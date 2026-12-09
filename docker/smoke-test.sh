#!/bin/sh
# Smoke test for a built NexusDAV image. Used by CI and runnable locally:
#   docker build --pull -t nexusdav:local . && docker/smoke-test.sh nexusdav:local
set -eu

IMAGE=${1:?usage: docker/smoke-test.sh <image>}
PORT=${SMOKE_PORT:-18080}
NAME=nexusdav-smoke-$$
WORKER=nexusdav-smoke-worker-$$
VOLUME=nexusdav-smoke-data-$$
FILES_VOLUME=nexusdav-smoke-files-$$
BASE="http://127.0.0.1:$PORT"
MIN_PHP=8.4.27

ok() { printf 'ok: %s\n' "$1"; }
fail() {
    printf 'FAIL: %s\n' "$1" >&2
    docker logs "$NAME" >&2 2>&1 || true
    exit 1
}

body=$(mktemp)
trap 'docker rm -f "$WORKER" "$NAME" >/dev/null 2>&1 || true; docker volume rm "$VOLUME" "$FILES_VOLUME" >/dev/null 2>&1 || true; rm -f "$body"' EXIT

# CVE-2026-109618 and CVE-2026-109619 are fixed from PHP 8.4.27.
php_version=$(docker run --rm --entrypoint php "$IMAGE" -r 'echo PHP_VERSION;')
docker run --rm --entrypoint php "$IMAGE" -r "exit(version_compare(PHP_VERSION, '$MIN_PHP', '>=') ? 0 : 1);" \
    || fail "PHP $php_version is older than $MIN_PHP"
ok "PHP $php_version"

settings=$(docker run --rm --entrypoint php "$IMAGE" -r 'echo ini_get("expose_php") ? "on" : "off", " ", extension_loaded("Zend OPcache") && ini_get("opcache.enable") ? "on" : "off", " ", ini_get("opcache.validate_timestamps") ? "on" : "off", " ", ini_get("allow_url_fopen") ? "on" : "off";')
[ "$settings" = "off on off off" ] || fail "expected expose_php off, OPcache on, validate_timestamps off, allow_url_fopen off; got: $settings"
ok "expose_php off, OPcache on, validate_timestamps off, allow_url_fopen off"

if docker run --rm --entrypoint sh "$IMAGE" -c 'command -v composer' >/dev/null 2>&1; then fail "composer is in the image"; fi
docker run --rm --entrypoint sh "$IMAGE" -c 'command -v curl && command -v sqlite3 && command -v mountpoint' >/dev/null 2>&1 || fail "curl, sqlite3 or mountpoint is missing"
ok "no composer in the image; curl, sqlite3 and mountpoint are there"

# pcntl: the worker stops gracefully. gmp: the Web Push library would print a
# notice on every use without it.
extensions=$(docker run --rm --entrypoint php "$IMAGE" -r 'echo extension_loaded("pcntl") ? "on" : "off", " ", extension_loaded("gmp") ? "on" : "off";')
[ "$extensions" = "on on" ] || fail "expected the pcntl and gmp extensions; got: $extensions"
ok "pcntl and gmp extensions"

set +e
root_log=$(docker run --rm -e PUID=0 "$IMAGE" 2>&1)
root_status=$?
set -e
[ "$root_status" -eq 1 ] || fail "PUID=0 should stop the container with status 1, got $root_status"
printf '%s\n' "$root_log" | grep -qF 'PUID must not be 0' || fail "PUID=0 stopped without the message: $root_log"
ok "PUID=0 is refused"

# refused NAME MESSAGE DOCKER_RUN_ARGS...: the container stops at start with the message.
refused() {
    what=$1
    message=$2
    shift 2
    set +e
    log=$(docker run --rm "$@" 2>&1)
    status=$?
    set -e
    [ "$status" -eq 1 ] || fail "$what should stop the container with status 1, got $status"
    printf '%s\n' "$log" | grep -qF "$message" || fail "$what stopped without the message: $log"
    ok "$what is refused"
}

refused "NEXUSDAV_FILES_PATH=/" 'use an absolute path' -e NEXUSDAV_FILES_PATH=/ "$IMAGE"
refused "NEXUSDAV_FILES_PATH=/etc" 'is a system folder' -e NEXUSDAV_FILES_PATH=/etc "$IMAGE"
refused "NEXUSDAV_FILES_PATH without a volume" 'is not a mounted volume' -e NEXUSDAV_FILES_PATH=/files "$IMAGE"
refused "NEXUSDAV_FILES_PATH without a volume (worker)" 'is not a mounted volume' -e NEXUSDAV_FILES_PATH=/files "$IMAGE" worker
refused "a backup folder inside the files" 'must not hold the backup folder' \
    -v "$FILES_VOLUME:/files" -e NEXUSDAV_FILES_PATH=/files -e NEXUSDAV_BACKUP_PATH=/files/backups "$IMAGE"

