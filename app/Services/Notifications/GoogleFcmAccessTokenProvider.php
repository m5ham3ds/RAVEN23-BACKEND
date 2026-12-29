<?php

namespace App\Services\Notifications;

use App\Contracts\Notifications\FcmAccessTokenProvider;
use Google\Client;
use RuntimeException;

final class GoogleFcmAccessTokenProvider implements FcmAccessTokenProvider
{
    public function accessToken(array $credentials): string
    {
        try {
            $client = new Client();
            $client->setAuthConfig($credentials);
            $client->setScopes(['https://www.googleapis.com/auth/firebase.messaging']);
            $token = $client->fetchAccessTokenWithAssertion();
        } catch (\Throwable $exception) {
            throw new RuntimeException('Firebase service-account authentication failed.', previous: $exception);
        }

        $accessToken = $token['access_token'] ?? null;
        if (! is_string($accessToken) || trim($accessToken) === '') {
            throw new RuntimeException('Firebase did not return an access token.');
        }

        return $accessToken;
    }
}
