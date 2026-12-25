<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PublicSharePreviewTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'array',
            'services.tmdb.api_key' => 'test-tmdb-key',
            'services.tmdb.base_url' => 'https://api.themoviedb.org/3',
            'services.raven23.public_site_url' => 'https://raven23w.github.io',
        ]);
        Cache::flush();
    }

    public function test_movie_share_route_returns_server_rendered_open_graph_metadata_and_website_handoff(): void
    {
        Http::fake([
            'api.themoviedb.org/3/movie/550*' => Http::response([
                'id' => 550,
                'title' => 'Fight Club',
                'overview' => 'An insomniac office worker and a soap maker form an underground fight club.',
                'poster_path' => '/fight-club.jpg',
                'backdrop_path' => '/fight-club-wide.jpg',
                'release_date' => '1999-10-15',
            ]),
        ]);

        $this->get('/share/m/550')
            ->assertOk()
            ->assertSee('<meta property="og:site_name" content="RAVEN23">', false)
            ->assertSee('<meta property="og:title" content="Fight Club · RAVEN23">', false)
            ->assertSee('<meta property="og:image" content="https://image.tmdb.org/t/p/w780/fight-club.jpg">', false)
            ->assertSee('<meta property="og:url" content=', false)
            ->assertSee('https://raven23w.github.io/m/550', false)
            ->assertSee('SHARED WITH RAVEN23', false)
            ->assertSee('An insomniac office worker', false);

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/3/movie/550')
            && $request['api_key'] === 'test-tmdb-key'
            && $request['language'] === 'en-US');
    }

    public function test_android_preview_button_uses_exact_app_intent_with_canonical_browser_fallback(): void
    {
        Http::fake([
            'api.themoviedb.org/3/movie/550*' => Http::response([
                'id' => 550,
                'title' => 'Fight Club',
                'overview' => 'A short synopsis.',
                'poster_path' => '/fight-club.jpg',
            ]),
        ]);

        $this->withHeader(
            'User-Agent',
            'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Chrome/120 Mobile Safari/537.36',
        )->get('/share/m/550')
            ->assertOk()
            ->assertSee(
                'href="intent://raven23w.github.io/m/550#Intent;scheme=https;package=com.m5ham3ds.raven23;S.browser_fallback_url=https%3A%2F%2Fraven23w.github.io%2Fm%2F550;end"',
                false,
            );
    }

    public function test_episode_share_route_uses_episode_title_synopsis_and_wide_still_for_its_preview(): void
    {
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match ($path) {
                '/3/tv/1396' => Http::response([
                    'id' => 1396,
                    'name' => 'Breaking Bad',
                    'overview' => 'A chemistry teacher turns to crime.',
                    'poster_path' => '/breaking-bad.jpg',
                    'backdrop_path' => '/breaking-bad-wide.jpg',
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
                    'overview' => 'Walt and Jesse face the consequences of their choices.',
                    'still_path' => '/face-off.jpg',
                ]),
                default => Http::response([], 404),
            };
        });

        $this->get('/share/t/1396.4.13')
            ->assertOk()
            ->assertSee('<title>Face Off — Breaking Bad · RAVEN23</title>', false)
            ->assertSee('<meta property="og:image" content="https://image.tmdb.org/t/p/w1280/face-off.jpg">', false)
            ->assertSee('Season 4 · Episode 13', false)
            ->assertSee('Walt and Jesse face the consequences', false)
            ->assertSee('https://raven23w.github.io/t/1396.4.13', false);

        Http::assertSentCount(3);
    }

    public function test_share_preview_rejects_malformed_media_routes(): void
    {
        $this->get('/share/t/1396.4.nope')->assertNotFound();
        $this->get('/share/m/not-a-number')->assertNotFound();
    }

    public function test_failed_metadata_lookup_does_not_expose_upstream_response_or_cache_error(): void
    {
        Http::fake([
            'api.themoviedb.org/3/movie/999999*' => Http::response([
                'status_message' => 'internal upstream diagnostic',
            ], 404),
        ]);

        $this->get('/share/m/999999')
            ->assertNotFound()
            ->assertSee('RAVEN23 shared title')
            ->assertDontSee('internal upstream diagnostic');
    }
}
