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
printf 'ARGS=%s\n' "$*" >> "$PHP_TRACE"
if [ "${2:-}" = "schedule:work" ]; then
    trap 'printf "%s\n" "stopped" > "$SCHEDULER_STOP_FILE"; exit 0' TERM INT
    printf '%s\n' "started" > "$SCHEDULER_START_FILE"
    while :; do
        sleep 1 &
        wait "$!" || true
    done
fi
if [ "${FAKE_PHP_FAIL:-0}" = "1" ]; then
    exit 23
fi
PHP
chmod +x "$TMP/bin/php"

cat > "$TMP/bin/frankenphp" <<'SERVER'
#!/bin/sh
case "${RAVEN23_SCHEDULER_ENABLED:-true}" in
    0|false|FALSE|False|no|NO|No|off|OFF|Off) ;;
    *)
        attempts=0
        while [ ! -s "$SCHEDULER_START_FILE" ] && [ "$attempts" -lt 50 ]; do
            sleep 0.1
            attempts=$((attempts + 1))
        done
        test -s "$SCHEDULER_START_FILE"
        ;;
esac
{
    printf 'DB_URL=%s\n' "${DB_URL:-}"
    printf 'DB_MIGRATION_URL=%s\n' "${DB_MIGRATION_URL:-unset}"
    printf 'MIGRATION_FLAG=%s\n' "${RAVEN23_RUN_MIGRATIONS_ON_START:-unset}"
    printf 'ARGS=%s\n' "$*"
} > "$WEB_TRACE"
SERVER
chmod +x "$TMP/bin/frankenphp"

BASE_ENV="PATH=$TMP/bin:$PATH PHP_TRACE=$TMP/php.trace WEB_TRACE=$TMP/web.trace SCHEDULER_START_FILE=$TMP/scheduler.started SCHEDULER_STOP_FILE=$TMP/scheduler.stopped"
APP_ENV_VALUES="APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= APP_ENV=production APP_DEBUG=false PORT=10000 DB_URL=postgresql://app.example/neondb"

# Default startup must start the Laravel scheduler and web server together.
env $BASE_ENV $APP_ENV_VALUES DB_MIGRATION_URL=postgresql://migrator.example/neondb \
    sh "$TMP/entrypoint.sh"
grep -Fx 'ARGS=artisan schedule:work --no-interaction' "$TMP/php.trace" >/dev/null
grep -Fx 'DB_URL=postgresql://app.example/neondb' "$TMP/web.trace" >/dev/null
grep -Fx 'DB_MIGRATION_URL=unset' "$TMP/web.trace" >/dev/null
grep -Fx 'MIGRATION_FLAG=unset' "$TMP/web.trace" >/dev/null
test -s "$TMP/scheduler.started"
test -s "$TMP/scheduler.stopped"

# The scheduler can be deliberately disabled without changing the web server.
: > "$TMP/php.trace"
env $BASE_ENV $APP_ENV_VALUES RAVEN23_SCHEDULER_ENABLED=false \
    sh "$TMP/entrypoint.sh"
test ! -s "$TMP/php.trace"
grep -Fx 'ARGS=run --config /etc/frankenphp/Caddyfile' "$WEB_TRACE" >/dev/null

# A release migration must finish before either long-running process starts.
: > "$TMP/php.trace"
: > "$TMP/web.trace"
rm -f "$TMP/scheduler.started" "$TMP/scheduler.stopped"
env $BASE_ENV $APP_ENV_VALUES DB_MIGRATION_URL=postgresql://migrator.example/neondb \
    RAVEN23_RUN_MIGRATIONS_ON_START=once sh "$TMP/entrypoint.sh"
first_php_line="$(sed -n '1p' "$TMP/php.trace")"
test "$first_php_line" = 'ARGS=artisan migrate --force --no-interaction'
grep -Fx 'ARGS=artisan schedule:work --no-interaction' "$TMP/php.trace" >/dev/null

# Invalid scheduler configuration fails closed instead of silently disabling it.
if env $BASE_ENV $APP_ENV_VALUES RAVEN23_SCHEDULER_ENABLED=maybe \
    sh "$TMP/entrypoint.sh" >/dev/null 2>&1; then
    echo "An invalid scheduler flag was accepted." >&2
    exit 1
fi

echo "PASS: scheduler starts by default, is supervised with FrankenPHP, stops with the web process, supports explicit opt-out, and starts only after release migrations."
