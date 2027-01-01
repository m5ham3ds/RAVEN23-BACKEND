# syntax=docker/dockerfile:1.7

# Run the CI test/build stage on the PHP 8.4 CLI baseline within composer.json's ^8.3 contract.
# Production is PHP 8.6 via the separately tested, pinned FrankenPHP runtime below.
FROM php:8.4-cli-trixie AS build

# Avoid saturating GitHub's package archive endpoint during parallel CI image builds.
ENV COMPOSER_MAX_PARALLEL_HTTP=4

RUN apt-get update && apt-get install -y --no-install-recommends \
      libpq-dev libsqlite3-dev libxml2-dev libonig-dev libcurl4-openssl-dev \
      libzip-dev unzip git ca-certificates \
    && docker-php-ext-install curl dom mbstring opcache pdo_pgsql pdo_sqlite xml zip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /opt/raven
COPY . .

RUN set -eu; \
    for file in composer.json composer.lock artisan bootstrap/app.php bootstrap/providers.php \
      public/index.php routes/api.php routes/web.php \
      app/Http/Controllers/Api/AuthController.php app/Http/Controllers/Api/HealthController.php \
      app/Http/Controllers/Api/AdminAuthController.php app/Http/Controllers/Api/AdminAdministratorsController.php \
      app/Http/Controllers/Api/AdminOperationsController.php app/Http/Controllers/Api/AdminReleasesController.php app/Http/Controllers/Api/AdminUserLifecycleController.php app/Http/Controllers/Api/AdminAnnouncementController.php app/Http/Controllers/Api/AdminRuntimeSettingsController.php app/Http/Controllers/Api/UserAnnouncementController.php \
      app/Http/Controllers/Api/SupportTicketController.php app/Http/Controllers/Api/AdminSupportTicketController.php \
      app/Http/Middleware/RequireActiveUserAccount.php app/Http/Middleware/PlatformAvailability.php \
      app/Http/Middleware/AuthenticateAdminSession.php \
      app/Http/Controllers/Api/AccountStateSyncController.php \
      app/Http/Controllers/Api/AccountStateSyncController.php \
      app/Http/Middleware/RequestCorrelationId.php app/Providers/AppServiceProvider.php \
      app/Models/UserProfile.php app/Models/UserPreference.php app/Models/UserDevice.php \
      app/Models/UserMedia.php app/Jobs/DeletePrivateObjectJob.php app/Jobs/DeliverNotificationOutboxJob.php app/Http/Controllers/Api/UserMediaController.php app/Console/Commands/CleanupOrphanedPrivateMedia.php app/Console/Commands/DispatchPendingNotificationOutbox.php \
      app/Console/Commands/NotificationOutboxStatus.php app/Console/Commands/PruneSupportTickets.php \
      app/Contracts/Notifications/NotificationOutboxTransport.php app/Contracts/Notifications/PushNotificationTransport.php app/Services/Notifications/DisabledPushNotificationTransport.php app/Services/Notifications/NotificationOutboxService.php app/Services/Notifications/LaravelNotificationOutboxTransport.php \
      database/migrations/2026_11_23_000014_create_user_media_table.php database/migrations/2026_11_24_000015_create_notification_outbox_table.php \
      config/cors.php config/security.php config/notifications.php config/support_tickets.php \
      app/Support/GoogleIdTokenVerifier.php app/Support/Raven23AuthSchema.php \
      database/migrations/0001_01_01_000000_create_users_table.php \
      database/migrations/2026_11_18_000001_add_raven23_auth_fields_to_users.php \
      database/migrations/2026_11_18_000002_ensure_personal_access_tokens_table.php \
      database/migrations/2026_11_18_000003_reconcile_raven23_auth_schema.php \
      database/migrations/2026_11_20_000004_add_device_metadata_to_personal_access_tokens.php \
      database/migrations/2026_11_21_000005_reconcile_guest_account_flag.php \
      database/migrations/2026_11_22_000006_create_email_verification_tokens_table.php \
      database/migrations/2026_11_22_000007_create_user_data_foundation_tables.php \
      app/Notifications/EmailVerificationNotification.php app/Notifications/PasswordResetNotification.php \
      tests/TestCase.php tests/Feature/AuthLifecycleTest.php tests/Feature/UserDataFoundationTest.php \
      tests/Feature/AccountStateSyncTest.php \
      tests/Feature/AccountStateSyncTest.php \
      tests/Feature/UserDataFoundationMigrationTest.php \
      tests/Feature/LaravelFoundationTest.php tests/Feature/RuntimeHealthTest.php \
      tests/Feature/SecurityResponseTest.php tests/Feature/SupportTicketsTest.php tests/Feature/SupportTicketRetentionTest.php tests/Feature/QueuedNotificationsTest.php tests/Fixtures/IdempotentNotificationOutboxTransportFake.php tests/Fixtures/TransientFailingNotificationOutboxTransportFake.php tests/Feature/PrivateObjectStorageTest.php tests/Feature/UserMediaTest.php \
      app/Services/Storage/PrivateMediaMigrationVerifier.php tests/Feature/PrivateMediaMigrationVerifierTest.php \
      app/Services/Storage/PrivateMediaMigrationManifestBuilder.php tests/Feature/PrivateMediaMigrationManifestBuilderTest.php \
      app/Services/Storage/PrivateMediaMigrationJournal.php app/Services/Storage/PrivateMediaMigrationSnapshotService.php \
      database/migrations/2026_11_28_000020_create_private_media_migration_journal_tables.php tests/Feature/PrivateMediaMigrationSnapshotTest.php \
      database/migrations/2026_12_25_000027_create_user_account_state_documents.php \
      database/migrations/2026_12_25_000028_create_admin_access_tables.php \
      database/migrations/2026_12_26_000029_create_admin_releases_table.php database/migrations/2026_12_26_000030_create_admin_operational_tables.php \
      database/migrations/2027_01_02_000039_create_support_ticket_tables.php \
      tests/Feature/AdminOperationsTest.php \
      tests/Feature/AdminAuthenticationTest.php \
      database/migrations/2026_12_25_000027_create_user_account_state_documents.php \
      tests/Integration/PostgresAuthLifecycleTest.php tests/Integration/PostgresNotificationOutboxTest.php tests/Integration/PostgresUserMediaTest.php \
      tests/Integration/S3PrivateObjectStorageTest.php tests/Fixtures/ConcurrentWellnessSyncWorker.php docker/Caddyfile docker/entrypoint.sh \
      docker/queue-worker.sh docker/php-production.ini; do \
        test -s "$file" || { echo "Required project file missing or empty: $file" >&2; exit 1; }; \
    done

