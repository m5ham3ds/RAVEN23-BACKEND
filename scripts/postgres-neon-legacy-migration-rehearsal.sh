#!/usr/bin/env bash
set -euo pipefail

# Rehearses the Neon legacy catalog/ledger against a disposable PostgreSQL 18
# CI database. This script refuses non-loopback and non-CI targets.
if [ "$RAVEN23_ALLOW_DISPOSABLE_PG_REHEARSAL" != "yes" ] ||
   [ "$PGHOST" != "127.0.0.1" ] ||
   [ "$PGPORT" != "5433" ] ||
   [ "$PGUSER" != "raven23_neon_test" ] ||
   [ "$PGDATABASE" != "raven23_neon_test" ] ||
   [ "$APP_TEST_IMAGE" != "raven23-backend:postgres-test" ]; then
  echo "::error::Neon legacy rehearsal is restricted to the dedicated disposable PostgreSQL 18 CI service."
  exit 1
fi

readonly PG_IMAGE="postgres:18-alpine"
readonly MIGRATION_ROLE="raven23_neon_migrator"
readonly MIGRATION_PASSWORD="synthetic_migration_only"
readonly TARGET_DATABASE="raven23_neon_legacy_rehearsal"
readonly REPOSITORY_ROOT="$PWD"

if [ ! -d "$REPOSITORY_ROOT/database/migrations" ]; then
  echo "::error::Repository migration directory was not found."
  exit 1
fi

migration_file_count="$(find "$REPOSITORY_ROOT/database/migrations" -maxdepth 1 -type f -name '*.php' -print | wc -l | tr -d '[:space:]')"
if [ "$migration_file_count" != "43" ]; then
  echo "::error::Expected the reviewed baseline of 43 migration files (including release grace-period policy, global device-access controls, versioned public app configuration and stable device identity metadata for Push subscriptions); found $migration_file_count."
  exit 1
fi

current_names_sql="$(
  find "$REPOSITORY_ROOT/database/migrations" -maxdepth 1 -type f -name '*.php' -printf '%f\n' |
    sort |
    sed 's/\.php$//' |
    sed "s/^/'/; s/$/'/" |
    paste -sd, -
)"

psql_as() {
  local user="$1"
  local password="$2"
  local database="$3"
  shift 3
  docker run --rm -i --network host \
    -e PGPASSWORD="$password" \
    --entrypoint psql "$PG_IMAGE" \
    -h "$PGHOST" -p "$PGPORT" -U "$user" -d "$database" \
    -v ON_ERROR_STOP=1 "$@"
}

createdb_as_admin() {
  docker run --rm --network host \
    -e PGPASSWORD="$PGPASSWORD" \
    --entrypoint createdb "$PG_IMAGE" \
    -h "$PGHOST" -p "$PGPORT" -U "$PGUSER" \
    --owner="$MIGRATION_ROLE" "$TARGET_DATABASE"
}

dropdb_as_admin() {
  docker run --rm --network host \
    -e PGPASSWORD="$PGPASSWORD" \
    --entrypoint dropdb "$PG_IMAGE" \
    -h "$PGHOST" -p "$PGPORT" -U "$PGUSER" \
    --if-exists --force "$TARGET_DATABASE"
}

database_created=false
role_created=false
cleanup() {
  local exit_code=$?
  if [ "$database_created" = "true" ]; then
    dropdb_as_admin >/dev/null 2>&1 || true
  fi
  if [ "$role_created" = "true" ]; then
    psql_as "$PGUSER" "$PGPASSWORD" "$PGDATABASE" \
      -c "DROP ROLE IF EXISTS $MIGRATION_ROLE;" >/dev/null 2>&1 || true
  fi
  exit "$exit_code"
}
trap cleanup EXIT

existing_database="$(psql_as "$PGUSER" "$PGPASSWORD" "$PGDATABASE" -Atc \
  "SELECT 1 FROM pg_database WHERE datname = '$TARGET_DATABASE'")"
if [ -n "$existing_database" ]; then
  echo "::error::The disposable rehearsal database already exists; refusing to overwrite it."
  exit 1
