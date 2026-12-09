#!/bin/sh
# Starts as root so PUID/PGID can match the host dataset, then drops to that user.
#
# Two roles, from the first argument or NEXUSDAV_ROLE:
#   app     (default) migrations, the first admin, then the web server.
#   worker  the queue worker: no migrations, no first admin, no web server.
#           It needs the app container's /data (for APP_KEY) and database.
set -eu

ROLE="${1:-${NEXUSDAV_ROLE:-app}}"

case "$ROLE" in
    app|worker) ;;
    *)
        echo "Unknown role \"$ROLE\". Use app or worker." >&2
        exit 1
        ;;
esac

PUID="${PUID:-568}"
PGID="${PGID:-568}"

if ! printf '%s' "$PUID" | grep -Eq '^[0-9]+$'; then
    echo "PUID must be a numeric user id." >&2
    exit 1
fi

if ! printf '%s' "$PGID" | grep -Eq '^[0-9]+$'; then
    echo "PGID must be a numeric group id." >&2
    exit 1
fi

if [ "$PUID" -eq 0 ]; then
    echo "PUID must not be 0: NexusDAV does not run as root. Choose the owner of the data volume." >&2
    exit 1
fi

if [ "$PGID" -eq 0 ]; then
    echo "Warning: PGID 0 gives the app the root group. Choose the group of the data volume." >&2
fi

groupmod -o -g "$PGID" nexusdav
usermod -o -u "$PUID" -g "$PGID" nexusdav

as_nexusdav() {
    setpriv --reuid=nexusdav --regid=nexusdav --init-groups -- "$@"
}

mkdir -p /data

# The file storage: /data/files on the data volume, or a volume of its own
# (NEXUSDAV_FILES_PATH). Both roles check it, so neither writes user files
# into the container when the volume is missing.
FILES_PATH=$(printf '%s' "${NEXUSDAV_FILES_PATH:-/data/files}" | sed 's:/*$::')
BACKUP_PATH=$(printf '%s' "${NEXUSDAV_BACKUP_PATH:-/data/backups}" | sed 's:/*$::')

refuse_files() {
    echo "NEXUSDAV_FILES_PATH: $1" >&2
    exit 1
}

