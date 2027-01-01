<?php

use App\Http\Controllers\Api\AccountStateSyncController;
use App\Http\Controllers\Api\AdminAdministratorsController;
use App\Http\Controllers\Api\AdminAnnouncementController;
use App\Http\Controllers\Api\AdminBillingController;
use App\Http\Controllers\Api\AdminPlaybackDiagnosticsController;
use App\Http\Controllers\Api\AdminSupportTicketController;
use App\Http\Controllers\Api\PlaybackDiagnosticsController;
use App\Http\Controllers\Api\AdminAppConfigController;
use App\Http\Controllers\Api\AdminAuthController;
use App\Http\Controllers\Api\AdminDevicesController;
use App\Http\Controllers\Api\AdminOperationsController;
use App\Http\Controllers\Api\AdminPushNotificationController;
use App\Http\Controllers\Api\AdminReleasesController;
use App\Http\Controllers\Api\AdminRuntimeSettingsController;
use App\Http\Controllers\Api\AdminUserLifecycleController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BillingCatalogController;
use App\Http\Controllers\Api\BookmarkSyncController;
use App\Http\Controllers\Api\CloudflareNotificationOutboxController;
use App\Http\Controllers\Api\ConfigBootstrapController;
use App\Http\Controllers\Api\EntitlementController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\InternalSchedulerController;
use App\Http\Controllers\Api\PlaylistSharingController;
use App\Http\Controllers\Api\PlaylistSyncController;
use App\Http\Controllers\Api\PreferenceSyncController;
use App\Http\Controllers\Api\SupportTicketController;
use App\Http\Controllers\Api\PublicMediaController;
use App\Http\Controllers\Api\PublicSubtitleController;
use App\Http\Controllers\Api\PushSubscriptionController;
use App\Http\Controllers\Api\RecentlyWatchedSyncController;
use App\Http\Controllers\Api\UserAnnouncementController;
use App\Http\Controllers\Api\UserMediaController;
use App\Http\Controllers\Api\WalletController;
use App\Http\Controllers\Api\WellnessSyncController;
use Illuminate\Support\Facades\Route;

Route::post('/v1/internal/notifications/outbox/deliver', [CloudflareNotificationOutboxController::class, 'deliver'])
    ->middleware(['cloudflare.queue.signature', 'throttle:600,1']);

Route::post('/v1/internal/scheduler/run', [InternalSchedulerController::class, 'run'])
    ->middleware(['cloudflare.queue.signature', 'throttle:10,1']);

