#!/bin/sh
#
# Container entrypoint. One image, three roles:
#
#   web        apache (default)
#   worker     queue:work — media processing
#   scheduler  maintenance:run on a loop
#   console    anything else, e.g. `docker compose run --rm app console migrate`
#
set -eu

ROLE="${1:-web}"

log() { echo "[entrypoint] $*" >&2; }

# ---------------------------------------------------------------- preflight
require_env() {
    for name in "$@"; do
        eval "value=\${$name:-}"
        if [ -z "$value" ]; then
            log "FATAL: $name is not set."
            exit 1
        fi
    done
}

require_env APP_URL DB_HOST DB_DATABASE DB_USERNAME JWT_SECRET

# A short secret means tokens are trivially forgeable; refuse rather than
# quietly running an insecure deployment.
if [ "${#JWT_SECRET}" -lt 32 ]; then
    log "FATAL: JWT_SECRET must be at least 32 characters (got ${#JWT_SECRET})."
    log "       Generate one with: openssl rand -base64 48"
    exit 1
fi

# Local storage inside a container is lost on every deploy. Warn loudly; do not
# block, because it is a legitimate choice when a volume is mounted.
if [ "${STORAGE_DRIVER:-local}" = "local" ]; then
    log "WARNING: STORAGE_DRIVER=local. Uploads live in the container filesystem"
    log "         and vanish when it is replaced unless storage/ is a volume."
    log "         For cloud, set STORAGE_DRIVER=spaces."
fi

# ---------------------------------------------------------------- wait for db
# Compose's depends_on only waits for the process, not for the server to accept
# connections. Poll with the app's own PDO settings so this proves exactly what
# the app needs, not merely that a port is open.
wait_for_database() {
    attempt=0
    limit="${DB_WAIT_ATTEMPTS:-60}"

    while [ "$attempt" -lt "$limit" ]; do
        if php -r '
            $dsn = sprintf("mysql:host=%s;port=%d;dbname=%s",
                getenv("DB_HOST"), (int) (getenv("DB_PORT") ?: 3306), getenv("DB_DATABASE"));
            try {
                new PDO($dsn, getenv("DB_USERNAME"), getenv("DB_PASSWORD") ?: "",
                    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]);
                exit(0);
            } catch (Throwable $e) { exit(1); }
        ' 2>/dev/null; then
            log "database is ready"
            return 0
        fi

        attempt=$((attempt + 1))
        [ $((attempt % 5)) -eq 1 ] && log "waiting for database ($attempt/$limit)…"
        sleep 2
    done

    log "FATAL: database did not become reachable after $((limit * 2))s."
    exit 1
}

# ---------------------------------------------------------------- storage
prepare_storage() {
    mkdir -p storage/logs storage/chunks storage/tmp storage/public

    # A mounted volume arrives owned by root; the web user must be able to write.
    chown -R www-data:www-data storage 2>/dev/null || true

    # public/storage -> storage/public, only meaningful for the local driver.
    if [ "${STORAGE_DRIVER:-local}" = "local" ] && [ ! -e public/storage ]; then
        ln -s ../storage/public public/storage || log "WARNING: could not link public/storage"
    fi
}

cd /var/www/html

case "$ROLE" in
    web)
        wait_for_database
        prepare_storage

        # One container must own migrations, or two starting at once race each
        # other. RUN_MIGRATIONS=false on replicas; run them as a deploy step.
        if [ "${RUN_MIGRATIONS:-true}" = "true" ]; then
            log "running migrations"
            php bin/console migrate
        else
            log "skipping migrations (RUN_MIGRATIONS=false)"
        fi

        log "starting apache"
        exec apache2-foreground
        ;;

    worker)
        wait_for_database
        prepare_storage

        # queue:work exits every QUEUE_MAX_JOBS to bound memory; the loop is
        # what makes that a restart rather than a stopped worker. Under an
        # orchestrator with restart:always the loop is belt and braces.
        log "starting queue worker"
        while true; do
            php bin/console queue:work --queue="${QUEUE_NAMES:-media,default}" || \
                log "worker exited with $? — restarting in 5s"
            sleep 5
        done
        ;;

    scheduler)
        wait_for_database

        # No cron daemon: a sleep loop is easier to reason about in a container
        # and logs to stdout like everything else.
        log "starting scheduler (every ${SCHEDULE_INTERVAL:-86400}s)"
        while true; do
            sleep "${SCHEDULE_INTERVAL:-86400}"
            log "running maintenance"
            php bin/console maintenance:run || log "maintenance failed with $?"
        done
        ;;

    console)
        shift
        exec php bin/console "$@"
        ;;

    *)
        # Anything else is run verbatim, so the image doubles as a shell.
        exec "$@"
        ;;
esac
