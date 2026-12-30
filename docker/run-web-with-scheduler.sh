#!/bin/sh
set -eu

scheduler_enabled="${RAVEN23_SCHEDULER_ENABLED:-true}"
case "$scheduler_enabled" in
    1|true|TRUE|True|yes|YES|Yes|on|ON|On)
        ;;
    0|false|FALSE|False|no|NO|No|off|OFF|Off)
        exec frankenphp run --config /etc/frankenphp/Caddyfile
        ;;
    *)
        echo "RAVEN23_SCHEDULER_ENABLED must be a boolean value." >&2
        exit 64
        ;;
esac

scheduler_pid=""
web_pid=""

stop_children() {
    if [ -n "$scheduler_pid" ]; then
        kill -TERM "$scheduler_pid" 2>/dev/null || true
    fi
    if [ -n "$web_pid" ]; then
        kill -TERM "$web_pid" 2>/dev/null || true
    fi
    if [ -n "$scheduler_pid" ]; then
        wait "$scheduler_pid" 2>/dev/null || true
    fi
    if [ -n "$web_pid" ]; then
        wait "$web_pid" 2>/dev/null || true
    fi
}

handle_signal() {
    status="$1"
    trap - INT TERM
    stop_children
    exit "$status"
}

trap 'handle_signal 143' TERM
trap 'handle_signal 130' INT

echo "Starting Laravel scheduler worker (RAVEN23_SCHEDULER_ENABLED=true)." >&2
php artisan schedule:work --no-interaction &
scheduler_pid=$!

frankenphp run --config /etc/frankenphp/Caddyfile &
web_pid=$!

if wait "$web_pid"; then
    web_status=0
else
    web_status=$?
fi

if [ -n "$scheduler_pid" ]; then
    kill -TERM "$scheduler_pid" 2>/dev/null || true
    wait "$scheduler_pid" 2>/dev/null || true
    scheduler_pid=""
fi
web_pid=""

exit "$web_status"