Route::prefix('v1')->middleware('platform.available')->group(function (): void {
    // Readiness includes PostgreSQL and required auth-schema checks.
    // /up remains an application-only liveness endpoint.
    Route::get('/health', [HealthController::class, 'apiHealth']);
    Route::get('/config/bootstrap', [ConfigBootstrapController::class, 'show'])->middleware('throttle:60,1');
    Route::get('/billing/plans', [BillingCatalogController::class, 'plans'])
        ->middleware('throttle:60,1');

    // Short-lived signed capability URL for private media consumers without bearer-header support.
    Route::get('/user/media/{owner}/{media}/temporary', [UserMediaController::class, 'showTemporary'])
        ->whereNumber('owner')
        ->whereUuid('media')
        ->name('api.v1.user.media.temporary')
        ->middleware(['signed', 'throttle:60,1']);

    Route::post('/auth/register', [AuthController::class, 'register'])->middleware(['device.available', 'throttle:auth-register']);
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware(['device.available', 'throttle:auth-login']);
    Route::post('/auth/google', [AuthController::class, 'google'])->middleware(['device.available', 'throttle:auth-google']);
    Route::post('/auth/guest', [AuthController::class, 'guest'])->middleware(['device.available', 'throttle:auth-guest']);
    Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:auth-password-reset');
    Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:auth-password-reset');
    Route::post('/auth/verify-email', [AuthController::class, 'verifyEmail'])->middleware('throttle:auth-email-verification');

    // ADMIN uses the canonical RAVEN23 user but issues a separate MFA session.
    // These routes intentionally do not use auth:sanctum.
    Route::prefix('admin')->group(function (): void {
        Route::post('/auth/login', [AdminAuthController::class, 'login'])->middleware('throttle:5,1');
        Route::post('/auth/google', [AdminAuthController::class, 'google'])->middleware('throttle:auth-google');
        Route::post('/auth/mfa/verify', [AdminAuthController::class, 'verifyMfa'])->middleware('throttle:8,1');

        Route::middleware(['admin.auth', 'throttle:120,1'])->group(function (): void {
            Route::get('/auth/me', [AdminAuthController::class, 'me']);
            Route::post('/auth/logout', [AdminAuthController::class, 'logout']);
            Route::get('/overview', [AdminOperationsController::class, 'overview'])
                ->middleware('admin.permission:dashboard.read');
            Route::get('/system-health', [AdminOperationsController::class, 'systemHealth'])
                ->middleware('admin.permission:system.health.read');
            Route::prefix('billing')->middleware('admin.permission:billing.read')->group(function (): void {
                Route::get('/overview', [AdminBillingController::class, 'overview']);
                Route::get('/wallets', [AdminBillingController::class, 'wallets']);
                Route::get('/transactions', [AdminBillingController::class, 'transactions']);
                Route::get('/entitlements', [AdminBillingController::class, 'entitlements']);
                Route::get('/subscription-events', [AdminBillingController::class, 'subscriptionEvents']);
            });
            Route::get('/support/playback/overview', [AdminPlaybackDiagnosticsController::class, 'overview'])
                ->middleware('admin.permission:support.playback.read');
            Route::get('/support/tickets', [AdminSupportTicketController::class, 'index'])
                ->middleware('admin.permission:support.tickets.read');
            Route::get('/support/tickets/{ticket}', [AdminSupportTicketController::class, 'show'])
                ->whereUuid('ticket')
                ->middleware('admin.permission:support.tickets.read');
            Route::post('/support/tickets/{ticket}/messages', [AdminSupportTicketController::class, 'reply'])
                ->whereUuid('ticket')
                ->middleware(['admin.permission:support.tickets.reply', 'throttle:12,1']);
            Route::patch('/support/tickets/{ticket}/status', [AdminSupportTicketController::class, 'updateStatus'])
                ->whereUuid('ticket')
                ->middleware('admin.permission:support.tickets.manage');
            Route::get('/devices', [AdminDevicesController::class, 'index'])
                ->middleware('admin.permission:devices.read');
            Route::post('/devices/{deviceId}/block', [AdminDevicesController::class, 'block'])
                ->whereUuid('deviceId')
                ->middleware('admin.permission:devices.block');
            Route::post('/devices/{deviceId}/restore', [AdminDevicesController::class, 'restore'])
                ->whereUuid('deviceId')
                ->middleware('admin.permission:devices.restore');
            Route::delete('/devices/{deviceId}', [AdminDevicesController::class, 'destroy'])
                ->whereUuid('deviceId')
                ->middleware('admin.permission:devices.delete');
            Route::get('/users', [AdminOperationsController::class, 'users'])->middleware('admin.permission:users.read');
            Route::get('/users/{userId}', [AdminUserLifecycleController::class, 'show'])->whereNumber('userId')->middleware('admin.permission:users.read');
            Route::post('/users/{userId}/suspend', [AdminUserLifecycleController::class, 'suspend'])->whereNumber('userId')->middleware('admin.permission:users.suspend');
            Route::post('/users/{userId}/restore', [AdminUserLifecycleController::class, 'restore'])->whereNumber('userId')->middleware('admin.permission:users.restore');
            Route::post('/users/{userId}/sessions/revoke', [AdminUserLifecycleController::class, 'revokeSessions'])->whereNumber('userId')->middleware('admin.permission:users.sessions.revoke');
            Route::post('/users/{userId}/entitlement', [AdminUserLifecycleController::class, 'entitlement'])->whereNumber('userId')->middleware('admin.permission:users.subscription.manage');
            Route::delete('/users/{userId}', [AdminUserLifecycleController::class, 'destroy'])->whereNumber('userId')->middleware('admin.permission:users.delete');
            Route::post('/users/{userId}/warning', [AdminAnnouncementController::class, 'warn'])->whereNumber('userId')->middleware('admin.permission:users.warn');
            Route::get('/notifications', [AdminOperationsController::class, 'notifications'])->middleware('admin.permission:notifications.read');
            Route::post('/notifications/push', [AdminPushNotificationController::class, 'store'])->middleware(['admin.permission:notifications.push', 'throttle:10,1']);
            Route::post('/notifications/announcements', [AdminAnnouncementController::class, 'store'])->middleware('admin.permission:notifications.publish');
            Route::patch('/notifications/announcements/{announcement}', [AdminAnnouncementController::class, 'update'])->whereUuid('announcement')->middleware('admin.permission:notifications.publish');
            Route::delete('/notifications/announcements/{announcement}', [AdminAnnouncementController::class, 'destroy'])->whereUuid('announcement')->middleware('admin.permission:notifications.delete');
            Route::get('/runtime-config', [AdminOperationsController::class, 'runtimeConfig'])->middleware('admin.permission:config.read');
            Route::get('/app-config', [AdminAppConfigController::class, 'index'])
                ->middleware('admin.permission:config.read');
            Route::post('/app-config/drafts', [AdminAppConfigController::class, 'createDraft'])
                ->middleware('admin.permission:config.publish');
            Route::put('/app-config/drafts/{revision}', [AdminAppConfigController::class, 'updateDraft'])
                ->whereNumber('revision')
                ->middleware('admin.permission:config.publish');
            Route::post('/app-config/drafts/{revision}/publish', [AdminAppConfigController::class, 'publishDraft'])
                ->whereNumber('revision')
                ->middleware('admin.permission:config.publish');
            Route::post('/app-config/{revision}/restore', [AdminAppConfigController::class, 'restore'])
                ->whereNumber('revision')
                ->middleware('admin.permission:config.publish');
            Route::put('/runtime-config', [AdminRuntimeSettingsController::class, 'update'])->middleware('admin.permission:config.write');
            Route::get('/audit-logs', [AdminOperationsController::class, 'auditLogs'])
                ->middleware('admin.permission:audit.read');
            Route::get('/releases', [AdminReleasesController::class, 'index'])
                ->middleware('admin.permission:releases.read');
            Route::post('/releases', [AdminReleasesController::class, 'store'])
                ->middleware('admin.permission:releases.publish');
            Route::put('/releases/{release}', [AdminReleasesController::class, 'update'])
                ->whereNumber('release')
                ->middleware('admin.permission:releases.publish');
            Route::delete('/releases/{release}', [AdminReleasesController::class, 'destroy'])
                ->whereNumber('release')
                ->middleware('admin.permission:releases.delete');
            Route::post('/releases/{release}/publish', [AdminReleasesController::class, 'publish'])
                ->whereNumber('release')
                ->middleware('admin.permission:releases.publish');
            Route::post('/releases/{release}/block', [AdminReleasesController::class, 'block'])
                ->whereNumber('release')
                ->middleware('admin.permission:releases.block');
            Route::post('/releases/{release}/restore', [AdminReleasesController::class, 'restore'])
                ->whereNumber('release')
                ->middleware('admin.permission:releases.restore');

            Route::get('/administrators', [AdminAdministratorsController::class, 'index'])
                ->middleware('admin.permission:admins.read');
            Route::post('/administrators', [AdminAdministratorsController::class, 'store'])
                ->middleware('admin.permission:admins.invite');
            Route::patch('/administrators/{administrator}/permissions', [AdminAdministratorsController::class, 'updatePermissions'])
                ->whereNumber('administrator')
                ->middleware('admin.permission:admins.update_permissions');
            Route::delete('/administrators/{administrator}', [AdminAdministratorsController::class, 'revoke'])
                ->whereNumber('administrator')
                ->middleware('admin.permission:admins.revoke');
        });
    });

    // Subtitle-provider keys remain server-side. These public read-only routes are rate-limited.
    Route::get('/public/subtitles/search', [PublicSubtitleController::class, 'search'])
        ->middleware('throttle:5,1');
    Route::get('/public/subtitles/{provider}/{fileId}/download', [PublicSubtitleController::class, 'download'])
        ->where('provider', 'opensubtitles|subsource|arabicsubs')
        ->whereNumber('fileId')
        ->middleware('throttle:12,1');

    // Public metadata proxy; TMDB credentials remain server-side.
    Route::get('/public/media/search', [PublicMediaController::class, 'search'])
        ->middleware('throttle:60,1');
    Route::get('/public/media/movie/{movieId}', [PublicMediaController::class, 'movie'])
        ->whereNumber('movieId')
        ->middleware('throttle:30,1');
    Route::get('/public/media/tv/{seriesId}', [PublicMediaController::class, 'tv'])
        ->whereNumber('seriesId')
        ->middleware('throttle:30,1');

    // Public, read-only shared lists. The response never exposes owner identifiers.
    Route::get('/shared-lists/{code}', [PlaylistSharingController::class, 'show'])
        ->where('code', 'fq-[A-Z0-9]{10}')
        ->middleware('throttle:30,1');
    Route::get('/users/check-username', [AuthController::class, 'usernameAvailable'])->middleware('throttle:auth-username-check');

    Route::middleware(['auth:sanctum', 'user.active'])->group(function (): void {
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::post('/devices/register', [PushSubscriptionController::class, 'registerFcm'])->middleware('throttle:auth-device-management');
        Route::post('/push/subscriptions', [PushSubscriptionController::class, 'registerOneSignal'])->middleware('throttle:auth-device-management');
        Route::delete('/push/subscriptions/{subscriptionId}', [PushSubscriptionController::class, 'unregisterOneSignal'])
            ->whereUuid('subscriptionId')
            ->middleware('throttle:auth-device-management');
        Route::post('/auth/email/verification-notification', [AuthController::class, 'sendEmailVerification'])->middleware('throttle:auth-email-verification');
        Route::get('/user/devices', [AuthController::class, 'devices'])->middleware('throttle:auth-device-management');
        Route::delete('/user/devices', [AuthController::class, 'revokeAllDevices'])->middleware('throttle:auth-device-management');
        Route::delete('/user/devices/{tokenId}', [AuthController::class, 'revokeDevice'])->whereNumber('tokenId')->middleware('throttle:auth-device-management');
        Route::get('/user/media/{media}', [UserMediaController::class, 'show'])
            ->whereUuid('media')
            ->name('api.v1.user.media.show')
            ->middleware('throttle:60,1');
        Route::post('/user/media', [UserMediaController::class, 'store'])->middleware('throttle:12,1');
        Route::delete('/user/media/{media}', [UserMediaController::class, 'destroy'])->whereUuid('media')->middleware('throttle:12,1');
        Route::get('/support/tickets', [SupportTicketController::class, 'index']);
        Route::post('/support/tickets', [SupportTicketController::class, 'store'])
            ->middleware('throttle:support-ticket-create');
        Route::get('/support/tickets/{ticket}', [SupportTicketController::class, 'show'])
            ->whereUuid('ticket');
        Route::post('/support/tickets/{ticket}/messages', [SupportTicketController::class, 'reply'])
            ->whereUuid('ticket')
            ->middleware('throttle:support-ticket-reply');

        Route::post('/diagnostics/playback/consent', [PlaybackDiagnosticsController::class, 'consent'])
            ->middleware('throttle:30,1');
        Route::post('/diagnostics/playback', [PlaybackDiagnosticsController::class, 'ingest'])
            ->middleware('throttle:120,1');
        Route::get('/user/entitlements', [EntitlementController::class, 'show']);
        Route::get('/user/announcements', [UserAnnouncementController::class, 'index']);
        Route::post('/user/announcements/{announcement}/read', [UserAnnouncementController::class, 'read'])->whereUuid('announcement');
        Route::get('/wallet', [WalletController::class, 'show']);
        Route::get('/wallet/transactions', [WalletController::class, 'transactions']);
        Route::get('/admin/access', [AdminAuthController::class, 'access'])->middleware('throttle:30,1');
        Route::get('/user/profile', [AuthController::class, 'profile']);
        Route::put('/user/profile', [AuthController::class, 'updateProfile']);
        Route::get('/user/preferences', [AuthController::class, 'preferences']);
        Route::put('/user/preferences', [AuthController::class, 'updatePreferences']);
        Route::get('/user/data-export', [AuthController::class, 'exportUserData']);
        Route::post('/user/change-email', [AuthController::class, 'changeEmail']);
        Route::post('/user/change-password', [AuthController::class, 'changePassword']);
        Route::delete('/user/account', [AuthController::class, 'deleteAccount']);

        Route::post('/sync/bookmarks', [BookmarkSyncController::class, 'sync']);
        Route::delete('/sync/bookmarks/{type}/{id}', [BookmarkSyncController::class, 'delete'])
            ->where('type', 'movie|tv')
            ->whereNumber('id');
        Route::post('/sync/recently-watched', [RecentlyWatchedSyncController::class, 'sync']);
        Route::post('/sync/recently-watched/ack', [RecentlyWatchedSyncController::class, 'acknowledge']);
        Route::post('/sync/playlists', [PlaylistSyncController::class, 'sync']);
        Route::put('/playlists/{playlist}/sharing', [PlaylistSharingController::class, 'update'])
            ->whereUuid('playlist')
            ->middleware('throttle:30,1');
        Route::post('/sync/preferences', [PreferenceSyncController::class, 'sync']);
        Route::post('/sync/account-state', [AccountStateSyncController::class, 'sync'])
            ->middleware('throttle:120,1');
        Route::post('/sync/wellness', [WellnessSyncController::class, 'sync']);
    });
});