fi

existing_role="$(psql_as "$PGUSER" "$PGPASSWORD" "$PGDATABASE" -Atc \
  "SELECT 1 FROM pg_roles WHERE rolname = '$MIGRATION_ROLE'")"
if [ -n "$existing_role" ]; then
  echo "::error::The disposable migration role already exists; refusing to reuse it."
  exit 1
fi

psql_as "$PGUSER" "$PGPASSWORD" "$PGDATABASE" \
  -c "CREATE ROLE $MIGRATION_ROLE LOGIN PASSWORD '$MIGRATION_PASSWORD' NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION;"
role_created=true
createdb_as_admin
database_created=true

# Synthetic-only fixture: 10 legacy public tables, the observed 9-entry
# migration ledger, and one account/token/session/cache/job. Nothing is copied
# from Neon or from a production system.
psql_as "$MIGRATION_ROLE" "$MIGRATION_PASSWORD" "$TARGET_DATABASE" <<'SQL'
CREATE TABLE users (
    id bigserial PRIMARY KEY,
    name varchar(255) NOT NULL,
    email varchar(255) NOT NULL,
    email_verified_at timestamp without time zone NULL,
    password varchar(255) NOT NULL,
    remember_token varchar(100) NULL,
    created_at timestamp without time zone NULL,
    updated_at timestamp without time zone NULL,
    username varchar(255) NOT NULL,
    profile_id integer NOT NULL DEFAULT 0,
    photo_url text NULL,
    provider varchar(255) NOT NULL DEFAULT 'email',
    google_id varchar(255) NULL,
    is_verified boolean NOT NULL DEFAULT false,
    is_account_verified boolean NOT NULL DEFAULT false,
    is_guest boolean NOT NULL DEFAULT false
);
CREATE UNIQUE INDEX users_email_unique ON users (email);
CREATE UNIQUE INDEX users_username_unique ON users (username);
CREATE UNIQUE INDEX users_google_id_unique ON users (google_id);
CREATE INDEX users_is_guest_index ON users (is_guest);

CREATE TABLE personal_access_tokens (
    id bigserial PRIMARY KEY,
    tokenable_type varchar(255) NOT NULL,
    tokenable_id bigint NOT NULL,
    name text NOT NULL,
    token varchar(64) NOT NULL,
    abilities text NULL,
    last_used_at timestamp without time zone NULL,
    expires_at timestamp without time zone NULL,
    created_at timestamp without time zone NULL,
    updated_at timestamp without time zone NULL,
    device_id varchar(64) NULL,
    device_name varchar(100) NULL,
    platform varchar(16) NULL
);
CREATE INDEX personal_access_tokens_tokenable_type_tokenable_id_index
    ON personal_access_tokens (tokenable_type, tokenable_id);
CREATE UNIQUE INDEX personal_access_tokens_token_unique ON personal_access_tokens (token);
CREATE INDEX personal_access_tokens_expires_at_index ON personal_access_tokens (expires_at);
CREATE INDEX personal_access_tokens_device_lookup
    ON personal_access_tokens (tokenable_type, tokenable_id, device_id);

CREATE TABLE cache (
    key varchar(255) PRIMARY KEY,
    value text NOT NULL,
    expiration integer NOT NULL
);
CREATE INDEX cache_expiration_index ON cache (expiration);

CREATE TABLE cache_locks (
    key varchar(255) PRIMARY KEY,
    owner varchar(255) NOT NULL,
    expiration integer NOT NULL
);
CREATE INDEX cache_locks_expiration_index ON cache_locks (expiration);