docker run -d --name "$NAME" -p "127.0.0.1:$PORT:8080" -v "$VOLUME:/data" \
    -e APP_URL="$BASE" \
    -e ADMIN_EMAIL=smoke@example.com \
    -e ADMIN_PASSWORD=smoke-test-password \
    -e DB_CONNECTION=sqlite \
    -e DB_DATABASE=/data/database/nexusdav.sqlite \
    "$IMAGE" >/dev/null

i=0
until curl -fs "$BASE/health" >/dev/null 2>&1; do
    i=$((i + 1))
    [ "$i" -lt 90 ] || fail "/health did not answer within 90 seconds"
    sleep 1
done

[ "$(curl -s "$BASE/health")" = '{"status":"ok"}' ] || fail "/health body"
ok "/health is ok"

if docker logs "$NAME" 2>&1 | grep -qi 'permission denied'; then fail "a permission error was logged at start"; fi
ok "no permission errors at start"

location=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' "$BASE/")
[ "$location" = "302 $BASE/login" ] || fail "/ should redirect to the portal sign-in, got: $location"
curl -s "$BASE/login" | grep -q 'Email or username' || fail "/login is not the portal sign-in page"
ok "/ redirects to the portal sign-in (on by default since 2.0.0)"

headers=$(curl -s -D - -o /dev/null "$BASE/admin/login" | tr -d '\r')
printf '%s\n' "$headers" | grep -q '^HTTP/[0-9.]* 200' || fail "/admin/login status"
printf '%s\n' "$headers" | grep -qi '^x-frame-options: DENY' || fail "/admin/login has no X-Frame-Options"
printf '%s\n' "$headers" | grep -qi "^content-security-policy: frame-ancestors 'none'; object-src 'none'; base-uri 'self'; form-action 'self'" || fail "/admin/login has no Content-Security-Policy"
if printf '%s\n' "$headers" | grep -qi '^strict-transport-security:'; then fail "/admin/login sends HSTS with an http APP_URL"; fi
if printf '%s\n' "$headers" | grep -qi '^x-powered-by:'; then fail "/admin/login sends X-Powered-By"; fi
ok "/admin/login is served with frame protection, a CSP, no HSTS over http and no X-Powered-By"

theme=$(docker exec "$NAME" php -r '$m = json_decode((string) @file_get_contents("/app/public/build/manifest.json"), true); echo $m["resources/css/filament/portal/theme.css"]["file"] ?? "";')
[ -n "$theme" ] || fail "the portal theme is not in public/build/manifest.json"
headers=$(curl -s -D - -o /dev/null "$BASE/build/$theme" | tr -d '\r')
printf '%s\n' "$headers" | grep -q '^HTTP/[0-9.]* 200' || fail "/build/$theme status"
printf '%s\n' "$headers" | grep -qi '^content-type: text/css' || fail "/build/$theme is not served as CSS"
ok "the portal theme is built and served"

version=$(docker exec "$NAME" php -r 'echo getenv("NEXUSDAV_VERSION");')
[ -n "$version" ] || fail "NEXUSDAV_VERSION is not set in the image"
ok "version $version"

docker exec "$NAME" test -f /app/bootstrap/cache/config.php || fail "config is not cached"
docker exec "$NAME" test -f /app/bootstrap/cache/routes-v7.php || fail "routes are not cached"
ok "config and routes are cached"

token=$(docker exec -u nexusdav "$NAME" php artisan tinker \
    --execute="echo app(App\Services\AppPasswordService::class)->issue(App\Models\User::query()->where('username', 'smoke')->firstOrFail(), 'smoke')['token'];" \
    | tail -n 1 | tr -d '\r\n')
[ -n "$token" ] || fail "could not issue an app password"

headers=$(curl -s -D - -o /dev/null -u "smoke:$token" -X PROPFIND -H 'Depth: 0' "$BASE/dav/" | tr -d '\r')
printf '%s\n' "$headers" | grep -q '^HTTP/[0-9.]* 207' || fail "PROPFIND with an app password did not return 207"
ok "PROPFIND with an app password returns 207"

request_id=$(printf '%s\n' "$headers" | sed -n 's/^[Xx]-[Rr]equest-[Ii]d: //p')
[ -n "$request_id" ] || fail "the answer has no X-Request-Id"
sleep 1
line=$(docker logs "$NAME" 2>&1 | grep -F "\"request_id\":\"$request_id\"" | grep -F ' INFO Request {') \
    || fail "no request log line for $request_id"
