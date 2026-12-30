# RAVEN23 Backend

Laravel 13 API for the RAVEN23 Android application.

## Project and dependencies

This repository contains the Laravel application itself: framework bootstrap, Artisan entrypoint, routes, configuration, migrations, tests and Composer manifests.

- Framework: Laravel 13
- PHP: 8.4 in CI and the production image
- HTTP runtime: FrankenPHP + Caddy
- Database: PostgreSQL
- Local feature tests: isolated in-memory SQLite
- Authentication: Laravel Sanctum and Google ID-token verification

Dependencies are installed from the committed `composer.lock`. Production builds must never run `composer update`.

## Local development

Requirements: PHP 8.3+, Composer 2, and PHP extensions including cURL, DOM, Fileinfo, Mbstring, PDO, OpenSSL and XML.

```sh
composer validate --strict
composer install
cp .env.example .env
php artisan key:generate
php artisan route:list --path=api/v1
php artisan test tests/Feature
```

The feature suite uses in-memory SQLite and does not require a live PostgreSQL service or provider credentials. For PostgreSQL integration tests, use a newly created disposable local database only:

```sh
DB_CONNECTION=pgsql DB_URL='postgresql://user:password@127.0.0.1:5432/raven23_test?sslmode=disable' \
  php artisan test tests/Integration/PostgresAuthLifecycleTest.php
```

Never point integration tests at a production database.

## Production container

The production image is built from the checked-in Laravel project and runs FrankenPHP/Caddy on port `10000`. It uses a non-root `raven:raven` account and handles `SIGTERM` through the foreground server process. HTTPS should terminate at the trusted ingress/load balancer; the container's Caddy listener is plain HTTP on the internal network by default.

Required runtime values:

- `APP_KEY`: stable Laravel encryption key.
- `DB_CONNECTION=pgsql`.
- Either `DB_URL` as a PostgreSQL URI, or the standard `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` fields.
- `PORT`: optional, default `10000`; non-root runtime ports must be in range 1024–65535.

Recommended persistent service defaults:

- `CACHE_STORE=database`
- `SESSION_DRIVER=database`
- `QUEUE_CONNECTION=database`

These share durable PostgreSQL state across replacement containers. Do not use `file` cache, file sessions, or local-disk queues as production persistence. Durable user uploads require object storage and are covered by the later storage phase.

Set `TRUSTED_PROXIES` to a comma-separated list of exact proxy IP addresses or CIDR ranges when the application is behind a TLS-terminating proxy. It is empty by default; the application does not trust arbitrary forwarded headers.

The image contains no provider-specific credentials, URLs, Render/Neon host assumptions, or database migration URL.

## Liveness, readiness and migration lifecycle

- `GET /up`: liveness only. It confirms Laravel has booted and does not require the database.
- `GET /ready`: readiness. It checks PostgreSQL connectivity and required authentication schema columns. It returns HTTP 503 when the database or schema is unavailable.
- `GET /api/v1/health`: API health compatibility response with generic source-commit metadata and the readiness result.

**Web container startup does not connect to PostgreSQL, write probe accounts/tokens, or run migrations.** This prevents an unknown or incorrectly configured database from being modified merely because a web container starts or restarts.

Run migrations as a separate, explicit release task after verifying the target database and backup policy. The task should use the same database/schema as the web service; when a provider supplies a direct/non-pooled connection for migrations, pass it only to the one-off migration task as `DB_URL`, not as an extra permanent runtime secret.

Example using the same image and an explicitly injected migration environment:

```sh
docker run --rm \
  --env APP_ENV=production \
  --env APP_KEY \
  --env DB_CONNECTION=pgsql \
  --env DB_URL \
  raven23-backend:release \
  php artisan migrate --force
```

The command above is an operator-invoked one-off task. It is not run by the web entrypoint. Confirm the database target before running it; never run it against production as an unreviewed test.

