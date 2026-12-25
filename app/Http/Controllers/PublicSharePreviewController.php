<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\PublicMediaController;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class PublicSharePreviewController extends Controller
{
    private const TMDB_IMAGE_BASE = 'https://image.tmdb.org/t/p';

    public function movie(
        Request $request,
        string $movieId,
        PublicMediaController $mediaController,
    ): Response {
        abort_unless(ctype_digit($movieId), 404);

        $language = $this->language($request);
        $apiRequest = Request::create(
            '/api/v1/public/media/movie/'.$movieId,
            'GET',
            ['language' => $language],
        );
        $upstream = $mediaController->movie($apiRequest, $movieId);
        $payload = $upstream->getData(true);

        if ($upstream->getStatusCode() !== 200 || ! is_array($payload['media'] ?? null)) {
            return $this->unavailable($request, $upstream->getStatusCode(), $this->siteUrl().'/m/'.$movieId, $language);
        }

        $media = $payload['media'];
        $title = $this->firstText($media, ['title', 'original_title']) ?? 'Movie';
        $description = $this->description(
            $media['overview'] ?? null,
            'Discover '.$title.' and open it in RAVEN23.',
        );
        $imagePath = $media['poster_path'] ?? $media['backdrop_path'] ?? null;
        $imageSize = isset($media['poster_path']) ? 'w780' : 'w1280';

        return $this->renderPreview(
            $request,
            title: $title,
            description: $description,
            imageUrl: $this->tmdbImage($imagePath, $imageSize),
            imageAlt: $title.' poster',
            canonicalUrl: $this->siteUrl().'/m/'.$movieId,
            mediaLabel: 'MOVIE',
            detailLabel: $this->releaseYear($media['release_date'] ?? null),
            language: $language,
        );
    }

    public function tv(
        Request $request,
        string $shareId,
        PublicMediaController $mediaController,
    ): Response {
        if (! preg_match('/^(\d{1,12})(?:\.(\d{1,3})(?:\.(\d{1,4}))?)?$/D', $shareId, $match)) {
            abort(404);
        }

        $seriesId = $match[1];
        $seasonNumber = isset($match[2]) && $match[2] !== '' ? (int) $match[2] : null;
        $episodeNumber = isset($match[3]) && $match[3] !== '' ? (int) $match[3] : null;
        $language = $this->language($request);
        $query = ['language' => $language];

        if ($seasonNumber !== null) {
            $query['season'] = $seasonNumber;
        }
        if ($episodeNumber !== null) {
            $query['episode'] = $episodeNumber;
        }

        $apiRequest = Request::create(
            '/api/v1/public/media/tv/'.$seriesId,
            'GET',
            $query,
        );
        $upstream = $mediaController->tv($apiRequest, $seriesId);
        $payload = $upstream->getData(true);

        if ($upstream->getStatusCode() !== 200 || ! is_array($payload['media'] ?? null)) {
            return $this->unavailable($request, $upstream->getStatusCode(), $this->siteUrl().'/t/'.$shareId, $language);
        }

        $media = $payload['media'];
        $season = is_array($payload['season'] ?? null) ? $payload['season'] : null;
        $episode = is_array($payload['episode'] ?? null) ? $payload['episode'] : null;
        $seriesName = $this->firstText($media, ['name', 'original_name']) ?? 'TV series';
        $detailLabel = null;
        $mediaLabel = 'TV SERIES';
        $descriptionSource = $media['overview'] ?? null;
        $imagePath = $media['poster_path'] ?? $media['backdrop_path'] ?? null;
        $imageSize = isset($media['poster_path']) ? 'w780' : 'w1280';

        if ($episode !== null) {
            $episodeName = $this->firstText($episode, ['name']) ?? 'Episode '.$episodeNumber;
            $title = $episodeName.' — '.$seriesName;
            $detailLabel = 'Season '.$seasonNumber.' · Episode '.$episodeNumber;
            $descriptionSource = $episode['overview'] ?? $descriptionSource;
            $imagePath = $episode['still_path']
                ?? $season['poster_path']
                ?? $imagePath;
            $imageSize = isset($episode['still_path']) ? 'w1280' : 'w780';
            $mediaLabel = 'EPISODE';
        } elseif ($season !== null) {
            $seasonName = $this->firstText($season, ['name']) ?? 'Season '.$seasonNumber;
            $title = $seasonName.' — '.$seriesName;
            $detailLabel = 'Season '.$seasonNumber;
            $descriptionSource = $season['overview'] ?? $descriptionSource;
            $imagePath = $season['poster_path'] ?? $imagePath;
            $imageSize = 'w780';
            $mediaLabel = 'SEASON';
        } else {
            $title = $seriesName;
        }

        $description = $this->description(
            $descriptionSource,
            'Discover '.$title.' and open it in RAVEN23.',
        );

        return $this->renderPreview(
            $request,
            title: $title,
            description: $description,
            imageUrl: $this->tmdbImage($imagePath, $imageSize),
            imageAlt: $title.' artwork',
            canonicalUrl: $this->siteUrl().'/t/'.$shareId,
            mediaLabel: $mediaLabel,
            detailLabel: $detailLabel,
            language: $language,
        );
    }

    private function renderPreview(
        Request $request,
        string $title,
        string $description,
        ?string $imageUrl,
        string $imageAlt,
        string $canonicalUrl,
        string $mediaLabel,
        ?string $detailLabel,
        string $language,
        int $status = 200,
    ): Response {
        $imageUrl ??= $this->siteUrl().'/assets/screenshots/movies-home.jpg';
        $imagePath = (string) parse_url($imageUrl, PHP_URL_PATH);
        $extension = strtolower(pathinfo($imagePath, PATHINFO_EXTENSION));
        $imageMime = match ($extension) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };
        $socialTitle = Str::limit(trim($title).' · RAVEN23', 120, '…');

        $response = response()->view('share-preview', [
            'title' => $title,
            'socialTitle' => $socialTitle,
            'description' => Str::limit($description, 200, '…'),
            'imageUrl' => $imageUrl,
            'imageAlt' => $imageAlt,
            'imageMime' => $imageMime,
            'previewUrl' => $request->url(),
            'canonicalUrl' => $canonicalUrl,
            'openAppUrl' => $this->appOpenUrl($request, $canonicalUrl),
            'homeUrl' => $this->siteUrl().'/',
            'brandIconUrl' => $this->siteUrl().'/assets/favicon.svg',
            'mediaLabel' => $mediaLabel,
            'detailLabel' => $detailLabel,
            'language' => $language,
        ], $status);

        return $response->header(
            'Cache-Control',
            $status === 200 ? 'public, max-age=300' : 'no-store',
        );
    }

    private function unavailable(
        Request $request,
        int $status,
        string $canonicalUrl,
        string $language,
    ): Response {
        $safeStatus = $status >= 400 && $status <= 599 ? $status : 503;

        return $this->renderPreview(
            $request,
            title: 'RAVEN23 shared title',
            description: 'This media preview is temporarily unavailable. Open RAVEN23 to try again.',
            imageUrl: null,
            imageAlt: 'RAVEN23',
            canonicalUrl: $canonicalUrl,
            mediaLabel: 'SHARED MEDIA',
            detailLabel: null,
            language: $language,
            status: $safeStatus,
        );
    }

    private function language(Request $request): string
    {
        return in_array($request->query('language'), ['en-US', 'ar-SA'], true)
            ? (string) $request->query('language')
            : 'en-US';
    }

    /**
     * @param array<string, mixed> $media
     * @param list<string> $keys
     */
    private function firstText(array $media, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $media[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    private function description(mixed $value, string $fallback): string
    {
        $text = is_string($value) ? strip_tags($value) : '';
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        return Str::limit($text !== '' ? $text : $fallback, 180, '…');
    }

    private function tmdbImage(mixed $path, string $size): ?string
    {
        if (! is_string($path)
            || ! preg_match('/^\/[A-Za-z0-9._-]{1,180}$/D', $path)
            || str_contains($path, '..')) {
            return null;
        }

        return self::TMDB_IMAGE_BASE.'/'.$size.$path;
    }

    private function releaseYear(mixed $date): ?string
    {
        return is_string($date) && preg_match('/^\d{4}/', $date)
            ? substr($date, 0, 4)
            : null;
    }



    private function appOpenUrl(Request $request, string $canonicalUrl): string
    {
        if (! preg_match('/android/i', (string) $request->userAgent())) {
            return $canonicalUrl;
        }

        $package = (string) config(
            'services.raven23.android_package',
            'com.m5ham3ds.raven23',
        );
        if (! preg_match('/^[A-Za-z][A-Za-z0-9_]*(?:\.[A-Za-z0-9_]+)+$/D', $package)) {
            return $canonicalUrl;
        }

        $parts = parse_url($canonicalUrl);
        if (! is_array($parts)
            || ($parts['scheme'] ?? null) !== 'https'
            || empty($parts['host'])
            || ! in_array($parts['host'], ['raven23w.github.io'], true)) {
            return $canonicalUrl;
        }

        $target = $parts['host'].($parts['path'] ?? '/');
        if (isset($parts['query']) && $parts['query'] !== '') {
            $target .= '?'.$parts['query'];
        }

        return 'intent://'.$target
            .'#Intent;scheme=https;package='.$package
            .';S.browser_fallback_url='.rawurlencode($canonicalUrl)
            .';end';
    }

    private function siteUrl(): string
    {
        return rtrim((string) config(
            'services.raven23.public_site_url',
            'https://raven23w.github.io',
        ), '/');
    }
}
