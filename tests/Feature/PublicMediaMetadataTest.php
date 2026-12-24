<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PublicMediaMetadataTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'array',
            'services.tmdb.api_key' => '',
            'services.tmdb.base_url' => 'https://api.themoviedb.org/3',
        ]);
        Cache::flush();
    }

    public function test_public_movie_metadata_is_projected_without_exposing_unneeded_tmdb_fields(): void
    {
        config(['services.tmdb.api_key' => 'test-tmdb-key']);
        Http::fake([
            'api.themoviedb.org/3/movie/550*' => Http::response([
                'id' => 550,
                'title' => 'Fight Club',
                'overview' => 'A film synopsis.',
                'poster_path' => '/fight-club.jpg',
                'backdrop_path' => '/fight-club-wide.jpg',
                'release_date' => '1999-10-15',
                'vote_average' => 8.4,
                'runtime' => 139,
                'genres' => [['id' => 18, 'name' => 'Drama']],
                'homepage' => 'https://example.test/private-not-needed',
                'internal_debug' => 'must not be returned',
            ]),
        ]);

        $this->getJson('/api/v1/public/media/movie/550?language=en-US')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('media.id', 550)
            ->assertJsonPath('media.title', 'Fight Club')
            ->assertJsonPath('media.vote_average', 8.4)
            ->assertJsonMissingPath('media.homepage')
            ->assertJsonMissingPath('media.internal_debug');

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/movie/550')
            && $request['api_key'] === 'test-tmdb-key'
            && $request['language'] === 'en-US');
    }

    public function test_tv_episode_metadata_returns_series_season_and_episode_separately(): void
    {
        config(['services.tmdb.api_key' => 'test-tmdb-key']);
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match ($path) {
                '/3/tv/1396' => Http::response([
                    'id' => 1396,
                    'name' => 'Breaking Bad',
                    'overview' => 'Series synopsis.',
                    'poster_path' => '/breaking-bad.jpg',
                    'vote_average' => 8.9,
                ]),
                '/3/tv/1396/season/4' => Http::response([
                    'id' => 4004,
                    'name' => 'Season 4',
                    'season_number' => 4,
                    'poster_path' => '/season-four.jpg',
                ]),
                '/3/tv/1396/season/4/episode/13' => Http::response([
                    'id' => 12345,
                    'name' => 'Face Off',
                    'season_number' => 4,
                    'episode_number' => 13,
                    'overview' => 'Episode synopsis.',
                    'still_path' => '/face-off.jpg',
                    'vote_average' => 9.8,
                ]),
                default => Http::response([], 404),
            };
        });

        $this->getJson('/api/v1/public/media/tv/1396?language=en-US&season=4&episode=13')
            ->assertOk()
            ->assertJsonPath('media.name', 'Breaking Bad')
            ->assertJsonPath('season.season_number', 4)
            ->assertJsonPath('episode.episode_number', 13)
            ->assertJsonPath('episode.name', 'Face Off');

        Http::assertSentCount(3);
    }

    public function test_episode_cannot_be_requested_without_a_season(): void
    {
        Http::fake();

        $this->getJson('/api/v1/public/media/tv/1396?episode=13')
            ->assertUnprocessable()
            ->assertJsonPath('code', 'invalid_media_request');

        Http::assertNothingSent();
    }

    public function test_missing_tmdb_credential_fails_closed_without_an_upstream_request(): void
    {
        Http::fake();

        $this->getJson('/api/v1/public/media/movie/550')
            ->assertServiceUnavailable()
            ->assertJsonPath('code', 'metadata_not_configured');

        Http::assertNothingSent();
    }

    public function test_tmdb_not_found_is_returned_without_leaking_upstream_details(): void
    {
        config(['services.tmdb.api_key' => 'test-tmdb-key']);
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return str_ends_with((string) $path, '/movie/999999')
                ? Http::response([
                    'status_message' => 'The resource you requested could not be found.',
                ], 404)
                : Http::response([], 500);
        });

        $this->getJson('/api/v1/public/media/movie/999999')
            ->assertNotFound()
            ->assertJsonPath('code', 'media_not_found')
            ->assertJsonMissingPath('status_message');

        Http::assertSentCount(1);
    }

    public function test_successful_metadata_is_cached_on_the_backend(): void
    {
        config(['services.tmdb.api_key' => 'test-tmdb-key']);
        Http::fake([
            'api.themoviedb.org/3/movie/550*' => Http::response([
                'id' => 550,
                'title' => 'Fight Club',
            ]),
        ]);

        $this->getJson('/api/v1/public/media/movie/550')->assertOk();
        $this->getJson('/api/v1/public/media/movie/550')->assertOk();

        Http::assertSentCount(1);
    }
}