A queue worker is a separate process using the same release image, stable `APP_KEY`, PostgreSQL queue tables and runtime environment. Run it as a separate background service / container; do not combine it with the HTTP server process:

```sh
docker run --rm --env-file .env raven23-backend:release /usr/local/bin/raven23-queue-worker
```

The worker handles the `mail` and `default` queues, sleeps between polls, recycles after one hour and uses a timeout shorter than the database queue `retry_after` window. Deployments should configure their process supervisor to restart the worker after exit. `failed_jobs` is the durable failure store; inspect or retry failed jobs through the normal Artisan queue commands. Verification and password-reset notifications are encrypted in the queue, dispatched after commit, and use bounded retries/backoff. Mail delivery remains disabled until a real provider and action URL are explicitly configured.

## Docker validation

```sh
docker build -t raven23-backend:local .
docker build --target postgres-test -t raven23-backend:postgres-test .
```

The default build validates Composer, PHP extensions and syntax, runs a clean SQLite migration and Feature suite, and verifies API routes. GitHub Actions additionally uses an isolated PostgreSQL 16 service to run database migrations and authentication lifecycle tests, launches the production FrankenPHP image against that temporary database, and checks liveness/readiness plus the non-root runtime user.

No Render or Neon service is needed for builds or CI.

## API contract

The Flutter application expects its API base URL to end in `/api/v1/`.

Implemented account endpoints:

- `POST /api/v1/auth/register`, `/login`, `/google`, `/guest`
- `POST /api/v1/auth/forgot-password`, `/reset-password` (unavailable until email delivery is configured)
- `GET /api/v1/users/check-username`
- Authenticated: `POST /api/v1/auth/logout`
- Authenticated: `GET/PUT /api/v1/user/profile`
- Authenticated: `GET/PUT /api/v1/user/preferences` (account locale and IANA timezone)
- Authenticated: `GET /api/v1/user/data-export` (server-held account, profile, preference and device data; excludes credentials and tokens)
- Authenticated: `POST /api/v1/user/change-email`, `/change-password`
- Authenticated: `DELETE /api/v1/user/account`

A valid `guest_token` upgrades the existing guest row during email or Google registration, preserving its account ID and revoking the old anonymous token. Device metadata (`device_id`, `device_name`, `platform`) is stored with Sanctum tokens, and re-authentication on the same installation replaces that installation's earlier token. The account also keeps one `user_devices` installation record per owner/device ID with first/last-seen timestamps; token sessions remain in `personal_access_tokens`.

Account data uses separate `user_profiles` and `user_preferences` records while preserving the legacy `users.profile_id` and `users.photo_url` fields for current Android response compatibility. Only locale and timezone are account-level preferences in this phase. Player, theme, audio/subtitle and other installation settings remain local to the device unless a later approved product contract says otherwise. Server timestamps are stored in UTC; the saved IANA `timezone` is for presentation and does not override the database/session timezone.

Google sign-in requires a verified Google identity token. A synthetic token accepted by a test double does not prove that Android OAuth is configured correctly.

## Current limitations

Email verification and password-reset notifications are queued and encrypted, but delivery remains disabled until an outbound provider and action URL are configured. Plan-based maximum device limits and an active-device listing endpoint are not implemented. Do not consider the backend production-ready until real-device Google sign-in, email verification/reset delivery, abuse controls, backups, monitoring and object storage are completed.


## Backend pre-publish remediation plan

Current P0/P1/P2 remediation and release gates are tracked in:
- `phases/PRELAUNCH-REMEDIATION-PLAN.md`
- `phases/reports/PRELAUNCH-BACKEND-READINESS-AND-PRIORITY-PLAN-2026-12-09.md`

Active work remains Backend-only on `main`. See the plan for the current section and deferred provider decisions.


## OpenSubtitles account-authenticated downloads

The OpenSubtitles integration keeps all credentials on the Laravel server. Configure these Render environment variables:

