<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Admin\PublicAppConfigSchema;
use App\Services\ReleasePolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class ConfigBootstrapController extends Controller
{
    public function show(Request $request, ReleasePolicy $releases, PublicAppConfigSchema $schema): Response
    {
        $platform = strtolower(trim((string) $request->header('X-RAVEN23-PLATFORM', 'android')));
        if (! in_array($platform, ['android', 'android_tv'], true)) {
            $platform = 'android';
        }

        $release = $releases->forPlatform($platform);
        $settings = [
            'config_source' => 'laravel',
            'updates' => [
                'forced_update' => (bool) $release['forced_update'],
                'latest_version' => (string) $release['latest_version'],
                'latest_build_number' => (int) $release['latest_build_number'],
                'min_build_number' => (int) $release['minimum_supported_build'],
                'app_download_url' => (string) $release['download_url'],
                'change_log' => (string) $release['release_notes'],
                'update_deadline_at' => $release['update_deadline_at'],
            ],
        ];

        // Add only explicitly public bootstrap keys. Runtime maintenance
        // messages are public; credentials and arbitrary DB values never are.
        if (Schema::hasTable('admin_runtime_settings')) {
            $stored = DB::table('admin_runtime_settings')
                ->whereIn('setting_key', ['maintenance_mode', 'maintenance_message'])
                ->pluck('setting_value', 'setting_key');
            $maintenance = isset($stored['maintenance_mode'])
                && json_decode((string) $stored['maintenance_mode'], true) === true;
            $message = isset($stored['maintenance_message'])
                ? json_decode((string) $stored['maintenance_message'], true)
                : '';
            $settings['runtime_settings'] = [
                'maintenance_mode' => $maintenance,
                'maintenance_message' => is_string($message) ? $message : '',
            ];
        }

        // Published snapshots are public app configuration only. The schema
        // rejects secrets, internal service URLs and keys outside the allowlist.
        if (Schema::hasTable('admin_app_config_state') && Schema::hasTable('admin_app_config_revisions')) {
            $activePayload = DB::table('admin_app_config_state as state')
                ->join('admin_app_config_revisions as revisions', 'revisions.id', '=', 'state.active_revision_id')
                ->where('state.id', 1)
                ->where('revisions.status', 'published')
                ->value('revisions.payload');

            if ($activePayload !== null) {
                try {
                    $decoded = json_decode((string) $activePayload, true, 512, JSON_THROW_ON_ERROR);
                    if (! is_array($decoded)) {
                        throw new \UnexpectedValueException('Published app configuration must be an object.');
                    }
                    $settings = array_merge($settings, $schema->normalize($decoded));
                } catch (Throwable $exception) {
                    Log::warning('The active public app configuration snapshot was rejected.', [
                        'exception' => $exception::class,
                    ]);
                }
            }
        }

        $etag = '"'.hash('sha256', json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)).'"';
        $validators = array_map('trim', explode(',', (string) $request->header('If-None-Match', '')));
        $matchesCurrent = in_array('*', $validators, true)
            || in_array($etag, $validators, true)
            || in_array('W/'.$etag, $validators, true);

        if ($matchesCurrent) {
            return new Response('', 304, [
                'ETag' => $etag,
                'Cache-Control' => 'no-cache, must-revalidate',
            ]);
        }

        return response()->json([
            'success' => true,
            'data' => $settings,
        ])->header('ETag', $etag)
            ->header('Cache-Control', 'no-cache, must-revalidate');
    }
}