printf '%s\n' "$line" | grep -qF '"method":"PROPFIND","path":"/dav/","status":207,"user":"smoke"' \
    || fail "unexpected request log line: $line"
if docker logs "$NAME" 2>&1 | grep -qF "${token#*.}"; then fail "the app password secret is in the log"; fi
ok "the request is logged with its ID, method, path, status and user, and no secret"

# dav METHOD PATH [CONTENT_TYPE BODY]: prints the status and keeps the answer in $body.
dav() {
    if [ $# -ge 4 ]; then
        printf '%b' "$4" | curl -s -o "$body" -w '%{http_code}' -u "smoke:$token" -X "$1" \
            -H "Content-Type: $3" --data-binary @- "$BASE$2"
    else
        curl -s -o "$body" -w '%{http_code}' -u "smoke:$token" -X "$1" "$BASE$2"
    fi
}

calendar=/dav/calendars/smoke/default
event='BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//NexusDAV//smoke//EN\r\nBEGIN:VEVENT\r\nUID:smoke-event\r\nDTSTAMP:20260101T000000Z\r\nDTSTART:20260101T100000Z\r\nDTEND:20260101T110000Z\r\nSUMMARY:Smoke event\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n'
task='BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//NexusDAV//smoke//EN\r\nBEGIN:VTODO\r\nUID:smoke-task\r\nDTSTAMP:20260101T000000Z\r\nSUMMARY:Smoke task\r\nEND:VTODO\r\nEND:VCALENDAR\r\n'
card='BEGIN:VCARD\r\nVERSION:3.0\r\nUID:smoke-card\r\nFN:Smoke Test\r\nN:Test;Smoke;;;\r\nEND:VCARD\r\n'
sync='<?xml version="1.0" encoding="utf-8"?><d:sync-collection xmlns:d="DAV:"><d:sync-token/><d:sync-level>1</d:sync-level><d:prop><d:getetag/></d:prop></d:sync-collection>'

[ "$(dav PUT "$calendar/smoke-event.ics" text/calendar "$event")" = "201" ] || fail "PUT event"
[ "$(dav PUT "$calendar/smoke-task.ics" text/calendar "$task")" = "201" ] || fail "PUT task"
[ "$(dav GET "$calendar/smoke-event.ics")" = "200" ] && grep -q 'UID:smoke-event' "$body" || fail "GET event"
[ "$(dav REPORT "$calendar/" application/xml "$sync")" = "207" ] || fail "sync-collection REPORT"
grep -q 'smoke-event.ics' "$body" && grep -q 'smoke-task.ics' "$body" && grep -q 'sync-token' "$body" \
    || fail "sync-collection did not list the event and the task"
[ "$(dav PUT /dav/addressbooks/smoke/default/smoke-card.vcf 'text/vcard; charset=utf-8' "$card")" = "201" ] || fail "PUT contact"
[ "$(dav GET /dav/addressbooks/smoke/default/smoke-card.vcf)" = "200" ] && grep -q 'FN:Smoke Test' "$body" || fail "GET contact"
[ "$(dav MKCALENDAR /dav/calendars/smoke/from-client/)" = "201" ] || fail "MKCALENDAR"
[ "$(dav DELETE /dav/calendars/smoke/from-client/)" = "204" ] || fail "DELETE calendar"
[ "$(dav DELETE "$calendar/smoke-event.ics")" = "204" ] || fail "DELETE event"
ok "a client can write, read and sync events, tasks and contacts, and create and delete a calendar"

location=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -X PROPFIND "$BASE/.well-known/caldav")
[ "$location" = "301 $BASE/dav/" ] || fail "/.well-known/caldav should redirect to /dav/, got: $location"
ok "/.well-known/caldav redirects to /dav/"

status=$(curl -s -o /dev/null -w '%{http_code}' -u "smoke:not-a-token" -X PROPFIND -H 'Depth: 0' "$BASE/dav/")
[ "$status" = "401" ] || fail "bad DAV login returned $status"
sleep 1
docker logs "$NAME" 2>&1 | grep -q 'Authentication failed' || fail "the failed login is not in docker logs"
ok "a failed login is in docker logs"

# A command run with docker exec logs to its own stderr, not to docker logs.
reset_err=$(mktemp)
reset=$(docker exec -u nexusdav "$NAME" php artisan nexusdav:reset-admin-password --generate --no-interaction 2>"$reset_err") \
    || fail "nexusdav:reset-admin-password failed"
