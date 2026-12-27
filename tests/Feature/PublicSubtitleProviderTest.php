<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class PublicSubtitleProviderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'array',
            'services.opensubtitles.api_key' => '',
            'services.opensubtitles.username' => '',
            'services.opensubtitles.password' => '',
            'services.subsource.api_key' => '',
            'services.arabicsubs.api_key' => '',
        ]);

        Cache::flush();
        foreach ([
            'opensubtitles:second',
            'subsource:minute',
            'subsource:hour',
            'subsource:day',
            'arabicsubs:minute',
            'arabicsubs:day',
            'arabicsubs:month',
        ] as $providerWindow) {
            RateLimiter::clear('raven23:provider:'.$providerWindow);
        }
    }

    public function test_search_fails_closed_when_provider_credentials_are_missing(): void
    {
        Http::fake();

        $this->getJson('/api/v1/public/subtitles/search?tmdb_id=550&media_type=movie&title=Fight%20Club&year=1999&language=ar')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(0, 'data');

        Http::assertNothingSent();
    }

    public function test_open_subtitles_search_uses_server_key_and_excludes_machine_translations(): void
    {
        config(['services.opensubtitles.api_key' => 'test-server-only-opensubtitles-key']);

        Http::fake([
            'api.opensubtitles.com/api/v1/subtitles*' => Http::response([
                'data' => [
                    [
                        'id' => '100',
                        'attributes' => [
                            'language' => 'ar',
                            'ai_translated' => false,
                            'machine_translated' => false,
                            'hearing_impaired' => false,
                            'release' => 'Fight.Club.1999.1080p.BluRay',
                            'download_count' => 123,
                            'new_download_count' => 4,
                            'ratings' => 8.7,
                            'votes' => 12,
                            'fps' => 23.976,
                            'uploader' => ['name' => 'Arabic Uploader', 'rank' => 'trusted'],
                            'from_trusted' => true,
                            'files' => [
                                ['file_id' => 4567, 'file_name' => 'Fight.Club.1999.ar.srt'],
                            ],
                        ],
                    ],
                    [
                        'id' => '101',
                        'attributes' => [
                            'language' => 'ar',
                            'ai_translated' => true,
                            'files' => [
                                ['file_id' => 4568, 'file_name' => 'machine.srt'],
                            ],
                        ],
                    ],
                    [
                        'id' => '102',
                        'attributes' => [
                            'language' => 'en',
                            'ai_translated' => false,
                            'files' => [
                                ['file_id' => 4569, 'file_name' => 'english.srt'],
                            ],
                        ],
                    ],
                ],
            ]),
        ]);

        $response = $this->getJson('/api/v1/public/subtitles/search?tmdb_id=550&media_type=movie&title=Fight%20Club&year=1999&language=ar')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 'raven23_opensubtitles_4567')
            ->assertJsonPath('data.0.language', 'ar')
            ->assertJsonPath('data.0.source', 'OpenSubtitles')
            ->assertJsonPath('data.0.uploaderName', 'Arabic Uploader')
            ->assertJsonPath('data.0.isTrustedUploader', true);

        $this->assertStringNotContainsString('test-server-only-opensubtitles-key', $response->getContent());
        $downloadUrl = (string) $response->json('data.0.url');
        parse_str((string) parse_url($downloadUrl, PHP_URL_QUERY), $capability);
        $expectedSignature = hash_hmac(
            'sha256',
            'opensubtitles|4567|ar|'.$capability['expires'],
            (string) config('app.key'),
        );
        $this->assertSame($expectedSignature, $capability['signature']);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/api/v1/subtitles')
            && $request->hasHeader('Api-Key', 'test-server-only-opensubtitles-key')
            && $request['languages'] === 'ar'
            && $request['ai_translated'] === 'exclude'
            && str_contains($request->url(), 'machine_translated=') === false);
    }

    public function test_open_subtitles_vip_search_uses_the_login_host_and_bearer_token(): void
    {
        config([
            'services.opensubtitles.api_key' => 'test-server-only-opensubtitles-key',
            'services.opensubtitles.username' => 'raven23-test-user',
            'services.opensubtitles.password' => 'raven23-test-password',
        ]);

        $token = $this->opensubtitlesJwt(now()->addHour()->timestamp);
        Http::fake(function ($request) use ($token) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/api/v1/login') {
                return Http::response([
                    'token' => $token,
                    'base_url' => 'vip-api.opensubtitles.com',
                    'status' => 200,
                    'user' => [],
                ]);
            }

            if (str_starts_with($request->url(), 'https://vip-api.opensubtitles.com/api/v1/subtitles?')) {
                return Http::response(['data' => []]);
            }

            return Http::response([], 404);
        });

        $this->getJson('/api/v1/public/subtitles/search?tmdb_id=550&media_type=movie&title=Fight%20Club&year=1999&language=ar')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.opensubtitles.com/api/v1/login'
            && $request->hasHeader('Api-Key', 'test-server-only-opensubtitles-key')
            && $request->hasHeader('Authorization') === false
            && $request['username'] === 'raven23-test-user'
            && $request['password'] === 'raven23-test-password');
        Http::assertSent(fn ($request): bool => str_starts_with($request->url(), 'https://vip-api.opensubtitles.com/api/v1/subtitles?')
            && $request->hasHeader('Api-Key', 'test-server-only-opensubtitles-key')
            && $request->hasHeader('Authorization', 'Bearer '.$token));
    }

    public function test_subsource_search_uses_documented_api_and_rejects_other_episode_candidates(): void
    {
        config(['services.subsource.api_key' => 'test-server-only-subsource-key']);

        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/api/v1/movies/search') {
                return Http::response([
                    'success' => true,
                    'data' => [[
                        'movieId' => 77,
                        'imdbId' => 'tt0903747',
                        'type' => 'series',
                    ]],
                ]);
            }

            if ($path === '/api/v1/subtitles') {
                return Http::response([
                    'success' => true,
                    'data' => [
                        [
                            'subtitleId' => 10,
                            'language' => 'arabic',
                            'releaseInfo' => ['Example.Show.S01E02.1080p.WEB-DL'],
                            'releaseType' => 'web',
                            'downloads' => 20,
                            'contributors' => [['displayname' => 'Arabic Translator']],
                            'translationType' => 'human',
                        ],
                        [
                            'subtitleId' => 11,
                            'language' => 'arabic',
                            'releaseInfo' => ['Example.Show.S01E03.1080p.WEB-DL'],
                            'releaseType' => 'web',
                        ],
                        [
                            'subtitleId' => 14,
                            'language' => 'arabic',
                            'releaseInfo' => ['Example.Show.S02E02.1080p.WEB-DL'],
                            'releaseType' => 'web',
                        ],
                        [
                            'subtitleId' => 12,
                            'language' => 'arabic',
                            'releaseInfo' => ['Example.Show.S01E01-E03.PACK'],
                            'releaseType' => 'web',
                        ],
                    ],
                ]);
            }

            return Http::response([], 404);
        });

        $response = $this->getJson('/api/v1/public/subtitles/search?tmdb_id=811&imdb_id=tt0903747&media_type=tv&title=Example%20Show&year=2008&season=1&episode=2&language=ar')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 'raven23_subsource_10')
            ->assertJsonPath('data.0.source', 'SubSource')
            ->assertJsonPath('data.0.translationType', 'human')
            ->assertJsonPath('data.0.uploaderName', 'Arabic Translator');

        $this->assertStringNotContainsString('test-server-only-subsource-key', $response->getContent());
        Http::assertSent(fn ($request): bool => parse_url($request->url(), PHP_URL_PATH) === '/api/v1/movies/search'
            && $request->hasHeader('X-API-Key', 'test-server-only-subsource-key')
            && $request['imdb'] === 'tt0903747'
            && $request['type'] === 'series');
    }

    public function test_arabicsubs_uses_exact_tmdb_identity_and_preserves_translation_type(): void
    {
        config(['services.arabicsubs.api_key' => 'test-server-only-arabicsubs-key']);

        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/api/v1/search') {
                return Http::response([
                    'items' => [[
                        'id' => 16,
                        'title' => 'Fight Club',
                        'year' => 1999,
                        'type' => 'movie',
                    ]],
                ]);
            }

            if ($path === '/api/v1/titles/16') {
                return Http::response([
                    'title' => [
                        'id' => 16,
                        'provider' => 'tmdb',
                        'providerId' => '550',
                        'title' => 'Fight Club',
                        'year' => 1999,
                        'type' => 'movie',
                    ],
                ]);
            }

            if ($path === '/api/v1/titles/16/subtitles') {
                return Http::response([
                    'items' => [[
                        'id' => 12345,
                        'originalFilename' => 'Fight.Club.1999.ar.srt',
                        'releaseLabel' => 'BluRay 1080p',
                        'translationType' => 'human',
                        'downloads' => 44,
                        'uploader' => ['name' => 'Arabic Translator'],
                    ]],
                ]);
            }

            return Http::response([], 404);
        });

        $response = $this->getJson('/api/v1/public/subtitles/search?tmdb_id=550&media_type=movie&title=Fight%20Club&year=1999&language=ar')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 'raven23_arabicsubs_12345')
            ->assertJsonPath('data.0.source', 'ArabicSubs')
            ->assertJsonPath('data.0.translationType', 'human')
            ->assertJsonPath('data.0.uploaderName', 'Arabic Translator');

        $this->assertStringNotContainsString('test-server-only-arabicsubs-key', $response->getContent());
        Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Bearer test-server-only-arabicsubs-key'));
    }

    public function test_download_rejects_missing_expired_or_forged_capabilities_before_upstream_request(): void
    {
        Http::fake();

        $this->getJson('/api/v1/public/subtitles/opensubtitles/4567/download')
            ->assertForbidden()
            ->assertJsonPath('code', 'invalid_download_capability');

        $expired = now()->subMinute()->timestamp;
        $expiredSignature = hash_hmac(
            'sha256',
            'opensubtitles|4567|ar|'.$expired,
            (string) config('app.key'),
        );
        $this->getJson('/api/v1/public/subtitles/opensubtitles/4567/download?'.http_build_query([
            'expires' => $expired,
            'signature' => $expiredSignature,
        ]))->assertForbidden();

        $future = now()->addMinutes(10)->timestamp;
        $forged = hash_hmac('sha256', 'opensubtitles|9999|ar|'.$future, (string) config('app.key'));
        $this->getJson('/api/v1/public/subtitles/opensubtitles/4567/download?'.http_build_query([
            'expires' => $future,
            'signature' => $forged,
        ]))->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_search_catalogue_caches_all_alternatives_across_requests(): void
    {
        config([
            'services.opensubtitles.api_key' => 'test-server-only-opensubtitles-key',
        ]);

        Http::fake([
            'api.opensubtitles.com/api/v1/subtitles*' => Http::response([
                'data' => [
                    [
                        'id' => '100',
                        'attributes' => [
                            'language' => 'ar',
                            'ai_translated' => false,
                            'release' => 'Fight.Club.1999.1080p.BluRay',
                            'download_count' => 123,
                            'files' => [['file_id' => 4567, 'file_name' => 'Fight.Club.1999.ar.srt']],
                        ],
                    ],
                    [
                        'id' => '101',
                        'attributes' => [
                            'language' => 'ar',
                            'ai_translated' => false,
                            'release' => 'Fight.Club.1999.720p.WEB-DL',
                            'download_count' => 90,
                            'files' => [['file_id' => 4568, 'file_name' => 'Fight.Club.1999.ar.720p.srt']],
                        ],
                    ],
                ],
            ]),
        ]);

        $path = '/api/v1/public/subtitles/search?tmdb_id=550&media_type=movie&title=Fight%20Club&year=1999&language=ar';
        $first = $this->getJson($path)
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertHeader('X-RAVEN23-Subtitle-Catalogue-Cache', 'miss');

        $second = $this->getJson($path)
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertHeader('X-RAVEN23-Subtitle-Catalogue-Cache', 'hit');

        $this->assertSame(
            collect($first->json('data'))->pluck('id')->sort()->values()->all(),
            collect($second->json('data'))->pluck('id')->sort()->values()->all(),
        );
        Http::assertSentCount(1);
    }

    public function test_open_subtitles_download_uses_cached_account_login_and_both_auth_headers(): void
    {
        config([
            'services.opensubtitles.api_key' => 'test-server-only-opensubtitles-key',
            'services.opensubtitles.username' => 'raven23-test-user',
            'services.opensubtitles.password' => 'raven23-test-password',
        ]);

        $token = $this->opensubtitlesJwt(now()->addHour()->timestamp);
        Http::fake(function ($request) use ($token) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/api/v1/login') {
                return Http::response([
                    'token' => $token,
                    'base_url' => 'api.opensubtitles.com',
                    'status' => 200,
                    'user' => [],
                ]);
            }

            if ($path === '/api/v1/download') {
                return Http::response([
                    'link' => 'https://dl.opensubtitles.org/files/4567.srt',
                ]);
            }

            if ($request->url() === 'https://dl.opensubtitles.org/files/4567.srt') {
                return Http::response(
                    "1\n00:00:01,000 --> 00:00:02,000\nمرحبا\n",
                    200,
                    ['Content-Type' => 'text/plain'],
                );
            }

            return Http::response([], 404);
        });

        $response = $this->downloadOpenSubtitlesFile(4567)
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('مرحبا', $response->getContent());
        $this->assertStringNotContainsString('dl.opensubtitles.org', $response->getContent());
        $this->assertStringNotContainsString('test-server-only-opensubtitles-key', $response->getContent());
        $this->assertStringNotContainsString($token, $response->getContent());

        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.opensubtitles.com/api/v1/login'
            && $request->hasHeader('Api-Key', 'test-server-only-opensubtitles-key')
            && $request->hasHeader('Authorization') === false
            && $request['username'] === 'raven23-test-user'
            && $request['password'] === 'raven23-test-password');

        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/api/v1/download')
            && $request->hasHeader('Api-Key', 'test-server-only-opensubtitles-key')
            && $request->hasHeader('Authorization', 'Bearer '.$token)
            && $request->hasHeader('User-Agent', 'RAVEN23 PRO v1.0'));

        Http::assertSent(fn ($request): bool => $request->url() === 'https://dl.opensubtitles.org/files/4567.srt'
            && $request->hasHeader('User-Agent', 'RAVEN23 PRO v1.0')
            && $request->hasHeader('Authorization') === false);
    }

    public function test_successful_provider_file_is_shared_and_reused_without_another_provider_call(): void
    {
        config([
            'services.opensubtitles.api_key' => 'test-server-only-opensubtitles-key',
            'services.opensubtitles.username' => 'raven23-test-user',
            'services.opensubtitles.password' => 'raven23-test-password',
        ]);

        $token = $this->opensubtitlesJwt(now()->addHour()->timestamp);
        Http::fake(function ($request) use ($token) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/api/v1/login') {
                return Http::response([
                    'token' => $token,
                    'base_url' => 'api.opensubtitles.com',
                    'status' => 200,
                    'user' => [],
                ]);
            }

            if ($path === '/api/v1/download') {
                return Http::response([
                    'link' => 'https://dl.opensubtitles.org/files/4567.srt',
                ]);
            }

            if ($request->url() === 'https://dl.opensubtitles.org/files/4567.srt') {
                return Http::response(
                    "1\n00:00:01,000 --> 00:00:02,000\nمرحبا\n",
                    200,
                    ['Content-Type' => 'text/plain'],
                );
            }

            return Http::response([], 404);
        });

        $first = $this->downloadOpenSubtitlesFile(4567)
            ->assertOk()
            ->assertHeader('X-RAVEN23-Subtitle-Cache', 'miss');
        $this->assertDatabaseHas('shared_subtitle_files', [
            'provider' => 'opensubtitles',
            'provider_file_id' => 4567,
            'language' => 'ar',
            'sha256' => hash('sha256', $first->getContent()),
        ]);

        // A different user/device makes the same signed public file request.
        RateLimiter::clear('raven23:provider:opensubtitles:second');
        $second = $this->downloadOpenSubtitlesFile(4567)
            ->assertOk()
            ->assertHeader('X-RAVEN23-Subtitle-Cache', 'hit');

        $this->assertSame($first->getContent(), $second->getContent());
        $this->assertSame($first->headers->get('ETag'), $second->headers->get('ETag'));
        Http::assertSentCount(3); // login + download-token request + one file fetch
    }

    public function test_non_arabic_non_english_downloads_work_but_are_not_shared(): void
    {
        config([
            'services.opensubtitles.api_key' => 'test-server-only-opensubtitles-key',
            'services.opensubtitles.username' => 'raven23-test-user',
            'services.opensubtitles.password' => 'raven23-test-password',
        ]);

        $token = $this->opensubtitlesJwt(now()->addHour()->timestamp);
        Http::fake(function ($request) use ($token) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/api/v1/login') {
                return Http::response([
                    'token' => $token,
                    'base_url' => 'api.opensubtitles.com',
                    'status' => 200,
                    'user' => [],
                ]);
            }

            if ($path === '/api/v1/download') {
                return Http::response(['link' => 'https://dl.opensubtitles.org/files/7777.srt']);
            }

            if ($request->url() === 'https://dl.opensubtitles.org/files/7777.srt') {
                return Http::response(
                    "1\n00:00:01,000 --> 00:00:02,000\nBonjour\n",
                    200,
                    ['Content-Type' => 'text/plain'],
                );
            }

            return Http::response([], 404);
        });

        $response = $this->downloadOpenSubtitlesFile(7777, 'fr')
            ->assertOk()
            ->assertHeader('X-RAVEN23-Subtitle-Cache', 'not-eligible');
        $this->assertStringContainsString('Bonjour', $response->getContent());
        $this->assertDatabaseMissing('shared_subtitle_files', [
            'provider' => 'opensubtitles',
            'provider_file_id' => 7777,
        ]);
        Http::assertSentCount(3);
    }

    public function test_open_subtitles_download_refreshes_a_rejected_token_once(): void
    {
        config([
            'services.opensubtitles.api_key' => 'test-server-only-opensubtitles-key',
            'services.opensubtitles.username' => 'raven23-test-user',
            'services.opensubtitles.password' => 'raven23-test-password',
        ]);

        $firstToken = $this->opensubtitlesJwt(now()->addHour()->timestamp, 'first');
        $secondToken = $this->opensubtitlesJwt(now()->addHour()->timestamp, 'second');
        $loginCount = 0;
        $downloadAuthorizations = [];

        Http::fake(function ($request) use (&$loginCount, &$downloadAuthorizations, $firstToken, $secondToken) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/api/v1/login') {
                $loginCount++;

                return Http::response([
                    'token' => $loginCount === 1 ? $firstToken : $secondToken,
                    'base_url' => 'api.opensubtitles.com',
                    'status' => 200,
                    'user' => [],
                ]);
            }

            if ($path === '/api/v1/download') {
                $downloadAuthorizations[] = $request->hasHeader('Authorization', 'Bearer '.$firstToken)
                    ? 'first'
                    : ($request->hasHeader('Authorization', 'Bearer '.$secondToken) ? 'second' : 'missing');

                if (count($downloadAuthorizations) === 1) {
                    return Http::response(['message' => 'Expired token'], 401);
                }

                return Http::response(['link' => 'https://dl.opensubtitles.org/files/4567.srt']);
            }

            if ($request->url() === 'https://dl.opensubtitles.org/files/4567.srt') {
                return Http::response(
                    "1\n00:00:01,000 --> 00:00:02,000\nمرحبا\n",
                    200,
                    ['Content-Type' => 'text/plain'],
                );
            }

            return Http::response([], 404);
        });

        $this->downloadOpenSubtitlesFile(4567)->assertOk();

        $this->assertSame(2, $loginCount);
        $this->assertCount(2, $downloadAuthorizations);
        $this->assertSame(['first', 'second'], $downloadAuthorizations);
    }

    public function test_open_subtitles_rejected_credentials_are_not_retried_for_every_download(): void
    {
        config([
            'services.opensubtitles.api_key' => 'test-server-only-opensubtitles-key',
            'services.opensubtitles.username' => 'raven23-test-user',
            'services.opensubtitles.password' => 'wrong-test-password',
        ]);

        $loginCount = 0;
        Http::fake(function ($request) use (&$loginCount) {
            if (parse_url($request->url(), PHP_URL_PATH) === '/api/v1/login') {
                $loginCount++;

                return Http::response(['message' => 'Unauthorized'], 401);
            }

            return Http::response([], 404);
        });

        $this->downloadOpenSubtitlesFile(4567)->assertServiceUnavailable()
            ->assertJsonPath('code', 'subtitle_provider_authentication_failed');
        RateLimiter::clear('raven23:provider:opensubtitles:second');
        $this->downloadOpenSubtitlesFile(4567)->assertServiceUnavailable()
            ->assertJsonPath('code', 'subtitle_provider_authentication_failed');

        $this->assertSame(1, $loginCount);
    }

    private function downloadOpenSubtitlesFile(int $fileId, string $language = 'ar')
    {
        $expires = now()->addMinutes(15)->timestamp;
        $signature = hash_hmac(
            'sha256',
            'opensubtitles|'.$fileId.'|'.$language.'|'.$expires,
            (string) config('app.key'),
        );

        return $this->get('/api/v1/public/subtitles/opensubtitles/'.$fileId.'/download?'.http_build_query([
            'lang' => $language,
            'expires' => $expires,
            'signature' => $signature,
        ]));
    }

    private function opensubtitlesJwt(int $expiresAt, string $nonce = 'test'): string
    {
        $encode = static fn (array $payload): string => rtrim(
            strtr(base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)), '+/', '-_'),
            '=',
        );

        return $encode(['alg' => 'HS256', 'typ' => 'JWT'])
            .'.'.$encode(['exp' => $expiresAt, 'jti' => $nonce])
            .'.test-signature';
    }
}
