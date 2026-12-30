#!/bin/sh
set -eu

ROOT="$(CDPATH= cd -- "$(dirname "$0")/../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT HUP INT TERM

mkdir -p "$TMP/bin"
cp "$ROOT/docker/entrypoint.sh" "$TMP/entrypoint.sh"
cp "$ROOT/docker/run-web-with-scheduler.sh" "$TMP/run-web-with-scheduler.sh"
sed \
    -e "s#/usr/local/bin/raven23-run-release-migrations#$ROOT/docker/run-release-migrations.sh#" \
    -e "s#/usr/local/bin/raven23-run-web-with-scheduler#$TMP/run-web-with-scheduler.sh#" \
    "$TMP/entrypoint.sh" > "$TMP/entrypoint.rewritten.sh"
mv "$TMP/entrypoint.rewritten.sh" "$TMP/entrypoint.sh"

cat > "$TMP/bin/php" <<'PHP'
#!/bin/sh
printf 'DB_URL=%s\nARGS=%s\n' "${DB_URL:-}" "$*" >> "$PHP_TRACE"
if [ "${FAKE_PHP_FAIL:-0}" = "1" ]; then
    exit 23
fi
PHP
chmod +x "$TMP/bin/php"

cat > "$TMP/bin/frankenphp" <<'SERVER'
#!/bin/sh
{
    printf 'DB_URL=%s\n' "${DB_URL:-}"
    printf 'DB_MIGRATION_URL=%s\n' "${DB_MIGRATION_URL:-unset}"
    printf 'MIGRATION_FLAG=%s\n' "${RAVEN23_RUN_MIGRATIONS_ON_START:-unset}"
    printf 'ARGS=%s\n' "$*"
} > "$WEB_TRACE"
SERVER
chmod +x "$TMP/bin/frankenphp"

BASE_ENV="PATH=$TMP/bin:$PATH PHP_TRACE=$TMP/php.trace WEB_TRACE=$TMP/web.trace"
APP_ENV_VALUES="APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= APP_ENV=production APP_DEBUG=false PORT=10000 DB_URL=postgresql://app.example/neondb"

# Ordinary starts must not run Artisan and must not pass migration secrets to
# the long-lived web process, even if an unused migration URL is present.
env $BASE_ENV $APP_ENV_VALUES RAVEN23_SCHEDULER_ENABLED=false DB_MIGRATION_URL=postgresql://migrator.example/neondb \
    sh "$TMP/entrypoint.sh"
test ! -s "$TMP/php.trace"
grep -Fx 'DB_URL=postgresql://app.example/neondb' "$TMP/web.trace" >/dev/null
grep -Fx 'DB_MIGRATION_URL=unset' "$TMP/web.trace" >/dev/null
grep -Fx 'MIGRATION_FLAG=unset' "$TMP/web.trace" >/dev/null

# A one-off release start must pass the migration URL only to Artisan, then
# launch FrankenPHP with the application URL and no migration credential.
: > "$TMP/web.trace"
env $BASE_ENV $APP_ENV_VALUES RAVEN23_SCHEDULER_ENABLED=false DB_MIGRATION_URL=postgresql://migrator.example/neondb \
    RAVEN23_RUN_MIGRATIONS_ON_START=once sh "$TMP/entrypoint.sh"
grep -Fx 'DB_URL=postgresql://migrator.example/neondb' "$TMP/php.trace" >/dev/null
grep -Fx 'ARGS=artisan migrate --force --no-interaction' "$TMP/php.trace" >/dev/null
grep -Fx 'DB_URL=postgresql://app.example/neondb' "$TMP/web.trace" >/dev/null
grep -Fx 'DB_MIGRATION_URL=unset' "$TMP/web.trace" >/dev/null
grep -Fx 'MIGRATION_FLAG=unset' "$TMP/web.trace" >/dev/null

# Missing credentials, an invalid flag, or a failed migration must fail
# closed and must never start the public web server.
rm -f "$TMP/web.trace"
if env $BASE_ENV $APP_ENV_VALUES RAVEN23_SCHEDULER_ENABLED=false RAVEN23_RUN_MIGRATIONS_ON_START=once \
    sh "$TMP/entrypoint.sh" >/dev/null 2>&1; then
    echo "Missing migration URL was accepted." >&2
    exit 1
fi
test ! -s "$TMP/web.trace"

if env $BASE_ENV $APP_ENV_VALUES RAVEN23_SCHEDULER_ENABLED=false RAVEN23_RUN_MIGRATIONS_ON_START=true \
    DB_MIGRATION_URL=postgresql://migrator.example/neondb \
    sh "$TMP/entrypoint.sh" >/dev/null 2>&1; then
    echo "An unsupported migration flag was accepted." >&2
    exit 1
fi
test ! -s "$TMP/web.trace"

if env $BASE_ENV $APP_ENV_VALUES RAVEN23_SCHEDULER_ENABLED=false DB_MIGRATION_URL=postgresql://migrator.example/neondb \
    RAVEN23_RUN_MIGRATIONS_ON_START=once FAKE_PHP_FAIL=1 \
    sh "$TMP/entrypoint.sh" >/dev/null 2>&1; then
    echo "A failed migration was ignored." >&2
    exit 1
fi
test ! -s "$TMP/web.trace"

echo "PASS: guarded one-off migrations use the migration URL only for Artisan, preserve the app URL, strip privileged variables before web startup, and fail closed."
