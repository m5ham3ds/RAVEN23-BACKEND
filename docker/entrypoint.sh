#!/bin/sh
set -eu

: "${PORT:=10000}"
: "${APP_ENV:=production}"
: "${APP_DEBUG:=false}"
: "${LOG_CHANNEL:=stderr}"

if [ -z "${APP_KEY:-}" ]; then
    echo "APP_KEY is required; provide a stable key through the runtime environment." >&2
    exit 1
fi

case "$(printf '%s' "$APP_DEBUG" | tr '[:upper:]' '[:lower:]')" in
    1|true|yes|on)
        if [ "$APP_ENV" = "production" ]; then
            echo "APP_DEBUG must be false in production." >&2
            exit 1
        fi
        ;;
esac

case "$PORT" in
    ''|*[!0-9]*)
        echo "PORT must be a numeric TCP port." >&2
        exit 1
        ;;
esac

if [ "$PORT" -lt 1024 ] || [ "$PORT" -gt 65535 ]; then
    echo "PORT must be between 1024 and 65535 for the non-root runtime." >&2
    exit 1
fi

export PORT APP_ENV APP_DEBUG LOG_CHANNEL

# An explicitly supplied release flag runs Laravel migrations with the
# dedicated migration identity. The helper removes DB_MIGRATION_URL before
# this process starts the long-running web server.
sh /usr/local/bin/raven23-run-release-migrations

# Child-shell unsets do not mutate this process environment. Strip both
# variables here before starting FrankenPHP or any custom command.
unset DB_MIGRATION_URL
unset RAVEN23_RUN_MIGRATIONS_ON_START

# Keep the historical custom-command behaviour, but never pass the migration
# credential or release flag to a user-supplied process either.
if [ "$#" -gt 0 ]; then
    exec "$@"
fi

exec frankenphp run --config /etc/frankenphp/Caddyfile