case "$FILES_PATH" in
    /*) ;;
    *) refuse_files "use an absolute path such as /files, not / and not a relative path." ;;
esac

case "$FILES_PATH/" in
    *//*|*/./*|*/../*) refuse_files "use a path without empty parts, . or .." ;;
esac

case "$FILES_PATH" in
    /data|/data/database|/data/database/*|/data/files/*)
        refuse_files "use /data/files or a folder outside /data." ;;
    /app|/app/*|/bin|/bin/*|/boot|/boot/*|/dev|/dev/*|/etc|/etc/*|/home|/home/*|/lib|/lib/*|/lib64|/lib64/*|/proc|/proc/*|/root|/root/*|/run|/run/*|/sbin|/sbin/*|/sys|/sys/*|/tmp|/tmp/*|/usr|/usr/*|/var|/var/*)
        refuse_files "$FILES_PATH is a system folder of the container; use a folder of its own, such as /files." ;;
esac

case "$FILES_PATH/" in
    "$BACKUP_PATH"/*) refuse_files "must not be the backup folder (NEXUSDAV_BACKUP_PATH) or inside it." ;;
esac

case "$BACKUP_PATH/" in
    "$FILES_PATH"/*) refuse_files "must not hold the backup folder (NEXUSDAV_BACKUP_PATH)." ;;
esac

case "$FILES_PATH" in
    /data/*) ;;
    *)
        if ! mountpoint -q "$FILES_PATH"; then
            refuse_files "$FILES_PATH is not a mounted volume. Mount a host folder there (for example /mnt/tank/nexusdav-files:$FILES_PATH); otherwise the files would be kept inside the container and lost with it."
        fi

        if [ -d /data/files ] && [ -n "$(ls -A /data/files | grep -vx '\.uploads' || true)" ]; then
            refuse_files "/data/files still holds files. Move them to $FILES_PATH first (docs/guide.md, Keeping files on a volume of their own), then remove /data/files."
        fi
        ;;
esac

# Writable for the app user. Not checked for /data/files before the app
# container first creates it.
check_files_writable() {
    if [ -d "$FILES_PATH" ] && ! as_nexusdav sh -c 'test -w "$1" && test -x "$1"' sh "$FILES_PATH"; then
        refuse_files "$FILES_PATH is not writable by PUID $PUID and PGID $PGID. Give that user the folder on the host."
    fi
}

if [ "$ROLE" = "worker" ]; then
    # The app container owns /data and creates the key; the worker starts
    # after it is healthy (compose.yaml) and only reads the key.
    if [ ! -s /data/app.key ]; then
        echo "The worker needs /data/app.key from the app container. Start the app first, with the same /data volume." >&2
        exit 1
    fi

    APP_KEY=$(cat /data/app.key)
    export APP_KEY

    check_files_writable

    if [ -z "${LOG_LEVEL:-}" ]; then
        unset LOG_LEVEL
    fi

    chown -R nexusdav:nexusdav /app/storage /app/bootstrap/cache /home/nexusdav

    cd /app

    # Cached once per start, like the app container.
    as_nexusdav php artisan optimize

    # The files volume holds this server's files (the app container checks
    # it in nexusdav:prepare).
    as_nexusdav php artisan nexusdav:files-check

    # queue:work stops by itself after an hour (or above 128 MB) to release
    # memory, and this loop starts it again without restarting the
    # container. On SIGTERM the running job finishes, then the worker exits.
    child=""
    stopping=""
    trap 'stopping=1; [ -n "$child" ] && kill -TERM "$child" 2>/dev/null' TERM INT

    while [ -z "$stopping" ]; do
        setpriv --reuid=nexusdav --regid=nexusdav --init-groups --inh-caps=-all -- php artisan queue:work \
            --sleep=3 --tries=3 --backoff=10 --timeout=120 \
            --max-time=3600 --memory=128 --no-interaction &
        child=$!
        status=0
        wait "$child" || status=$?

        # A signal interrupts the first wait; wait again for the worker to finish its job.
        if [ -n "$stopping" ]; then
            wait "$child" 2>/dev/null || true
            break
        fi

        child=""

        # 0 after --max-time, 12 above --memory: both are a planned restart.
        if [ "$status" -ne 0 ] && [ "$status" -ne 12 ]; then
            echo "The queue worker stopped with status $status; starting it again in 10 seconds." >&2
            sleep 10
        fi
    done

    exit 0
fi

chown nexusdav:nexusdav /data

# A changed PUID or PGID would leave the SQLite files owned by the old user.
if [ -d /data/database ]; then
    chown -R nexusdav:nexusdav /data/database
fi

# The same for file homes, which can be large: only when the owner changed.
# -h changes a symbolic link itself, never what it points to. A share that
# refuses it (NFS with root squash) keeps its owner; the check below tells.
if [ -d "$FILES_PATH" ] && [ "$(stat -c '%u:%g' "$FILES_PATH")" != "$PUID:$PGID" ]; then
    chown -R -h nexusdav:nexusdav "$FILES_PATH" 2>/dev/null \
        || echo "Warning: the owner of $FILES_PATH could not be changed to $PUID:$PGID everywhere. Set it on the host." >&2
fi

check_files_writable

if [ -d /data/backups ] && [ "$(stat -c '%u:%g' /data/backups)" != "$PUID:$PGID" ]; then
    chown -R -h nexusdav:nexusdav /data/backups
fi

if [ ! -s /data/app.key ]; then
    key=$(php -r 'echo "base64:".base64_encode(random_bytes(32));')
    (umask 077 && printf '%s' "$key" > /data/app.key)
fi

chown nexusdav:nexusdav /data/app.key
chmod 600 /data/app.key

APP_KEY=$(cat /data/app.key)
export APP_KEY

# An empty value would override config/logging.php's debug default.
if [ -z "${LOG_LEVEL:-}" ]; then
    unset LOG_LEVEL
fi

chown -R nexusdav:nexusdav /app/storage /app/bootstrap/cache /home/nexusdav

cd /app

as_nexusdav php artisan nexusdav:prepare

# Holiday calendars move forward to three years ahead. A failure is logged and
# does not stop the start; the next start tries again.
as_nexusdav php artisan nexusdav:holidays-refresh --start-up || echo "nexusdav: the holiday calendars could not all be refreshed; see the log" >&2

# Cache config, routes, events, views and Filament components (optimize runs
# filament:optimize) once per start, so each request does not rebuild them.
# Environment changes need a restart.
as_nexusdav php artisan optimize

exec setpriv --reuid=nexusdav --regid=nexusdav --init-groups --inh-caps=-all \
    frankenphp php-server --listen :8080 --root /app/public