RUN composer validate --strict \
    && composer install --no-interaction --prefer-dist --no-progress --optimize-autoloader \
    && composer audit --no-interaction \
    && php -r '$required = ["curl","ctype","dom","fileinfo","filter","hash","mbstring","openssl","pcre","PDO","session","simplexml","tokenizer","xml","pdo_pgsql","pdo_sqlite"]; foreach ($required as $extension) { if (!extension_loaded($extension)) { fwrite(STDERR, "Missing required PHP extension: ".$extension.PHP_EOL); exit(1); } }'

# Source-level checks and deterministic SQLite Feature suite.
RUN set -eu; \
    touch .env; \
    find app bootstrap config database docker public routes tests -type f -name '*.php' -print0 \
      | xargs -0 -r -n1 php -l; \
    php artisan --version; \
    sh -n docker/entrypoint.sh docker/run-release-migrations.sh docker/queue-worker.sh; \
    sh tests/Operational/entrypoint-migration-guard.sh; \
    APP_ENV=testing APP_KEY='base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=' \
      DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= \
      CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array \
      php artisan migrate:fresh --force; \
    APP_ENV=testing APP_KEY='base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=' \
      DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= \
      CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array \
      php artisan test tests/Feature --display-warnings; \
    php artisan route:list --except-vendor > /tmp/raven23-routes.txt; \
    for route in 'auth/register' 'auth/login' 'auth/google' \
      'auth/guest' 'user/profile' 'user/media' 'user/change-password' 'ready' 'api/v1/health'; do \
        grep -Fq "$route" /tmp/raven23-routes.txt || { echo "Missing route: $route" >&2; exit 1; }; \
    done

# Isolated PostgreSQL 16 integration target used by GitHub Actions only.
FROM build AS postgres-test

WORKDIR /opt/raven
CMD ["php", "artisan", "test", "tests/Integration/PostgresAuthLifecycleTest.php"]

# Rebuild the pinned FrankenPHP 1.14.1 binary with the patched Go networking module.
# The upstream release image contains golang.org/x/net v0.63.0; Trivy reports
# CVE-2026-97044 and CVE-2026-97047 as fixed in v0.64.0. Keep the upstream
# FrankenPHP release unchanged and apply the dependency-only v0.65.0 update.
FROM dunglas/frankenphp:1.14-builder-php8-trixie@sha256:8d7698d565d625eba0a8203f02018cad72b9b16ae15f83290cd6dbefc6829f4f AS frankenphp-patched

WORKDIR /go/src/app
RUN go get golang.org/x/net@v0.65.0 && go mod tidy && go mod edit -require=golang.org/x/net@v0.65.0 && go mod download all && test "$(go list -m -f '{{.Version}}' golang.org/x/net)" = "v0.65.0"

WORKDIR /go/src/app/caddy
RUN go get golang.org/x/net@v0.65.0 && go mod tidy && go mod edit -require=golang.org/x/net@v0.65.0 && go mod download all && test "$(go list -m -f '{{.Version}}' golang.org/x/net)" = "v0.65.0"