CREATE TABLE failed_jobs (
    id bigserial PRIMARY KEY,
    uuid varchar(255) NOT NULL UNIQUE,
    connection text NOT NULL,
    queue text NOT NULL,
    payload text NOT NULL,
    exception text NOT NULL,
    failed_at timestamp with time zone NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE job_batches (
    id varchar(255) PRIMARY KEY,
    name varchar(255) NOT NULL,
    total_jobs integer NOT NULL,
    pending_jobs integer NOT NULL,
    failed_jobs integer NOT NULL,
    failed_job_ids text NOT NULL,
    options text NULL,
    cancelled_at integer NULL,
    created_at integer NOT NULL,
    finished_at integer NULL
);

CREATE TABLE jobs (
    id bigserial PRIMARY KEY,
    queue varchar(255) NOT NULL,
    payload text NOT NULL,
    attempts smallint NOT NULL,
    reserved_at integer NULL,
    available_at integer NOT NULL,
    created_at integer NOT NULL
);
CREATE INDEX jobs_queue_index ON jobs (queue);

CREATE TABLE migrations (
    id serial PRIMARY KEY,
    migration varchar(255) NOT NULL,
    batch integer NOT NULL
);

CREATE TABLE password_reset_tokens (
    email varchar(255) PRIMARY KEY,
    token varchar(255) NOT NULL,
    created_at timestamp without time zone NULL
);

CREATE TABLE sessions (
    id varchar(255) PRIMARY KEY,
    user_id bigint NULL,
    ip_address varchar(45) NULL,
    user_agent text NULL,
    payload text NOT NULL,
    last_activity integer NOT NULL
);
CREATE INDEX sessions_last_activity_index ON sessions (last_activity);
CREATE INDEX sessions_user_id_index ON sessions (user_id);

INSERT INTO migrations (migration, batch) VALUES
    ('0001_01_01_000000_create_users_table', 1),
    ('0001_01_01_000001_create_cache_table', 1),
    ('0001_01_01_000002_create_jobs_table', 1),
    ('2026_11_18_000001_add_raven23_auth_fields_to_users', 1),
    ('2026_11_18_153036_create_personal_access_tokens_table', 1),
    ('2026_11_18_000002_ensure_personal_access_tokens_table', 2),
    ('2026_11_18_000003_reconcile_raven23_auth_schema', 3),
    ('2026_11_20_000004_add_device_metadata_to_personal_access_tokens', 4),
    ('2026_11_21_000005_reconcile_guest_account_flag', 5);

INSERT INTO users (
    id, name, email, email_verified_at, password, remember_token,
    created_at, updated_at, username, profile_id, photo_url, provider,
    google_id, is_verified, is_account_verified, is_guest
) VALUES (
    42, 'Synthetic Legacy Account', 'neon-legacy-42@example.test',
    '2026-11-20 08:00:00', 'synthetic-password-hash', 'synthetic-remember-token',
    '2026-11-20 08:00:00', '2026-11-21 08:00:00', 'legacy_neon_user_42',
    27, 'https://cdn.example.test/legacy-profile.webp', 'email',
    NULL, false, false, false
);

INSERT INTO personal_access_tokens (
    id, tokenable_type, tokenable_id, name, token, abilities,
    last_used_at, expires_at, created_at, updated_at,
    device_id, device_name, platform
) VALUES (
    71, 'App\Models\User', 42, 'Synthetic legacy TV session', repeat('a', 64),
    '["*"]', '2026-11-21 10:00:00', NULL, '2026-11-20 09:00:00',
    '2026-11-21 10:00:00', '55555555-5555-4555-8555-555555555555',
    'Synthetic Android TV', 'tv'
);

INSERT INTO cache (key, value, expiration)
VALUES ('synthetic-legacy-cache-key', 'synthetic-legacy-cache-value', 2000000000);

INSERT INTO jobs (id, queue, payload, attempts, reserved_at, available_at, created_at)
VALUES (19, 'default', '{"synthetic_legacy_job":true}', 0, NULL, 2000000000, 1900000000);

INSERT INTO sessions (id, user_id, ip_address, user_agent, payload, last_activity)
VALUES (
    'synthetic-legacy-session-42', 42, '192.0.2.42', 'Synthetic migration fixture',
    'synthetic-legacy-session-payload', 2000000000
);
SQL

before_ledger_rows="$(psql_as "$MIGRATION_ROLE" "$MIGRATION_PASSWORD" "$TARGET_DATABASE" -Atc 'SELECT COUNT(*) FROM migrations')"
before_current_rows="$(psql_as "$MIGRATION_ROLE" "$MIGRATION_PASSWORD" "$TARGET_DATABASE" -Atc \
  "SELECT COUNT(*) FROM migrations WHERE migration IN ($current_names_sql)")"
before_orphan_rows="$(psql_as "$MIGRATION_ROLE" "$MIGRATION_PASSWORD" "$TARGET_DATABASE" -Atc \
  "SELECT COUNT(*) FROM migrations WHERE migration = '2026_11_18_153036_create_personal_access_tokens_table'")"

if [ "$before_ledger_rows" != "9" ] || [ "$before_current_rows" != "8" ] || [ "$before_orphan_rows" != "1" ]; then
  echo "::error::Synthetic legacy migration ledger does not match the reviewed Neon ledger shape."
  exit 1
fi

database_url="postgresql://$MIGRATION_ROLE:$MIGRATION_PASSWORD@$PGHOST:$PGPORT/$TARGET_DATABASE?sslmode=disable"

docker run --rm --network host \
  -e APP_ENV=testing \
  -e APP_KEY='base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=' \
  -e APP_DEBUG=false \
  -e DB_CONNECTION=pgsql \
  -e DB_SSLMODE=disable \
  -e DB_URL="$database_url" \
  --entrypoint php "$APP_TEST_IMAGE" \
  artisan migrate --force --no-interaction

expect_scalar() {
  local expected="$1"
  local sql="$2"
  local label="$3"
  local actual

  actual="$(psql_as "$MIGRATION_ROLE" "$MIGRATION_PASSWORD" "$TARGET_DATABASE" -Atc "$sql")"
  if [ "$actual" != "$expected" ]; then
    echo "::error::$label: expected $expected, got $actual."
    exit 1
  fi
}

# The current repository has 43 migrations; one additional historical
# orphan ledger row is intentionally preserved from the synthetic Neon shape.
expect_scalar "44" "SELECT COUNT(*) FROM migrations" "Final migration ledger row count"
expect_scalar "43" "SELECT COUNT(DISTINCT migration) FROM migrations WHERE migration IN ($current_names_sql)" "Current repository migrations applied"
expect_scalar "1" "SELECT COUNT(*) FROM migrations WHERE migration = '2026_11_18_153036_create_personal_access_tokens_table'" "Preserved historical migration ledger row"
expect_scalar "1" "SELECT COUNT(*) FROM user_profiles WHERE user_id = 42 AND profile_id = 27 AND photo_url = 'https://cdn.example.test/legacy-profile.webp'" "Legacy profile backfill"
expect_scalar "1" "SELECT COUNT(*) FROM user_preferences WHERE user_id = 42 AND timezone = 'UTC'" "Legacy preferences backfill"
expect_scalar "1" "SELECT COUNT(*) FROM user_devices WHERE user_id = 42 AND device_id = '55555555-5555-4555-8555-555555555555' AND device_name = 'Synthetic Android TV' AND platform = 'tv'" "Legacy device backfill"
expect_scalar "1" "SELECT COUNT(*) FROM personal_access_tokens WHERE id = 71 AND tokenable_id = 42 AND token = repeat('a', 64)" "Existing Sanctum token preservation"
expect_scalar "1" "SELECT COUNT(*) FROM sessions WHERE id = 'synthetic-legacy-session-42' AND user_id = 42" "Existing session preservation"
expect_scalar "1" "SELECT COUNT(*) FROM cache WHERE key = 'synthetic-legacy-cache-key' AND value = 'synthetic-legacy-cache-value'" "Existing cache row preservation"
expect_scalar "1" "SELECT COUNT(*) FROM jobs WHERE id = 19 AND queue = 'default' AND payload = '{\"synthetic_legacy_job\":true}'" "Existing queued job preservation"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'user_playlists' AND column_name = 'is_public'" "Playlist sharing column"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'user_playlists' AND column_name = 'share_code'" "Playlist sharing code column"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'user_push_subscriptions' AND column_name = 'device_id'" "Push subscription installation UUID column"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'user_push_subscriptions' AND column_name = 'device_fingerprint'" "Push subscription stable device fingerprint column"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'user_push_subscriptions' AND column_name = 'device_name'" "Push subscription device name column"
expect_scalar "1" "SELECT COUNT(*) FROM private_media_migration_state WHERE id = 1 AND revision = 0" "Private media migration checkpoint"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'public' AND table_name = 'user_account_state_documents'" "Account-state document table"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'public' AND table_name = 'user_account_state_operations'" "Account-state idempotency table"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = 'public' AND table_name = 'user_account_state_documents' AND constraint_type = 'UNIQUE'" "Account-state owner/collection uniqueness"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = 'public' AND table_name = 'user_account_state_operations' AND constraint_type = 'UNIQUE'" "Account-state operation idempotency uniqueness"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'public' AND table_name = 'admin_releases'" "Admin release history table"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'admin_releases' AND column_name = 'build_number'" "Admin release build number column"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'admin_releases' AND column_name = 'grace_period_hours'" "Release grace-period policy column"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'public' AND table_name = 'device_access_controls'" "Global device access control table"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'device_access_controls' AND column_name = 'device_id'" "Global device identifier column"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'user_devices' AND column_name = 'device_fingerprint'" "Stable fingerprint on registered devices"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'personal_access_tokens' AND column_name = 'device_fingerprint'" "Stable fingerprint on active sessions"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'device_access_controls' AND column_name = 'device_fingerprint'" "Stable fingerprint on device access controls"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.table_constraints tc JOIN information_schema.key_column_usage kcu ON tc.constraint_catalog = kcu.constraint_catalog AND tc.constraint_schema = kcu.constraint_schema AND tc.constraint_name = kcu.constraint_name WHERE tc.table_schema = 'public' AND tc.table_name = 'device_access_controls' AND tc.constraint_type = 'UNIQUE' AND kcu.column_name = 'device_fingerprint'" "Unique stable device fingerprint control"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.table_constraints tc JOIN information_schema.key_column_usage kcu ON tc.constraint_catalog = kcu.constraint_catalog AND tc.constraint_schema = kcu.constraint_schema AND tc.constraint_name = kcu.constraint_name WHERE tc.table_schema = 'public' AND tc.table_name = 'device_access_controls' AND tc.constraint_type = 'UNIQUE' AND kcu.column_name = 'device_id'" "Global device identifier uniqueness"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = 'public' AND table_name = 'admin_releases' AND constraint_type = 'UNIQUE'" "Admin release platform/channel/build uniqueness"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = 'public' AND table_name = 'admin_releases' AND constraint_type = 'FOREIGN KEY'" "Admin release creator foreign key"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'public' AND table_name = 'user_account_statuses'" "User suspension table"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'public' AND table_name = 'admin_announcements'" "Admin announcements table"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'public' AND table_name = 'admin_announcement_reads'" "Announcement read receipts"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'public' AND table_name = 'admin_runtime_settings'" "Admin runtime settings table"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'public' AND table_name = 'admin_app_config_revisions'" "Versioned app config revision table"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'public' AND table_name = 'admin_app_config_state'" "Active app config state table"
expect_scalar "1" "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'admin_app_config_revisions' AND column_name = 'rollback_of_revision_id'" "App config immutable rollback reference"
expect_scalar "1" "SELECT COUNT(*) FROM admin_app_config_state WHERE id = 1 AND active_revision_id IS NULL" "Empty app config publication state"

# A second migrate pass must be a no-op and leave the ledger unchanged.
docker run --rm --network host \
  -e APP_ENV=testing \
  -e APP_KEY='base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=' \
  -e APP_DEBUG=false \
  -e DB_CONNECTION=pgsql \
  -e DB_SSLMODE=disable \
  -e DB_URL="$database_url" \
  --entrypoint php "$APP_TEST_IMAGE" \
  artisan migrate --force --no-interaction

expect_scalar "44" "SELECT COUNT(*) FROM migrations" "Idempotent second migration pass"

echo "PASS: PostgreSQL 18 Neon-shaped legacy migration rehearsal; 35 pending migrations applied, one historical ledger row preserved, and synthetic account/session/cache/queue data retained."
