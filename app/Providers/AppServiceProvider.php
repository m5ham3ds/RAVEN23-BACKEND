<?php

namespace App\Providers;

use App\Contracts\Notifications\FcmAccessTokenProvider;
use App\Contracts\Notifications\NotificationOutboxTransport;
use App\Contracts\Notifications\PushNotificationTransport;
use App\Contracts\Storage\PrivateObjectStorage;
use App\Services\Notifications\DisabledPushNotificationTransport;
use App\Services\Notifications\FcmPushNotificationTransport;
use App\Services\Notifications\GoogleFcmAccessTokenProvider;
use App\Services\Notifications\LaravelNotificationOutboxTransport;
use App\Services\QueueWorkerTelemetry;
use App\Services\Storage\FilesystemPrivateObjectStorage;
use App\Services\Storage\S3CompatiblePrivateObjectStorage;
use Aws\S3\S3ClientInterface;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(NotificationOutboxTransport::class, LaravelNotificationOutboxTransport::class);
        $this->app->singleton(FcmAccessTokenProvider::class, GoogleFcmAccessTokenProvider::class);
        $this->app->singleton(PushNotificationTransport::class, static function ($app): PushNotificationTransport {
            if ((bool) config('services.raven23_push.enabled', false)
                && (string) config('services.raven23_push.provider', 'none') === 'fcm') {
                return $app->make(FcmPushNotificationTransport::class);
            }

            return $app->make(DisabledPushNotificationTransport::class);
        });
        $this->app->singleton(QueueWorkerTelemetry::class);

        $this->app->singleton(PrivateObjectStorage::class, static function (): PrivateObjectStorage {
            $disk = (string) config('filesystems.private_disk', 'private_media');
            $diskConfig = (array) config("filesystems.disks.{$disk}", []);
            $filesystem = Storage::disk($disk);

            if (($diskConfig['driver'] ?? null) === 's3') {
                $client = method_exists($filesystem, 'getClient')
                    ? $filesystem->getClient()
                    : null;

                if (! ($client instanceof S3ClientInterface)) {
                    throw new RuntimeException('The configured S3-compatible private storage client is unavailable.');
                }

                $root = implode('/', array_filter([
                    trim((string) ($diskConfig['root'] ?? ''), '/'),
                    trim((string) ($diskConfig['prefix'] ?? ''), '/'),
                ]));

                return new S3CompatiblePrivateObjectStorage(
                    $client,
                    (string) ($diskConfig['bucket'] ?? ''),
                    $root,
                );
            }

            return new FilesystemPrivateObjectStorage($filesystem);
        });
    }

    public function boot(): void
    {
        $telemetry = $this->app->make(QueueWorkerTelemetry::class);

        Event::listen(WorkerStarting::class, static function (WorkerStarting $event) use ($telemetry): void {
            $telemetry->onWorkerStarting($event);
        });
        Event::listen(Looping::class, static function (Looping $event) use ($telemetry): void {
            // Returning null is required: a non-null Looping response can stop the worker loop.
            $telemetry->onLooping($event);
        });
        Event::listen(JobProcessing::class, static function (JobProcessing $event) use ($telemetry): void {
            $telemetry->onJobProcessing($event);
        });
        Event::listen(JobAttempted::class, static function (JobAttempted $event) use ($telemetry): void {
            $telemetry->onJobAttempted($event);
        });
        Event::listen(WorkerStopping::class, static function (WorkerStopping $event) use ($telemetry): void {
            $telemetry->onWorkerStopping($event);
        });

        $secret = (string) config('app.key');

        $fingerprint = static function (string $purpose, string $value) use ($secret): string {
            // PII/device identifiers never appear in cache keys or logs.
            return $purpose.':'.hash_hmac('sha256', $value, $secret);
        };

        $ipFingerprint = static function (Request $request) use ($fingerprint): string {
            return $fingerprint('ip', (string) ($request->ip() ?: 'unknown'));
        };

        $emailFingerprint = static function (Request $request) use ($fingerprint): ?string {
            $email = Str::lower(trim((string) $request->input('email', '')));

            return $email === '' ? null : $fingerprint('email', $email);
        };

        $deviceFingerprint = static function (Request $request) use ($fingerprint): ?string {
            $deviceId = trim((string) $request->input('device_id', ''));

            return $deviceId === '' ? null : $fingerprint('device', $deviceId);
        };

        $limit = static fn (string $key, int $perMinute): Limit => Limit::perMinute(max(1, $perMinute))->by($key);

        RateLimiter::for('auth-register', function (Request $request) use ($limit, $ipFingerprint, $emailFingerprint): array {
            $limits = [
                $limit(
                    'register:'.$ipFingerprint($request),
                    (int) config('security.rate_limits.register_ip_per_minute', 5),
                ),
            ];

            if (($identity = $emailFingerprint($request)) !== null) {
                $limits[] = $limit(
                    'register:'.$identity,
                    (int) config('security.rate_limits.register_identity_per_minute', 5),
                );
            }

            return $limits;
        });

        RateLimiter::for('auth-login', function (Request $request) use ($limit, $ipFingerprint, $emailFingerprint): array {
            $limits = [
                $limit(
                    'login:'.$ipFingerprint($request),
                    (int) config('security.rate_limits.login_ip_per_minute', 30),
                ),
            ];

            if (($identity = $emailFingerprint($request)) !== null) {
                $limits[] = $limit(
                    'login:'.$identity,
                    (int) config('security.rate_limits.login_identity_per_minute', 10),
                );
            }

            return $limits;
        });

        RateLimiter::for('auth-google', function (Request $request) use ($limit, $ipFingerprint, $deviceFingerprint): array {
            $limits = [
                $limit(
                    'google:'.$ipFingerprint($request),
                    (int) config('security.rate_limits.google_ip_per_minute', 10),
                ),
            ];

            if (($device = $deviceFingerprint($request)) !== null) {
                $limits[] = $limit(
                    'google:'.$device,
                    (int) config('security.rate_limits.device_ip_per_minute', 30),
                );
            }

            return $limits;
        });

        RateLimiter::for('auth-guest', function (Request $request) use ($limit, $ipFingerprint, $deviceFingerprint): array {
            $limits = [
                $limit(
                    'guest:'.$ipFingerprint($request),
                    (int) config('security.rate_limits.guest_ip_per_minute', 10),
                ),
            ];

            if (($device = $deviceFingerprint($request)) !== null) {
                $limits[] = $limit(
                    'guest:'.$device,
                    (int) config('security.rate_limits.device_ip_per_minute', 30),
                );
            }

            return $limits;
        });

        RateLimiter::for('auth-password-reset', function (Request $request) use ($limit, $ipFingerprint, $emailFingerprint): array {
            $limits = [
                $limit(
                    'password-reset:'.$ipFingerprint($request),
                    (int) config('security.rate_limits.password_reset_ip_per_minute', 5),
                ),
            ];

            if (($identity = $emailFingerprint($request)) !== null) {
                $limits[] = $limit(
                    'password-reset:'.$identity,
                    (int) config('security.rate_limits.password_reset_identity_per_minute', 3),
                );
            }

            return $limits;
        });

        RateLimiter::for('support-ticket-create', function (Request $request) use ($limit, $ipFingerprint, $fingerprint): array {
            $limits = [
                $limit('support-ticket-create:'.$ipFingerprint($request), 12),
            ];

            if ($request->user()) {
                $limits[] = $limit(
                    'support-ticket-create:'.$fingerprint('user', (string) $request->user()->getAuthIdentifier()),
                    (int) config('support_tickets.create_limit_per_minute', 3),
                );
            }

            return $limits;
        });

        RateLimiter::for('support-ticket-reply', function (Request $request) use ($limit, $ipFingerprint, $fingerprint): array {
            $limits = [
                $limit('support-ticket-reply:'.$ipFingerprint($request), 40),
            ];

            if ($request->user()) {
                $limits[] = $limit(
                    'support-ticket-reply:'.$fingerprint('user', (string) $request->user()->getAuthIdentifier()),
                    (int) config('support_tickets.reply_limit_per_minute', 15),
                );
            }

            return $limits;
        });

        RateLimiter::for('auth-device-management', function (Request $request) use ($limit, $ipFingerprint, $fingerprint): array {
            $perMinute = (int) config('security.rate_limits.device_management_per_minute', 30);
            $limits = [$limit('device-management:'.$ipFingerprint($request), $perMinute)];

            if ($request->user()) {
                $limits[] = $limit(
                    'device-management:'.$fingerprint('user', (string) $request->user()->getAuthIdentifier()),
                    $perMinute,
                );
            }

            return $limits;
        });

        RateLimiter::for('auth-email-verification', function (Request $request) use ($limit, $ipFingerprint, $emailFingerprint, $fingerprint): array {
            $limits = [
                $limit(
                    'email-verification:'.$ipFingerprint($request),
                    (int) config('security.rate_limits.email_verification_ip_per_minute', 5),
                ),
            ];

            $identity = $emailFingerprint($request);
            if ($identity === null) {
                $userId = $request->input('user_id') ?? $request->user()?->getAuthIdentifier();
                if ($userId !== null) {
                    $identity = $fingerprint('user', (string) $userId);
                }
            }

            if ($identity !== null) {
                $limits[] = $limit(
                    'email-verification:'.$identity,
                    (int) config('security.rate_limits.email_verification_identity_per_minute', 3),
                );
            }

            return $limits;
        });

        RateLimiter::for('auth-username-check', function (Request $request) use ($limit, $ipFingerprint, $fingerprint): array {
            $limits = [
                $limit(
                    'username-check:'.$ipFingerprint($request),
                    (int) config('security.rate_limits.username_check_ip_per_minute', 30),
                ),
            ];

            $username = Str::lower(trim((string) $request->query('username', '')));
            if ($username !== '') {
                $limits[] = $limit(
                    'username-check:'.$fingerprint('username', $username),
                    (int) config('security.rate_limits.username_check_ip_per_minute', 30),
                );
            }

            return $limits;
        });
    }
}
