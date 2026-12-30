<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class VerifyCloudflareQueueDeliverySignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('services.raven23_push.cloudflare_queue.delivery_secret', '');
        $timestamp = (string) $request->header('X-Raven23-Timestamp', '');
        $signature = strtolower((string) $request->header('X-Raven23-Signature', ''));

        if (strlen($secret) < 32) {
            abort(503);
        }

        if (! preg_match('/^[0-9]{10}$/', $timestamp)
            || abs(now()->timestamp - (int) $timestamp) > 300
            || ! preg_match('/^[a-f0-9]{64}$/', $signature)) {
            abort(401);
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret);
        if (! hash_equals($expected, $signature)) {
            abort(401);
        }

        return $next($request);
    }
}
