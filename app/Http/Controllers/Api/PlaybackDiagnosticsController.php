<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class PlaybackDiagnosticsController
{
    private const EVENT_KEYS = [
        'schema_version',
        'event_id',
        'occurred_at',
        'event_type',
        'media_type',
        'surface',
        'provider_key',
        'failure_category',
        'reason_code',
        'outcome',
        'network_class',
        'startup_ms',
        'watched_ms',
        'buffering_ms',
        'buffer_count',
        'error_count',
        'source_switch_count',
    ];

    public function consent(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user === null || $user->is_guest) {
            return response()->json([
                'success' => false,
                'message' => 'Playback diagnostics require a signed-in account.',
            ], 403)->header('Cache-Control', 'no-store');
        }

        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'consent_version' => ['required', 'integer', 'in:1'],
        ]);

        $now = now('UTC');
        $existing = DB::table('playback_diagnostic_consents')
            ->where('user_id', $user->getAuthIdentifier())
            ->first();

        if ($data['enabled']) {
            $values = [
                'consent_version' => 1,
                'consented_at' => $now,
                'revoked_at' => null,
                'updated_at' => $now,
            ];
            if ($existing) {
                DB::table('playback_diagnostic_consents')
                    ->where('user_id', $user->getAuthIdentifier())
                    ->update($values);
            } else {
                DB::table('playback_diagnostic_consents')->insert([
                    'user_id' => $user->getAuthIdentifier(),
                    ...$values,
                    'created_at' => $now,
                ]);
            }
        } elseif ($existing) {
            DB::table('playback_diagnostic_consents')
                ->where('user_id', $user->getAuthIdentifier())
                ->update([
                    'revoked_at' => $now,
                    'updated_at' => $now,
                ]);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'enabled' => (bool) $data['enabled'],
                'consent_version' => 1,
                'updated_at' => $now->toIso8601String(),
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function ingest(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user === null || $user->is_guest) {
            return response()->json([
                'success' => false,
                'message' => 'Playback diagnostics require a signed-in account.',
            ], 403)->header('Cache-Control', 'no-store');
        }

        $consent = DB::table('playback_diagnostic_consents')
            ->where('user_id', $user->getAuthIdentifier())
            ->where('consent_version', 1)
            ->whereNull('revoked_at')
            ->first();

        if (! $consent) {
            return response()->json([
                'success' => false,
                'code' => 'playback_diagnostics_consent_required',
                'message' => 'Playback diagnostics consent is not active.',
            ], 403)->header('Cache-Control', 'no-store');
        }

        if (strlen($request->getContent()) > 16 * 1024) {
            return response()->json([
                'success' => false,
                'message' => 'The diagnostic batch exceeds the 16 KiB limit.',
            ], 413)->header('Cache-Control', 'no-store');
        }

        $allowedTopLevel = ['schema_version', 'events'];
        if (array_diff(array_keys($request->all()), $allowedTopLevel) !== []) {
            return response()->json([
                'success' => false,
                'message' => 'The diagnostic payload contains unsupported fields.',
            ], 422)->header('Cache-Control', 'no-store');
        }

        $keys = implode(',', self::EVENT_KEYS);
        $data = $request->validate([
            'schema_version' => ['required', 'integer', 'in:1'],
            'events' => ['required', 'array', 'min:1', 'max:'.(int) config('playback_diagnostics.max_batch_size', 10)],
            'events.*' => ['required', 'array:'.$keys],
            'events.*.schema_version' => ['required', 'integer', 'in:1'],
            'events.*.event_id' => ['required', 'uuid', 'distinct'],
            'events.*.event_type' => ['required', 'string', 'in:playback_end,playback_failure,subtitle_failure,provider_health_result'],
            'events.*.occurred_at' => ['required', 'date'],
            'events.*.media_type' => ['required', 'string', 'in:movie,tv,anime,live_tv,other'],
            'events.*.surface' => ['required', 'string', 'in:mobile,tv,other'],
            'events.*.provider_key' => ['required', 'string', 'in:quickjs,stremio,vidking,web_embed,anime_site,live_tv,other,unknown'],
            'events.*.failure_category' => ['sometimes', 'nullable', 'string', 'in:network,provider,startup,buffering,decoding,subtitles,configuration,other'],
            'events.*.reason_code' => ['required', 'string', 'in:completed,user_exit,content_switch,route_disposed,startup_timeout,source_unavailable,network_unavailable,decode_failure,subtitle_unavailable,provider_unavailable,other,unknown'],
            'events.*.outcome' => ['required', 'string', 'in:completed,exited,failed,partial,unknown'],
            'events.*.network_class' => ['sometimes', 'nullable', 'string', 'in:wifi,cellular,ethernet,none,other,unknown'],
            'events.*.startup_ms' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:600000'],
            'events.*.watched_ms' => ['required', 'integer', 'min:0', 'max:86400000'],
            'events.*.buffering_ms' => ['required', 'integer', 'min:0', 'max:86400000'],
            'events.*.buffer_count' => ['required', 'integer', 'min:0', 'max:10000'],
            'events.*.error_count' => ['required', 'integer', 'min:0', 'max:1000'],
            'events.*.source_switch_count' => ['required', 'integer', 'min:0', 'max:1000'],
        ]);

        $records = count($data['events']);
        $userId = (string) $user->getAuthIdentifier();
        $hashKey = (string) config('playback_diagnostics.hash_key');
        if ($hashKey === '') {
            return response()->json([
                'success' => false,
                'message' => 'Playback diagnostics are not configured.',
            ], 503)->header('Cache-Control', 'no-store');
        }

        $now = now('UTC');
        foreach ($data['events'] as $event) {
            $occurredAt = CarbonImmutable::parse($event['occurred_at']);
            if (abs($occurredAt->getTimestamp() - $now->getTimestamp()) > 900) {
                return response()->json([
                    'success' => false,
                    'message' => 'A diagnostic event timestamp is outside the accepted clock-skew window.',
                ], 422)->header('Cache-Control', 'no-store');
            }
        }

        $rateKey = 'playback-diagnostics:'.hash_hmac('sha256', $userId, $hashKey);
        $maxPerHour = max(1, (int) config('playback_diagnostics.max_records_per_hour', 20));
        $current = RateLimiter::attempts($rateKey);
        if ($current + $records > $maxPerHour) {
            return response()->json([
                'success' => false,
                'code' => 'playback_diagnostics_rate_limited',
                'message' => 'Playback diagnostic reporting limit reached.',
            ], 429)->header('Retry-After', (string) RateLimiter::availableIn($rateKey))
                ->header('Cache-Control', 'no-store');
        }

        RateLimiter::increment($rateKey, 3600, $records);

        $version = $this->trustedHeader(
            $request->header('X-RAVEN23-VERSION'),
            '/^[A-Za-z0-9][A-Za-z0-9.+-]{0,31}$/D',
            'unknown',
        );
        $build = $this->trustedHeader(
            $request->header('X-RAVEN23-BUILD'),
            '/^[0-9]{1,20}$/D',
            'unknown',
        );
        $platform = $this->trustedHeader(
            $request->header('X-RAVEN23-PLATFORM'),
            '/^(android|android_tv|ios|macos|windows|linux)$/D',
            'other',
        );

        $userHash = hash_hmac('sha256', $userId, $hashKey);
        $rows = [];
        foreach ($data['events'] as $event) {
            $occurredAt = CarbonImmutable::parse($event['occurred_at']);
            $rows[] = [
                'event_id' => strtolower((string) $event['event_id']),
                'occurred_at' => $occurredAt,
                'user_hash' => $userHash,
                'event_type' => $event['event_type'],
                'media_type' => $event['media_type'],
                'surface' => $event['surface'],
                'provider_key' => $event['provider_key'],
                'failure_category' => $event['failure_category'] ?? 'other',
                'reason_code' => $event['reason_code'],
                'outcome' => $event['outcome'],
                'network_class' => $event['network_class'] ?? 'unknown',
                'startup_ms' => $event['startup_ms'] ?? null,
                'watched_ms' => $event['watched_ms'],
                'buffering_ms' => $event['buffering_ms'],
                'buffer_count' => $event['buffer_count'],
                'error_count' => $event['error_count'],
                'source_switch_count' => $event['source_switch_count'],
                'app_version' => $version,
                'app_build' => $build,
                'platform' => $platform,
                'created_at' => $now,
            ];
        }

        $inserted = DB::table('playback_diagnostic_events')->insertOrIgnore($rows);

        return response()->json([
            'success' => true,
            'data' => [
                'accepted' => (int) $inserted,
                'duplicates' => max(0, $records - (int) $inserted),
            ],
        ])->header('Cache-Control', 'no-store');
    }

    private function trustedHeader(?string $value, string $pattern, string $fallback): string
    {
        $value = trim((string) $value);

        return $value !== '' && preg_match($pattern, $value) === 1
            ? $value
            : $fallback;
    }
}
