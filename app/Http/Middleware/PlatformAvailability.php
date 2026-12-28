<?php

namespace App\Http\Middleware;

use App\Services\ReleasePolicy;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

final class PlatformAvailability
{
    public function handle(Request $request, Closure $next): Response
    {
        $isAdmin = $request->is('api/v1/admin/*');
        $isHealth = $request->is('api/v1/health') || $request->is('up') || $request->is('ready');
        $isBootstrap = $request->is('api/v1/config/bootstrap');

        if ($isAdmin || $isHealth || $isBootstrap) {
            return $next($request);
        }

        if (Schema::hasTable('admin_runtime_settings')) {
            $raw = DB::table('admin_runtime_settings')
                ->where('setting_key', 'maintenance_mode')
                ->value('setting_value');

            if (is_string($raw) && json_decode($raw, true) === true) {
                $value = DB::table('admin_runtime_settings')
                    ->where('setting_key', 'maintenance_message')
                    ->value('setting_value');
                $message = is_string($value) ? json_decode($value, true) : null;

                return response()->json([
                    'success' => false,
                    'code' => 'maintenance_mode',
                    'message' => is_string($message) && trim($message) !== ''
                        ? $message
                        : 'RAVEN23 is temporarily unavailable for maintenance.',
                ], 503, [
                    'Retry-After' => '300',
                    'Cache-Control' => 'no-store',
                ]);
            }
        }

        // Old clients must still be able to fetch this public policy. All
        // other app API traffic is rejected once its supported-build deadline
        // has passed (or an emergency update is published).
        if (Schema::hasTable('admin_releases')) {
            $platform = strtolower(trim((string) $request->header('X-RAVEN23-PLATFORM', 'android')));
            if (! in_array($platform, ['android', 'android_tv'], true)) {
                $platform = 'android';
            }

            $policy = app(ReleasePolicy::class)->forPlatform($platform);
            if ($policy['forced_update']) {
                $clientBuild = max(0, (int) $request->header('X-RAVEN23-BUILD', 0));
                $requiredBuild = (int) $policy['minimum_supported_build'];
                if ($requiredBuild > 0 && $clientBuild < $requiredBuild) {
                    return response()->json([
                        'success' => false,
                        'code' => 'update_required',
                        'message' => 'This RAVEN23 build is no longer supported. Update the app to continue.',
                        'data' => [
                            'platform' => $platform,
                            'installed_build' => $clientBuild,
                            'minimum_supported_build' => $requiredBuild,
                            'latest_build_number' => (int) $policy['latest_build_number'],
                            'latest_version' => (string) $policy['latest_version'],
                            'download_url' => (string) $policy['download_url'],
                            'update_deadline_at' => $policy['update_deadline_at'],
                        ],
                    ], 426, [
                        'Cache-Control' => 'no-store',
                    ]);
                }
            }
        }

        return $next($request);
    }
}