new_password=$(printf '%s\n' "$reset" | tail -n 1)
[ "${#new_password}" -eq 24 ] || fail "the generated admin password was not printed"
matched=$(docker exec -u nexusdav "$NAME" php artisan tinker \
    --execute="echo Illuminate\Support\Facades\Hash::check('$new_password', (string) App\Models\User::query()->where('username', 'smoke')->value('password')) ? 'match' : 'mismatch';" | tail -n 1)
[ "$matched" = "match" ] || fail "the reset password does not match"
grep -q 'Admin password reset from the command line' "$reset_err" || fail "the reset was not logged"
if grep -qF "$new_password" "$reset_err"; then fail "the new password was logged"; fi
rm -f "$reset_err"
ok "nexusdav:reset-admin-password works as nexusdav and is logged without the password"

docker logs "$NAME" 2>&1 | grep -q 'Holiday calendars: 0 refreshed, 0 up to date, 0 failed.' \
    || fail "the start did not run nexusdav:holidays-refresh"
docker exec -u nexusdav "$NAME" php artisan tinker --execute="\$h = app(App\Services\Holidays\HolidayCalendarService::class)->create(App\Models\User::query()->where('username', 'smoke')->firstOrFail(), 'holidays', 'Holidays', '#B91C1C', 'CA-ON'); \$h->forceFill(['to_year' => \$h->to_year - 1])->save();" >/dev/null \
    || fail "a holiday calendar could not be created"
refresh=$(docker exec -u nexusdav "$NAME" php artisan nexusdav:holidays-refresh) || fail "nexusdav:holidays-refresh failed"
printf '%s\n' "$refresh" | grep -q 'Holiday calendars: 1 refreshed, 0 up to date, 0 failed.' || fail "a holiday calendar behind its range was not refreshed: $refresh"
refresh=$(docker exec -u nexusdav "$NAME" php artisan nexusdav:holidays-refresh) || fail "nexusdav:holidays-refresh failed"
printf '%s\n' "$refresh" | grep -q 'Holiday calendars: 0 refreshed, 1 up to date, 0 failed.' || fail "an up-to-date holiday calendar was refreshed again: $refresh"
ok "nexusdav:holidays-refresh runs at start and extends a holiday calendar's range"

if docker exec "$NAME" sh -c 'ls /app/storage/logs/*.log >/dev/null 2>&1'; then
    fail "a log file was written under storage/logs"
fi
ok "nothing is written under storage/logs"

docker exec "$NAME" mkdir -p /data/files/smoke
refused "moving the files to a volume while /data/files still holds homes" '/data/files still holds files' \
    -v "$VOLUME:/data" -v "$FILES_VOLUME:/files" -e NEXUSDAV_FILES_PATH=/files "$IMAGE" worker
docker exec "$NAME" rmdir /data/files/smoke

# Worker mode: the same image and /data, started after the app.
docker run -d --name "$WORKER" -v "$VOLUME:/data" \
    -e DB_CONNECTION=sqlite \
    -e DB_DATABASE=/data/database/nexusdav.sqlite \
    "$IMAGE" worker >/dev/null

i=0
until docker exec -u nexusdav "$WORKER" php artisan nexusdav:worker-status >/dev/null 2>&1; do
    i=$((i + 1))
    [ "$i" -lt 60 ] || { docker logs "$WORKER" >&2 2>&1 || true; fail "the worker wrote no heartbeat within 60 seconds"; }
    sleep 1
done
ok "the worker container starts and writes its heartbeat"

if docker logs "$WORKER" 2>&1 | grep -qiE 'migrat|first admin|frankenphp'; then
    fail "the worker ran migrations, created an admin or started the web server"
fi
docker exec "$WORKER" sh -c 'curl -fs http://127.0.0.1:8080/health' >/dev/null 2>&1 && fail "the worker serves HTTP"
ok "the worker runs no migrations and no web server"

probe=$(docker exec -u nexusdav "$NAME" php artisan nexusdav:worker-status --probe --wait=30) \
    || { docker logs "$WORKER" >&2 2>&1 || true; fail "no worker ran the probe job: $probe"; }
printf '%s\n' "$probe" | grep -q "Probe job ran on $(docker inspect -f '{{.Config.Hostname}}' "$WORKER")" \
    || fail "the probe job ran somewhere else: $probe"
docker logs "$WORKER" 2>&1 | grep -q 'Worker probe ran' || fail "the probe job is not in the worker's log"
ok "a job queued by the app runs in the worker"

docker stop -t 20 "$WORKER" >/dev/null
[ "$(docker inspect -f '{{.State.ExitCode}}' "$WORKER")" = "0" ] || fail "the worker did not stop cleanly"
ok "the worker stops cleanly on SIGTERM"

echo "Smoke test passed for $IMAGE"
