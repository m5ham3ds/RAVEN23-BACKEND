<?php

namespace App\Services\SubtitleProviders;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Server-only OpenSubtitles account session and authenticated download client.
 *
 * Search remains a public API-key operation. Downloads use the configured
 * OpenSubtitles account and a cached, encrypted JWT session.
 */
final class OpenSubtitlesAccountClient
{
    private const DEFAULT_HOST = 'api.opensubtitles.com';

    private const VIP_HOST = 'vip-api.opensubtitles.com';

    private const USER_AGENT = 'RAVEN23 PRO v1.0';

    private const SESSION_TTL_FALLBACK_SECONDS = 2700;

    private const SESSION_EXPIRY_SAFETY_SECONDS = 120;

    public function hasApiKey(): bool
    {
        return trim((string) config('services.opensubtitles.api_key', '')) !== '';
    }

    public function isConfigured(): bool
    {
        return $this->hasApiKey()
            && trim((string) config('services.opensubtitles.username', '')) !== ''
            && trim((string) config('services.opensubtitles.password', '')) !== '';
    }

    /**
     * Resolve the correct API host for subtitle search. VIP sessions require
     * the bearer token on every request to the VIP host.
     *
     * @return array{base_url: string, headers: array<string, string>}
     */
    public function searchContext(): array
    {
        $session = $this->session();
        $host = $session['base_url'] ?? self::DEFAULT_HOST;
        $headers = [
            'Api-Key' => trim((string) config('services.opensubtitles.api_key', '')),
            'User-Agent' => self::USER_AGENT,
            'Accept' => 'application/json',
        ];

        if ($session !== null && $host === self::VIP_HOST) {
            $headers['Authorization'] = 'Bearer '.$session['token'];
        }

        return [
            'base_url' => 'https://'.$host.'/api/v1',
            'headers' => $headers,
        ];
    }

    /**
     * Request a temporary download link using both application and account
     * credentials. An expired/rejected JWT is refreshed once, never looped.
     */
    public function requestDownload(int $fileId): ?Response
    {
        if ($this->isConfigured() === false) {
            return null;
        }

        $session = $this->session();
        if ($session === null) {
            return null;
        }

        $response = $this->sendDownloadRequest($fileId, $session);
        if ($response->status() !== 401) {
            return $response;
        }

        $freshSession = $this->obtainSession(true, $session['token']);
        if ($freshSession === null) {
            return null;
        }

        return $this->sendDownloadRequest($fileId, $freshSession);
    }

    /**
     * @return array{token: string, base_url: string, expires_at: int}|null
     */
    private function session(): ?array
    {
        if ($this->isConfigured() === false) {
            return null;
        }

        return $this->obtainSession();
    }

    /**
     * @return array{token: string, base_url: string, expires_at: int}|null
     */
    private function obtainSession(bool $forceRefresh = false, ?string $previousToken = null): ?array
    {
        $apiKey = trim((string) config('services.opensubtitles.api_key', ''));
        $username = trim((string) config('services.opensubtitles.username', ''));
        $password = (string) config('services.opensubtitles.password', '');
        $fingerprint = hash('sha256', $apiKey."\0".$username."\0".$password);

        $sessionKey = 'raven23:opensubtitles:session:'.$fingerprint;
        $lockKey = 'raven23:opensubtitles:session-lock:'.$fingerprint;
        $rejectedKey = 'raven23:opensubtitles:credentials-rejected:'.$fingerprint;

        if (Cache::get($rejectedKey, false) === true) {
            return null;
        }

        if ($forceRefresh === false) {
            $cached = $this->readCachedSession($sessionKey);
            if ($cached !== null) {
                return $cached;
            }
        }

        try {
            return Cache::lock($lockKey, 20)->block(12, function () use (
                $apiKey,
                $username,
                $password,
                $sessionKey,
                $rejectedKey,
                $forceRefresh,
                $previousToken,
            ): ?array {
                $cached = $this->readCachedSession($sessionKey);

                if ($forceRefresh && $cached !== null) {
                    // Another request already refreshed this token while this
                    // request was waiting for the shared session lock.
                    if ($previousToken !== null && hash_equals($previousToken, $cached['token'])) {
                        Cache::forget($sessionKey);
                    } else {
                        return $cached;
                    }
                } elseif ($forceRefresh === false && $cached !== null) {
                    return $cached;
                }

                if (Cache::get($rejectedKey, false) === true) {
                    return null;
                }

                $this->respectLoginRateLimit($sessionKey);

                try {
                    $response = Http::asJson()
                        ->acceptJson()
                        ->withHeaders([
                            'Api-Key' => $apiKey,
                            'User-Agent' => self::USER_AGENT,
                        ])
                        ->timeout(8)
                        ->post('https://'.self::DEFAULT_HOST.'/api/v1/login', [
                            'username' => $username,
                            'password' => $password,
                        ]);
                } catch (Throwable) {
                    return null;
                }

                if ($response->status() === 401) {
                    // OpenSubtitles advises against repeated login attempts
                    // with rejected credentials. The fingerprint changes
                    // automatically as soon as Render credentials change.
                    Cache::put($rejectedKey, true, now()->addDay());

                    return null;
                }

                if ($response->successful() === false) {
                    return null;
                }

                $token = trim((string) $response->json('token', ''));
                $host = strtolower(trim((string) $response->json('base_url', self::DEFAULT_HOST)));
                if ($token === '' || in_array($host, [self::DEFAULT_HOST, self::VIP_HOST], true) === false) {
                    return null;
                }

                $ttl = $this->tokenTtlSeconds($token);
                if ($ttl < 1) {
                    return null;
                }

                $expiresAt = now()->timestamp + $ttl;
                try {
                    Cache::put($sessionKey, [
                        'token' => Crypt::encryptString($token),
                        'base_url' => $host,
                        'expires_at' => $expiresAt,
                    ], now()->addSeconds($ttl));
                } catch (Throwable) {
                    // Do not continue with an uncached bearer token. A later
                    // request can retry login without exposing credentials.
                    return null;
                }

                return [
                    'token' => $token,
                    'base_url' => $host,
                    'expires_at' => $expiresAt,
                ];
            });
        } catch (LockTimeoutException) {
            return $this->readCachedSession($sessionKey);
        }
    }

