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
