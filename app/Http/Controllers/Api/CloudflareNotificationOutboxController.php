<?php

namespace App\Http\Controllers\Api;

use App\Services\Notifications\CloudflareNotificationOutboxDeliveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CloudflareNotificationOutboxController
{
    public function deliver(Request $request, CloudflareNotificationOutboxDeliveryService $delivery): JsonResponse
    {
        $data = $request->validate([
            'outbox_id' => ['required', 'uuid'],
        ]);

        $result = $delivery->deliver((string) $data['outbox_id']);

        return response()->json([
            'success' => true,
            ...$result,
        ])->header('Cache-Control', 'no-store');
    }
}
