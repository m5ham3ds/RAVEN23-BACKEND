#!/bin/sh
set -eu

# This release-only path is opt-in. The migration URL is passed only to the
# Artisan migration process and is removed from the long-running web process.
case "${RAVEN23_RUN_MIGRATIONS_ON_START:-}" in
    "")
        ;;
    once)
        if [ -z "${DB_MIGRATION_URL:-}" ]; then
            echo "RAVEN23_RUN_MIGRATIONS_ON_START=once requires DB_MIGRATION_URL." >&2
            exit 1
        fi

        echo "Running the explicitly enabled one-off Laravel release migrations."
        DB_URL="$DB_MIGRATION_URL" php artisan migrate --force --no-interaction
        echo "Release migrations completed successfully."
        ;;
    *)
        echo "RAVEN23_RUN_MIGRATIONS_ON_START must be empty or exactly 'once'." >&2
        exit 1
        ;;
esac

# Never expose the privileged migration credential to FrankenPHP/Caddy or
# application request workers. DB_URL remains the limited application role.
unset DB_MIGRATION_URL
unset RAVEN23_RUN_MIGRATIONS_ON_START