WORKDIR /go/src/app/caddy/frankenphp
RUN GOBIN=/usr/local/bin ../../go.sh install -ldflags "-w -s -X 'github.com/caddyserver/caddy/v2.CustomVersion=FrankenPHP v1.14.1 PHP 8.6.0 Caddy' -X 'github.com/caddyserver/caddy/v2.CustomBinaryName=frankenphp' -X 'github.com/caddyserver/caddy/v2/modules/caddyhttp.ServerHeader=FrankenPHP Caddy'" -buildvcs=true
RUN go version -m /usr/local/bin/frankenphp | tee /tmp/frankenphp-build-info && grep -F 'golang.org/x/net' /tmp/frankenphp-build-info && grep -E 'golang.org/x/net[[:space:]]+v0\.65\.0' /tmp/frankenphp-build-info

# Production runtime: pinned FrankenPHP/PHP 8.6 image, Caddy HTTP server,
# PHP production settings, and no Render/Neon-specific startup behaviour.
FROM dunglas/frankenphp:1.14.1-php8-trixie@sha256:daa6a68f8d59f5d09a1d0ea981e8193c6a9edb8ea81b3071d2b9915fb1b1ba69 AS runtime
COPY --from=frankenphp-patched /usr/local/bin/frankenphp /usr/local/bin/frankenphp

ENV COMPOSER_MAX_PARALLEL_HTTP=4

ARG RAVEN23_SOURCE_COMMIT=unknown
ARG RAVEN23_DEPENDENCY_LOCK_COMMIT=${RAVEN23_SOURCE_COMMIT}
ENV RAVEN23_SOURCE_COMMIT=${RAVEN23_SOURCE_COMMIT}
ENV RAVEN23_DEPENDENCY_LOCK_COMMIT=${RAVEN23_DEPENDENCY_LOCK_COMMIT}
LABEL org.opencontainers.image.revision=${RAVEN23_SOURCE_COMMIT}
LABEL io.raven23.dependencies-lock-revision=${RAVEN23_DEPENDENCY_LOCK_COMMIT}
ENV PORT=10000 \
    APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    DB_CONNECTION=pgsql \
    CACHE_STORE=database \
    SESSION_DRIVER=database \
    QUEUE_CONNECTION=database

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
COPY --from=build /opt/raven /var/www/html
COPY docker/Caddyfile /etc/frankenphp/Caddyfile
COPY docker/entrypoint.sh /usr/local/bin/raven23-entrypoint
COPY docker/run-release-migrations.sh /usr/local/bin/raven23-run-release-migrations
COPY docker/queue-worker.sh /usr/local/bin/raven23-queue-worker
COPY docker/php-production.ini /usr/local/etc/php/conf.d/99-raven23-production.ini

RUN set -eu; \
    cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"; \
    install-php-extensions curl dom mbstring opcache pdo_pgsql xml; \
    php -r '$required = ["curl", "dom", "mbstring", "openssl", "pdo_pgsql", "tokenizer", "xml"]; foreach ($required as $extension) { if (!extension_loaded($extension)) { fwrite(STDERR, "Missing production PHP extension: ".$extension.PHP_EOL); exit(1); } }'; \
    composer install --no-dev --no-interaction --prefer-dist --no-progress --optimize-autoloader; \
    apt-get update && \
    apt-get upgrade -y --no-install-recommends && \
    apt-get install -y --no-install-recommends libcap2-bin; \
    groupadd --gid 10001 raven; \
    useradd --uid 10001 --gid 10001 --create-home --no-log-init --shell /usr/sbin/nologin raven; \
    if getcap /usr/local/bin/frankenphp | grep -q .; then setcap -r /usr/local/bin/frankenphp; fi; \
    mkdir -p /data /config storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs; \
    chown -R raven:raven /data /config storage bootstrap/cache; \
    chmod 755 /usr/local/bin/raven23-entrypoint /usr/local/bin/raven23-run-release-migrations /usr/local/bin/raven23-queue-worker; \
    apt-get purge -y libcap2-bin linux-libc-dev; \
    apt-get autoremove -y --purge; \
    rm -rf /var/lib/apt/lists/*

USER raven:raven

EXPOSE 10000
STOPSIGNAL SIGTERM

HEALTHCHECK --interval=30s --timeout=5s --start-period=15s --retries=3 \
  CMD ["php", "-r", "$headers = @get_headers('http://127.0.0.1:' . (getenv('PORT') ?: '10000') . '/up'); exit(is_array($headers) && str_contains($headers[0] ?? '', ' 200 ') ? 0 : 1);"]

ENTRYPOINT ["/usr/local/bin/raven23-entrypoint"]