    /**
     * @return array{token: string, base_url: string, expires_at: int}|null
     */
    private function readCachedSession(string $sessionKey): ?array
    {
        $cached = Cache::get($sessionKey);
        if (is_array($cached) === false
            || ! isset($cached['token'], $cached['base_url'], $cached['expires_at'])
            || ! is_string($cached['token'])
            || ! is_string($cached['base_url'])
            || ! is_numeric($cached['expires_at'])) {
            return null;
        }

        $expiresAt = (int) $cached['expires_at'];
        if ($expiresAt <= now()->timestamp + 30) {
            Cache::forget($sessionKey);

            return null;
        }

        $host = strtolower($cached['base_url']);
        if (in_array($host, [self::DEFAULT_HOST, self::VIP_HOST], true) === false) {
            Cache::forget($sessionKey);

            return null;
        }

        try {
            $token = Crypt::decryptString($cached['token']);
        } catch (Throwable) {
            Cache::forget($sessionKey);

            return null;
        }

        if ($token === '') {
            Cache::forget($sessionKey);

            return null;
        }

        return [
            'token' => $token,
            'base_url' => $host,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * OpenSubtitles rate-limits login more strictly than ordinary API calls.
     * A distributed cache timestamp serializes the one-login-per-second rule.
     */
    private function respectLoginRateLimit(string $sessionKey): void
    {
        $rateKey = 'raven23:opensubtitles:last-login:'.substr(hash('sha256', $sessionKey), 0, 24);
        $lastAttempt = (float) Cache::get($rateKey, 0);
        $waitSeconds = 1.0 - (microtime(true) - $lastAttempt);

        if ($lastAttempt > 0 && $waitSeconds > 0) {
            usleep((int) ceil($waitSeconds * 1_000_000));
        }

        Cache::put($rateKey, microtime(true), now()->addMinute());
    }

    /**
     * Read only the JWT expiry claim to avoid caching past its lifetime.
     * The token remains opaque and is never trusted for authorization locally.
     */
    private function tokenTtlSeconds(string $token): int
    {
        $segments = explode('.', $token);
        if (count($segments) !== 3) {
            return self::SESSION_TTL_FALLBACK_SECONDS;
        }

        $payload = strtr($segments[1], '-_', '+/');
        $payload .= str_repeat('=', (4 - strlen($payload) % 4) % 4);
        $decoded = base64_decode($payload, true);
        $claims = is_string($decoded) ? json_decode($decoded, true) : null;
        $expiry = is_array($claims) ? filter_var($claims['exp'] ?? null, FILTER_VALIDATE_INT) : false;

        if ($expiry === false) {
            return self::SESSION_TTL_FALLBACK_SECONDS;
        }

        return min(
            21600,
            max(0, (int) $expiry - now()->timestamp - self::SESSION_EXPIRY_SAFETY_SECONDS),
        );
    }

    /**
     * @param array{token: string, base_url: string, expires_at: int} $session
     */
    private function sendDownloadRequest(int $fileId, array $session): Response
    {
        return Http::asJson()
            ->acceptJson()
            ->withHeaders([
                'Api-Key' => trim((string) config('services.opensubtitles.api_key', '')),
                'Authorization' => 'Bearer '.$session['token'],
                'User-Agent' => self::USER_AGENT,
            ])
            ->timeout(8)
            ->post('https://'.$session['base_url'].'/api/v1/download', [
                'file_id' => $fileId,
            ]);
    }
}
