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

    public function test_public_search_combines_arabic_and_english_and_only_returns_matching_movie_and_tv_titles(): void
    {
        config(['services.tmdb.api_key' => 'test-tmdb-key']);
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path !== '/3/search/multi') {
                return Http::response([], 404);
            }

            return $request['language'] === 'en-US'
                ? Http::response([
                    'page' => 1,
                    'total_pages' => 2,
                    'results' => [
                        ['id' => 550, 'media_type' => 'movie', 'title' => 'Fight Club', 'original_title' => 'Fight Club', 'poster_path' => '/fight.jpg'],
                        ['id' => 110, 'media_type' => 'tv', 'name' => 'The Fight', 'original_name' => 'The Fight'],
                        ['id' => 7, 'media_type' => 'person', 'name' => 'Brad Pitt'],
                        ['id' => 8, 'media_type' => 'movie', 'title' => 'Unrelated Title'],
                        ['id' => 9, 'media_type' => 'movie', 'title' => 'Adult Fight', 'adult' => true],
                    ],
                ])
                : Http::response([
                    'page' => 1,
                    'total_pages' => 1,
                    'results' => [
                        ['id' => 550, 'media_type' => 'movie', 'title' => 'نادي القتال', 'original_title' => 'Fight Club'],
                        ['id' => 12, 'media_type' => 'tv', 'name' => 'Fighting'],
                    ],
                ]);
        });

        $response = $this->getJson('/api/v1/public/media/search?query=fight&language=en-US')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('query', 'fight')
            ->assertJsonPath('corrected_query', null)
            ->assertJsonPath('results.0.title', 'Fight Club');

        $results = $response->json('results');
        $this->assertSame(
            ['movie:550', 'tv:110', 'tv:12'],
            array_map(fn (array $item): string => $item['media_type'].':'.$item['id'], $results),
        );

        foreach ($results as $item) {
            $this->assertContains('fight', $item['matched_terms']);
        }

        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/search/multi')
            && $request['api_key'] === 'test-tmdb-key'
            && $request['include_adult'] === 'false'
            && $request['language'] === 'en-US');
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/search/multi')
            && $request['language'] === 'ar-SA');
        $this->assertStringNotContainsString('test-tmdb-key', $response->getContent());
    }

    public function test_public_search_does_not_match_when_only_the_query_starts_with_a_short_title_word(): void
    {
        config(['services.tmdb.api_key' => 'test-tmdb-key']);
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/3/trending/all/week') {
                return Http::response(['results' => []]);
            }

            if ($path === '/3/search/multi' && $request['language'] === 'en-US') {
                return Http::response([
                    'total_pages' => 1,
                    'results' => [
                        ['id' => 88, 'media_type' => 'movie', 'title' => 'The Night'],
                    ],
                ]);
            }

            return Http::response(['total_pages' => 1, 'results' => []]);
        });

        $this->getJson('/api/v1/public/media/search?query=there&language=en-US')
            ->assertOk()
            ->assertJsonCount(0, 'results')
            ->assertJsonPath('corrected_query', null);

        Http::assertSentCount(3);
    }

    public function test_public_search_corrects_a_typo_using_cached_tmdb_title_vocabulary(): void
    {
        config(['services.tmdb.api_key' => 'test-tmdb-key']);
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            $query = $request['query'] ?? '';
            $language = $request['language'] ?? '';

            if ($path === '/3/trending/all/week') {
                return Http::response([
                    'results' => [
                        ['id' => 1, 'media_type' => 'movie', 'title' => 'Avengers: Doomsday', 'original_title' => 'Avengers: Doomsday'],
                    ],
                ]);
            }

            if ($path === '/3/search/multi' && $query === 'avngers doomsday') {
                return Http::response(['results' => [], 'total_pages' => 1]);
            }

            if ($path === '/3/search/multi' && $query === 'avengers doomsday') {
                return Http::response([
                    'total_pages' => 1,
                    'results' => $language === 'en-US'
                        ? [['id' => 1, 'media_type' => 'movie', 'title' => 'Avengers: Doomsday', 'original_title' => 'Avengers: Doomsday']]
                        : [['id' => 1, 'media_type' => 'movie', 'title' => 'المنتقمون: يوم القيامة', 'original_title' => 'Avengers: Doomsday']],
                ]);
            }

            return Http::response([], 404);
        });

        $this->getJson('/api/v1/public/media/search?query=avngers%20doomsday&language=en-US')
            ->assertOk()
            ->assertJsonPath('corrected_query', 'avengers doomsday')
            ->assertJsonPath('results.0.title', 'Avengers: Doomsday')
            ->assertJsonCount(1, 'results');

        Http::assertSentCount(5);
    }

    public function test_arabic_search_normalizes_hamza_and_diacritics_for_title_matching(): void
    {
        config(['services.tmdb.api_key' => 'test-tmdb-key']);
        Http::fake(function ($request) {
            if (parse_url($request->url(), PHP_URL_PATH) !== '/3/search/multi') {
                return Http::response([], 404);
            }

            return $request['language'] === 'ar-SA'
                ? Http::response([
                    'results' => [
                        ['id' => 77, 'media_type' => 'movie', 'title' => 'الْأَفْنْجَرْز', 'original_title' => 'Avengers'],
                    ],
                ])
                : Http::response(['results' => []]);
        });

        $this->getJson('/api/v1/public/media/search?query=الافنجرز&language=ar-SA')
            ->assertOk()
            ->assertJsonPath('results.0.id', 77)
            ->assertJsonPath('results.0.title', 'الْأَفْنْجَرْز');
    }

    public function test_public_search_validates_query_language_and_page_before_calling_tmdb(): void
    {
        config(['services.tmdb.api_key' => 'test-tmdb-key']);
        Http::fake();

        $this->getJson('/api/v1/public/media/search?query=a')->assertUnprocessable();
        $this->getJson('/api/v1/public/media/search?query=avengers&language=fr-FR')->assertUnprocessable();
        $this->getJson('/api/v1/public/media/search?query=avengers&page=6')->assertUnprocessable();
        // Laravel's TrimStrings/ConvertEmptyStringsToNull middleware normalizes
        // whitespace-only input before controller validation.
        $this->getJson('/api/v1/public/media/search?query=%20%20')
            ->assertUnprocessable()
            ->assertJsonStructure(['message', 'errors' => ['query']]);

        Http::assertNothingSent();
    }

    public function test_public_search_uses_cached_tmdb_search_payloads(): void
    {
        config(['services.tmdb.api_key' => 'test-tmdb-key']);
        Http::fake(function ($request) {
            if (parse_url($request->url(), PHP_URL_PATH) === '/3/trending/all/week') {
                return Http::response(['results' => []]);
            }

            return Http::response([
                'total_pages' => 1,
                'results' => [
                    ['id' => 550, 'media_type' => 'movie', 'title' => 'Fight Club'],
                ],
            ]);
        });

        $this->getJson('/api/v1/public/media/search?query=fight')->assertOk();
        $this->getJson('/api/v1/public/media/search?query=fight')->assertOk();

        Http::assertSentCount(3);
    }
}