- `OPENSUBTITLES_API_KEY`: the application API key from the OpenSubtitles API Consumers page.
- `OPENSUBTITLES_USERNAME`: the OpenSubtitles account username.
- `OPENSUBTITLES_PASSWORD`: the account password.

Subtitle search uses the application API key. When account login returns the VIP API hostname, searches are routed to that hostname with the returned bearer token as required by OpenSubtitles. Downloads call `POST /login`, cache the returned JWT encrypted with the Laravel application key, and call `POST /download` using both `Api-Key` and `Authorization: Bearer` headers. The JWT cache lifetime follows its `exp` claim with a safety margin; an HTTP 401 triggers one controlled re-login and one download retry.

Invalid login credentials are not repeatedly submitted: a rejected credential fingerprint is held for 24 hours. Changing the API key, username or password changes the fingerprint and permits a new login attempt. Search can still work with only the API key, but OpenSubtitles downloads are deliberately unavailable until all three environment variables are configured. Never add these values to the Flutter app or to a tracked real `.env` file.


## Cloudflare notification delivery (staged, disabled by default)

The Cloudflare Queue path keeps the encrypted notification outbox and FCM credentials in Laravel. Immediately after the outbox transaction commits, Laravel publishes only an outbox UUID to the Cloudflare Queue HTTP API. The Queue consumer Worker is the **primary event-driven delivery path**: each arriving message invokes the Worker's `queue()` handler and forwards that UUID to the signed internal Laravel delivery endpoint. Normal push delivery does not wait for Laravel Cron. Device tokens and message payloads remain inside the backend.

The Worker consumer uses a one-second maximum batch wait for low-volume notifications. Cloudflare Queues invokes a push-based consumer only when messages are available; it does not poll an empty queue. The two-hour Cron Trigger is only a recovery/maintenance path for stale outbox records and scheduled cleanup tasks. It is not the normal push trigger.

Render Free web services can sleep after 15 minutes without inbound traffic. This design does not run a permanent Render queue worker: Render is contacted only by ordinary app/admin requests, a real queued notification, or the infrequent recovery Cron. The two-hour recovery cadence leaves roughly 1 hour 45 minutes for the service to sleep after each Cron wake when there is no other traffic.

Worker source: `cloudflare/notifications-worker`.

Create two Cloudflare Queues before deploying the Worker:

- `raven23-notifications` (primary)
- `raven23-notifications-dlq` (dead-letter queue)

Connect the Cloudflare Git project with root directory `cloudflare/notifications-worker`. Use build command `npm install --no-audit --no-fund && npm test` and deploy command `npm run deploy`. Wrangler applies both the queue consumer binding and the recovery Cron from `wrangler.jsonc`; after deployment, verify that the `raven23-notifications` queue shows `raven23-notifications-worker` as its active consumer. The dead-letter queue must remain `raven23-notifications-dlq`. Add the Worker secret `DELIVERY_SECRET`; it must match the backend `RAVEN23_CLOUDFLARE_DELIVERY_SECRET` and contain at least 32 characters.

For the backend, create a Cloudflare API token scoped to this account with **Queues Edit** permission. Configure these server-side environment variables: `RAVEN23_CLOUDFLARE_ACCOUNT_ID`, `RAVEN23_CLOUDFLARE_QUEUE_ID`, `RAVEN23_CLOUDFLARE_QUEUE_API_TOKEN`, and `RAVEN23_CLOUDFLARE_DELIVERY_SECRET`. In the Render backend environment, set `RAVEN23_PUSH_DISPATCH_DRIVER=cloudflare` and keep `RAVEN23_PUSH_ENABLED` enabled only after FCM registration and receiving are smoke-tested in the Android app. Production readiness rejects the database dispatch driver; it is limited to local/testing.

The Worker never receives FCM registration tokens or notification contents. Its signed backend request contains only `outbox_id`; Laravel verifies the short-lived HMAC signature, claims the outbox record, decrypts the payload and sends through the configured FCM transport. Duplicate delivery is guarded by the database claim and status.
