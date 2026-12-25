<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;

class PublicMediaController extends Controller
{
    public function search(Request $request): JsonResponse
    {
        $validated = Validator::make($request->query(), [
            'query' => ['required', 'string', 'min:2', 'max:80'],
            'language' => ['sometimes', 'string', 'in:en-US,ar-SA'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:5'],
        ])->validate();

        $query = trim((string) $validated['query']);
        if (mb_strlen($query, 'UTF-8') < 2) {
            return $this->failure('invalid_search_request', 422);
        }

        $language = $validated['language'] ?? 'en-US';
        $alternateLanguage = $language === 'ar-SA' ? 'en-US' : 'ar-SA';
        $page = (int) ($validated['page'] ?? 1);
        $tokens = $this->searchTokens($query);

        if ($tokens === []) {
            return $this->failure('invalid_search_request', 422);
        }

        // Search both TMDB locales so either language can find original titles
        // as well as translated metadata.
        $primary = $this->tmdb('search/multi', [
            'query' => $query,
            'include_adult' => 'false',
            'language' => $language,
            'page' => $page,
        ]);

        if ($primary instanceof JsonResponse) {
            return $primary;
        }

        $alternate = $this->tmdb('search/multi', [
            'query' => $query,
            'include_adult' => 'false',
            'language' => $alternateLanguage,
            'page' => $page,
        ]);

        $rawResults = $primary['results'] ?? [];
        if (is_array($alternate)) {
            $rawResults = array_merge($rawResults, $alternate['results'] ?? []);
        }

        $results = $this->matchingSearchResults($rawResults, $tokens);
        $correctedQuery = null;

        // On weak exact matches, compare words against a cached TMDB trending
        // title vocabulary and retry only when a safe close correction exists.
        if (count($results) < 3) {
            $trending = $this->tmdb('trending/all/week', [
                'language' => $language,
            ]);

            if (is_array($trending)) {
                $candidateQuery = $this->correctSearchQuery(
                    $query,
                    $tokens,
                    $trending['results'] ?? [],
                );

                if ($candidateQuery !== null && $candidateQuery !== $query) {
                    $correctedTokens = $this->searchTokens($candidateQuery);
                    $correctedPrimary = $this->tmdb('search/multi', [
                        'query' => $candidateQuery,
                        'include_adult' => 'false',
                        'language' => $language,
                        'page' => $page,
                    ]);

                    $correctedRaw = is_array($correctedPrimary)
                        ? ($correctedPrimary['results'] ?? [])
                        : [];

                    $correctedAlternate = $this->tmdb('search/multi', [
                        'query' => $candidateQuery,
                        'include_adult' => 'false',
                        'language' => $alternateLanguage,
                        'page' => $page,
                    ]);

                    if (is_array($correctedAlternate)) {
                        $correctedRaw = array_merge(
                            $correctedRaw,
                            $correctedAlternate['results'] ?? [],
                        );
                    }

                    $correctedResults = $this->matchingSearchResults(
                        $correctedRaw,
                        $correctedTokens,
                    );

                    if ($correctedResults !== []) {
                        $correctedQuery = $candidateQuery;
                        $results = $this->mergeSearchResults($correctedResults, $results);
                    }
                }
            }
        }

        return response()->json([
            'success' => true,
            'query' => $query,
            'corrected_query' => $correctedQuery,
            'language' => $language,
            'page' => $page,
            'total_pages' => max(
                1,
                min(500, (int) ($primary['total_pages'] ?? 1)),
                is_array($alternate) ? (int) ($alternate['total_pages'] ?? 1) : 1,
            ),
            'results' => array_slice($results, 0, 12),
        ])->header('Cache-Control', 'public, max-age=60');
    }

    /**
     * @return list<string>
     */
    private function searchTokens(string $value): array
    {
        $normalized = $this->normalizeSearchText($value);
        $tokens = preg_split('/\s+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter(
            $tokens,
            fn (string $token): bool => mb_strlen($token, 'UTF-8') >= 2,
        )));
    }

    private function normalizeSearchText(string $value): string
    {
        $value = mb_strtolower($value, 'UTF-8');
        $value = strtr($value, [
            'أ' => 'ا',
            'إ' => 'ا',
            'آ' => 'ا',
            'ٱ' => 'ا',
            'ى' => 'ي',
            'ئ' => 'ي',
            'ؤ' => 'و',
        ]);
        $value = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $value) ?? $value;
        $value = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value) ?? $value;

        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }

    /**
     * @param list<array<string, mixed>> $results
     * @param list<string> $tokens
     * @return list<array<string, mixed>>
     */
    private function matchingSearchResults(array $results, array $tokens): array
    {
        $matched = [];

        foreach ($results as $result) {
            if (! is_array($result)
                || ! in_array($result['media_type'] ?? null, ['movie', 'tv'], true)
                || ($result['adult'] ?? false) === true
                || ! isset($result['id'])) {
                continue;
            }

            $titleText = implode(' ', array_filter([
                $result['title'] ?? null,
                $result['name'] ?? null,
                $result['original_title'] ?? null,
                $result['original_name'] ?? null,
            ], 'is_string'));

            $titleTokens = $this->searchTokens($titleText);
            $matchedTerms = [];

            foreach ($tokens as $token) {
                foreach ($titleTokens as $titleToken) {
                    if (str_contains($titleToken, $token) || str_starts_with($token, $titleToken)) {
                        $matchedTerms[] = $token;
                        break;
                    }
                }
            }

            // Every suggestion must match at least one requested word in a
            // localized or original title/name. People and adult media are out.
            if ($matchedTerms === []) {
                continue;
            }

            $projection = $this->only($result, [
                'id', 'media_type', 'title', 'name', 'original_title',
                'original_name', 'overview', 'poster_path', 'backdrop_path',
                'release_date', 'first_air_date', 'vote_average',
                'vote_count', 'genre_ids', 'original_language', 'popularity',
            ]);
            $projection['matched_terms'] = $matchedTerms;
            $key = $projection['media_type'].':'.$projection['id'];

            if (! isset($matched[$key])) {
                $matched[$key] = $projection;
            } else {
                // The requested locale is added first; fill it from the
                // alternate locale only where translated title fields are absent.
                $matched[$key] = array_merge($projection, $matched[$key]);
            }
        }

        return array_values($matched);
    }

    /**
     * @param list<array<string, mixed>> $preferred
     * @param list<array<string, mixed>> $fallback
     * @return list<array<string, mixed>>
     */
    private function mergeSearchResults(array $preferred, array $fallback): array
    {
        $merged = [];

        foreach (array_merge($preferred, $fallback) as $result) {
            $key = ($result['media_type'] ?? '').':'.($result['id'] ?? '');
            if ($key === ':' || isset($merged[$key])) {
                continue;
            }

            $merged[$key] = $result;
        }

        return array_values($merged);
    }

    /**
     * @param list<string> $tokens
     * @param list<array<string, mixed>> $trending
     */
    private function correctSearchQuery(string $query, array $tokens, array $trending): ?string
    {
        $vocabulary = [];

        foreach ($trending as $item) {
            if (! is_array($item)) {
                continue;
            }

            $title = implode(' ', array_filter([
                $item['title'] ?? null,
                $item['name'] ?? null,
                $item['original_title'] ?? null,
                $item['original_name'] ?? null,
            ], 'is_string'));

            foreach ($this->searchTokens($title) as $word) {
                $vocabulary[$word] = $word;
            }
        }

        if ($vocabulary === []) {
            return null;
        }

        $corrected = [];
        $changed = false;

        foreach ($tokens as $token) {
            $length = mb_strlen($token, 'UTF-8');
            if ($length < 4) {
                $corrected[] = $token;
                continue;
            }

            $bestWord = null;
            $bestDistance = PHP_INT_MAX;

            foreach ($vocabulary as $candidate) {
                $candidateLength = mb_strlen($candidate, 'UTF-8');
                if (abs($candidateLength - $length) > 1) {
                    continue;
                }

                $distance = $this->unicodeEditDistance($token, $candidate);
                if ($distance < $bestDistance) {
                    $bestDistance = $distance;
                    $bestWord = $candidate;
                }

                if ($bestDistance === 0) {
                    break;
                }
            }

            $threshold = $length >= 8 ? 2 : 1;
            if ($bestWord !== null && $bestDistance > 0 && $bestDistance <= $threshold) {
                $corrected[] = $bestWord;
                $changed = true;
            } else {
                $corrected[] = $token;
            }
        }

        return $changed ? implode(' ', $corrected) : null;
    }

    private function unicodeEditDistance(string $left, string $right): int
    {
        $leftCharacters = preg_split('//u', $left, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $rightCharacters = preg_split('//u', $right, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $rightLength = count($rightCharacters);
        $previous = range(0, $rightLength);

        foreach ($leftCharacters as $leftIndex => $leftCharacter) {
            $current = [$leftIndex + 1];

            for ($rightIndex = 0; $rightIndex < $rightLength; $rightIndex++) {
                $cost = $leftCharacter === $rightCharacters[$rightIndex] ? 0 : 1;
                $current[] = min(
                    $current[$rightIndex] + 1,
                    $previous[$rightIndex + 1] + 1,
                    $previous[$rightIndex] + $cost,
                );
            }

            $previous = $current;
        }

        return $previous[$rightLength];
    }

    public function movie(Request $request, string $movieId): JsonResponse
    {
        $validated = Validator::make($request->query(), [
            'language' => ['sometimes', 'string', 'regex:/^[a-z]{2}(?:-[A-Z]{2})?$/'],
        ])->validate();

        $movie = $this->tmdb('movie/'.$movieId, [
            'language' => $validated['language'] ?? 'en-US',
        ]);

        if ($movie instanceof JsonResponse) {
            return $movie;
        }

        return $this->publicResponse([
            'success' => true,
            'media' => $this->only($movie, [
                'id', 'adult', 'backdrop_path', 'genres', 'original_language',
                'original_title', 'overview', 'poster_path', 'release_date',
                'runtime', 'status', 'tagline', 'title', 'vote_average', 'vote_count',
            ]),
        ]);
    }

    public function tv(Request $request, string $seriesId): JsonResponse
    {
        $validated = Validator::make($request->query(), [
            'language' => ['sometimes', 'string', 'regex:/^[a-z]{2}(?:-[A-Z]{2})?$/'],
            'season' => ['sometimes', 'integer', 'min:0', 'max:999'],
            'episode' => ['sometimes', 'integer', 'min:1', 'max:9999'],
        ])->validate();

        if (array_key_exists('episode', $validated) && array_key_exists('season', $validated) === false) {
            return $this->failure('invalid_media_request', 422);
        }

        $language = $validated['language'] ?? 'en-US';
        $media = $this->tmdb('tv/'.$seriesId, ['language' => $language]);

        if ($media instanceof JsonResponse) {
            return $media;
        }

        $season = null;
        $episode = null;
        if (array_key_exists('season', $validated)) {
            $seasonNumber = (int) $validated['season'];
            $season = $this->tmdb('tv/'.$seriesId.'/season/'.$seasonNumber, [
                'language' => $language,
            ]);

            if ($season instanceof JsonResponse) {
                return $season;
            }

            if (array_key_exists('episode', $validated)) {
                $episodeNumber = (int) $validated['episode'];
                $episode = $this->tmdb(
                    'tv/'.$seriesId.'/season/'.$seasonNumber.'/episode/'.$episodeNumber,
                    ['language' => $language],
                );

                if ($episode instanceof JsonResponse) {
                    return $episode;
                }
            }
        }

        return $this->publicResponse([
            'success' => true,
            'media' => $this->only($media, [
                'id', 'adult', 'backdrop_path', 'episode_run_time', 'first_air_date',
                'genres', 'last_air_date', 'name', 'number_of_episodes',
                'number_of_seasons', 'original_language', 'original_name',
                'overview', 'poster_path', 'status', 'vote_average', 'vote_count',
            ]),
            'season' => $season === null ? null : $this->only($season, [
                'id', 'air_date', 'name', 'overview', 'poster_path',
                'season_number', 'vote_average',
            ]),
            'episode' => $episode === null ? null : $this->only($episode, [
                'id', 'air_date', 'episode_number', 'name', 'overview',
                'runtime', 'season_number', 'still_path', 'vote_average',
            ]),
        ]);
    }

    /**
     * Read-only metadata proxy. The TMDB credential never leaves the server.
     *
     * @return array<string, mixed>|JsonResponse
     */
    private function tmdb(string $path, array $query): array|JsonResponse
    {
        $apiKey = trim((string) config('services.tmdb.api_key', ''));
        if ($apiKey === '') {
            return $this->failure('metadata_not_configured', 503);
        }

        $cacheKey = 'raven23:public-media:v1:'.hash(
            'sha256',
            $path.'|'.json_encode($query, JSON_THROW_ON_ERROR),
        );

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $baseUrl = rtrim((string) config('services.tmdb.base_url', 'https://api.themoviedb.org/3'), '/');

        try {
            $response = Http::acceptJson()
                ->timeout(8)
                ->get($baseUrl.'/'.$path, ['api_key' => $apiKey] + $query);
        } catch (ConnectionException) {
            return $this->failure('metadata_unavailable', 503);
        }

        if ($response->status() === 404) {
            return $this->failure('media_not_found', 404);
        }

        if ($response->successful() === false) {
            return $this->failure('metadata_unavailable', 502);
        }

        $payload = $response->json();
        if (is_array($payload) === false) {
            return $this->failure('metadata_unavailable', 502);
        }

        Cache::put($cacheKey, $payload, now()->addMinutes(30));

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $fields
     * @return array<string, mixed>
     */
    private function only(array $payload, array $fields): array
    {
        return array_intersect_key($payload, array_flip($fields));
    }

    private function publicResponse(array $payload): JsonResponse
    {
        return response()->json($payload)->header('Cache-Control', 'public, max-age=300');
    }

    private function failure(string $code, int $status): JsonResponse
    {
        $message = match ($status) {
            404 => 'The requested media was not found.',
            422 => 'The public media request is invalid.',
            default => 'Media metadata is temporarily unavailable.',
        };

        return response()->json([
            'success' => false,
            'code' => $code,
            'message' => $message,
        ], $status)->header('Cache-Control', 'no-store');
    }
}
