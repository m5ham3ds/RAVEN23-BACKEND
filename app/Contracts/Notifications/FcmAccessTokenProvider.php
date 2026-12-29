<?php

namespace App\Contracts\Notifications;

interface FcmAccessTokenProvider
{
    /** @param array<string, mixed> $credentials */
    public function accessToken(array $credentials): string;
}
