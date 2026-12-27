<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SubtitleProviders\OpenSubtitlesAccountClient;
use Illuminate\Http\Client\Response as UpstreamResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

class PublicSubtitleController extends Controller
{
    private const MAX_SHARED_SUBTITLE_CACHE_BYTES = 8388608;

    private const SHARED_SUBTITLE_CACHE_DAYS = 180;

    private const OPEN_SUBTITLES_BASE = 'https://api.opensubtitles.com/api/v1';

    private const SUBSOURCE_BASE = 'https://api.subsource.net/api/v1';

    private const ARABICSUBS_BASE = 'https://arabicsubs.com/api/v1';

    private const MAX_DOWNLOAD_BYTES = 25165824;

    private readonly OpenSubtitlesAccountClient $openSubtitlesAccount;

    public function __construct(OpenSubtitlesAccountClient $openSubtitlesAccount)
    {
        $this->openSubtitlesAccount = $openSubtitlesAccount;
    }

    public function search(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tmdb_id' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'imdb_id' => ['nullable', 'string', 'regex:/^tt\d{5,12}$/i'],
            'media_type' => ['required', 'string', 'in:movie,tv,anime'],
            'title' => ['required', 'string', 'min:1', 'max:180'],
            'year' => ['nullable', 'integer', 'between:1900,2200'],
            'season' => ['nullable', 'integer', 'min:0', 'max:999', 'required_unless:media_type,movie'],
            'episode' => ['nullable', 'integer', 'min:1', 'max:9999', 'required_unless:media_type,movie'],
            'language' => ['sometimes', 'string', 'regex:/^[a-z]{2,3}$/i'],
        ]);

        $criteria = [
            'tmdb_id' => (int) $validated['tmdb_id'],
            'imdb_id' => strtolower(trim((string) ($validated['imdb_id'] ?? ''))),
            'media_type' => $validated['media_type'],
            'title' => trim($validated['title']),
            'year' => isset($validated['year']) ? (int) $validated['year'] : null,
            'season' => isset($validated['season']) ? (int) $validated['season'] : null,
            'episode' => isset($validated['episode']) ? (int) $validated['episode'] : null,
            'language' => $this->normaliseLanguage((string) ($validated['language'] ?? 'ar')),
        ];

        $cacheKey = 'raven23:public-subtitles:v2:'.hash(
            'sha256',
            json_encode($criteria, JSON_THROW_ON_ERROR),
        );
        $catalogueCacheHit = Cache::has($cacheKey);
        $results = Cache::get($cacheKey);

        if (is_array($results) === false) {
            try {
                $results = Cache::lock($cacheKey.':lock', 90)->block(35, function () use ($cacheKey, $criteria): array {
                    $cached = Cache::get($cacheKey);
                    if (is_array($cached)) {
                        return $cached;
                    }

                    // Keep the complete catalogue, including every alternative.
                    // A single-flight lock prevents simultaneous users from
                    // multiplying the same provider searches and quota usage.
                    $catalogue = array_merge(
                        $this->searchOpenSubtitles($criteria),
                        $this->searchSubSource($criteria),
                        $this->searchArabicSubs($criteria),
                    );
                    Cache::put(
                        $cacheKey,
                        $catalogue,
                        now()->addSeconds($catalogue === [] ? 600 : 1209600),
                    );

                    return $catalogue;
                });
            } catch (LockTimeoutException) {
                $results = Cache::get($cacheKey);
                if (is_array($results) === false) {
                    return $this->failure('subtitle_search_temporarily_unavailable', 503)
                        ->header('Retry-After', '3');
                }
            }
        }

        $results = $this->signDownloadCapabilities($results);

        return response()->json([
            'success' => true,
            'data' => array_values($results),
        ])
            ->header('Cache-Control', 'private, max-age=300')
            ->header('X-RAVEN23-Subtitle-Catalogue-Cache', $catalogueCacheHit ? 'hit' : 'miss');
    }

    public function download(Request $request, string $provider, int $fileId): Response|JsonResponse
    {
        if ($fileId < 1) {
            return $this->failure('invalid_subtitle_request', 422);
        }

        if (in_array($provider, ['opensubtitles', 'subsource', 'arabicsubs'], true) === false) {
            return $this->failure('subtitle_provider_not_found', 404);
        }

        $language = $this->normalizeSubtitleLanguage($request->query('lang'));
        if ($this->hasValidDownloadCapability($request, $provider, $fileId, $language) === false) {
            return $this->failure('invalid_download_capability', 403);
        }

        return $this->downloadWithSharedCache($provider, $fileId, $language);
    }

    /**
     * @param array<string, mixed> $criteria
     * @return list<array<string, mixed>>
     */
    private function searchOpenSubtitles(array $criteria): array
    {
        $apiKey = trim((string) config('services.opensubtitles.api_key', ''));
        if ($apiKey === '' || $this->reserveOpenSubtitlesRequest() === false) {
            return [];
        }

        $isMovie = $criteria['media_type'] === 'movie';
        $parameters = [
            'ai_translated' => 'exclude',
            'languages' => $criteria['language'],
            'order_by' => 'download_count',
            'order_direction' => 'desc',
            'type' => $isMovie ? 'movie' : 'episode',
        ];

        if ($isMovie) {
            $parameters['tmdb_id'] = (string) $criteria['tmdb_id'];
        } else {
            $parameters['parent_tmdb_id'] = (string) $criteria['tmdb_id'];
            $parameters['season_number'] = (string) $criteria['season'];
            $parameters['episode_number'] = (string) $criteria['episode'];
        }

        ksort($parameters);

        try {
            $context = $this->openSubtitlesAccount->searchContext();
            $response = Http::acceptJson()
                ->withHeaders($context['headers'])
                ->timeout(8)
                ->get($context['base_url'].'/subtitles', $parameters);

            if ($response->successful() === false || is_array($response->json('data')) === false) {
                return [];
            }

            $results = [];
            foreach ($response->json('data') as $item) {
                if (is_array($item) === false || is_array($item['attributes'] ?? null) === false) {
                    continue;
                }

                $attributes = $item['attributes'];
                $language = $this->normaliseLanguage((string) ($attributes['language'] ?? ''));
                if ($language !== $criteria['language']) {
                    continue;
                }

                if ($this->isTruthy($attributes['ai_translated'] ?? false)
                    || $this->isTruthy($attributes['machine_translated'] ?? false)) {
                    continue;
                }

                $files = $attributes['files'] ?? [];
                if (is_array($files) === false) {
                    continue;
                }

                $uploader = is_array($attributes['uploader'] ?? null)
                    ? $attributes['uploader']
                    : [];

                foreach ($files as $file) {
                    if (is_array($file) === false) {
                        continue;
                    }

                    $fileId = filter_var($file['file_id'] ?? null, FILTER_VALIDATE_INT);
                    if (empty($fileId) || $fileId < 1) {
                        continue;
                    }

                    $fileName = (string) ($file['file_name'] ?? '');
                    $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
                    $results[] = [
                        'id' => 'raven23_opensubtitles_'.$fileId,
                        'url' => 'raven23-api://opensubtitles/'.$fileId,
                        'flagUrl' => '',
                        'format' => in_array($extension, ['srt', 'vtt', 'ass', 'ssa'], true) ? $extension : 'auto',
                        'encoding' => 'UTF-8/auto',
                        'display' => $this->languageName($language),
                        'language' => $language,
                        'media' => $isMovie ? 'movie' : 'tv',
                        'isHearingImpaired' => $this->isTruthy($attributes['hearing_impaired'] ?? false),
                        'release' => (string) ($attributes['release'] ?? $fileName),
                        'source' => 'OpenSubtitles',
                        'translationType' => 'human',
                        'isExactIdentity' => true,
                        'downloadCount' => $this->nullableInt($attributes['download_count'] ?? null),
                        'newDownloadCount' => $this->nullableInt($attributes['new_download_count'] ?? null),
                        'providerRating' => $this->nullableFloat($attributes['ratings'] ?? null),
                        'providerVotes' => $this->nullableInt($attributes['votes'] ?? null),
                        'frameRate' => $this->nullableFloat($attributes['fps'] ?? null),
                        'uploaderName' => $uploader['name'] ?? null,
                        'uploaderRank' => $uploader['rank'] ?? null,
                        'isTrustedUploader' => $this->nullableBool($attributes['from_trusted'] ?? null),
                        'foreignParts' => $this->nullableBool($attributes['foreign_parts_only'] ?? null),
                        'createdAt' => $attributes['upload_date'] ?? null,
                    ];
                }
            }

            return $results;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param array<string, mixed> $criteria
     * @return list<array<string, mixed>>
     */
    private function searchSubSource(array $criteria): array
    {
        $apiKey = trim((string) config('services.subsource.api_key', ''));
        $languageName = $this->subSourceLanguageName($criteria['language']);
        $imdbId = $criteria['imdb_id'];

        if ($apiKey === '' || $languageName === null || $imdbId === ''
            || $this->reserveSubSourceRequest() === false) {
            return [];
        }

        try {
            $headers = [
                'X-API-Key' => $apiKey,
                'Accept' => 'application/json, application/zip, */*',
            ];
            $isMovie = $criteria['media_type'] === 'movie';

            $movieResponse = Http::acceptJson()
                ->withHeaders($headers)
                ->timeout(8)
                ->get(self::SUBSOURCE_BASE.'/movies/search', [
                    'searchType' => 'imdb',
                    'imdb' => $imdbId,
                    'type' => $isMovie ? 'movie' : 'series',
                    ...($isMovie === false ? ['season' => (string) $criteria['season']] : []),
                ]);

            if ($movieResponse->successful() === false || is_array($movieResponse->json('data')) === false) {
                return [];
            }

            $movieId = null;
            foreach ($movieResponse->json('data') as $row) {
                if (is_array($row) === false) {
                    continue;
                }

                $returnedImdb = strtolower(trim((string) ($row['imdbId'] ?? '')));
                $rowType = strtolower(trim((string) ($row['type'] ?? '')));
                $typeMatches = $isMovie
                    ? $rowType === 'movie'
                    : in_array($rowType, ['series', 'tv'], true);
                $candidateId = $this->nullableInt($row['movieId'] ?? null);

                if ($candidateId && $candidateId > 0 && $returnedImdb === $imdbId && $typeMatches) {
                    $movieId = $candidateId;
                    break;
                }
            }

            if ($movieId === null) {
                return [];
            }

            if ($this->reserveSubSourceRequest() === false) {
                return [];
            }

            $subtitleResponse = Http::acceptJson()
                ->withHeaders($headers)
                ->timeout(8)
                ->get(self::SUBSOURCE_BASE.'/subtitles', [
                    'movieId' => (string) $movieId,
                    'language' => $languageName,
                    'page' => '1',
                    'limit' => '100',
                ]);

            if ($subtitleResponse->successful() === false || is_array($subtitleResponse->json('data')) === false) {
                return [];
            }

            $results = [];
            $seen = [];
            foreach ($subtitleResponse->json('data') as $row) {
                if (is_array($row) === false) {
                    continue;
                }

                $id = $this->nullableInt($row['subtitleId'] ?? $row['id'] ?? null);
                $rowLanguage = strtolower(trim((string) ($row['language'] ?? '')));
                $release = $this->releaseInfo($row['releaseInfo'] ?? '');
                $releaseType = strtolower(trim((string) ($row['releaseType'] ?? '')));

                if (empty($id) || $id < 1 || isset($seen[$id]) || $rowLanguage !== $languageName || $releaseType === 'trailer') {
                    continue;
                }

                if ($isMovie === false && $this->releaseMatchesEpisode($release, $criteria['season'], $criteria['episode']) === false) {
                    continue;
                }

                $seen[$id] = true;
                $rating = is_array($row['rating'] ?? null) ? $row['rating'] : [];
                $contributors = is_array($row['contributors'] ?? null) ? $row['contributors'] : [];
                $names = [];
                foreach ($contributors as $contributor) {
                    if (is_array($contributor) === false) {
                        continue;
                    }
                    $name = trim((string) ($contributor['displayname'] ?? ''));
                    if ($name !== '') {
                        $names[] = $name;
                    }
                }

                $results[] = [
                    'id' => 'raven23_subsource_'.$id,
                    'url' => 'raven23-api://subsource/'.$id,
                    'flagUrl' => '',
                    'format' => 'auto',
                    'encoding' => 'zip/auto',
                    'display' => $this->languageName($criteria['language']),
                    'language' => $criteria['language'],
                    'media' => $isMovie ? 'movie' : 'tv',
                    'isHearingImpaired' => $this->isTruthy($row['hearingImpaired'] ?? false),
                    'release' => $release,
                    'source' => 'SubSource',
                    'productionType' => $row['productionType'] ?? null,
                    'translationType' => $row['translationType'] ?? null,
                    'isExactIdentity' => true,
                    'releaseType' => $row['releaseType'] ?? null,
                    'downloadCount' => $this->nullableInt($row['downloads'] ?? null),
                    'ratingGood' => $this->nullableInt($rating['good'] ?? null),
                    'ratingBad' => $this->nullableInt($rating['bad'] ?? null),
                    'providerVotes' => $this->nullableInt($rating['total'] ?? null),
                    'frameRate' => $this->nullableFloat($row['framerate'] ?? null),
                    'uploaderName' => implode(', ', array_values(array_unique($names))),
                    'foreignParts' => $this->nullableBool($row['foreignParts'] ?? null),
                    'createdAt' => $row['createdAt'] ?? null,
                ];
            }

            return $results;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param array<string, mixed> $criteria
     * @return list<array<string, mixed>>
     */
    private function searchArabicSubs(array $criteria): array
    {
        $apiKey = trim((string) config('services.arabicsubs.api_key', ''));
        if ($apiKey === '' || $criteria['language'] !== 'ar') {
            return [];
        }

        $isMovie = $criteria['media_type'] === 'movie';
        $expectedType = $isMovie ? 'movie' : 'series';
        $titleCacheKey = 'raven23:arabicsubs:title:'.hash('sha256', json_encode([
            $criteria['tmdb_id'],
            $criteria['title'],
            $criteria['year'],
            $expectedType,
        ], JSON_THROW_ON_ERROR));

        try {
            $title = Cache::remember($titleCacheKey, now()->addDay(), function () use ($apiKey, $criteria, $expectedType): ?array {
                if ($this->reserveArabicSubsRequest() === false) {
                    return null;
                }

                $search = Http::acceptJson()
                    ->withToken($apiKey)
                    ->timeout(6)
                    ->get(self::ARABICSUBS_BASE.'/search', [
                        'q' => $criteria['title'],
                        'limit' => '25',
                    ]);

                if ($search->successful() === false || is_array($search->json('items')) === false) {
                    return null;
                }

                foreach ($search->json('items') as $candidate) {
                    if (is_array($candidate) === false) {
                        continue;
                    }

                    $candidateId = $this->nullableInt($candidate['id'] ?? null);
                    $candidateType = strtolower(trim((string) ($candidate['type'] ?? '')));
                    $candidateYear = $this->nullableInt($candidate['year'] ?? null);
                    $yearMatches = $criteria['year'] === null || $candidateYear === null || $candidateYear === $criteria['year'];

                    if (empty($candidateId) || $candidateType !== $expectedType || $yearMatches === false) {
                        continue;
                    }

                    if ($this->reserveArabicSubsRequest() === false) {
                        return null;
                    }

                    $details = Http::acceptJson()
                        ->withToken($apiKey)
                        ->timeout(6)
                        ->get(self::ARABICSUBS_BASE.'/titles/'.$candidateId);

                    $detail = $details->json('title');
                    if ($details->successful() === false || is_array($detail) === false) {
                        continue;
                    }

                    $provider = strtolower(trim((string) ($detail['provider'] ?? '')));
                    $providerId = trim((string) ($detail['providerId'] ?? ''));
                    $detailType = strtolower(trim((string) ($detail['type'] ?? '')));

                    if ($provider !== 'tmdb'
                        || $providerId !== (string) $criteria['tmdb_id']
                        || $detailType !== $expectedType) {
                        continue;
                    }

                    return [
                        'id' => $candidateId,
                        'title' => (string) ($detail['title'] ?? $candidate['title'] ?? $criteria['title']),
                        'year' => $this->nullableInt($detail['year'] ?? $candidate['year'] ?? null),
                    ];
                }

                return null;
            });

            if (is_array($title) === false || isset($title['id']) === false) {
                return [];
            }

            $subtitleCacheKey = 'raven23:arabicsubs:subtitles:'.hash('sha256', json_encode([
                $title['id'],
                $criteria['season'],
                $criteria['episode'],
            ], JSON_THROW_ON_ERROR));

            return Cache::remember($subtitleCacheKey, now()->addMinutes(5), function () use ($apiKey, $criteria, $title, $isMovie): array {
                if ($this->reserveArabicSubsRequest() === false) {
                    return [];
                }

                $query = [
                    'limit' => '100',
                    'offset' => '0',
                ];
                if ($isMovie === false) {
                    $query['season'] = (string) $criteria['season'];
                    $query['episode'] = (string) $criteria['episode'];
                }

                $response = Http::acceptJson()
                    ->withToken($apiKey)
                    ->timeout(6)
                    ->get(self::ARABICSUBS_BASE.'/titles/'.$title['id'].'/subtitles', $query);

                if ($response->successful() === false || is_array($response->json('items')) === false) {
                    return [];
                }

                $results = [];
                foreach ($response->json('items') as $row) {
                    if (is_array($row) === false) {
                        continue;
                    }

                    $id = $this->nullableInt($row['id'] ?? null);
                    if (empty($id) || $id < 1) {
                        continue;
                    }

                    $fileName = (string) ($row['originalFilename'] ?? '');
                    $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
                    $results[] = [
                        'id' => 'raven23_arabicsubs_'.$id,
                        'url' => 'raven23-api://arabicsubs/'.$id,
                        'flagUrl' => '',
                        'format' => in_array($extension, ['srt', 'ass', 'ssa', 'vtt'], true) ? $extension : 'auto',
                        'encoding' => 'UTF-8/auto',
                        'display' => 'Arabic',
                        'language' => 'ar',
                        'media' => $isMovie ? 'movie' : 'tv',
                        'isHearingImpaired' => $this->isTruthy($row['hearingImpaired'] ?? false),
                        'release' => (string) ($row['releaseLabel'] ?? $fileName),
                        'source' => 'ArabicSubs',
                        'translationType' => $row['translationType'] ?? null,
                        'isExactIdentity' => true,
                        'downloadCount' => $this->nullableInt($row['downloads'] ?? null),
                        'uploaderName' => $row['uploader']['name'] ?? null,
                        'createdAt' => $row['createdAt'] ?? null,
                    ];
                }

                return $results;
            });
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Resolve a provider file through the durable shared cache first.
     *
     * The database stores gzip-compressed subtitle bytes, not temporary provider
     * links or bearer tokens. A cache lock makes a cold download single-flight
     * across users and app instances.
     */
    private function downloadWithSharedCache(
        string $provider,
        int $fileId,
        string $language,
    ): Response|JsonResponse {
        // Only Arabic and English are eligible for community-wide storage.
        // Other languages remain downloadable but are never persisted or read
        // from this shared cache.
        if (in_array($language, ['ar', 'en'], true) === false) {
            return $this->downloadProviderFile($provider, $fileId)
                ->header('X-RAVEN23-Subtitle-Cache', 'not-eligible');
        }

        $cached = $this->sharedSubtitleFileResponse($provider, $fileId, $language);
        if ($cached !== null) {
            return $cached;
        }

        $lockKey = 'raven23:shared-subtitle-file:'.hash('sha256', $provider.'|'.$fileId);
        try {
            return Cache::lock($lockKey, 90)->block(35, function () use ($provider, $fileId, $language): Response|JsonResponse {
                $cached = $this->sharedSubtitleFileResponse($provider, $fileId, $language);
                if ($cached !== null) {
                    return $cached;
                }

                $response = $this->downloadProviderFile($provider, $fileId);
                if ($response instanceof Response && $response->getStatusCode() === 200) {
                    return $this->storeSharedSubtitleFile($provider, $fileId, $language, $response);
                }

                return $response;
            });
        } catch (LockTimeoutException) {
            $cached = $this->sharedSubtitleFileResponse($provider, $fileId, $language);
            if ($cached !== null) {
                return $cached;
            }

            return $this->failure('subtitle_download_pending', 503)
                ->header('Retry-After', '3');
        }
    }

    private function downloadProviderFile(string $provider, int $fileId): Response|JsonResponse
    {
        return match ($provider) {
            'opensubtitles' => $this->downloadOpenSubtitles($fileId),
            'subsource' => $this->downloadSubSource($fileId),
            'arabicsubs' => $this->downloadArabicSubs($fileId),
            default => $this->failure('subtitle_provider_not_found', 404),
        };
    }

    /**
     * Return a shared file only after checking its expiry, decoded size and SHA-256.
     */
    private function sharedSubtitleFileResponse(
        string $provider,
        int $fileId,
        string $language,
    ): ?Response {
        $row = DB::table('shared_subtitle_files')
            ->where('provider', $provider)
            ->where('provider_file_id', $fileId)
            ->where('language', $language)
            ->first();

        if ($row === null) {
            return null;
        }

        if ($row->expires_at === null || now()->greaterThanOrEqualTo($row->expires_at)) {
            DB::table('shared_subtitle_files')->where('id', $row->id)->delete();

            return null;
        }

        $compressed = base64_decode((string) $row->content_gzip, true);
        $body = is_string($compressed)
            ? @gzdecode($compressed, self::MAX_DOWNLOAD_BYTES + 1)
            : false;

        if (! is_string($body)
            || $body === ''
            || strlen($body) > self::MAX_DOWNLOAD_BYTES
            || ! hash_equals((string) $row->sha256, hash('sha256', $body))
            || strlen($body) !== (int) $row->size_bytes) {
            DB::table('shared_subtitle_files')->where('id', $row->id)->delete();

            return null;
        }

        return $this->sharedSubtitleResponse($provider, $fileId, $body, (string) $row->sha256, true);
    }

    private function storeSharedSubtitleFile(
        string $provider,
        int $fileId,
        string $language,
        Response $response,
    ): Response {
        $body = $response->getContent();
        if (! is_string($body)
            || $body === ''
            || strlen($body) > self::MAX_SHARED_SUBTITLE_CACHE_BYTES) {
            // Large provider files still work; they are simply not persisted in
            // PostgreSQL, keeping the shared cache bounded and safe to operate.
            return $response
                ->header('X-RAVEN23-Subtitle-Cache', 'not-stored')
                ->header('Cache-Control', 'private, max-age=300');
        }

        $compressed = gzencode($body, 6);
        if (! is_string($compressed)) {
            return $response
                ->header('X-RAVEN23-Subtitle-Cache', 'not-stored')
                ->header('Cache-Control', 'private, max-age=300');
        }

        $sha256 = hash('sha256', $body);
        $now = now();
        DB::table('shared_subtitle_files')->updateOrInsert(
            [
                'provider' => $provider,
                'provider_file_id' => $fileId,
            ],
            [
                'language' => $language,
                'content_gzip' => base64_encode($compressed),
                'sha256' => $sha256,
                'size_bytes' => strlen($body),
                'expires_at' => $now->copy()->addDays(self::SHARED_SUBTITLE_CACHE_DAYS),
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );

        return $this->sharedSubtitleResponse($provider, $fileId, $body, $sha256, false);
    }

    private function sharedSubtitleResponse(
        string $provider,
        int $fileId,
        string $body,
        string $sha256,
        bool $cacheHit,
    ): Response {
        return response($body, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="raven23-'.$provider.'-'.$fileId.'.bin"',
            'Cache-Control' => 'private, max-age=86400',
            'ETag' => '"'.$sha256.'"',
            'X-RAVEN23-Subtitle-Cache' => $cacheHit ? 'hit' : 'miss',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function downloadOpenSubtitles(int $fileId): Response|JsonResponse
    {
        if ($this->openSubtitlesAccount->hasApiKey() === false
            || $this->openSubtitlesAccount->isConfigured() === false) {
            return $this->failure('subtitle_provider_not_configured', 503);
        }
        if ($this->reserveOpenSubtitlesRequest() === false) {
            return $this->failure('provider_rate_limited', 429);
        }

        try {
            $tokenResponse = $this->openSubtitlesAccount->requestDownload($fileId);
            if ($tokenResponse === null) {
                return $this->failure('subtitle_provider_authentication_failed', 503);
            }

            $url = $tokenResponse->json('link');
            if ($tokenResponse->successful() === false || is_string($url) === false || $url === '') {
                return $this->failure('subtitle_download_unavailable', 503);
            }

            $download = $this->fetchAllowedDownload(
                $url,
                'opensubtitles.com',
                ['User-Agent' => 'RAVEN23 PRO v1.0', 'Accept' => '*/*'],
            );
            if ($download === null || $download->successful() === false) {
                return $this->failure('subtitle_download_unavailable', 503);
            }

            return $this->binarySubtitleResponse($download, $fileId);
        } catch (\Throwable) {
            return $this->failure('subtitle_download_unavailable', 503);
        }
    }

    private function downloadSubSource(int $fileId): Response|JsonResponse
    {
        $apiKey = trim((string) config('services.subsource.api_key', ''));
        if ($apiKey === '') {
            return $this->failure('subtitle_provider_not_configured', 503);
        }
        if ($this->reserveSubSourceRequest() === false) {
            return $this->failure('provider_rate_limited', 429);
        }

        try {
            $download = $this->fetchAllowedDownload(
                self::SUBSOURCE_BASE.'/subtitles/'.$fileId.'/download',
                'subsource.net',
                ['X-API-Key' => $apiKey, 'Accept' => '*/*'],
            );

            if ($download === null || $download->successful() === false) {
                return $this->failure('subtitle_download_unavailable', 503);
            }

            return $this->binarySubtitleResponse($download, $fileId);
        } catch (\Throwable) {
            return $this->failure('subtitle_download_unavailable', 503);
        }
    }

    private function downloadArabicSubs(int $fileId): Response|JsonResponse
    {
        $apiKey = trim((string) config('services.arabicsubs.api_key', ''));
        if ($apiKey === '') {
            return $this->failure('subtitle_provider_not_configured', 503);
        }
        if ($this->reserveArabicSubsRequest() === false) {
            return $this->failure('provider_rate_limited', 429);
        }

        try {
            $download = $this->fetchAllowedDownload(
                self::ARABICSUBS_BASE.'/subtitles/'.$fileId.'/download',
                'arabicsubs.com',
                ['Authorization' => 'Bearer '.$apiKey, 'Accept' => '*/*'],
            );

            if ($download === null || $download->successful() === false) {
                return $this->failure('subtitle_download_unavailable', 503);
            }

            return $this->binarySubtitleResponse($download, $fileId);
        } catch (\Throwable) {
            return $this->failure('subtitle_download_unavailable', 503);
        }
    }

    /**
     * Follow only HTTPS redirects that stay inside the selected provider's domain.
     *
     * @param array<string, string> $headers
     */
    private function fetchAllowedDownload(string $url, string $allowedDomain, array $headers = []): ?UpstreamResponse
    {
        for ($attempt = 0; $attempt < 4; $attempt++) {
            if ($this->isAllowedProviderUrl($url, $allowedDomain) === false) {
                return null;
            }

            $response = Http::withOptions(['allow_redirects' => false])
                ->withHeaders($headers)
                ->timeout(20)
                ->get($url);

            if (in_array($response->status(), [301, 302, 303, 307, 308], true) === false) {
                return $response;
            }

            $location = trim((string) $response->header('Location'));
            if ($location === '') {
                return null;
            }

            $url = $this->resolveRedirectUrl($url, $location);
            if ($url === '') {
                return null;
            }
        }

        return null;
    }

    private function isAllowedProviderUrl(string $url, string $allowedDomain): bool
    {
        $parts = parse_url($url);
        if (is_array($parts) === false
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['port'])) {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($allowedDomain === 'opensubtitles.com' && $host === 'dl.opensubtitles.org') {
            return true;
        }

        return $host === $allowedDomain || str_ends_with($host, '.'.$allowedDomain);
    }

    private function resolveRedirectUrl(string $baseUrl, string $location): string
    {
        if (str_starts_with($location, 'https://')) {
            return $location;
        }

        $base = parse_url($baseUrl);
        if (is_array($base) === false || isset($base['host']) === false || str_starts_with($location, '/') === false) {
            return '';
        }

        return 'https://'.$base['host'].$location;
    }

    private function binarySubtitleResponse(UpstreamResponse $upstream, int $fileId): Response|JsonResponse
    {
        $body = $upstream->body();
        if ($body === '' || strlen($body) > self::MAX_DOWNLOAD_BYTES) {
            return $this->failure('subtitle_download_unavailable', 503);
        }

        return response($body, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="raven23-subtitle-'.$fileId.'.bin"',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function reserveOpenSubtitlesRequest(): bool
    {
        return $this->reserveProviderRequest('opensubtitles', [
            'second' => [4, 1],
        ]);
    }

    private function reserveSubSourceRequest(): bool
    {
        return $this->reserveProviderRequest('subsource', [
            'minute' => [50, 60],
            'hour' => [1700, 3600],
            'day' => [6800, 86400],
        ]);
    }

    private function reserveArabicSubsRequest(): bool
    {
        return $this->reserveProviderRequest('arabicsubs', [
            'minute' => [4, 60],
            'day' => [180, 86400],
            'month' => [4500, 2592000],
        ]);
    }

    /**
     * Reserve one request against each provider-wide safety window.
     *
     * @param array<string, array{0: int, 1: int}> $windows
     */
    private function reserveProviderRequest(string $provider, array $windows): bool
    {
        foreach ($windows as $window => [$limit]) {
            $key = 'raven23:provider:'.$provider.':'.$window;
            if (RateLimiter::tooManyAttempts($key, $limit)) {
                return false;
            }
        }

        foreach ($windows as $window => [, $decaySeconds]) {
            RateLimiter::hit(
                'raven23:provider:'.$provider.':'.$window,
                $decaySeconds,
            );
        }

        return true;
    }

    /**
     * @param list<array<string, mixed>> $results
     * @return list<array<string, mixed>>
     */
    private function signDownloadCapabilities(array $results): array
    {
        $key = trim((string) config('app.key', ''));
        if ($key === '') {
            return [];
        }

        $signed = [];
        foreach ($results as $result) {
            $parts = parse_url((string) ($result['url'] ?? ''));
            $provider = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
            $path = is_array($parts) ? trim((string) ($parts['path'] ?? ''), '/') : '';
            $fileId = ctype_digit($path) ? (int) $path : 0;

            if (in_array($provider, ['opensubtitles', 'subsource', 'arabicsubs'], true) === false
                || $fileId < 1) {
                continue;
            }

            $language = $this->normalizeSubtitleLanguage($result['language'] ?? null);
            $expires = now()->addMinutes(30)->timestamp;
            $signature = hash_hmac(
                'sha256',
                $this->downloadCapabilityPayload($provider, $fileId, $language, $expires),
                $key,
            );

            $result['url'] = 'raven23-api://'.$provider.'/'.$fileId.'?'.http_build_query([
                'lang' => $language,
                'expires' => $expires,
                'signature' => $signature,
            ]);
            $signed[] = $result;
        }

        return $signed;
    }

    private function hasValidDownloadCapability(
        Request $request,
        string $provider,
        int $fileId,
        string $language,
    ): bool {
        $key = trim((string) config('app.key', ''));
        $expiresRaw = (string) $request->query('expires', '');
        $signature = strtolower((string) $request->query('signature', ''));
        $queryLanguage = $this->normalizeSubtitleLanguage($request->query('lang'));

        if ($key === ''
            || ! hash_equals($language, $queryLanguage)
            || ctype_digit($expiresRaw) === false
            || preg_match('/^[a-f0-9]{64}$/D', $signature) !== 1) {
            return false;
        }

        $expires = (int) $expiresRaw;
        $now = now()->timestamp;
        if ($expires < $now || $expires > $now + 31 * 60) {
            return false;
        }

        $expected = hash_hmac(
            'sha256',
            $this->downloadCapabilityPayload($provider, $fileId, $language, $expires),
            $key,
        );

        return hash_equals($expected, $signature);
    }

    private function normalizeSubtitleLanguage(mixed $value): string
    {
        if (! is_string($value)) {
            return 'und';
        }

        $normalized = strtolower(str_replace('_', '-', trim($value)));
        $primary = explode('-', $normalized, 2)[0];

        return match ($primary) {
            'ar', 'ara', 'arabic' => 'ar',
            'en', 'eng', 'english' => 'en',
            default => preg_match('/^[a-z]{2,8}$/D', $primary) === 1
                ? $primary
                : 'und',
        };
    }

    private function downloadCapabilityPayload(
        string $provider,
        int $fileId,
        string $language,
        int $expires,
    ): string {
        return strtolower($provider).'|'.$fileId.'|'.$language.'|'.$expires;
    }

    private function releaseMatchesEpisode(string $release, int $season, int $episode): bool
    {
        if (preg_match('/E\d+\s*-\s*E?\d+/i', $release) === 1) {
            return false;
        }

        if (preg_match('/S0*(\d+)[ ._-]*E0*(\d+)(?!\d)/i', $release, $match) === 1) {
            return (int) $match[1] === $season && (int) $match[2] === $episode;
        }

        if (preg_match('/(?<![a-z0-9])(\d+)x0*(\d+)(?!\d)/i', $release, $match) === 1) {
            return (int) $match[1] === $season && (int) $match[2] === $episode;
        }

        if (preg_match('/(?<![a-z0-9])E0*(\d+)(?!\d)/i', $release, $match) === 1
            && preg_match('/S0*\d+/i', $release) !== 1) {
            return (int) $match[1] === $episode;
        }

        return false;
    }

    private function releaseInfo(mixed $value): string
    {
        if (is_array($value)) {
            return implode(' | ', array_values(array_filter(array_map(
                static fn ($item): string => trim((string) $item),
                $value,
            ))));
        }

        return trim((string) $value);
    }

    private function normaliseLanguage(string $language): string
    {
        $code = strtolower(trim(explode('-', str_replace('_', '-', $language))[0]));

        return match ($code) {
            'ara', 'arabic' => 'ar',
            'eng', 'english' => 'en',
            default => $code,
        };
    }

    private function languageName(string $language): string
    {
        return match ($language) {
            'ar' => 'Arabic',
            'en' => 'English',
            'es' => 'Spanish',
            'fr' => 'French',
            'de' => 'German',
            'ja' => 'Japanese',
            'ko' => 'Korean',
            'zh' => 'Chinese',
            'it' => 'Italian',
            'pt' => 'Portuguese',
            'ru' => 'Russian',
            'tr' => 'Turkish',
            default => strtoupper($language),
        };
    }

    private function subSourceLanguageName(string $language): ?string
    {
        return [
            'ar' => 'arabic',
            'bg' => 'bulgarian',
            'zh' => 'chinese',
            'hr' => 'croatian',
            'cs' => 'czech',
            'da' => 'danish',
            'nl' => 'dutch',
            'en' => 'english',
            'et' => 'estonian',
            'fi' => 'finnish',
            'fr' => 'french',
            'de' => 'german',
            'el' => 'greek',
            'he' => 'hebrew',
            'hi' => 'hindi',
            'hu' => 'hungarian',
            'id' => 'indonesian',
            'it' => 'italian',
            'ja' => 'japanese',
            'ko' => 'korean',
            'lv' => 'latvian',
            'lt' => 'lithuanian',
            'ms' => 'malay',
            'no' => 'norwegian',
            'pl' => 'polish',
            'pt' => 'portuguese',
            'ro' => 'romanian',
            'ru' => 'russian',
            'sr' => 'serbian',
            'sk' => 'slovak',
            'sl' => 'slovenian',
            'es' => 'spanish',
            'sv' => 'swedish',
            'th' => 'thai',
            'tr' => 'turkish',
            'uk' => 'ukrainian',
        ][$language] ?? null;
    }

    private function isTruthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT);

        return $parsed === false ? null : $parsed;
    }

    private function nullableFloat(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    private function nullableBool(mixed $value): ?bool
    {
        if ($value === null) {
            return null;
        }

        return $this->isTruthy($value);
    }

    private function failure(string $code, int $status): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => $code,
            'message' => 'Subtitle service is temporarily unavailable.',
        ], $status)->header('Cache-Control', 'no-store');
    }
}
