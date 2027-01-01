<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminPushCampaignService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class AdminOperationsController extends Controller
{
    public function overview(): JsonResponse
    {
        $verifiedUsers = DB::table('users')
            ->where(function ($query): void {
                $query->whereNotNull('email_verified_at')
                    ->orWhere('is_verified', true);
            })
            ->count();

        $metrics = [
            'total_users' => DB::table('users')->count(),
            'verified_users' => $verifiedUsers,
            'unverified_users' => max(0, DB::table('users')->where('is_guest', false)->count() - $verifiedUsers),
            'guest_users' => DB::table('users')->where('is_guest', true)->count(),
            'active_administrators' => DB::table('admin_memberships')->where('status', 'active')->count(),
            'active_admin_sessions' => DB::table('admin_sessions')
                ->whereNull('revoked_at')->where('expires_at', '>', now())->count(),
            'registered_devices' => DB::table('user_devices')->count(),
            'push_subscriptions' => DB::table('user_push_subscriptions')->count(),
            'notifications_pending' => DB::table('notification_outbox')->where('status', 'pending')->count(),
            'notifications_failed' => DB::table('notification_outbox')->where('status', 'failed')->count(),
        ];

        return response()->json([
            'success' => true,
            'data' => [
                'metrics' => $metrics,
                'generated_at' => now()->toISOString(),
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function users(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', 'all');
        $perPage = min(50, max(1, (int) $request->query('per_page', 25)));
        $page = max(1, (int) $request->query('page', 1));

        $query = DB::table('users')
            ->select([
                'users.id',
                'users.name',
                'users.email',
                'users.username',
                'users.provider',
                'users.is_verified',
                'users.is_guest',
                'users.email_verified_at',
                'users.created_at',
            ])
            ->selectSub(
                DB::table('user_devices')->selectRaw('COUNT(*)')
                    ->whereColumn('user_devices.user_id', 'users.id'),
                'devices_count'
            )
            ->selectSub(
                DB::table('user_devices')->selectRaw('MAX(last_seen_at)')
                    ->whereColumn('user_devices.user_id', 'users.id'),
                'last_seen_at'
            )
            ->selectSub(
                DB::table('user_push_subscriptions')->selectRaw('COUNT(*)')
                    ->whereColumn('user_push_subscriptions.user_id', 'users.id'),
                'push_subscriptions_count'
            )
            ->selectSub(DB::table('user_account_statuses')->select('status')->whereColumn('user_account_statuses.user_id', 'users.id')->limit(1), 'account_status')
            ->selectSub(DB::table('user_account_statuses')->select('reason')->whereColumn('user_account_statuses.user_id', 'users.id')->limit(1), 'suspension_reason')
            ->selectSub(DB::table('user_entitlements')->select('starts_at')->whereColumn('user_entitlements.user_id', 'users.id')->where('code', 'ad_free')->limit(1), 'ad_free_starts_at')
            ->selectSub(DB::table('user_entitlements')->select('expires_at')->whereColumn('user_entitlements.user_id', 'users.id')->where('code', 'ad_free')->limit(1), 'ad_free_expires_at')
            ->selectSub(DB::table('user_entitlements')->select('revoked_at')->whereColumn('user_entitlements.user_id', 'users.id')->where('code', 'ad_free')->limit(1), 'ad_free_revoked_at')
            ->selectSub(DB::table('admin_memberships')->selectRaw('COUNT(*)')->whereColumn('admin_memberships.user_id', 'users.id'), 'admin_membership_count');

        if ($term !== '') {
            $pattern = '%'.mb_strtolower($term).'%';
            $query->where(function ($where) use ($pattern): void {
                $where->whereRaw('LOWER(users.name) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(users.email) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(users.username) LIKE ?', [$pattern]);
            });
        }

        if ($status === 'guest') {
            $query->where('users.is_guest', true);
        } elseif ($status === 'verified') {
            $query->where('users.is_guest', false)
                ->where(function ($where): void {
                    $where->whereNotNull('users.email_verified_at')
                        ->orWhere('users.is_verified', true);
                });
        } elseif ($status === 'unverified') {
            $query->where('users.is_guest', false)->whereNull('users.email_verified_at')->where('users.is_verified', false);
        } elseif ($status === 'suspended') {
            $query->whereExists(fn ($q) => $q
                ->selectRaw('1')
                ->from('user_account_statuses')
                ->whereColumn('user_account_statuses.user_id', 'users.id')
                ->where('status', 'suspended'));
        } elseif ($status === 'active') {
            $query->whereNotExists(fn ($q) => $q
                ->selectRaw('1')
                ->from('user_account_statuses')
                ->whereColumn('user_account_statuses.user_id', 'users.id')
                ->where('status', 'suspended'));
        }

        $total = (clone $query)->count('users.id');
        $items = $query->orderByDesc('users.id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get()
            ->map(static function (object $row): array {
                $guest = (bool) $row->is_guest;
                $verified = $row->email_verified_at !== null || (bool) $row->is_verified;

                return [
                    'id' => (string) $row->id,
                    'name' => (string) $row->name,
                    'email' => (string) $row->email,
                    'username' => (string) $row->username,
                    'provider' => (string) ($row->provider ?? 'email'),
                    'status' => $guest ? 'guest' : ($verified ? 'verified' : 'unverified'),
                    'account_status' => $row->account_status ?? 'active',
                    'suspension_reason' => $row->suspension_reason,
                    'is_admin' => (int) $row->admin_membership_count > 0,
                    'subscription_status' => $row->ad_free_revoked_at !== null
                        ? 'revoked'
                        : (($row->ad_free_starts_at !== null
                            && strtotime((string) $row->ad_free_starts_at) <= time()
                            && ($row->ad_free_expires_at === null
                                || strtotime((string) $row->ad_free_expires_at) > time()))
                            ? 'active'
                            : 'inactive'),
                    'ad_free_expires_at' => $row->ad_free_expires_at,
                    'joined_at' => $row->created_at,
                    'last_seen_at' => $row->last_seen_at,
                    'devices_count' => (int) $row->devices_count,
                    'push_subscriptions_count' => (int) $row->push_subscriptions_count,
                ];
            })
            ->values();

        return response()->json([
            'success' => true,
            'data' => [
                'items' => $items,
                'pagination' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => $total,
                    'last_page' => max(1, (int) ceil($total / $perPage)),
                ],
                'filters' => ['q' => $term, 'status' => $status],
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function notifications(): JsonResponse
    {
        $counts = DB::table('notification_outbox')
            ->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $subscriptions = DB::table('user_push_subscriptions')
            ->selectRaw('provider, COUNT(*) AS total')
            ->groupBy('provider')
            ->pluck('total', 'provider');

        $announcements = DB::table('admin_announcements as a')
            ->leftJoin('users as target', 'target.id', '=', 'a.user_id')
            ->whereNull('a.deleted_at')
            ->select([
                'a.id',
                'a.title',
                'a.body',
                'a.category',
                'a.status',
                'a.published_at',
                'a.user_id as target_user_id',
                'target.name as target_user_name',
                'target.email as target_user_email',
            ])
            ->orderByDesc('a.published_at')
            ->limit(100)
            ->get();

        // Encrypted payloads and push tokens are deliberately never selected.
        $items = DB::table('notification_outbox as outbox')
            ->join('users', 'users.id', '=', 'outbox.user_id')
            ->select([
                'outbox.id',
                'outbox.notification_type',
                'outbox.status',
                'outbox.attempts',
                'outbox.available_at',
                'outbox.last_dispatched_at',
                'outbox.sent_at',
                'outbox.last_error_type',
                'outbox.created_at',
                'users.name as user_name',
                'users.email as user_email',
            ])
            ->orderByDesc('outbox.created_at')
            ->limit(50)
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'summary' => [
                    'pending' => (int) ($counts['pending'] ?? 0),
                    'processing' => (int) ($counts['processing'] ?? 0),
                    'sent' => (int) ($counts['sent'] ?? 0),
                    'failed' => (int) ($counts['failed'] ?? 0),
                    'fcm_subscriptions' => (int) ($subscriptions['fcm'] ?? 0),
                    'onesignal_subscriptions' => (int) ($subscriptions['onesignal'] ?? 0),
                ],
                'push_delivery_enabled' => (bool) config('services.raven23_push.enabled', false),
                'push_delivery_ready' => app(AdminPushCampaignService::class)->isReady(),
                'push_provider' => (string) config('services.raven23_push.provider', 'none'),
                'push_dispatch_driver' => (string) config('services.raven23_push.dispatch_driver', 'database'),
                'push_readiness' => app(AdminPushCampaignService::class)->readinessStatus(),
                'items' => $items,
                'announcements' => $announcements,
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function runtimeConfig(): JsonResponse
    {
        $databaseStatus = 'available';
        try {
            DB::select('SELECT 1');
        } catch (Throwable) {
            $databaseStatus = 'unavailable';
        }

        $stored = DB::table('admin_runtime_settings')->pluck('setting_value', 'setting_key');
        $message = isset($stored['maintenance_message'])
            ? json_decode((string) $stored['maintenance_message'], true)
            : '';

        return response()->json([
            'success' => true,
            'data' => [
                'settings' => [
                    'maintenance_mode' => isset($stored['maintenance_mode'])
                        && json_decode((string) $stored['maintenance_mode'], true) === true,
                    'maintenance_message' => is_string($message) ? $message : '',
                ],
                'items' => [
                    ['name' => 'Application environment', 'value' => app()->environment()],
                    ['name' => 'Laravel version', 'value' => app()->version()],
                    ['name' => 'PHP version', 'value' => PHP_VERSION],
                    ['name' => 'Database driver', 'value' => DB::connection()->getDriverName()],
                    ['name' => 'Database connectivity', 'value' => $databaseStatus],
                    ['name' => 'Queue connection', 'value' => (string) config('queue.default')],
                    ['name' => 'Cache store', 'value' => (string) config('cache.default')],
                    ['name' => 'Application timezone', 'value' => (string) config('app.timezone')],
                    ['name' => 'Debug mode', 'value' => config('app.debug') ? 'enabled' : 'disabled'],
                    ['name' => 'Push delivery', 'value' => app(AdminPushCampaignService::class)->isReady() ? 'ready' : 'disabled or not configured'],
                    ['name' => 'Push provider', 'value' => (string) config('services.raven23_push.provider', 'none')],
                    ['name' => 'Server time', 'value' => now()->toIso8601String()],
                ],
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function systemHealth(): JsonResponse
    {
        $readinessResponse = app(HealthController::class)->readiness();
        $readiness = $readinessResponse->getData(true);
        $readinessChecks = is_array($readiness['checks'] ?? null) ? $readiness['checks'] : [];

        $databaseReady = ($readinessChecks['database'] ?? null) === 'ok';
        $schemaReady = ($readinessChecks['schema'] ?? null) === 'ready';

        $checks = [
            [
                'key' => 'application',
                'status' => 'healthy',
                'summary' => 'The protected ADMIN API request is being served.',
                'metrics' => [],
            ],
            [
                'key' => 'database',
                'status' => $databaseReady ? 'healthy' : 'critical',
                'summary' => $databaseReady
                    ? 'The configured database accepted a readiness query.'
                    : 'The database readiness query failed.',
                'metrics' => ['connected' => $databaseReady],
            ],
            [
                'key' => 'schema',
                'status' => $schemaReady ? 'healthy' : 'degraded',
                'summary' => $schemaReady
                    ? 'Required application tables and columns passed the readiness check.'
                    : 'The readiness check found an incomplete or unavailable schema.',
                'metrics' => ['ready' => $schemaReady],
            ],
        ];

        $cacheKey = null;
        $cacheStore = null;
        $cacheReady = false;
        try {
            $cacheStore = Cache::store();
            $cacheKey = 'raven23:admin-health:'.bin2hex(random_bytes(12));
            $probeValue = bin2hex(random_bytes(12));
            $cacheStore->put($cacheKey, $probeValue, now()->addSeconds(15));
            $cacheReady = hash_equals($probeValue, (string) $cacheStore->get($cacheKey, ''));
        } catch (Throwable) {
            $cacheReady = false;
        } finally {
            if ($cacheKey !== null && $cacheStore !== null) {
                try {
                    $cacheStore->forget($cacheKey);
                } catch (Throwable) {
                    // The short-lived probe key expires even if cleanup fails.
                }
            }
        }

        $checks[] = [
            'key' => 'cache',
            'status' => $cacheReady ? 'healthy' : 'degraded',
            'summary' => $cacheReady
                ? 'The configured cache store passed a temporary write/read probe.'
                : 'The configured cache store did not pass its temporary write/read probe.',
            'metrics' => ['driver' => (string) config('cache.default', 'unknown')],
        ];

        $queueDriver = (string) config('queue.default', 'unknown');
        $queueStatus = 'unmeasured';
        $queueSummary = 'The configured queue driver has no metrics adapter in this health endpoint.';
        $queueMetrics = ['driver' => $queueDriver];

        if ($queueDriver === 'sync') {
            $queueStatus = 'healthy';
            $queueSummary = 'The sync queue executes jobs inline and does not require a separate worker.';
            $queueMetrics['pending_jobs'] = null;
            $queueMetrics['failed_jobs'] = null;
        } elseif ($queueDriver === 'database') {
            try {
                if (! Schema::hasTable('jobs')) {
                    throw new RuntimeException('The database jobs table is missing.');
                }

                $pendingJobs = DB::table('jobs')->whereNull('reserved_at')->count();
                $oldestAvailable = DB::table('jobs')
                    ->whereNull('reserved_at')
                    ->min('available_at');
                $failedJobs = Schema::hasTable('failed_jobs')
                    ? DB::table('failed_jobs')->count()
                    : null;
                $stalePending = $oldestAvailable !== null
                    && (int) $oldestAvailable <= now()->subMinutes(15)->timestamp;

                $queueStatus = ($failedJobs ?? 0) > 0 || $stalePending
                    ? 'degraded'
                    : 'healthy';
                $queueSummary = $queueStatus === 'healthy'
                    ? 'Database queue tables are available and no aged pending work or failed jobs were detected.'
                    : 'The database queue has failed jobs or pending work older than 15 minutes.';
                $queueMetrics += [
                    'pending_jobs' => (int) $pendingJobs,
                    'failed_jobs' => $failedJobs === null ? null : (int) $failedJobs,
                    'oldest_pending_at' => $oldestAvailable === null
                        ? null
                        : now()->setTimestamp((int) $oldestAvailable)->toIso8601String(),
                ];
            } catch (Throwable) {
                $queueStatus = 'critical';
                $queueSummary = 'The database queue could not be inspected.';
            }
        }

        $checks[] = [
            'key' => 'queue',
            'status' => $queueStatus,
            'summary' => $queueSummary,
            'metrics' => $queueMetrics,
        ];

        $workerApplicable = $queueDriver !== 'sync';
        $checks[] = [
            'key' => 'queue_worker',
            'status' => $workerApplicable ? 'unmeasured' : 'not_applicable',
            'summary' => $workerApplicable
                ? 'No worker-heartbeat contract is configured; queue depth does not prove a worker is online.'
                : 'A separate worker is not required by the sync queue driver.',
            'metrics' => [],
        ];

        $checks[] = [
            'key' => 'scheduler',
            'status' => 'unmeasured',
            'summary' => 'No scheduler heartbeat or last-run record is configured for verification.',
            'metrics' => [],
        ];

        try {
            if (! Schema::hasTable('notification_outbox')) {
                throw new RuntimeException('The notification outbox table is unavailable.');
            }

            $notificationCounts = DB::table('notification_outbox')
                ->selectRaw('status, COUNT(*) AS total')
                ->groupBy('status')
                ->pluck('total', 'status')
                ->map(static fn ($value): int => (int) $value)
                ->all();
            $failedNotifications = (int) ($notificationCounts['failed'] ?? 0);

            $checks[] = [
                'key' => 'notifications',
                'status' => $failedNotifications > 0 ? 'degraded' : 'healthy',
                'summary' => $failedNotifications > 0
                    ? 'The notification outbox contains failed deliveries that need review.'
                    : 'The notification outbox is queryable and contains no failed deliveries.',
                'metrics' => [
                    'pending' => (int) ($notificationCounts['pending'] ?? 0),
                    'processing' => (int) ($notificationCounts['processing'] ?? 0),
                    'sent' => (int) ($notificationCounts['sent'] ?? 0),
                    'failed' => $failedNotifications,
                ],
            ];
        } catch (Throwable) {
            $checks[] = [
                'key' => 'notifications',
                'status' => 'degraded',
                'summary' => 'The notification outbox could not be inspected.',
                'metrics' => [],
            ];
        }

        try {
            $pushReadiness = app(AdminPushCampaignService::class)->readinessStatus();
            $pushEnabled = (bool) ($pushReadiness['enabled'] ?? false);
            $pushReady = (bool) ($pushReadiness['ready'] ?? false);
            $pushStatus = ! $pushEnabled
                ? 'disabled'
                : ($pushReady ? 'healthy' : 'degraded');

            $checks[] = [
                'key' => 'push',
                'status' => $pushStatus,
                'summary' => ! $pushEnabled
                    ? 'Push delivery is intentionally disabled by the current server configuration.'
                    : ($pushReady
                        ? 'The configured FCM sender passed its configuration-readiness checks.'
                        : 'Push delivery is enabled but its configuration is incomplete.'),
                'metrics' => [
                    'enabled' => $pushEnabled,
                    'ready' => $pushReady,
                    'provider' => (string) ($pushReadiness['provider'] ?? 'unknown'),
                    'dispatch_driver' => (string) ($pushReadiness['dispatch_driver'] ?? 'unknown'),
                    'missing_requirements' => array_values(array_filter(
                        is_array($pushReadiness['missing'] ?? null) ? $pushReadiness['missing'] : [],
                        'is_string',
                    )),
                ],
            ];
        } catch (Throwable) {
            $checks[] = [
                'key' => 'push',
                'status' => 'degraded',
                'summary' => 'Push readiness could not be evaluated.',
                'metrics' => [],
            ];
        }

        $checks[] = [
            'key' => 'external_services',
            'status' => 'unmeasured',
            'summary' => 'Scraper, TMDB, subtitle and other external integrations do not yet expose an approved server-side health-probe contract.',
            'metrics' => [],
        ];

        $statuses = array_column($checks, 'status');
        $overallStatus = in_array('critical', $statuses, true)
            ? 'critical'
            : (in_array('degraded', $statuses, true)
                ? 'degraded'
                : (in_array('unmeasured', $statuses, true) ? 'unmeasured' : 'healthy'));

        return response()->json([
            'success' => true,
            'data' => [
                'overall_status' => $overallStatus,
                'generated_at' => now()->toIso8601String(),
                'checks' => $checks,
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));
        $query = DB::table('admin_audit_logs as logs')
            ->leftJoin('admin_memberships as actor_membership', 'actor_membership.id', '=', 'logs.actor_membership_id')
            ->leftJoin('users as actor', 'actor.id', '=', 'actor_membership.user_id')
            ->leftJoin('admin_memberships as subject_membership', 'subject_membership.id', '=', 'logs.subject_membership_id')
            ->leftJoin('users as subject', 'subject.id', '=', 'subject_membership.user_id')
            ->select([
                'logs.id',
                'logs.event',
                'logs.metadata',
                'logs.created_at',
                'actor.name as actor_name',
                'actor.email as actor_email',
                'subject.name as subject_name',
                'subject.email as subject_email',
            ]);

        if ($term !== '') {
            $pattern = '%'.mb_strtolower($term).'%';
            $query->where(function ($where) use ($pattern): void {
                $where->whereRaw('LOWER(logs.event) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(actor.email) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(subject.email) LIKE ?', [$pattern]);
            });
        }

        $items = $query->orderByDesc('logs.created_at')->limit(100)->get()
            ->map(function (object $row): array {
                $metadata = is_array($row->metadata)
                    ? $row->metadata
                    : (json_decode((string) ($row->metadata ?? '{}'), true) ?: []);

                return [
                    'id' => (string) $row->id,
                    'event' => (string) $row->event,
                    'actor' => (string) ($row->actor_email ?: $row->actor_name ?: 'System'),
                    'subject' => (string) ($row->subject_email ?: $row->subject_name ?: ''),
                    'metadata' => $this->redactMetadata($metadata),
                    'created_at' => $row->created_at,
                ];
            })
            ->values();

        return response()->json([
            'success' => true,
            'data' => ['items' => $items, 'limit' => 100],
        ])->header('Cache-Control', 'no-store');
    }

    private function redactMetadata(array $metadata): array
    {
        $safe = [];
        foreach ($metadata as $key => $value) {
            if (preg_match('/password|token|secret|otp|credential|authorization|api[_-]?key/i', (string) $key)) {
                continue;
            }
            if (is_array($value)) {
                $safe[$key] = $this->redactMetadata($value);
            } elseif (is_scalar($value) || $value === null) {
                $safe[$key] = $value;
            }
        }

        return $safe;
    }
}
