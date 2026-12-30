<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class InternalSchedulerController
{
    private const LOCK_SECONDS = 840;

    public function run(Request $request): JsonResponse
    {
        $lock = Cache::lock('raven23-internal-scheduler-run', self::LOCK_SECONDS);

        if (! $lock->get()) {
            return response()->json([
                'success' => true,
                'status' => 'already_running',
            ])->header('Cache-Control', 'no-store');
        }

        try {
            $exitCode = Artisan::call('schedule:run', ['--no-interaction' => true]);
        } finally {
            $lock->release();
        }

        if ($exitCode !== 0) {
            Log::warning('RAVEN23 scheduled task runner returned a non-zero exit code', [
                'request_id' => $request->attributes->get('raven23_request_id'),
                'exit_code' => $exitCode,
            ]);

            return response()->json([
                'success' => false,
                'status' => 'failed',
            ], 503)->header('Cache-Control', 'no-store');
        }

        Log::info('RAVEN23 scheduled tasks execution completed', [
            'request_id' => $request->attributes->get('raven23_request_id'),
        ]);

        return response()->json([
            'success' => true,
            'status' => 'completed',
        ])->header('Cache-Control', 'no-store');
    }
}
