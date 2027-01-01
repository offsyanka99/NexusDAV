# NexusDAV guide

This is the operator and planning guide. The [README](../README.md) is the short project page. What each app includes is in [apps](apps/README.md).

Related documents:

- [Architecture](architecture.md) — components and request flow for Version 1
- [Data model](data-model.md) — tables and relationships
- [DAV endpoints](dav-endpoints.md) — sabre/dav paths

Version 1 and Version 2 are built. Releases are published as `ghcr.io/offsyanka99/nexusdav` for amd64 and arm64. The current release is `2.5.0` (first release `0.1.0`). 2.0.0 adds the user portal (on by default), scheduled server tasks and a free-space limit for uploads; 2.0.1 fixes the portal calendar and updates dependencies. 2.1.0 adds repeating events, drag, a color on one event and birthday calendars in the portal, contact photos and duplicate merge, a file quota, and a Trash for deleted files, including moving several files and uploading or downloading a folder. 2.1.1 adds outbound email through one SMTP account, Dashboard health for the disk, the queue and email, a portal upload that continues after a reload, and a queued import for a calendar or address-book file over 20 MB. 2.1.2 adds read-only viewing of images, PDFs, video and text files in Files, and a markdown toolbar on a note. 2.2.0 adds two-factor sign-in, automatic backups with restore, a Trash for events, tasks, notes and contacts, read-only calendar links, app password scopes, a Not synced list on Diagnostics, secrets from files and a Prometheus metrics endpoint. 2.2.1 is the first published image of 2.2.0 (its build stopped on a failing test) and adds security updates of Laravel and web-token/jwt-library. 2.2.3 copies each backup to a mounted folder, a WebDAV folder or an SFTP folder, adds a Backups on/off switch and lists failed queue jobs on Diagnostics. 2.2.4 adds uploadable email templates, an Email page (the email settings moved there from Configuration) and example templates in `examples/email-templates/`. 2.2.5 renders tables in email templates and gives the HTML part of a templated mail a simple inline style. 2.2.6 fixes portal tables not showing an edit or delete until the page is reloaded, gives the portal calendar taller hour rows, adds **Default event length** to the portal Account page: a new event ends that long (15 minutes to 4 hours, 1 hour by default) after it starts, and keeps its length when **Starts** changes. 2.2.7 opens **New event** on a double-clicked spot of the portal calendar grid (at the clicked 15-minute slot and time), adds the portal browser smoke tests to CI, and fixes the calendar for double-clicked daylight-saving days and malformed dates. 2.3.0 is a hardening release. 2.4.0 lets the files live on a volume of their own (`NEXUSDAV_FILES_PATH`), refuses to start or serve Files from a volume that is not this server's, and makes a factory reset and a restore work with a mounted files folder. 2.4.1 reorganizes the code behind the user portal and changes nothing an admin or a user sees. 2.4.2 keeps the Calendar link dialog open after Create link and adds the `gd` and `exif` PHP extensions to the image, which a contact photo upload in the portal needs. 2.4.3 adds **View** of Word documents and spreadsheets in Files. 2.4.4 caps Notes and Tasks at 5,000 items per view, limits factory-reset password tries, prunes old failed queue jobs on a schedule and checks that every trashed item belongs to one collection. 2.4.5 lists a task's or a note's subtasks in the same portal dialog and saves them together, storing the order for other task apps when the list is reordered. 2.4.6 removes note subtasks from the portal: a note's dialog no longer lists or deletes them, and a task that points at a note moves on its own. 2.4.7 updates dependencies: Laravel 13.49, Filament 5.12.7, Symfony 8.2.2, Guzzle 8.9, CommonMark 2.12 and Yasumi 2.13. Holiday calendars are rebuilt on the next start. 2.5.0 adds passkeys, attachments, sending a contact, task or note by email, external calendars, sharing of files and folders, time zones on events, AI agent access, and opening a task from its row. A folder upload stops at 255 folders deep or 4,096 bytes of path. Library updates clear the known Composer advisories, including phpseclib 3.0.60. "Version 1" and "Version 1.x" in these documents name the feature plan, not release numbers. 1.6.0 follows 0.5.0 and adds the export and import of server settings and a factory reset (Danger Zone on the Configuration page). 0.5.0 completed the five milestones of the Version 1.x plan: the admin panel in English and Russian (M1), reliable sync (M2), sharing of calendars and address books (M3), Files, WebDAV file storage (M4), and WebDAV-Push with a queue worker (M5). The server passes automated sync tests with the vdirsyncer and python caldav clients, and 0.1.1 was tested by hand with DAVx5 and Thunderbird; Apple clients have not been tried by the project yet (see [Client compatibility](#client-compatibility)).

NexusDAV is built for homelabs and small teams that want calendars, contacts, tasks, notes and files without running a full groupware suite.

What it does not aim to be:

- A mail, chat or office-document suite (use Nextcloud for that).
- A hosted multi-tenant service.

Current limitations:

- No user portal before Version 2; all management goes through the admin panel.
- Notes (VJOURNAL) show up only in a few clients (see [Client compatibility](#client-compatibility)).
- Email is off until it is set up (see [Email](#email)). Emailed replies to invitations are not read or processed.
- The database cannot be switched after install in Version 1 (see [Database](#database)).

## Quick start

1. Get the Compose files and create your environment file. The Compose files pull the published image, `ghcr.io/offsyanka99/nexusdav:2.5.0`:

   ```bash
   git clone https://github.com/offsyanka99/NexusDAV.git
   cd NexusDAV
   cp .env.example .env
   ```

2. Edit `.env` and set at least:

   ```dotenv
   APP_URL=https://dav.example.com
   ADMIN_EMAIL=admin@example.com
   ADMIN_PASSWORD=change-me-to-a-long-random-password
   ```

   For PostgreSQL also set `DB_PASSWORD`. `APP_KEY` is generated on first start and stored on the data volume.

3. Start the server (pick one database):

   ```bash
   # PostgreSQL (recommended for production)
   docker compose -f compose.yaml -f compose.postgres.yaml up -d

   # or SQLite (simple deployments and development)
   docker compose -f compose.yaml -f compose.sqlite.yaml up -d
   ```

   On first start the container runs database migrations and creates the first admin account from `ADMIN_EMAIL` / `ADMIN_PASSWORD`.

   For [WebDAV-Push](#webdav-push), also start the queue worker: add `COMPOSE_PROFILES=worker` to `.env` before `up -d` (see [Queue worker](#queue-worker-optional)). Nothing else needs it.

   To build the image from the checkout instead, add `-f compose.build.yaml` as the last file and `--build`, for example `docker compose -f compose.yaml -f compose.sqlite.yaml -f compose.build.yaml up -d --build`.

4. Log in to the admin panel at `http://localhost:8080/admin` (or your `APP_URL`) with the admin credentials from step 2, then create your first user. The user gets a default calendar and address book; add more from the user page. The admin panel creates users and collections. Events, tasks and notes are written by a CalDAV client, not in the admin panel.

5. Connect a client (DAVx5, Thunderbird, Apple Calendar / Contacts) using your server URL and the user's **app password**. See [Client setup and compatibility](#client-setup-and-compatibility). The app redirects `/.well-known/caldav` and `/.well-known/carddav` to `/dav/`. Some proxies never forward those paths; the fallback is in [Reverse proxy and `.well-known`](#reverse-proxy-and-well-known).

Remove `ADMIN_PASSWORD` from `.env` after the first login. If you lose access to the admin account later, see [Resetting the admin password](#resetting-the-admin-password).

### Installing on TrueNAS SCALE

TrueNAS SCALE 24.10 (Electric Eel) and later run Apps on Docker, so a Docker Compose file can be installed directly as a **Custom App**:

1. Create a dataset for NexusDAV's data: **Storage > Datasets > Add Dataset**, for example `tank/apps/nexusdav`. With PostgreSQL, also create a second dataset for its data, for example `tank/apps/nexusdav/postgres`. Keep both on a pool local to this machine. SQLite needs a local filesystem; a dataset mounted from another machine over the network does not qualify (see [Database](#database)).
2. Copy [docs/truenas/custom-app.sqlite.yaml](truenas/custom-app.sqlite.yaml) (good for a single NAS) or [docs/truenas/custom-app.postgres.yaml](truenas/custom-app.postgres.yaml) (recommended for more than a couple of users).
3. Edit every line marked `CHANGE ME`: the dataset path(s) from step 1, `APP_URL`, `ADMIN_EMAIL`, `ADMIN_PASSWORD`, and the host port if `8080` is already used by another app. The file has no separate place for environment variables or a `.env` file, so values are written directly into it.
4. For [WebDAV-Push](#webdav-push), also remove the `# ` at the start of each line of the worker block at the end of the file, and give it the same dataset path, image tag and (PostgreSQL) `DB_PASSWORD` as the app. TrueNAS cannot pick Compose profiles, so the block is commented out by default.
5. **Apps > Discover Apps**, then **Custom App** (top right) **> Install via YAML**. Paste the edited file and install.
6. Continue from step 4 of [Quick start](#quick-start).

`PUID` and `PGID` default to `568`, the UID TrueNAS SCALE apps conventionally run as, so the dataset's ownership matches what the container expects. `PUID=0` (root) is refused: the container stops with `PUID must not be 0` in its log. Set `PUID` to the owner of the dataset instead. Each container is capped at 1 CPU. NexusDAV is limited to 768 MB, and PostgreSQL to 1 GB. Those are ceilings; raise them in the YAML if the app is stopped for running out of memory during a large sync. Put it behind an HTTPS reverse proxy before exposing it outside your network — Nginx Proxy Manager and Caddy are themselves TrueNAS SCALE apps, or use one of the files in [docs/proxy](proxy/). To upload large files to Files, the proxy and the dataset need the settings in [Large file uploads](#large-file-uploads-files).

With Files on, every user's files are stored in `/data/files` on the same dataset as the database (SQLite) or the app data (PostgreSQL), so size that dataset for them, and set a quota on it if the pool is shared. To keep the files on another dataset or on an NFS share, mount it at `/files` on the app and the worker and set `NEXUSDAV_FILES_PATH: /files` on both (see [Keeping files on a volume of their own](#keeping-files-on-a-volume-of-their-own)). A second volume mounted at `/data/files` still works as before.

## Requirements

Running with Docker needs only Docker Engine with the Compose plugin. The table below applies to development and to anyone running the code without Docker.

> Versions listed below reflect the planned target at the time of writing and will be confirmed or adjusted as development progresses.

| Component | Version | Notes |
|---|---|---|
| PHP | **8.4 – 8.5**, 8.4 recommended | NexusDAV requires 8.4+ (Laravel 13 itself supports 8.3+). sabre/dav 4.7 is officially tested up to PHP 8.4, so 8.4 is the safe target until 8.5 is verified. Use **8.4.27+** (or equivalent patched version) to include the fixes for CVE-2026-109618 and CVE-2026-109619. |
| Laravel | **13.x** | Supports PHP 8.3 – 8.5. |
| Filament | **5.x** | Requires PHP 8.2+, Laravel 11.28+, Livewire 4, Tailwind CSS 4.1+. Fully compatible with Laravel 13. |
| Livewire | **4.x** (4.4.2+) | Pulled in by Filament 5. Also used by the user portal. |
| Tailwind CSS | **4.1+** | Required by Filament 5. Built with Vite. |
| sabre/dav | **4.7.x** (4.7.1) | Requires sabre/http ^5.0.5, sabre/event ^5.0, sabre/vobject ^4.2.1. |
| PostgreSQL | **17 or 18** | Primary database. PostgreSQL 14 reaches end of life on 12 Nov 2026. |
| SQLite | 3.x | For simple deployments and development. |
| Node.js | Current LTS | Frontend build only (Vite, Tailwind). |
| Composer | 2.x | |

**Security note (October 2026):** PHP 8.4.27, 8.3.36, 8.2.35 and 8.5.12 fix two critical unauthenticated RCE vulnerabilities (CVE-2026-109618, CVE-2026-109619). The Docker image must use a patched PHP version.

**Required PHP extensions:** `ctype`, `curl`, `date`, `dom`, `exif`, `fileinfo`, `filter`, `gd`, `gmp`, `hash`, `iconv`, `intl`, `json`, `libxml`, `mbstring`, `openssl`, `pcntl`, `pcre`, `pdo`, `pdo_pgsql`, `pdo_sqlite`, `session`, `simplexml`, `tokenizer`, `xml`, `zip`. `pcntl` lets the queue worker stop gracefully; `gmp` serves the Web Push library (without it the library prints a notice on every use). The image has both. `gd` (with JPEG and WebP support) and `exif` prepare a contact photo uploaded in the portal.

`intl` is required by Filament. PHP must also be built with Argon2 support (`password_hash` with `PASSWORD_ARGON2ID`); the official PHP Docker images include it.

**WebDAV-Push:** sabre/dav does not provide this. Version 1.x implements the bitfire draft [bitfireAT/webdav-push](https://github.com/bitfireAT/webdav-push) at commit `611abe2e8a0cdd7570cb936844b6588f7145b27d` (`draft-bitfire-webdav-push-00`). NexusDAV stays on that commit until the project publishes a release, then switches to the release. It is switched on or off in the admin panel, and its messages are sent by the queue worker (see [WebDAV-Push](#webdav-push)).

## Tech stack

- **Core**: PHP + [sabre/dav](https://github.com/sabre-io/dav)
- **Application**: [Laravel](https://laravel.com/)
- **Admin panel**: [Filament](https://filamentphp.com/) (Livewire + Tailwind CSS)
- **User portal**: Laravel + Livewire + Tailwind CSS
- **Frontend styling**: Tailwind CSS
- **Deployment**: Docker Compose (base file + PostgreSQL / SQLite overrides)

See [Requirements](#requirements) for the exact versions.

**Use the latest stable versions** of all libraries and dependencies when possible. WebDAV-Push is the exception: the bitfire draft commit named under [Requirements](#requirements), until that project publishes a release.

## Configuration

Docker Compose is split into a shared base file and one override per database, so the database is already defined at install time:

```
compose.yaml            # application (pinned image), shared volumes, ports; the optional worker
compose.postgres.yaml   # adds the postgres service and DB_* variables
compose.sqlite.yaml     # sets DB_CONNECTION=sqlite and the database file path
compose.build.yaml      # optional, last: builds the image from this checkout
```

Reverse proxy overrides (Caddy, Traefik) are in [docs/proxy](proxy/); see [Reverse proxy and `.well-known`](#reverse-proxy-and-well-known).

### Queue worker (optional)

A second container, `nexusdav-worker`, runs the same image in worker mode: it takes jobs from the database queue and runs them, so the app never waits for them. [WebDAV-Push](#webdav-push) sends its messages through it, and it runs the [scheduled tasks](#scheduled-tasks) (Version 2). Without push and without scheduled tasks it can stay off.

- **Start it:** add `COMPOSE_PROFILES=worker` to `.env` and run `docker compose … up -d` as usual, or add `--profile worker` to the command. Without the profile it is not started.
- **What it uses:** the same environment, the same `/data` volume and the same database as the app (the database file adds its variables to the worker too). With SQLite both containers use the same file; WAL mode allows that on one host. It has no port, runs no migrations and creates no admin, and it starts once the app is healthy.
- **Is it running?** `docker compose exec nexusdav php artisan nexusdav:worker-status` prints "Worker running", "Worker stale" (no heartbeat for five minutes) or "No worker has been seen". `--probe` also sends a test job and waits for the worker to run it. The worker writes its heartbeat to the database about once a minute, and the worker container's health check uses the same command.
- **Restarts:** `queue:work` stops by itself after an hour, or above 128 MB, and starts again inside the container. On `docker compose stop` the job that is running finishes first.
- **TrueNAS:** the custom app files have a worker block that is commented out; remove the `# ` from its lines to use it. To stop only the worker, run `docker stop <worker container>` in the TrueNAS shell (`docker ps` shows its name); it starts again when the app is restarted or updated.
- **In the panel:** the Dashboard's **Server status** and the **Health** card on Diagnostics show **Queue**: "Running" or "Not running", with the jobs waiting (jobs that are due; a reminder waiting for its time does not count) and the failed jobs (beside **Database** and **Disk**: "Low" when free space is under twice **Keep this much free space**). Needs attention warns when push is on and the worker does not run, when a job has failed and when free space is low. Diagnostics also shows its last heartbeat, and a **Failed jobs** table: the time, the job, the queue and the first line of the error (quoted values, addresses, paths and URLs hidden), with **Retry** and **Delete** for one job or all of them. From the shell, `php artisan queue:failed` lists the same jobs. `GET /health` checks only the database, so a stopped worker or a full disk does not restart the container.

### Scheduled tasks

Server maintenance runs on a schedule (Version 2): **Scheduled tasks** in the admin panel lists each task with its schedule, its last result and its next run, and the Dashboard has a **Scheduled tasks** card (the next task due, the last result of each, and a warning when the worker is not running). **Needs attention** lists a task whose last run failed.

- **Schedule:** **Edit schedule** sets a task to Off, Daily, Weekly or Monthly (day 1 to 28) at a time, or a custom five-field cron expression (minute, hour, day of the month, month, day of the week; at most once an hour). Times are in the server time zone (**Configuration → Time zone**). The dialog shows the next run it makes.
- **Environment:** `NEXUSDAV_SCHEDULE_<TASK>` (the task key in capitals, hyphens as underscores, for example `NEXUSDAV_SCHEDULE_HOLIDAYS_REFRESH`) sets a schedule as a cron expression or `off`; the panel then shows it locked. The schedules are in the settings file like the other settings.
- **Where they run:** on the [queue worker](#queue-worker-optional), as one job per run with one try and its own time limit (10 minutes unless the task says otherwise). The worker checks about once a minute. When the worker was stopped at a task's time, the task runs once when it starts again (**Catch-up** in the history), however many times were missed. Two runs of one task never overlap.
- **Run now** queues a run at once; the row shows **Waiting for the worker** until the worker takes it. **History** shows the last 30 runs with their result, time, duration and a short summary (counts only; a failure names only the error's type).
- **Without the worker:** call `php artisan nexusdav:schedule-run --due` from a host cron every few minutes (for example `*/5 * * * * docker compose exec -T nexusdav php artisan nexusdav:schedule-run --due`). `nexusdav:schedule-run --task=<key>` runs one task now, and `nexusdav:schedule-list` lists the tasks, their schedule, next run and last result.
- **The tasks** (all times in the server time zone, all changeable):

  | Task | Default | What it does |
  |---|---|---|
  | Refresh holiday calendars (`holidays-refresh`) | Monthly, the 1st at 03:00 | Extends holiday calendars to three years ahead and remakes those made with older holiday data. It also runs at every start of the app container (**Start-up** in the history). |
  | Refresh birthday calendars (`birthdays-refresh`) | Daily at 05:00 | Rebuilds every birthday calendar from its address books, so the age in "Turns N" moves on after a birthday. Contact changes refresh the calendar on their own as well. |
  | Refresh external calendars (`external-calendars-refresh`) | Hourly, at 10 minutes past | Fetches each [external calendar](apps/calendar.md#external-calendars) whose own interval has passed and copies the changed events (8 minutes at most; the rest wait for the next run). A feed that fails keeps its last copy and is tried again later, less often while it keeps failing, at least once a day. Fetches nothing while **External calendars** is off. |
  | Remove temporary files (`clean-temporary-files`) | Daily at 04:00 | Removes, after a day, unfinished uploads in `/data/files/.uploads/`, the remains of deleted users' files there, import work folders (`nexusdav-import-*`) in the temporary directory, and an import file left under `/data/files/.meta` after a day. Also runs at every start of the app container, because the worker cannot see the app container's temporary directory. Never follows a link. |
  | Remove old diagnostics (`prune-diagnostics`) | Daily at 02:00 | Deletes failed logins and DAV errors older than **Keep failed logins and DAV errors for**. |
  | Remove expired push subscriptions (`prune-push-subscriptions`) | Daily at 02:15 | Deletes WebDAV-Push subscriptions that expired, or were removed more than an hour ago. |
  | Remove old sync history (`prune-sync-history`) | Daily at 02:30 | Deletes calendar and address book changes older than **Keep sync history for**, in batches. |
  | Remove expired records (`clean-expired-records`) | Daily at 02:45 | Deletes DAV locks whose timeout passed and push messages that were never sent (older than a day). Expired and revoked app passwords stay, shown as such. |
  | Remove old failed jobs (`prune-failed-jobs`) | Daily at 02:50 | Deletes failed background jobs older than 30 days. Newer ones stay on Diagnostics to retry or delete. |
  | Empty the trash (`empty-trash`) | Daily at 04:30 | Removes the files, folders, events, tasks, notes and contacts that have been in a user's Trash for longer than **Keep deleted items for**. |
  | Back up the server (`backup`) | Daily at 03:00 | Writes an archive of the database, and of the files when **Include files in backups** is on, to the backups folder, and deletes the oldest beyond **Backups to keep** ([Automatic backups](#automatic-backups)). Time limit 14 minutes. |
  | Count file storage (`count-file-storage`) | Weekly, Sunday at 03:30 | Counts the space every user's files take, for the Dashboard and the users' Storage cards (5 minutes at most; users left keep their last count). |
  | Email daily agendas (`agenda-mail`) | Daily at 06:30 | Emails each user who turned on **Daily agenda by email** their events and overdue tasks ([Email](#email)). Nothing is sent while email or the portal is off. |
  | Email the admin summary (`admin-report`) | Daily at 07:00 | Emails each active admin the counts of the last day ([Email](#email)). Nothing is sent while email is off. |

  Until Version 2 these ran when traffic triggered them (inside a DAV write, a failed login or a push job); a quiet server now cleans up all the same, and no request carries the work.
- **Queue:** the database queue hands a job out again only after `DB_QUEUE_RETRY_AFTER` seconds, 900 by default (it was 90), so a long task is not run twice. Keep it above every task's time limit.

See [Quick start](#quick-start) for the exact commands. PostgreSQL is recommended for production; SQLite is intended for simple deployments and development.

The `.env` file contains only what the application needs to boot: database connection, `APP_URL` and the initial admin account. `APP_KEY` is not in `.env`. It is generated on first start and stored on the data volume. All other server settings are configured in the admin panel (Settings and Configuration pages) and stored in the database. If a setting's environment variable is set, that value wins and the field is read-only in the panel, with a lock and the variable's name. See [Settings in the admin panel](#settings-in-the-admin-panel).

### Environment variables

The variables used in this guide are listed in `.env.example` with safe placeholder values.

| Variable | Required | Default | Secret | Description |
|---|---|---|---|---|
| `APP_URL` | Yes | none | No | Public HTTPS address of the server. Must match what clients and the reverse proxy use. Links in emails (password links included) always use it, whatever host a request names. |
| `ADMIN_EMAIL` | First start | none | No | Email of the first admin account. |
| `ADMIN_PASSWORD` | First start | none | Yes | Password of the first admin account, at least 12 characters. A shorter value stops the first start. Remove it after the first login. |
| `DB_CONNECTION` | Set by the compose override | set by override | No | `pgsql` or `sqlite`. Do not change after install. |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` | PostgreSQL | see `.env.example` | No | SQLite uses `DB_DATABASE` as the file path. |
| `DB_PASSWORD` | PostgreSQL only | none | Yes | Database password. |
| `APP_KEY` | No | generated | Yes | Not set in `.env`. Generated on first start and stored at `/data/app.key`. |
| `LOG_LEVEL` | No | `debug` | No | Minimum level written to the log. Compose passes it through only when set. A blank value is ignored. When set, the log level on the Settings page is locked. |
| `LOG_CHANNEL` | No | `stderr` in the image | No | Set by the Dockerfile so logs reach `docker compose logs`. Leave it unset in `.env`. |
| `TRUSTED_PROXIES` | No | `127.0.0.1,::1` | No | Peers whose `X-Forwarded-For`, `-Proto` and `-Host` are trusted: addresses or CIDR ranges, separated by commas. Unset or empty means the loopback only, so a reverse proxy in another container, on the Docker host or on another machine must be listed (see [Reverse proxy](#reverse-proxy-and-well-known)). An unlisted proxy's headers are ignored: every client counts as the proxy's address in logs and throttling, and the app does not see HTTPS. Once an hour per peer the log says `X-Forwarded-For from a peer not in TRUSTED_PROXIES is ignored` with that peer's address, which is usually the one to list. `*` trusts every peer: the brute-force limit then sees every client as the proxy's address, the per-address limit is turned off, and `nexusdav:prepare` prints a warning. |
| `PUID`, `PGID` | No | `568` | No | User and group that own `/data` inside the container. `PUID=0` is refused; `PGID=0` starts with a warning. |
| `NEXUSDAV_BACKUP_PATH` | No | `/data/backups` in the image | No | Folder of the [automatic backups](#automatic-backups). Keep it on the data volume, or on another mounted volume, outside the files folder. |
| `NEXUSDAV_FILES_PATH` | No | `/data/files` in the image | No | Folder of every user's [files](#files). Set it to a mounted volume outside `/data`, such as `/files`, on the app **and** the worker ([Keeping files on a volume of their own](#keeping-files-on-a-volume-of-their-own)). The container refuses to start when it is not a mounted volume, is not writable by `PUID`/`PGID`, or holds the files of another server. |
| `NEXUSDAV_VERSION` | No | set at build | No | Shown on the Dashboard. The image sets it from the `NEXUSDAV_VERSION` build argument: a release uses its version and the tagged commit (for example `0.1.6+4f82db8`), CI uses `ci+<commit>`, and a local build shows `dev`. |
| `NEXUSDAV_METRICS_TOKEN` | No | empty | No | Bearer token of [`GET /metrics`](#prometheus-metrics). Empty or shorter than 16 characters keeps `/metrics` off (404); a token that is set but too short gets a notice from `nexusdav:prepare`. Can come from `NEXUSDAV_METRICS_TOKEN_FILE`. |

**Secrets from files (Docker secrets).** `ADMIN_PASSWORD`, `DB_PASSWORD`, `NEXUSDAV_SMTP_PASSWORD`, `NEXUSDAV_METRICS_TOKEN` and `NEXUSDAV_BACKUP_TARGET_PASSWORD` can be read from a file instead: set `ADMIN_PASSWORD_FILE`, `DB_PASSWORD_FILE`, `NEXUSDAV_SMTP_PASSWORD_FILE`, `NEXUSDAV_METRICS_TOKEN_FILE` or `NEXUSDAV_BACKUP_TARGET_PASSWORD_FILE` to its path and leave the variable itself unset or empty. Built in PR 108 of the Version 2.1.x plan, in 2.2.0 (the backup target password in 2.2.3).

- The file is read at every start of the app and the worker, and for each command; it is not copied into `.env` or the settings file, and its contents are never logged or printed.
- One trailing newline is removed (a secret file usually ends with one). Any other space is kept.
- The start stops, naming only the variables and the path, when both `NAME` and `NAME_FILE` are set (even to the same value), or when the file is missing, unreadable or empty.
- The file must be readable by `PUID`/`PGID` (568 by default): the server reads it after dropping root.
- A password from a file locks its field in the panel like the variable does, showing the variable's name (for example `NEXUSDAV_SMTP_PASSWORD`).
- No other variable has a `_FILE` form. `APP_KEY` stays the file `/data/app.key`.

With Compose, put the secret in a file next to `compose.yaml` and add an override, for example `compose.secrets.yaml`, after the database file (`docker compose -f compose.yaml -f compose.postgres.yaml -f compose.secrets.yaml up -d`):

```yaml
services:
  nexusdav:
    environment:
      - DB_PASSWORD_FILE=/run/secrets/db_password
    secrets: [db_password]
  nexusdav-worker:
    environment:
      - DB_PASSWORD_FILE=/run/secrets/db_password
    secrets: [db_password]
  postgres:
    environment:
      - POSTGRES_PASSWORD_FILE=/run/secrets/db_password
    secrets: [db_password]

secrets:
  db_password:
    file: ./db_password.txt
```

Leave `DB_PASSWORD` out of `.env` then; Compose passes it on as empty, which counts as unset. The `postgres` image reads `POSTGRES_PASSWORD_FILE` itself, but only when it creates the database; an existing database keeps its password.

The application stops at start with a clear message if a required variable is missing.

If you lose access to the admin account, see [Resetting the admin password](#resetting-the-admin-password).

### Settings in the admin panel

These settings are changed on the **Settings** and **Configuration** pages. A change applies from the next request, with no restart. Each has an environment variable; when it is set, that value wins and the panel shows the field locked. Leave the variable unset to manage the setting in the panel. With Docker, add a variable to the `environment:` list of the `nexusdav` service in `compose.yaml`; the worker shares that list. On TrueNAS, add it to the worker block too.

| Setting | Page | Variable | Default |
|---|---|---|---|
| CalDAV on or off | Settings | `NEXUSDAV_CALDAV` | on |
| CardDAV on or off | Settings | `NEXUSDAV_CARDDAV` | on |
| Tasks (VTODO) on or off | Settings | `NEXUSDAV_TASKS` | on |
| Notes (VJOURNAL) on or off | Settings | `NEXUSDAV_NOTES` | on |
| Sharing on or off | Settings | `NEXUSDAV_SHARING` | on |
| Calendar links on or off | Settings | `NEXUSDAV_CALENDAR_LINKS` | off |
| External calendars on or off | Settings | `NEXUSDAV_EXTERNAL_CALENDARS` | off |
| AI agents on or off | Settings | `NEXUSDAV_AI_AGENTS` | off |
| Files on or off | Settings | `NEXUSDAV_FILES` | off |
| Maximum upload size for Files (MB, 1 to 102400) | Settings | `NEXUSDAV_FILES_MAX_UPLOAD_MB` | `128` |
| Keep this much free space (MB, 0 is off) | Settings | `NEXUSDAV_FILES_MIN_FREE_MB` | `1024` |
| Keep deleted items for (days, 1 to 3650) | Settings | `NEXUSDAV_TRASH_DAYS` | `30` |
| WebDAV-Push on or off | Settings | `NEXUSDAV_PUSH` | off |
| Include Files in push | Settings | `NEXUSDAV_PUSH_FILES` | off |
| Push subscriptions per user (1 to 10000) | Settings | `NEXUSDAV_PUSH_MAX_SUBSCRIPTIONS` | `100` |
| Allow private networks (push services on plain http or the LAN) | Settings | `NEXUSDAV_PUSH_ALLOW_PRIVATE` | off |
| Push log level | Settings | `NEXUSDAV_PUSH_LOG_LEVEL` | `info` |
| User portal on or off | Settings | `NEXUSDAV_PORTAL` | on (off before 2.0.0) |
| Portal log level | Settings | `NEXUSDAV_PORTAL_LOG_LEVEL` | `info` |
| Log level | Settings | `LOG_LEVEL` | `debug` |
| Keep sync history for (days) | Settings | `NEXUSDAV_SYNC_HISTORY_DAYS` | `90` |
| Backups on or off | Settings | `NEXUSDAV_BACKUP` | on |
| Backups to keep (1 to 365) | Settings | `NEXUSDAV_BACKUP_KEEP` | `7` |
| Include files in backups | Settings | `NEXUSDAV_BACKUP_FILES` | off |
| Copy backups to (off, folder, URL) | Settings | `NEXUSDAV_BACKUP_TARGET` (`off`, `folder`, `url`) | off |
| Backup copy folder | Settings | `NEXUSDAV_BACKUP_TARGET_PATH` | empty |
| Backup copy URL | Settings | `NEXUSDAV_BACKUP_TARGET_URL` | empty |
| Backup copy username | Settings | `NEXUSDAV_BACKUP_TARGET_USERNAME` | empty |
| Backup copy password (stored encrypted) | Settings | `NEXUSDAV_BACKUP_TARGET_PASSWORD` (or `_FILE`) | empty |
| SFTP host key | Settings | `NEXUSDAV_BACKUP_TARGET_HOST_KEY` | empty, filled by **Check** |
| Copies to keep on the target (0 to 365) | Settings | `NEXUSDAV_BACKUP_TARGET_KEEP` | `0` (as many as Backups to keep) |
| Default panel language (`en` or `ru`) | Configuration | `NEXUSDAV_LOCALE` | `en` |
| Server time zone | Configuration | `NEXUSDAV_TIMEZONE` | `UTC` |
| Time format (`24` or `12`) | Configuration | `NEXUSDAV_TIME_FORMAT` | `24` |
| Week starts on (`0` Sunday to `6` Saturday) | Configuration | `NEXUSDAV_WEEK_START` | `1` |
| Failures per username | Configuration | `NEXUSDAV_RATE_LIMIT_MAX_ATTEMPTS` | `5` |
| Failures per address | Configuration | `NEXUSDAV_RATE_LIMIT_PER_ADDRESS` | `20` |
| Failed sign-ins per account per hour | Configuration | `NEXUSDAV_RATE_LIMIT_PER_ACCOUNT` | `30` |
| Rate-limit window (seconds) | Configuration | `NEXUSDAV_RATE_LIMIT_DECAY_SECONDS` | `60` |
| Session lifetime (minutes of inactivity in the admin panel) | Configuration | `SESSION_LIFETIME` | `120` |
| Portal session lifetime (minutes of inactivity in the portal) | Configuration | `NEXUSDAV_PORTAL_SESSION_LIFETIME` | `480` |
| Secure session cookie | Configuration | `SESSION_SECURE_COOKIE` | on when `APP_URL` is `https` |
| Keep diagnostics for (days) | Configuration | `NEXUSDAV_DIAGNOSTICS_RETENTION_DAYS` | `30` |
| Close messages after (seconds) | Configuration | `NEXUSDAV_NOTIFICATION_SECONDS` | `6` (0 keeps them until closed) |
| Outbound email on or off | Configuration | `NEXUSDAV_MAIL` | off |
| SMTP server | Configuration | `NEXUSDAV_SMTP_HOST` | empty |
| SMTP port | Configuration | `NEXUSDAV_SMTP_PORT` | `587` |
| SMTP encryption (`starttls`, `tls` or `none`) | Configuration | `NEXUSDAV_SMTP_ENCRYPTION` | `starttls` |
| SMTP username (empty: no sign-in) | Configuration | `NEXUSDAV_SMTP_USERNAME` | empty |
| SMTP password (stored encrypted, not in the settings file) | Configuration | `NEXUSDAV_SMTP_PASSWORD` | empty |
| From address | Configuration | `NEXUSDAV_MAIL_FROM_ADDRESS` | empty |
| From name | Configuration | `NEXUSDAV_MAIL_FROM_NAME` | `NexusDAV` |
| Mail each user at a panel sign-in | Configuration | `NEXUSDAV_MAIL_LOGIN` | off |
| Mail each user whose sign-ins are blocked | Configuration | `NEXUSDAV_MAIL_LOCKOUT` | off |

**Inactivity timeout:** an admin who does nothing in the admin panel for the session lifetime is returned to the sign-in page by the panel itself, with a message ("You were signed out because of inactivity") that stays until it is closed. A page load, a save or any other action that reaches the server counts as activity; reading a page without clicking does not. The time is shared between browser tabs, so activity in one tab keeps the other tabs signed in. A page that finds the server session already gone (for example after a restart that lost sessions, or a server-side sign-out) takes the same path instead of showing "This page has expired".

**User portal.** Version 2 (released in 2.0.0) adds a user portal at the server's address, `/`, where every active user with a password signs in with their **email or username** and their **main password** to manage their own data. The **User portal** switch (Settings → User portal) is on by default; while it is off, `/` and every portal address open the admin panel, as in 1.x. It has its sign-in page, a Dashboard with **Upcoming events** (the next seven days, by day; an event opens its day in Calendar), **Overdue tasks** (how late each is) and **Storage** (with Refresh) cards, one per app that is on, a navigation with one page per app (Calendar, Tasks, Notes, Contacts, Files; an app is hidden while its service is off on the Settings page), and in the user menu:

- **Account:** the user's time zone (empty: the server's), **Show week numbers**, **Working hours** (start and end, default 9:00 to 17:00; the calendar shades the hours outside them and weekends), **Default event length** (15 minutes to 4 hours, default 1 hour: a new event ends this long after it starts; when **Starts** changes in the event dialog, **Ends** moves by the same amount, so the event keeps its length), **Daily agenda by email** (off by default; see [Email](#email)), and **Change password** (needs the current password; at least 12 characters; signs out the user's other sessions, not their devices).
- **App passwords:** the user's own app passwords for their devices: generate one (shown once) for calendars, contacts, files or a mix of them, with **Full access** or **Read only**, see when each was last used, and revoke it. A user can have at most 100 app passwords in use (not revoked and not expired); revoke one to make room. The same limit applies when an admin generates one.
- **AI agents** (while **AI agents** is on): the user's agent tokens for an AI assistant; see [AI agents](#ai-agents).
- **Language** and the light, dark or system **theme**.

**Search in the portal:** every app but the Dashboard has one search field, at the right of the page heading, in the same place and size: **Search events**, **Search contacts**, **Search tasks**, **Search notes** and **Search files**. On a phone it is under the heading.

**Calendar** (`/calendar`): a sidebar with **New event**, a month calendar to pick a day, and **My calendars** and **Shared with me** with a checkbox each to show or hide that calendar; a holiday calendar has a sparkle mark and a read-only share a lock. The main part has **Today**, back and forward, the period, a **Day**, **Week**, **Workweek** or **Month** view. **Search events** lists the events of the calendars shown under the field, newest first, 20 at a time with **Show more** at the bottom of the list. Events have their calendar's color; all-day and multi-day events are in the row on top. Clicking an event shows its time, calendar, location and description, with **Edit** and **Delete** for an event in a calendar the user may change. **New event** and **Edit** take a title, start and end or all day, location, description, calendar and **Repeat**: daily, weekly on chosen days, monthly on the same day or the same weekday, or yearly; every so many days, weeks, months or years; ending never, on a date or after a number of times; and skipped dates. A new repeating event is written in the user's time zone, so it stays at the same local time after a change to or from summer time. Another calendar in **Edit** moves the event there; a repeating event moves whole. An edit keeps everything else the event has, such as reminders and attendees from a client. Recurring events are shown with every occurrence. **Edit** and **Delete** on one ask for **This occurrence**, **This and the following** (the series ends there and a new one goes on with the change) or **All occurrences** (a changed time moves every occurrence by as much). A rule a calendar app wrote that the editor cannot show reads "Custom rule (set in another app)" and is kept unless another rule is chosen; occurrences changed on their own that no longer fall on a new rule are removed, and the dialog says so first. If a device changed the event since it was opened, saving says so and offers **Reload**. **New event** opens on an empty spot of the grid: a double-click on a cell of the Month view or of the all-day row opens it for that day, all day; a double-click on a spot of the Day, Week or Workweek grid opens it at that time, snapped to 15 minutes, so a new event starts where the pointer was. In the Day, Week and Workweek views an event the user may change can be dragged to another time or day (in steps of 15 minutes) and its end dragged by its bottom edge; in the all-day row and the Month view an event is dragged to another day and keeps its time of day. With the keyboard, focus the event and use the arrow keys: in the time grid 15 minutes or a day, Shift with up and down to change the end; in the all-day row and the Month view a day, or a week with up and down. Press Enter to save or Escape to cancel. A recurring event then asks which occurrences to change. A drag is refused if a device changed the event since the page was drawn. The portal keeps the view, the day and the hidden calendars for the user.

**Tasks** (`/tasks`): the tasks of every calendar the user has that holds tasks, own and shared, in one list: open tasks first, by due date, then by title, with each task's subtasks indented under it. Filters choose one **List** and **Show completed** (off: completed and cancelled tasks are hidden); the search finds tasks by title, description, location and categories. A task that is past due, in the user's time zone, has its date in red (a due date without a time from the next day). **New task** takes a title, a due date (with **Due at a time**, a date and time), a description and the list. Each task has **Mark complete** (or **Reopen**), **Add subtask** (in the same list), **Edit** and **Delete**; deleting a task with subtasks deletes them too, and the confirmation says how many. Another **List** in **Edit** moves the task there with its subtasks; a subtask moves only with its parent. Subtasks are the ones task apps such as jtx Board show, both ways. **Edit** and **New task** list one level of subtasks, up to 100. A subtask can be marked complete, renamed, given a due date and a description, reordered or deleted, and that is saved with the task, or not at all when the task or a listed subtask was changed on another device. The green check in a subtask's header marks it complete, and **Reopen** in the same place undoes that; **Save** writes it. The check stays off for a recurring subtask. A completed subtask stays in the list. The order is stored in `X-APPLE-SORT-ORDER` only when the list is reordered, or when a subtask is added to a list that already uses that property; jtx Board may keep its own order. **This occurrence** and **This and the following** show the subtasks and do not change them. A recurring task is edited and deleted like a recurring event, after choosing the **Occurrence** (the next one is chosen first); "This and the following" leaves its subtasks with the earlier part. It is completed in a task app. A task repeats from its due date when it has no start date. Tasks of a read-only share can be seen, not changed. A view lists at most 5,000 tasks (open ones with the earliest due date first) and says so; a filter or the search narrows it.

**Notes** (`/notes`): the notes of every calendar the user has that holds notes, own and shared, newest date first, then the notes without a date. A **Calendar** filter chooses one; the search finds notes by title, text and categories. **New note** takes a title, the text, an optional date and the calendar; clicking a note opens it to edit, and **Delete** removes it. Another **Calendar** in the edit moves the note there. A checkbox in the text stays markdown in the note. A note without a date is a note in jtx Board, one with a date a journal entry. Notes of a read-only share open read only. A view lists at most 5,000 notes, the newest, and says so; a filter or the search narrows it. A note with a date can repeat; a recurring note is edited and deleted like a recurring task. An edit keeps everything else the note has, such as categories from jtx Board. The **Text** field has a formatting toolbar: bold, italic, underline, strikethrough, a bulleted and a numbered list, headings 1 to 3, a quote, a horizontal line, a checkbox, a link (`http`, `https` and `mailto` only) and code (inline within a line; a selection of several lines becomes a code block between ```` ``` ```` lines that keeps its indentation), with Ctrl or Cmd + B, I, U and K. A second press removes the mark. The toolbar writes markdown into the text (`**bold**`, `++underline++`, `- [ ] task`), so jtx Board and other clients show those marks; **Preview** shows the note as the portal renders it, and a read-only note opens rendered. HTML in a note is shown as text, and an image mark shows its label, never the picture. Saving without changing the text keeps the note's text exactly as a client wrote it.

**Contacts** (`/contacts`): a sidebar with **New contact** and the address books, and the contacts of the address books that are ticked, by family name, with a search over names, organisations, emails, phone numbers (with or without spaces and dashes) and notes. The list shows each contact on two lines, the display name and the email, with the photo or two initials on the left. The open contact is on the right: the photo or initials, the details, and **Edit**, **Delete** and **Export** at the bottom. **New contact** and **Edit** take the first, last and display name, birthday, organisation and job title, emails, phones and postal addresses each with a type, a photo, a note and (new contact only) the address book; a new contact is saved as vCard 3.0, and an edited one keeps its vCard version. A photo chosen in the form (JPEG, PNG, GIF or WebP, up to 6 MB) is resized to fit 512 by 512 and saved as a JPEG in that version; **Remove photo** takes it off. **Edit** shows the photo at the top, the same size beside **Add photo** or beside **Change photo** and **Remove photo**. **Remove photo** is a button; pressing it again before Save puts the photo back. An edit changes only what was changed in the form and keeps everything else, such as a photo left as it is, custom fields and labels from the phone. **Delete** asks first. **Export** downloads that one contact as a `.vcf` file, the card as stored. Contacts of a read-only share can be seen and exported, not changed. **My address books** has **New address book** (a name and a description; the address is made from the name, as for calendars) and **Shared with me** lists the address books shared with the user, each with a checkbox that shows or hides its contacts. Each address book has a `...` menu: **Edit details**, **Share** and **Delete** (the confirmation says how many contacts go and how many people lose the share) for the user's own; **Rename** (the user's own name and description for it, as a client's rename) and **Leave** for one shared with them. **Share** works as for calendars. **Export VCF** downloads every contact of the address book as one `.vcf` file named after it, with each card as stored (own address books and received shares). **Import VCF** reads a `.vcf` file into an address book the user may change, as Import ICS does for calendars. **Find duplicates**, under **New contact**, lists contacts that look like one person, in every address book the user can open: they share an email (upper and lower case alike), or they share a phone number (the last eight digits, so `+44 20 7946 0958` and `020 7946 0958` match) and a name. A name alone or a phone alone is not enough, and a group of more than 20 is listed without **Merge**. Only the first 20,000 contacts are compared, and the page says so when there are more. **Merge** keeps one card the user can change (the newest by default) and asks, for each field the cards disagree on, whose name, organisation, job title, birthday, note and photo to keep; emails, phones and addresses can come from every card, each value once. Everything else on the kept card stays, such as custom fields and labels from the phone; nothing else is taken from the others. The other cards are then deleted on every device, except a copy in an address book the user cannot change, which stays as it is (its values can still be taken).

**Attachments:** the dialogs of an event, a task, a note and a contact list the item's attachments and take new ones: **Attach files** from the computer, and **Attach from Files** (while Files is on for the user: type to search the user's file home) a copy of a file, so changing or deleting that file later leaves the attachment as it is. A file can be at most 5 MB, and an item can have at most 20 attachments and 10 MB of them together; an item that already has more, from another app, can still be edited, only adding is refused. The files are kept inside the item, base64 encoded, so every app that syncs the item gets them: an event, task or note stores each as an `ATTACH` with the file's name and type (jtx Board shows them; a calendar app that does not show embedded files keeps them), a contact as `X-NEXUSDAV-ATTACHMENT`, which other contacts apps usually keep but do not show. An attachment that is a web address, from another app, is listed as a link and kept. Clicking an attachment downloads it (never opened in the browser), for the owner and the people the calendar or address book is shared with; the trash button beside it removes it when the item is saved, and pressing it again before Save keeps it. This is not RFC 8607 managed attachments (Version 2.x): the files count toward the item's size, not the Files quota.

**Files** (`/files`): the user's file home, the same files a WebDAV client sees. The sidebar has **New**, with **Upload file**, **Upload folder** and **New folder**, the folder tree, **Trash** and **Storage** (how much the user's files take: counted in the background by the queue worker when first shown, on **Refresh** and every week, showing **Counting…** meanwhile; without a worker, or when no worker takes the count within 20 seconds, counted in the page; uploads, copies and deletes are added to the last count right away). With a storage quota, a bar under it shows "1% used of 5 GB" for the files and the Trash together, amber from 90% and red when full; an upload or a copy over the quota first deletes the oldest Trash entries for good, and is refused when that is not enough. The main part has the breadcrumb (Files > …) and the list with name, modified and size, sortable, folders first; clicking a folder's name opens it. Clicking a row selects it and shows its details on the right (type, size, modified) with **View**, **Download** (a folder downloads as a zip; a folder has **Open** instead of **View**) and a **⋯** menu with **Move to…**, **Copy to…**, **Rename** and **Delete** (a folder with everything in it, after a confirmation that counts what is inside; the file or folder goes to the **Trash**, it is not gone yet). A photo shows a thumbnail at the top of the details; clicking it opens **View**. Double-clicking a row opens a folder, or opens a file in **View** when View can show it. **View** shows the file in a dialog with **Download** and **Close**, without changing it: a JPEG, PNG, GIF, WebP or PDF up to 20 MB, an MP4 or WebM video of any size (the browser's player; a codec the browser cannot play shows a message), or a text file such as `.txt`, `.md`, `.json` (indented), `.csv`, `.log`, `.xml`, `.yaml`, `.html` or `.svg` (shown as source) and source code, up to 1 MB, or a Word document (`.docx`, `.docm`) or a spreadsheet (`.xlsx`, `.xlsm`, `.ods`) up to 20 MB. A document shows as pages; a spreadsheet shows its values, one sheet at a time with a tab per sheet, and at most the first 1,000 rows and 100 columns of a sheet. The layout is close to the original but not exact; macros never run, and pictures or links that point outside the file do not load. A larger image, PDF, text file, document or spreadsheet says "This file is too large to show here." and keeps **Download**. **View** is only offered when the file's content matches its extension. The checkbox on each row checks several entries of the open folder, and the one in the header checks them all; with two or more checked, the right side shows **Move to…**, **Copy to…** and **Delete** for all of them, and a drag of a checked row moves them all. An entry that is refused (a lock, a taken name, a folder into itself) stays checked, the others are done, and the notification gives the reason for each. Dragging a row onto a folder in the tree moves it there. **Search files** finds files and folders by name in every folder of the home (every word typed, in any case), with the folder each one is in under its name; it shows at most 500 matches and stops after 3 seconds, and says so when not every match is shown. Clicking a folder in the results opens it and ends the search. A folder is never moved or copied into itself. A copy keeps the original, and a file a client has locked can still be copied; a move into a locked folder is refused. **Upload file** takes one or more files, each up to **Maximum upload size**: they are sent in 8 MB pieces, with a progress bar, **Cancel**, and **Retry** after a lost connection (it goes on where it stopped). Choosing the same file again after a reload continues from the bytes the server kept, when the name, the size and the modified time match. A file with the name of one already in the folder waits for **Replace** or **Skip**. **Upload folder** uploads a folder from the computer with its folders (at most 10,000 files at once, 255 folders deep, or 4,096 bytes of path; an empty folder is not sent by the browser), reusing a folder that is already there. Files and folders dragged from the computer onto the Files page upload into the open folder the same way, without the browser's "Upload N files to this site?" question that **Upload folder** brings in Chrome. A folder download is a zip of at most 10,000 files and folders, without compression, built in `/data/files/.uploads/` and removed once sent, so it needs that much free space. Leaving the page while an upload is on its way asks first. While files are uploading, the queue shows a summary ("12 of 340 files uploaded") with one overall progress bar above a list of at most about ten rows that scrolls, so a large folder does not push the file list out of sight. **Trash** (`/files/trash`) lists what was deleted, from the portal or from a WebDAV client: name, the folder it was in, when it was deleted and its size. **Restore** puts it back where it was (a folder that is gone is made again) under its old name or one you type, and asks for another name when the old one is taken; the dead properties come back, a lock does not. **Delete for good** removes it at once, and anything left is removed after **Keep deleted items for** days (30 by default) by the daily `empty-trash` task. The Storage box and card show how much the Trash holds. A file in the Trash counts against the storage quota until it is removed. Names follow the WebDAV rules, a file a WebDAV client has locked cannot be changed, and every change reaches the user's devices (WebDAV-Push included).

**Sharing files and folders** (released in 2.5.0): while Files and Sharing are both on, the **⋯** menu of a file's or a folder's details on **Files** has **Share**. It lists the people the entry is shared with, changes their access or removes them, and adds people as for a calendar (two or more letters of a name, username or email; at most ten active users are offered). A file is shared read only; a folder read only or read and write. Each person added gets the share notice by email (`template_share`, `kind` file or folder) when outbound email is on. The details show "Shared with N people". The other user finds it under **Shared with me** in the Files sidebar (`/files/shared`): each share with who shared it and the access, **Download** (a folder as a zip) and **Leave** (removes only their share). Clicking a folder opens it, with the breadcrumb; inside a folder shared read and write they also get **New** (upload a file or a folder, new folder), **Rename** and **Delete** on what is inside, but not on the shared folder itself. Their changes are the owner's files: they count toward the owner's quota, a delete goes to the owner's **Trash**, a WebDAV client locking a file blocks them as it blocks the owner, and the owner's devices get WebDAV-Push. A share follows the file or folder when the owner renames or moves it (in the portal, with an agent or a WebDAV client), and goes when it is deleted; a restore from the Trash does not share it again. A share is for the portal only: the sharee's WebDAV clients and AI agents never see it, and the owner's home answers 404 to them as before. While Sharing or Files is off, **Share** and **Shared with me** are hidden and a share's address answers 404; the shares are kept. Deleting either user deletes the share.

**Managing calendars in the portal:** under **My calendars**, **New calendar** takes a name, a color, a description, and whether it also holds tasks and notes (while those are on). Its address is made from the name (for example `work`, or `rabota` for "Работа"; `work-2` when `work` is taken). Each calendar has a `...` menu: **Edit details**, **Share** and **Delete** (the confirmation says how many events, tasks and notes go, and how many people lose the share) for the user's own calendars; **Name and color** (the user's own, as a client's rename) and **Leave** for a calendar shared with them. **Export ICS**, in every calendar's menu, downloads all its events, tasks and notes as one `.ics` file named after the calendar. **Import ICS**, in the menu of a calendar the user may change, reads a `.ics` file of at most 128 MB (an export from another server, for example): an item whose UID is already in the calendar is skipped, or replaced when **Replace** is chosen; items the calendar does not hold (tasks in a calendar without tasks) are left out; an item a client could not upload either, or one without a UID, is refused and listed with the reason, and the others are still imported. A recurring event and its exceptions stay one item. A line of the file longer than 10 MB (a folded line counts unfolded) or an item larger than 16 MB stops the import with that reason. A file of up to 20 MB is imported while the page waits, so the reverse proxy's timeout must allow that path. A larger file is imported by the queue worker: the page shows how many items are in so far, **Cancel** stops it, and leaving the page is fine. The result opens on Calendar or Contacts and in a notification. With the worker stopped, the import waits until the worker runs. **Share** lists the people it is shared with, changes their access or removes them, and adds people: type two or more letters of a name, username or email, and at most ten active users are offered, never the user themself. While Sharing is off, Share and Shared with me are hidden.

**Holiday calendars:** **Add holiday calendar** asks for a country, then a region where the country has them (empty: the whole country), the language of the names (the place's own, English or Russian), and the holiday types (**Official holiday** is on). The name and the language are filled in from the place, and can be changed. The server makes one all-day event per holiday from last year to three years ahead, and the message says how many. Every device shows the calendar read only, the owner's too; it can be shared read only. Its `...` menu has **Edit details** (the same choices; the events follow) and **Refresh** (makes the events again), which report "N added, M changed, K removed" or "Nothing changed". At every start, the web container runs `nexusdav:holidays-refresh`, which moves each holiday calendar forward to three years ahead and remakes those made with an older version of the holiday data; it writes only the events that differ, and a failure is logged without stopping the start. The admin panel's **Calendars** tab marks a holiday calendar with its place, and its Share dialog offers read only.

**Birthday calendar:** **Add birthdays calendar** (shown when the user can open an address book) makes a calendar named "Birthdays" with one all-day yearly event per contact that has a birthday, from the user's own address books, or from the ones ticked (address books shared with the user can be ticked too). The event is "<name>'s birthday"; when the year is known its description says how old the person turns next. A birthday without a year is still a yearly event, and one on February 29 falls on the last day of February. A contact without a UID is skipped. Every device shows the calendar read only, the owner's too; it can be renamed, recoloured, shared read only and deleted. A change to a contact in a ticked address book refreshes the calendar in the background a few seconds later (with the queue worker running); the `...` menu's **Refresh** does it now, and the scheduled task **Refresh birthday calendars** does it every morning, so "Turns N" moves on after each birthday. An address book that is no longer shared with the user stops being read.

**External calendars:** with **External calendars** on (Settings → Services, off by default, `NEXUSDAV_EXTERNAL_CALENDARS`), **Add external calendar** takes the `https` or `webcal` address of an iCalendar (`.ics`) feed published elsewhere (a school, a sports team, another calendar service), a name, a color and how often it is refreshed (every hour, 6 hours, day or week; 6 hours by default). The server fetches the feed before it creates anything; a feed that cannot be fetched or read says why, and nothing is added. It keeps a read-only copy of the feed's events, which the portal shows with a globe mark and every device syncs as a read-only calendar. Its `...` menu has **Edit details** (the name, the color, the address, the interval, and how the last refresh went) and **Refresh** (at most once a minute), which reports "N added, M changed, K removed", "Nothing changed" or "The feed has not changed". The scheduled task **Refresh external calendars** fetches each one when its interval has passed. What the server does:

- Only `https`, and only public addresses: the address and every redirect (at most 5) must resolve to public addresses only, never a private, loopback, link-local or reserved one, whatever **Allow private networks** says. The connection goes to the address that was checked. `http`, and an address with a user name or password in it, are refused.
- A feed larger than 20 MB, one that is not iCalendar, and one with more than 20,000 events are refused. Only events are copied: tasks, notes and reminders (alarms) in the feed are left out, and an event without a start is skipped. An event changed only in its `DTSTAMP` is not rewritten, so clients do not sync it again. The server sends `If-None-Match` and `If-Modified-Since`, so an unchanged feed costs one short answer.
- A fetch that fails keeps the last copy and stores only the reason (shown in **Edit details**); the next try waits the interval, and longer while it keeps failing, up to a day.
- The address is stored encrypted with the app key and never appears in a log line, Diagnostics or the settings file: feed addresses often hold a private token. After a change of the app key the refresh fails with "The address can no longer be read"; enter it again in **Edit details**.
- It can be renamed, recoloured, shared read only and deleted, and can have a calendar link. Deleting it removes the copy and leaves the feed as it is. Turning **External calendars** off stops new calendars and every refresh; the copies stay. The admin panel's **Calendars** tab marks one with "External calendar".

**Trash for events, tasks, notes and contacts:** an event, task, note or contact deleted from one of the user's own calendars or address books, in the portal, by a client (a DAV `DELETE`) or by someone it is shared with, is kept in the owner's **Trash** for **Keep deleted items for** days (30 by default). Calendar, Tasks, Notes and Contacts each have a **Trash** link in the sidebar (`/calendar/trash`, `/tasks/trash`, `/notes/trash`, `/contacts/trash`) that lists that kind: the name, its calendar or address book, and when it was deleted. **Restore** puts it back as it was, as a new item that every device syncs and is told about by push; it is refused, and stays in the Trash, when another item of that calendar or address book has its UID, when the user can no longer change it, or when it no longer holds that kind (tasks turned off). **Delete for good** removes it. A recurring event is one item, with all its occurrences. Deleting a whole calendar or address book takes its trash with it. Moving an item to another calendar, and the refresh of a holiday or birthday calendar, keep nothing. Items in a read-only share cannot be deleted, so they never reach the Trash. The daily **Empty the trash** task removes what is older than the setting.

**Calendar links:** with **Calendar links** on (Settings → Services, off by default, `NEXUSDAV_CALENDAR_LINKS`), the `...` menu of a calendar the user owns has **Calendar link**. **Create link** makes a secret address, `https://dav.example.com/ical/<48 random characters>.ics`, and shows it with its `webcal://` form, both with a copy button, and when it was last used. Any calendar app (Google Calendar, Outlook, Apple Calendar, Thunderbird) can subscribe to it without a password and sees the calendar's events, read only, updated when the app polls (the feed suggests every hour). Tasks, notes and reminders (alarms) are not in it; attendees and descriptions are, so share the link only where the events may be seen. **New link** replaces the address, and apps that use the old one stop updating; **Turn off link** removes it. One calendar has at most one link. The link answers 404 when it is turned off, while the setting is off, while the owner is deactivated, and after the calendar is deleted; holiday and birthday calendars can have one too. Unknown addresses count against the client's address like failed sign-ins, so guessing is throttled (429). The response carries an `ETag` (a poll without a change gets 304), `Cache-Control: private, max-age=300` and `X-Robots-Tag: noindex`, and the token never appears in the log. The token is stored hashed, and encrypted with the app key so the dialog can show it again; after a change of the app key the dialog asks for a new link.

The portal shows times in the user's time zone, with the server's time format and week start (Configuration). A signed-in user who is not an admin and opens `/admin` sees **Access denied** with a link back to the portal, and stays signed in.

- **The main password** now signs in to the portal (and, for admins, to the admin panel). It still never works on `/dav/`: devices keep using app passwords. A user without a password, or a disabled user, cannot sign in; the user's page in the admin panel shows **Portal sign-in**. Disabling a user, or taking away admin rights, also signs out every session of that user, so enabling or promoting the account again needs a new sign-in.
- **One sign-in for both:** an admin signed in to the portal is signed in to `/admin` too (the user menus link to each other), and signing out of one signs out of both.
- **Two idle lifetimes:** the admin panel uses **Session lifetime**, the portal **Portal session lifetime**. Each counts its own inactivity; when either runs out, the user is signed out of both. The session cookie lasts for the longer of the two.
- **Failed portal sign-ins** have the same limits as the admin panel and DAV. The per-address counter is shared by all three; the per-account counter is separate for each, so too many wrong portal passwords do not lock the account out of the admin panel. They are on Diagnostics with the source **User portal** (reasons: unknown user, bad password, user disabled, no password). Portal sign-ins are logged at **Portal log level**, with the username only.

**Admin panel messages:** success and info messages close by themselves after **Close messages after** seconds. `0` keeps them until you close them. Errors and warnings always stay until closed, and so does the one-time app password secret.

What the service switches do:

- **CalDAV or CardDAV off:** paths under `/dav/calendars/` or `/dav/addressbooks/` answer 403 with "CalDAV is turned off on this server." (or CardDAV). Discovery no longer offers the home. Stored data is kept and comes back when the service is turned on.
- **Tasks or Notes off:** calendars stop listing `VTODO` or `VJOURNAL` as supported, so no task or note can be created or changed. Existing ones stay readable and can be deleted.
- **Sharing off:** a calendar or address book shared with a user is no longer listed in that user's home, and its path answers 404. The shares are kept and come back when sharing is turned on. The owner's calendar does not change.
- **Shared address books and clients:** DAVx5 and Thunderbird cannot delete a shared address book. DAVx5 can only switch syncing off for it, and removing it in Thunderbird only removes it on the device. A sharee stops a share on the device, and an admin removes it in the panel. Thunderbird keeps its own Read-only flag for a book when the access changes: untick it in the address book's properties and restart. A sharee with read and write changes the owner's contacts for everyone.

**Language.** The admin panel ships in English and Russian. Each admin chooses a language under **Language** in the user menu; the item shows the language in use, and "Server default (…)" when it is not the admin's own choice. **Server default** clears the choice and follows the Configuration setting. A language chosen in the user menu always wins over the Configuration setting, so changing the server default does not change an admin who chose their own (Configuration says so when you save). The login page always uses the server default. A value of `NEXUSDAV_LOCALE` that is not a shipped language falls back to English. Only the panel is translated: DAV responses, `/health`, the container log and the reasons stored for Diagnostics stay in English, so log searches keep working; the Diagnostics page shows those reasons in the admin's language. To add a language, see [CONTRIBUTING.md](../CONTRIBUTING.md#translations).

The server time zone applies to users without their own time zone, becomes the `calendar-timezone` of new calendars (the owner's own zone wins when set), is the zone the panel shows times in, and the zone of the times in the log lines of the app and the worker (stored times stay in UTC). Turning on secure cookies is refused unless the panel is open over HTTPS, so an admin cannot sign themselves out by accident.

### Resetting the admin password

Run the reset command on the server. Shell access to the container is the proof of ownership; nothing is exposed on the web.

```bash
# Use compose.postgres.yaml or compose.sqlite.yaml, matching how the stack was started.
docker compose -f compose.yaml -f compose.postgres.yaml exec -u nexusdav nexusdav php artisan nexusdav:reset-admin-password --email=admin@example.com
```

Run artisan commands as `-u nexusdav`. Without it they run as root and can leave root-owned files that the server cannot write.

The command asks for the new password twice (input hidden, at least 12 characters). Options:

| Option | Effect |
|---|---|
| `--email=` | The admin account to reset. May be left out when there is only one admin. A non-admin email is refused. |
| `--generate` | Generate a 24-character password and print it once, instead of asking. Use it for `--no-interaction` runs. |
| `--revoke-app-passwords` | Also revoke every app password of that admin. Without it, an interactive run asks; a non-interactive run keeps them. |
| `--clear-two-factor` | Also turn off the admin's [two-factor sign-in](#two-factor-sign-in), for when the authenticator app and the recovery codes are lost. Without it, two-factor stays on and the command says so. |

The reset signs out the admin's existing sessions: their rows are removed from the session table, and any other session ends on its next request because the password changed. The reset is logged with the username and the counts of ended sessions and revoked app passwords, never with the password. A command run with `docker compose exec` writes that log line to its own output, not to `docker compose logs`, so keep the output if you need a record. If the admin account is disabled, the command says so; enable it from another admin account. The command sends no email, and works with email off.

A web-based reset triggered by an environment variable is deliberately not used: anyone who reaches the page first after a restart could set the admin password. With [email](#email) on, **Forgot password?** on the sign-in page sends a link to the account's own address instead.

### Danger Zone: Reset to Default

The last section of **Configuration** returns the server to a fresh install (1.6.0). It deletes every other user, all calendars, address books, contacts, events, tasks, notes and files, every app password (yours too), shares, push subscriptions and keys, diagnostics, saved settings, queued jobs and your other sessions. It keeps your account and password, the settings from the environment, `APP_KEY` and the container log. You get a new default calendar and address book, like a new user, and stay signed in. Nothing of it can be undone: take a backup first (see [Backup, restore and upgrade](#backup-restore-and-upgrade)).

1. **Reset to Default** shows what would be deleted, with today's numbers, and what is kept. **Export settings first** downloads the settings file.
2. **Continue** asks for the server's name from `APP_URL` (for example `dav.example.com`) and your password. **Reset** stays disabled until the name matches. A wrong password is refused and logged as a warning; after 5 wrong passwords in a minute, wait a minute. These are the sign-in rate limits, so changed limits apply here too; wrong passwords also count toward the limit per address, and a try over the limit is on Diagnostics.
3. While the reset runs (usually seconds; longer with many files), every request answers **503** with `Retry-After`, `/health` excepted, and the queue worker takes no job. Requests that had already started, such as a long upload, are waited for (up to 30 seconds) before anything is deleted. If they are still running then, the reset stops, nothing is deleted, and the page says to try again in a minute. Clients retry and then get **401**: set them up again with a new app password. The log gets a `WARNING Factory reset` line with the numbers.

Every admin can run it. It is refused if another admin demoted or disabled you meanwhile, so it can never remove the last active admin. If it fails, nothing is deleted and the files are put back. A reset that is cut off (the container stopped) leaves the server closed for at most 15 minutes; delete `/data/.nexusdav-resetting` to open it sooner.

### Authentication

- Main user passwords: **Argon2id**
- **App passwords / personal access tokens** (for DAVx5, Thunderbird and other clients), available from Version 1. Each one opens **Calendars**, **Contacts** and **Files**, or only the ones ticked when it was generated (tasks and notes are part of calendars). The choice is fixed: to change it, revoke the password and generate another. A password from before this choice existed opens all three. Both lists of app passwords show the choice in **Scopes**. Give each device its own and revoke it when the device is lost. A request outside the password's choice answers 403 "This app password cannot access files." (or calendars, or contacts), and discovery does not offer that home
- **Read-only app passwords:** an app password is generated with **Full access** or **Read only**, fixed like its scopes. A read-only one reads, syncs and registers for WebDAV-Push (and removes its own push registration); every other write, and `LOCK`, answers 403 "This app password can only read.". Older passwords have full access. Both lists of app passwords show it in **Access**
- **Agent tokens** for [AI agents](#ai-agents) are app passwords of their own kind: they work only on `/mcp`, never on `/dav/`, and an app password never works on `/mcp`. Each one is refused where it does not belong with the usual 401, and Diagnostics records the reason (**AI agent token used** or **app password used**)
- **Rate limiting and brute-force protection** on the login form and the DAV endpoints, available from Version 1. Failures are counted per address and username, and per address across usernames (see the [troubleshooting row](#troubleshooting)). The sign-in of the admin panel and the portal also stops after 30 wrong passwords or two-factor codes for one account in an hour, from any number of addresses (**Failed sign-ins per account per hour**); the account's devices keep working on DAV with their app passwords. **Forgot password?** and the page its link opens are limited per address and email like a sign-in, and a refused request is on Diagnostics.
- **Two-factor sign-in** with an authenticator app, optional per user (see below)
- **Passkeys** for the panel and the portal, optional per user (released in 2.5.0; see [Passkeys](#passkeys))

### Two-factor sign-in

Each user can turn on a 6-digit code from an authenticator app (Aegis, Google Authenticator, Microsoft Authenticator, 1Password, any app for RFC 6238 codes) after the password. It is off until the user turns it on, and it covers the panel and the portal only: an app password on `/dav/` never asks for a code, so calendar, contacts and files clients keep syncing as before.

- **Where:** the portal's **Account** page, and **Sign-in security** in the admin panel's user menu (called **Two-factor sign-in** before passkeys). The section shows On or Off and how many recovery codes are left.
- **Set up:** your password, then scan the QR code (or type the secret shown under it), then enter a current code from the app. Nothing is stored until that code matches. Eight recovery codes are shown once: copy or download them and keep them apart from the phone. Turning it on signs out your other sessions (with the database session driver); this one stays.
- **Sign in:** the password first, then the code on the same page, or **Use a recovery code**. A code is accepted once, within 30 seconds either side of the server's time. Each recovery code works once. One sign-in covers both the portal and the admin panel, as without two-factor.
- **The clock:** codes depend on the server's time. Keep the host in sync with NTP (a container uses the host's clock); a clock more than about a minute off refuses every code.
- **Wrong codes** count like wrong passwords: five in a minute lock the account's sign-in for a minute, and each one is on Diagnostics with the reason **bad code** (never the code).
- **New recovery codes** need your password and a current code; the old ones stop working. **Turn off** needs your password and a current code or a recovery code.
- **Lost phone and recovery codes:** an admin opens the user's page and uses **Turn off two-factor**, with the admin's own password. Diagnostics → **Account changes** records who did it, for whom and when, and the log gets a warning line. An admin cannot turn off their own from that page; for a locked-out admin, run [`nexusdav:reset-admin-password --clear-two-factor`](#resetting-the-admin-password) from the container shell.
- A password change, a password-reset link and a factory reset do not turn it off.
- The secret is stored encrypted with `APP_KEY`, the recovery codes hashed. If the secret cannot be read (the key was changed by hand), the sign-in is refused with the usual message and the log names the account; turn it off as above.

### Passkeys

Released in 2.5.0. A passkey signs in to the admin panel and the portal with the fingerprint, face or device PIN of a phone, a computer, a security key or a password manager, instead of the password. Like two-factor sign-in it covers the panel and the portal only: DAV clients keep their app passwords.

- **Where:** the **Passkeys** section on the portal's **Account** page and on **Sign-in security** in the admin panel's user menu. It lists each passkey with its name, when it was added and when it was last used, with **Rename** and **Delete**.
- **Add:** **Add a passkey**, a name (for example "Phone") and your current password, then the browser asks where to keep it. A user can have 20. Deleting one here stops it signing in; remove it from the device or password manager as well.
- **Sign in:** **Sign in with a passkey** under the sign-in form, then pick the passkey. There is no username to type and no two-factor code: the device checks the fingerprint, face or PIN itself (user verification is required). The account must still be allowed on that panel: a passkey of a user who is not an admin does not open the admin panel, and a disabled user is refused.
- **Only at `APP_URL`:** a passkey belongs to the host name of `APP_URL` (for example `dav.example.com`), and the browser uses it only on a secure page at that address, `https` or `http://localhost`. At another address (an IP address, a second host name) the button is not shown and the Passkeys section says where passkeys work. Changing the host name of `APP_URL` makes every passkey stop working; add them again.
- **Refused passkeys** count like wrong passwords for the address and show on Diagnostics with the reason **passkey not accepted** (and the account, when the passkey is known). Attempts are limited per address like sign-ins.
- **Lost device:** an admin opens the user's page and uses **Remove passkeys**, with the admin's own password; Diagnostics → **Account changes** records it. A user can also delete a passkey after signing in with the password. A password change and a password-reset link do not remove passkeys. A factory reset removes every user, so only the admin's passkeys stay.
- Only the public key is stored, never a secret: a copy of the database cannot sign in.

### AI agents

With **AI agents** on (Settings → Services, off by default, `NEXUSDAV_AI_AGENTS`), an AI assistant that speaks MCP (Model Context Protocol), such as Claude Desktop or an agent in an editor, can work with a user's calendars, tasks, notes, contacts and files.

- **Agent tokens:** the portal's user menu has **AI agents**, where a user creates a token (with the current password): a name, an optional expiry date, **Full access** or **Read only**, and the scopes (calendars, contacts, files), fixed like an app password's. The token is shown once, with the address and a configuration snippet for an MCP client; it is stored hashed. The list shows when each token was last used, when it expires, and **Revoke**. Agent tokens count toward the 100 app passwords in use. An admin sees them on the user's page and on Diagnostics, marked **AI agent**.
- **The endpoint:** `https://dav.example.com/mcp`, MCP over Streamable HTTP without streams: one JSON answer per `POST`, no sessions (protocol versions `2025-06-18`, `2025-03-26` and `2024-11-05`). The token goes in `Authorization: Bearer <token>`. While the setting is off the address answers 404. Other methods answer 405, a browser page from another site (an `Origin` that is not `APP_URL`'s) 403, a missing or wrong token 401 with `WWW-Authenticate: Bearer realm="NexusDAV"`. Wrong tokens count like wrong passwords (429 with `Retry-After` once too many) and are on Diagnostics with the source **AI agent**; a deactivated user's tokens stop working.
- **The tools:** `list_calendars`, `list_events`, `search_events`, `get_event`, `create_event`, `update_event`, `delete_event`; `list_tasks`, `get_task`, `create_task`, `update_task`, `delete_task`; `list_notes`, `get_note`, `create_note`, `update_note`, `delete_note`; `list_address_books`, `search_contacts`, `get_contact`, `create_contact`, `update_contact`, `delete_contact`; `list_files`, `search_files`, `read_file` (up to 1 MB; a file that is not UTF-8 text comes back in base64), `write_file` (up to 10 MB), `create_folder`, `move_file`, `delete_file`. An agent sees only the tools its token's scopes and access allow and the services that are on; a read-only token gets no tool that changes anything.
- **What an agent can reach** is what the user can reach in the portal: their own calendars, address books and files, and what is shared with them, with the share's access. A change goes through the same code as a portal change, so every device syncs it and is told by push, and a deleted item goes to the owner's Trash. Times without an offset are in the user's time zone.
- **Logs:** each tool call is logged at **Portal log level** with the username and the tool's name only, never its arguments or results.

### Database

- **Primary (recommended for production)**: PostgreSQL, via `compose.postgres.yaml`
- **Also supported**: SQLite (for simple deployments and development), via `compose.sqlite.yaml`

**Choose before the first start.** Switching between SQLite and PostgreSQL after install is not supported in Version 1. To move servers, export your data (ICS / VCF export is planned for Version 2) and import it into a fresh install.

SQLite runs in WAL mode with a busy timeout of 5 seconds, so a DAV write and the admin panel can use the same file. WAL needs a local filesystem. Keep the SQLite file on a local disk. Do not put it on an NFS or SMB share. A TrueNAS dataset that is local to the host is fine. A dataset that is mounted from another machine over the network is not.

### Email

Outbound email (Version 2.x) goes to one external SMTP account, which delivers it. NexusDAV runs no mail server, does not deliver to the recipient's own server, and does not receive email. Email is off by default; with it off, nothing is queued or sent and everything else works as before.

- **Set it up** on the **Email** page, tab **Delivery** (in earlier versions, the **Email** section of **Configuration**): **Outbound email**, the **SMTP server**, **Port**, **Encryption** (**STARTTLS**, usually port 587, requires STARTTLS; **TLS**, usually port 465, is TLS from the start; **None** is plain, without STARTTLS, and sends the password unencrypted; with **None**, a password and a server other than this machine, a warning under **Password** says so), **Username** (empty: no sign-in), **Password**, **From address** and **From name**. Each field can be set by its environment variable instead ([Settings in the admin panel](#settings-in-the-admin-panel)), and is then locked.
- **The password** is stored encrypted with `APP_KEY`, like the WebDAV-Push keys, is never shown again (leave the field empty to keep it), is not in the settings file, and is never logged. A password set by `NEXUSDAV_SMTP_PASSWORD` is not stored in the database. After a change of `APP_KEY`, enter it again.
- **Send a test message** (under the fields) uses the saved settings and sends one message to your own address at once. It reports success, or that it could not connect, the sign-in was refused or the address was refused; it shows no host or server answer, and the log gets the error's class only.
- **Sending:** every other mail is a job for the [queue worker](#queue-worker-optional), so a page or a DAV request never waits for SMTP, and a mail that fails never undoes the change it is about. A failure is tried again after 1, 5, 15 and 60 minutes, then kept as a failed job. The mailer is built from the settings when each mail is sent, so a change applies to the next mail with no restart. A log line of a mail has its type and the recipient's domain, never the address or the text. `GET /health` does not check SMTP, so a mail server that is down never restarts the container.
- **Watching it:** the Dashboard's **Server status** has an **Email** entry: **Off**, or **OK** with when the last mail went out (or "No message sent yet"). **Check** under it opens the connection and signs in (waiting at most 5 seconds) and sends nothing; when that fails the entry shows **Unavailable** with "Could not connect." or "The sign-in was refused." **Diagnostics → Mail** lists the newest 100 mails that are waiting, waiting to try again, failed, or not sent because email was off, each with its type, the recipient's domain and the time, never the address, the subject or the text. A failed one has **Retry** (back on the queue, with its tries reset) and **Delete**. **Needs attention** on the Dashboard counts failed mail.

**Account notices** (Version 2.x) go to the account's own address, in the user's language:

- **Password links.** **Forgot password?** on the sign-in page of the portal and of the admin panel asks for the email address and sends a link that sets a new password (at least 12 characters). The page answers the same way whether or not the address has an account. A link works once and for 60 minutes; a second request within a minute sends nothing new. The token is stored hashed (`password_reset_tokens`); a new email address or a new password voids a link sent before. Setting the password signs out every panel session of the account; app passwords keep working. A signed-in user has **Email me a password link** on the portal's **Account** page, for when they forget the current one. With email off, the page says email is not set up, and an admin's password is reset with the [shell command](#resetting-the-admin-password). The admin panel's link is for active admins; the portal's for every active user while the portal is on.
- **New users.** **Create user** with the password left empty can tick **Email a sign-in link** (shown while the portal is on, disabled while email is off): the new user gets a link to choose a password in the portal. Admins still need a password when they are created.
- **Sign-in notices** (`NEXUSDAV_MAIL_LOGIN`, off by default, on the Email page's **Notices** tab): one mail at each sign-in to the admin panel or the portal, with the time and the panel. DAV requests send none.
- **Lockout notices** (`NEXUSDAV_MAIL_LOCKOUT`, off by default, on the **Notices** tab): one mail when too many wrong passwords block sign-ins to an account (DAV, the portal or the admin panel), however many tries the block then refuses. A name that is not an account gets no mail, and the answer to the client is the same.
- At most 10 account mails reach one user in an hour; the others are not sent, and the log counts them.

**Share notices** (Version 2.x): when a calendar or an address book is shared with a user, from the portal or from the admin panel, that user gets one email in their language: who owns it, its name, and whether the access is read only or read and write. Changing the access or removing the share sends nothing; sharing again after a removal sends a new notice. A disabled user gets none. The share is saved first, so email off or a mail that fails never undoes it; with email off, the message after sharing says "No email was sent: outbound email is off." At most 50 share notices an hour go out for one owner's collections; the others are counted in the log.

**Invitations** (Version 2.x): when you save an event you organize (its `ORGANIZER` is your account's email address) from a client or the portal, the server emails an iCalendar invitation to each attendee who is not a user of this server. The mail has a short text in your language and the invitation as a `text/calendar` part (iTIP `REQUEST`, or `CANCEL`), which calendar apps and webmail offer to add and answer; **Reply-To** is your address, so answers come back to you and not to the server, which does not read them.

- **Who gets one:** attendees with a `mailto:` address that is not the email of any account here (a disabled account counts as an account). Users of this server, you, and attendees marked `SCHEDULE-AGENT=CLIENT` or `NONE` (a client that sends invitations itself) get none.
- **When:** a new event; a change of the time, the repeat rule or its exceptions, the title, the place or the description (everyone again, as an update); an added attendee (only the new one); a removed attendee, a deleted event or `STATUS:CANCELLED` (a cancellation). A change of color, categories, alarms or answers sends nothing. Moving an event to another of your calendars, importing a file, events that are over and events organized by someone else send nothing. Deleting a whole calendar sends no cancellations.
- **Only your own events:** the organizer must be an active user who has the calendar, as its owner or through a share.
- The event is saved exactly as the client sent it; alarms are left out of the mailed copy. Clients that send their own invitations by email, such as Thunderbird, can make attendees get two; such a client should mark its attendees `SCHEDULE-AGENT=CLIENT`.
- **Email off:** the event is still saved; the portal says "Invitations were not sent: outbound email is off.", and Diagnostics keeps one row an hour per user with the number of invitations not sent, without addresses or titles. At most 50 invitations an hour go out per user; the others are counted in the log.

**Reminders** (Version 2.x): an event alarm of the email kind (`ACTION:EMAIL`, set in a client that offers "email" as the alarm type) is mailed to the calendar's owner at the alarm's time, in the owner's language and time zone: the title as the subject, the time, the place and the description. Only the owner gets it, never the alarm's own recipients, attendees or users the calendar is shared with. Pop-up and sound alarms stay on the devices and send no mail; tasks get no email reminders.

- **Needs the [queue worker](#queue-worker-optional):** each reminder is a job that waits for its time. One that the worker runs more than 15 minutes late (the worker was stopped) is skipped, and the log says so.
- **Repeating events:** only the next reminder is queued; sending it queues the following one. Changing the event or its alarms replaces the queued reminders; deleting it or its calendar drops them.
- **Email off:** nothing is sent, and Diagnostics keeps one row an hour per user with the number of reminders not sent. At most 50 reminders an hour go out per user; the others are counted in the log.
- The event is never changed. The Dashboard's jobs waiting count only jobs that are due, so reminders waiting for their time are not a backlog.

**Contacts, tasks and notes by email** (Version 2.x): **Send by email** (the envelope button of a contact, a task or a note in the portal, shown while email is on) sends the item to one address, with an optional message of up to 2000 characters. The mail is in the sender's language: a line naming the sender and the item, the message, and the item as stored, attached as a `.vcf` (vCard) or `.ics` (iCalendar) file the recipient opens in their app. **Reply-To** is the sender's email. Anything the user can read can be sent, including items of a collection shared with them read only; a task goes without its subtasks, and a repeating task or note with all its occurrences. An item over 10 MB (large attachments) is refused. At most 20 such mails an hour go out per user; the others are refused with a message and counted in the log, which names the recipient's domain only.

**Reports** (Version 2.x), sent by two [scheduled tasks](#scheduled-tasks). With email off, nothing is sent and the run's history says "Not sent: outbound email is off."

- **Admin summary** (`admin-report`, daily at 07:00): each active admin gets counts only, in their language: new users and failed sign-ins in the last 24 hours, the failed jobs now, and whether free space is low. It names no user, item or address.
- **Daily agenda** (`agenda-mail`, daily at 06:30, off for every user until they turn it on): **Daily agenda by email** on the portal's **Account** page. The user gets their events of the next seven days, from the calendars they show in the portal (their own and those shared with them), and their overdue tasks, in their language and time zone. A day with neither sends nothing. While the portal is off, no agenda is sent, since the switch is on the portal.

Replies to emailed invitations are not read or processed. People who have an account respond through on-server CalDAV scheduling (Version 2).

#### Email templates

Every mail above has a built-in plain text in the recipient's language. An admin can replace the text of one kind of mail with a Markdown template, on the Email page's **Templates** tab. A mail with no template keeps the built-in text.

Ready-made templates for every name, in English and Russian, are in the repository under `examples/email-templates/en/` and `examples/email-templates/ru/`. Each file is named after its template, for example `template_password_reset.md`. Upload one, choose the same name and its language, and change the wording as you like.

- **Upload template:** choose the **Name** (which mail it replaces), the **Language** (**Any**, or one language of the server) and a `.md` or `.txt` file, UTF-8, at most 32 KB. A template with the same name and language is replaced. The file name does not matter.
- **Which template a mail uses:** the one in the recipient's language, then the one for **Any**, then the built-in text. With only an **Any** template and a Russian one, an English recipient gets the **Any** one.
- **The mail:** the text part is the Markdown with the values filled in; the HTML part is the same Markdown rendered as for notes, plus tables since 2.2.5 (headings, lists, bold, tables in the `| a | b |` form, links to `http`, `https` and `mailto`; HTML in the template is shown as text, and an image is its label, so nothing is loaded). An invitation keeps its calendar part. A template cannot change the recipient, the From address, the reply-to address or any header but the subject.
- **Subject:** an optional first line `Subject: …` replaces the built-in subject. It is one line, at most 200 characters after filling; without it the built-in subject is used.
- **Placeholders:** `{{name}}` inserts a value as text: a value never adds markup, and in a one-line value a line break becomes a space. `{{#list}}…{{/list}}` repeats its inside for each item of the list; a section whose inside uses none of the item's values (a heading) is shown once when the list has items, and left out when it is empty. `{{^list}}…{{/list}}` is shown only when the list is empty. Sections cannot be nested.
- **Refused on upload,** with the reason: `{{{` and `{{&`, a placeholder the mail does not have, a section that is not closed, a file over 32 KB or not UTF-8. A password or new-account template must contain `{{url}}` in its body, since that link is the point of the mail.
- **Preview** fills the template with sample values and shows the subject, the text and the HTML; it sends nothing. **Send test** queues one message with the sample values to your own address, at most five an hour. **Download** gives the saved file back; **Remove** deletes it, and the next mail of that kind uses the built-in text again.
- Templates are in the [settings file](#backup-restore-and-upgrade) and in database backups. The log and Diagnostics never show a template or a body.

| Name | Mail | Placeholders |
|---|---|---|
| `template_admin_summary` | Daily server summary | `new_users`, `failed_signins`, `failed_jobs`, `disk` (OK, low or unavailable), `hours` |
| `template_daily_agendas` | Daily agenda | `name` (the recipient's display name); list `events` with `day`, `time`, `title`; list `tasks` with `title`, `due` |
| `template_share` | Share notice | `owner`, `name`, `kind` (calendar, address book, file or folder), `access` (read only, or read and write) |
| `template_invitation` | Invitation | `kind` (new, update or cancel), `title`, `when`, `where`, `description`, `organizer` |
| `template_reminder` | Reminder | `title`, `when`, `where`, `description` |
| `template_sign_in` | Sign-in notice | `username`, `panel` (admin panel or user portal), `time`, `zone` |
| `template_lockout` | Lockout notice | `username`, `minutes` |
| `template_password_reset` | Password reset | `username`, `minutes`, `url` (required) |
| `template_new_account` | New account | `username`, `minutes`, `url` (required) |

The words in `disk`, `kind`, `access` and `panel` are in the recipient's language. `description` keeps its line breaks.

An agenda template, for example:

```markdown
Subject: Your agenda, {{name}}
{{#events}}
## Events
{{/events}}
{{#events}}
- {{day}}, {{time}}: {{title}}
{{/events}}
{{#tasks}}
## Overdue tasks
{{/tasks}}
{{#tasks}}
- {{title}} ({{due}})
{{/tasks}}
```

## Reverse proxy and `.well-known`

In production NexusDAV is expected to run behind a reverse proxy (Caddy, nginx, Traefik) that terminates HTTPS. Two things matter:

1. **Service discovery.** The application serves `/.well-known/caldav` and `/.well-known/carddav` and redirects them to `/dav/`. Clients such as Apple Calendar / Contacts, Thunderbird and DAVx5 can then use the domain (or the root URL) instead of a full collection path. The proxy must forward those two paths to the app. Some proxies swallow unknown paths and never do. For those, configure the fallback redirects below in the proxy itself.
2. **A DAV-aware proxy.** The proxy must pass through all HTTP methods used by DAV (`PROPFIND`, `PROPPATCH`, `REPORT`, `MKCOL`, `MKCALENDAR`, `COPY`, `MOVE`, `LOCK`, `UNLOCK`) and the `Authorization` header, forward the `Host` and `X-Forwarded-Proto` headers, and allow request bodies up to 128 MB (vCards with photos, events with attachments), or up to Maximum upload size for Files (see [Large file uploads](#large-file-uploads-files)). `APP_URL` must match the public HTTPS address. Only the loopback is trusted by default, so set `TRUSTED_PROXIES` to the address the app sees the proxy at (see [Environment variables](#environment-variables) and below).

Serve only the host name in `APP_URL` and refuse other names in a default server, as the [nginx example](proxy/nginx.conf) does. Links in emails use `APP_URL` in any case.

When `APP_URL` is `https`, the admin panel and the portal send `Strict-Transport-Security: max-age=31536000` (without `includeSubDomains`, so other services on the domain are not affected): a browser that has seen it uses only HTTPS for this host for a year. The proxy does not need to add it.

The DAV root is `/dav/`. It is fixed once chosen, because clients store full URLs.

**Ready-to-use configurations** are in [docs/proxy](proxy/). Each one forwards everything to the app, adds the `.well-known` fallback redirects, and allows 128 MB bodies. They were tested in front of the image over HTTPS with test certificates: discovery, `PROPFIND` with an app password, `MKCALENDAR`, `REPORT`, `DELETE`, a 5 MB vCard, `https` links in the admin panel, and the client address (not the proxy's) in the log.

| Proxy | Files | How to use |
|---|---|---|
| Caddy | [Caddyfile](proxy/Caddyfile), [compose.caddy.yaml](proxy/compose.caddy.yaml) | Copy both next to `compose.yaml`, set the host name in `Caddyfile`, and add `-f compose.caddy.yaml` last. Caddy gets the certificate itself; ports 80 and 443 must reach the machine. |
| nginx | [nginx.conf](proxy/nginx.conf) | A server block for nginx on the host (upstream `127.0.0.1:8080`) or in a container on the app's network (upstream `nexusdav:8080`). Set the host name and certificate paths. nginx 1.25.1 or newer. |
| Traefik | [compose.traefik.yaml](proxy/compose.traefik.yaml) | Labels for an existing Traefik v3 that watches Docker. Copy it next to `compose.yaml`, set the host name, and match the entrypoint, certificate resolver and network names to your Traefik. Add `-f compose.traefik.yaml` last. |

The Caddy and Traefik files stop publishing port 8080, so only the proxy reaches the app. With nginx on the host, publish the app on the loopback only (`127.0.0.1:8080:8080`).

**`TRUSTED_PROXIES` for each setup.** The Caddy file puts Caddy and the app on a network of their own with a fixed subnet and trusts that subnet. The Traefik file needs `TRUSTED_PROXIES` in `.env`: the subnet of the `proxy` network, from `docker network inspect proxy --format '{{range .IPAM.Config}}{{.Subnet}}{{end}}'`; every container on that network is then trusted. A proxy on the Docker host (nginx, or Caddy outside Docker) reaches the app through Docker, so the app sees the gateway of its Docker network, not `127.0.0.1`: `docker inspect nexusdav --format '{{range .NetworkSettings.Networks}}{{.Gateway}}{{end}}'` prints it. The gateway can change when the network is created again (`docker compose down`); the log notice then names the new address. A proxy on another machine: its address.

The fallbacks look like this. Traefik answers `301` to `GET` and `308` to other methods; both send the client to `/dav/`.

```nginx
location = /.well-known/caldav  { return 301 https://$host/dav/; }
location = /.well-known/carddav { return 301 https://$host/dav/; }
```

```caddy
redir /.well-known/caldav https://{host}/dav/ 301
redir /.well-known/carddav https://{host}/dav/ 301
```

Every answer from the app carries an `X-Request-Id` header. A proxy can add it to its own access log (the nginx file shows how), so a proxy line can be matched with the app's log line.

### Large file uploads (Files)

An upload to Files is streamed to disk, so its size is limited by **Maximum upload size**, not by memory. The setting goes up to 102400 MB (100 GB); it is 128 MB by default. Uploads up to 1 GB have been tested; try one file of the size you need before relying on it. Everything between the client and the app must allow the same size:

1. **Maximum upload size** on **Settings → Files** (or `NEXUSDAV_FILES_MAX_UPLOAD_MB`): at least the largest file, for example `51200` for 50 GB. A larger upload gets 413 and leaves nothing behind.
2. **The reverse proxy.** It is the usual reason a large upload fails.
   - **nginx and Nginx Proxy Manager:** `client_max_body_size 0;` (no limit) or a size above the largest file, and `proxy_request_buffering off;`, or nginx first writes the whole upload to its own disk. Raise `proxy_read_timeout` and `proxy_send_timeout` for slow links. In Nginx Proxy Manager, put these lines in the host's **Advanced** tab.
   - **Caddy:** `max_size` in the `request_body` block at least the largest file.
   - **Traefik v3:** no body limit, but the entrypoint's `respondingTimeouts.readTimeout` is 60 seconds by default and cuts a long upload off. Raise it, or set it to `0`, in Traefik's static configuration (for example `--entryPoints.websecure.transport.respondingTimeouts.readTimeout=0`).
   - **Cloudflare** (proxy or tunnel): a request body is limited to 100 MB on the Free and Pro plans, so larger files cannot pass through it with a WebDAV client. The portal's **Upload file** sends 8 MB pieces and is not affected. Reach the server another way for WebDAV, for example over a VPN.
3. **Free space on the data volume.** An upload is written to `/data/files/.uploads/` and renamed into place on the same volume, so it needs room for the whole file. A portal upload left unfinished stays there until a day after its last piece. Replacing a file needs room for the old and the new copy until the upload finishes. A full disk answers 507 and leaves nothing behind, and so does an upload, a piece of a portal upload or a portal import that would leave less free space than **Keep this much free space** (Settings → Files, 1024 MB by default, 0 turns it off), which keeps room for the database and the other users. The Dashboard's Files storage card warns when the free space is below twice that. On TrueNAS, check the dataset's quota as well as the pool.
4. **Time.** 50 GB take about 7 minutes at 1 Gbit/s and more than an hour at 100 Mbit/s. The app does not stop a long upload or copy; the proxy's timeouts and the client's own limits can.
5. **The client.** rclone and curl send a file as one `PUT` and work with any size the server allows. Other clients may have limits or timeouts of their own.

Calendars and contacts are not affected: their bodies stay limited to 128 MB (PHP's `post_max_size`), also when a client sends them without a `Content-Length` (chunked), and also on a path such as `/dav/files/../calendars/...`, which is a calendar write, not a file upload. Every DAV body other than a file upload is copied to a temporary file with that limit before the server checks the password, so a large body from an unknown client is never held in memory.

## Client setup and compatibility

### Client compatibility

NexusDAV targets standards-compliant clients. The table shows the Version 1 targets and what has been tested so far. Reports for other clients and versions are welcome (see [CONTRIBUTING.md](../CONTRIBUTING.md)). The steps the project runs by hand, and their results per client and database, are in the [client checklist](testing/client-checklist.md).

| Client | CalDAV (events) | CardDAV (contacts) | Tasks (VTODO) | Notes (VJOURNAL) | Status |
|---|---|---|---|---|---|
| **DAVx5** (Android) | Yes | Yes | Yes, via **jtx Board** | Yes, via **jtx Board** | Primary target. Client checklist passed on 0.1.3 and 0.1.4 with DAVx⁵ 4.5.21 + jtx Board 2.17.00: calendar, contacts, tasks and notes. Sharing passed on 0.3.0 (shared calendars, tasks, notes and address books). A first sync of 2,000 contacts takes about 10 minutes on the phone ([#1](https://github.com/offsyanka99/NexusDAV/issues/1)) |
| **Thunderbird** | Yes | Yes | Yes | No (not supported by the client) | Target. Client checklist passed on 0.1.3 and 0.1.4 with 159.0: calendar, contacts and tasks. Sharing passed on 0.3.0 (shared calendars and address books, read-only and read-write) |
| **Apple Calendar / Contacts** (macOS, iOS) | Yes | Yes | Yes, in Reminders (not in Calendar) | No | Client checklist passed on 0.1.6 with an iPad (iOS 18.5, native apps): discovery, events, recurring events, tasks, contacts, shared calendars and address books (0.3.0), offline edits, two devices editing one item, a calendar deleted and created again, and a large first sync (see Troubleshooting for what the iPad keeps after a calendar is re-created) |
| **vdirsyncer** 0.21.0 | Yes | Yes | Synced as files | Synced as files | Tested for 0.1.1 (automated) |
| **python caldav** 3.7.0 | Yes | — | Yes | Yes | Tested for 0.1.1 (automated) |
| Other standards-compliant clients | Expected | Expected | Client-dependent | Client-dependent | Best effort |

**Files (WebDAV file storage, 0.4.0).** The steps and their results are in [Files testing](testing/files-testing.md).

| Client | Status |
|---|---|
| **GNOME Files** (gvfs, `dav://` and `davs://`) | Passed on 0.4.0 over HTTPS behind Caddy, on PostgreSQL and SQLite, with Nautilus 50.2.2 and gvfs: list, create a folder, copy in and out, rename, move and delete. Copy and paste into another folder shows "Operation not supported" although the copy is complete; choose Skip ([results](testing/files-testing.md#results-of-the-release-pass)) |
| **rclone** 1.60.1 | Passed on 0.4.0 over HTTPS behind Caddy, on PostgreSQL and SQLite: mkdir, upload and download (identical), server-side rename, move and copy, folder move and delete |
| **DAVx5 WebDAV mounts** (Android) | 4.5.21 on Android 17, 0.4.0, both databases: connects, lists and downloads. DAVx5's mount offers few functions, so it is a way to read files, not to manage them |
| Windows Explorer, macOS Finder | Not tested by the project; reports are welcome |

**WebDAV-Push (0.5.0).** The steps are P1 to P12 in [push testing](testing/push-testing.md) and the Push section of the [client checklist](testing/client-checklist.md#12-webdav-push).

| Client | Status |
|---|---|
| **DAVx⁵** 4.4.10+ (Android) with ntfy or FCM | Release pass passed on 0.5.0-rc.1+1908632 on PostgreSQL and SQLite (November 10, 2026): all of step 12 and the regression steps with DAVx⁵ and Thunderbird ([results](testing/client-checklist.md#12-webdav-push)). Push is verified with ntfy and with FCM on the Android phone |
| Thunderbird, Apple Calendar and Contacts, vdirsyncer | No WebDAV-Push support in the client; they sync on their own schedule as before |

**Recommended clients for testing**

- **Android:** DAVx⁵ (Google Play) + jtx Board — events, contacts, tasks and notes
- **Desktop:** Thunderbird — events, contacts and tasks
- **iOS / macOS:** Apple Calendar, Contacts and Reminders (not part of the project's own test pass; reports welcome)
- **Automation:** vdirsyncer and python caldav (already used in CI)

**What was tested by hand** (0.1.3 and 0.1.4, PostgreSQL and SQLite behind HTTPS, November 2026; every step with its result is in the [client checklist](testing/client-checklist.md#results)):

- **DAVx⁵ 4.5.21** (Google Play) + **jtx Board 2.17.00** on a Pixel 7 Pro (Android 17): discovery, events, recurring events with exceptions, tasks, notes, contacts with a photo, a calendar created from the client, offline edits, two devices editing the same event, and a first sync of 5,000 events and 2,000 contacts. 0.1.1 was also tested on a Pixel 10 Pro.
- **Thunderbird 159.0** (Snap package on Ubuntu): the same steps except notes and creating a calendar, which Thunderbird does not do.
- **iPad, native Contacts:** a first sync of 2,000 contacts (74 s) on 0.1.4.
- **iPad (iOS 18.5):** the checklist steps 1 to 7 on 0.1.6; notes were tested on the Android phone only.
- **Files and a regression pass on 0.4.0** (`0.4.0+5aea720`, PostgreSQL and SQLite behind Caddy over HTTPS, November 8 and 9, 2026): GNOME Files, rclone and a DAVx5 WebDAV mount against the Files steps, and discovery, items and offline edits (DAVx5, Thunderbird) and sharing again; every step passed ([results](testing/files-testing.md#results-of-the-release-pass)).

0.1.2 and 0.1.3 changed only the admin panel (languages) and a test tool. On 0.1.3 everything passed except a calendar deleted and created again with the same name while a client was offline: the client kept the old events. 0.1.4 fixes that in the server's sync tokens (see [DAV endpoints](dav-endpoints.md#sync-tokens)), and both clients passed that step on 0.1.4. 0.1.5 adds sync history retention, safe concurrent writes and readable log levels; 0.1.6 retries a write when the database is busy and answers 503 instead of 500 when it stays busy. 0.1.7 adds a setting that closes admin panel messages by themselves, shows the commit next to the version on the Dashboard, and keeps the Edit and Delete buttons in view for long calendar and address book names. 0.2.0 closes admin panel messages by themselves after the configured time, returns an idle admin to the sign-in page when the session lifetime has passed, and shows which language the panel is in and why. The client checklist passed on 0.1.6 with DAVx5, Thunderbird and an iPad, on both databases (later changes are in the admin panel only), and the optional step 10 (offline longer than the sync history) passed as a server-side check on 5 November ([results](testing/client-checklist.md#pass-2-m2-release-candidate-pr-19)).

**What was tested by automated clients** (SQLite, November 2026; recorded on 0.1.0 and unchanged up to 0.1.4, whose sync-token change is covered by its own tests):

- **vdirsyncer 0.21.0** started from the server URL only, discovered the default calendar and address book, uploaded a local contact and event, synced a server-side edit down and a local delete up.
- **python caldav 3.7.0** started from `/.well-known/caldav`, found the principal and the default calendar, created a calendar with `MKCALENDAR`, saved a weekly event (expanded by the server to three occurrences), a task that it then completed, and a note, ran an incremental sync that returned only the changed event and then the deletion, and deleted the calendar.
- The image smoke test, run on every CI build, writes, reads and syncs an event, a task and a contact, and creates and deletes a calendar, over plain HTTP.

**About notes (VJOURNAL):** Notes are stored as standard CalDAV VJOURNAL entries. A CalDAV client writes them. The admin panel creates and manages the collection that holds them; it does not edit the notes. Client support is limited — currently mainly DAVx5 with jtx Board. Apple Notes and Thunderbird do not use VJOURNAL, so notes will not appear in those clients. A user portal that can edit them is planned for later. See [Notes](apps/notes.md).

**About tasks (VTODO):** on Android, DAVx5 only syncs the data; a separate tasks app is needed to display it. On Apple devices, tasks appear in Reminders. See [Tasks](apps/tasks.md).

### Connecting a client

Use the same steps for every client; only the menu names differ.

1. In the admin panel, create a user and generate an **app password** for each device. Do not use the main account password in clients.
2. Enter your server address (`APP_URL`, for example `https://dav.example.com`) and the user's email or username.
3. Paste the app password.
4. If discovery fails, enter the full DAV root URL instead of the domain: `APP_URL` followed by `/dav/` (for example `https://dav.example.com/dav/`).

- **DAVx⁵ + jtx Board (recommended Android setup):** add an account in DAVx⁵ (*Login with URL and user name*), enter the URL and app password. Install **jtx Board** to view and edit tasks (VTODO) and notes (VJOURNAL).
- **Thunderbird:** add a calendar (*New Calendar > On the Network > CalDAV*) and an address book (*New Address Book > CardDAV*).
- **Apple Calendar / Contacts:** add an account of type *Other* (CalDAV / CardDAV account).

The steps for DAVx5 and Thunderbird were checked against the versions in [Client compatibility](#client-compatibility). The Apple steps are not verified yet.

### Sharing

An admin shares a calendar or an address book with other users in the panel. Clients cannot create or change shares.

**How to share (admin panel):**

1. Open **Users**, choose the owner, and open the **Calendars** or **Address books** tab.
2. **Share** on a row: choose one or more users and one access level, **Read only** or **Read and write**, then **Share**. To give different users different levels, share once per level.
3. **Shared with** on the same row opens a table of the people it is shared with. Change access in the row, remove a share, or select several rows and use **Set access** or **Remove**.
4. The **Shared with this user** tab on a user's page lists what other users shared with them and removes it.
5. **Settings → Services → Sharing** turns sharing on or off for the whole server. Off hides every share from the people it was shared with and keeps the shares; turning it on brings them back.

Users can also share their own calendars, and leave a calendar shared with them, in the user portal (see **Managing calendars in the portal** above).

**What a client shows.** The sharee's client finds the shared collection in its own calendar or address book home, usually named "<name> (<owner's name>)", and syncs it like any other. The owner's items stay in the owner's collection; the sharee never sees the owner's other collections or account.

- **Read only:** the client shows the collection as read-only, and a write is refused with 403. The sharee can still rename their own copy.
- **Read and write:** the sharee can add, change and delete items in the owner's collection. Those changes belong to the owner and to everyone the collection is shared with.
- A shared calendar carries its events, tasks and notes. Tasks and notes follow the Tasks and Notes switches.
- A sharee's own name, color and order for a shared collection stay on their side and do not change the owner's.
- Removing a share in the panel, or switching sharing off, removes the collection from the sharee's client on its next sync (DAVx5: **Refresh list**; Thunderbird: remove the old entry yourself). The owner's data is never touched.
- Clients leave a share by switching it off on the device. DAVx5 and Thunderbird do not send a `DELETE` for a shared address book.
- Nothing is shared until an admin creates a share.

Shares are stored as rows linked to the owner's collection (see [data model](data-model.md)). Deleting a user or a collection deletes its shares, and the delete confirmation lists them.

### Files

Files is each user's own WebDAV storage for documents and other files. It is not a shared drive and not CalDAV. It arrived in 0.4.0 and is **off until an admin switches it on**, also after an upgrade.

**Switching it on.** **Settings → Files** in the admin panel, with no restart. Or set `NEXUSDAV_FILES=true`; the field is then locked. While Files is off, `/dav/files/` answers 403 "Files is turned off on this server." and the files stay on the data volume. **Maximum upload size** (128 MB by default) is shown when Files is on; see [Large file uploads](#large-file-uploads-files).

**Where the files are.** In `/data/files/<username>/` on the data volume, created on the user's first request, or in `<NEXUSDAV_FILES_PATH>/<username>/` on a volume of their own ([Keeping files on a volume of their own](#keeping-files-on-a-volume-of-their-own)). The path is not a panel setting. A user's page in the panel shows whether their file home exists. Deleting the user deletes the home with every file in it, and the confirmation says so.

**URL and sign-in.** `https://dav.example.com/dav/files/<username>/`. Sign in with the username and an **app password**; the admin panel password does not work for DAV. An app password opens the user's files unless **Files** was unticked when it was generated, so the one a phone uses for calendars and contacts may open them too. Give each device its own.

**Clients.** Files has no discovery, so a client needs the full URL.

- **GNOME Files** and other gvfs file managers: `davs://<username>@dav.example.com/dav/files/<username>/` (`dav://` over plain HTTP).
- **rclone:** `rclone config create nexusdav webdav url https://dav.example.com/dav/files/<username>/ vendor other user <username> pass '<app password>'`, then `rclone copy`, `rclone ls` and the rest. `rclone moveto` and `copyto` use `MOVE` and `COPY` on the server.
- **DAVx5 on Android:** **WebDAV mounts** in its main menu, with the same URL. A mount connects, lists and downloads; DAVx5 itself offers few functions there, so use rclone or a file manager that speaks WebDAV for more.
- Windows Explorer and the macOS Finder are not tested by the project. Windows' built-in WebDAV client has a file size limit of its own that is low by default.

**What works.** Upload, download (also a part of a file), rename, move, copy and delete of files and of whole folders, `LOCK` and `UNLOCK` for office programs, and properties that follow a copy or a move. A name has up to 255 bytes and no control characters, and is stored in Unicode NFC, so macOS and Linux see the same file. The helper files of macOS and Windows (`._*`, `.DS_Store`, `desktop.ini`) are stored like any other file.

**What it does not do.** Show a file or folder shared with the user to a WebDAV client: file sharing is in the portal only (see Sharing files and folders under the portal). A delete is not final for 30 days: a file or folder a WebDAV client or the portal deletes goes to the user's **Trash** (see Files in the portal), which only the portal shows; a replaced file (a `MOVE` or `COPY` with `Overwrite`) goes there too. A user's space is limited by the **Storage quota (GB)** on the user form (empty for no limit). The quota counts the user's files and their Trash: when an upload or a copy needs room the quota does not have, the oldest Trash entries are deleted for good until it fits, so a delete still frees room for new files; when even an empty Trash would not be enough, it answers 507. A smaller replace, a move and a delete always work, and a restore from the Trash that would go over the quota is refused. Before a user's files are counted for the first time, the first write counts them; when that takes longer than 10 seconds it answers 507 with `Retry-After: 60` and the worker finishes the count. A folder reports the quota used, the Trash included, and what is left of it; without a quota it reports the free space of the whole volume. The admin panel shows one server-wide figure: a **Files storage** card on the Dashboard with the total size, the number of files, the users who have files and the free space of the volume. The total is counted when an admin clicks **Refresh** on the card (it walks every file and stops after 30 seconds on a very large library, then reads "At least"), never when the Dashboard opens, so it can be older than the files. Offer sync tokens: a client lists a folder to see what changed. Edit files in the browser: the user portal of Version 2 will manage a person's own files.

**Isolation.** A home is private. Another user's home answers 404, exactly like a username that does not exist, and a path with `..` is refused. A symbolic link put on the disk by an admin or another process is never listed, opened or followed.

**Backup.** `/data/files` is part of the data volume, so back it up together with the database (see [Backup, restore and upgrade](#backup-restore-and-upgrade)); a files volume of its own is backed up on its own, at the same time. The [automatic backups](#automatic-backups) leave the files out unless **Include files in backups** is on. Files can be many times larger than the database; for a large library copy the volume instead. `.uploads/` in the files folder holds uploads in progress and needs no backup.

**Known client behaviour.** GNOME Files shows "Operation not supported. Do you want to skip it?" after a copy and paste into another folder, although the copy is complete: it tries to set the copy's modification time, which its WebDAV support cannot do. Choose **Skip**. **Retry** makes a second copy.

#### Keeping files on a volume of their own

The files can live on a volume of their own, such as another dataset or a share on another server, while `/data` (the database, the app key and the backups) stays where it is. Mount the volume at `/files` on **both** the app and the worker, and set `NEXUSDAV_FILES_PATH` on both:

```yaml
    volumes:
      - /mnt/tank/apps/nexusdav/data:/data
      - /mnt/tank/usersdata/files:/files
    environment:
      NEXUSDAV_FILES_PATH: /files
```

Each user's files are then in `/files/<username>/`, the Trash in `/files/.meta/` and uploads in progress in `/files/.uploads/`, all on that volume. The quota, **Keep this much free space** and the free space on the Dashboard's **Files storage** card are about that volume.

**What the start checks.** The app and the worker refuse to start, with one line in the log that says what to fix, when the path:

- is not absolute, is `/data` or inside it (other than `/data/files`), is a system folder of the container, or holds or is inside the backup folder;
- is outside `/data` and nothing is mounted there (the files would otherwise be kept inside the container and lost with it);
- is not writable by `PUID`/`PGID`. The app container changes the owner of the folder to `PUID`:`PGID` when it differs; a share that refuses it (NFS with `root_squash`) keeps its owner, so set it on the server;
- is set while `/data/files` still holds files (move them first, below).

**The volume is recognized.** At the first start the folder gets a file `.nexusdav-files` with a random id, and `/data/files-volume.id` keeps the same id. At every start, and while running, NexusDAV compares them. When the share was not mounted on the host (the host path is then an empty local folder), or another server's volume is mounted, the start stops with "does not hold the files of this server" or "holds the files of another NexusDAV server". With Files off, it is only a warning. While the volume is unavailable:

- `/dav/files/` answers 503 with `Retry-After: 60`, and the portal's Files and Trash say "The file storage is not available". Calendars and contacts work as usual.
- The **Files storage** card on the Dashboard says so.
- A backup with files, a restore, a factory reset and deleting a user are refused, and **Count file storage** and **Empty the trash** skip the files, so nothing acts on an empty folder.

To start over with the folder as it is (on purpose, for example an empty new volume while the old files are given up), delete `/data/files-volume.id` and start again.

**NFS.** NFS v4.1 or later, with locking (the default for v4). The export must let `PUID` (568 by default) write: map it on the server (`all_squash` with `anonuid`/`anongid`, or the owner set there), because the container cannot change owners through `root_squash`. Mount the share on the host and bind it, or let Docker mount it with a Compose `nfs` volume (`driver_opts`), which fails the start when the server cannot be reached instead of using a local folder. SMB/CIFS is not supported: it has no POSIX owners, refuses characters that WebDAV allows (`:`, `?`, `*`, `"`, `<`, `>`, `|`, `\`) and is case-insensitive. Keep the SQLite database on the local `/data`.

**Backups.** **Include files in backups** reads the whole volume, over the network for a share, and a run stops after 14 minutes; for a large library leave it off and back the volume up where it is (a snapshot or replication on its server).

**Moving the files of an existing install.** NexusDAV does not move them itself:

1. Stop the app and the worker.
2. Copy the folder on the host, with the hidden entries (`.nexusdav-files`, `.meta`, `.uploads`), for example `rsync -aHX --numeric-ids /mnt/tank/apps/nexusdav/data/files/ /mnt/tank/usersdata/files/`. `rsync` can be run again to resume.
3. Add the volume and `NEXUSDAV_FILES_PATH` to the app and the worker.
4. Delete the old folder (`/mnt/tank/apps/nexusdav/data/files` on the host): the start refuses while `/data/files` still holds files.
5. Start, then open Files in the portal or a client to check.

### WebDAV-Push

With WebDAV-Push a client hears within seconds that a calendar, an address book or a folder changed, instead of finding out on its next scheduled sync. NexusDAV implements the bitfire draft (see [Requirements](#requirements)). It arrived in 0.5.0 and is **off until an admin switches it on**, also after an upgrade.

**What it needs.**

1. **The queue worker.** The app only records changes; the worker sends the messages. Start it as in [Queue worker](#queue-worker-optional). Without it, messages wait in the queue, and the Dashboard warns.
2. **Push switched on:** **Settings → WebDAV-Push**, or `NEXUSDAV_PUSH=true` on the app and the worker (the field is then locked).
3. **A client that supports it.** DAVx⁵ 4.4.10 or newer on Android, with a UnifiedPush distributor: the **ntfy** app (with ntfy.sh or your own ntfy server), or Google's **FCM** through Play services. Pick it in DAVx⁵ under **Settings → Push**, then sync the account once. Other clients keep syncing on their schedule.

**What happens.** On its next sync DAVx⁵ subscribes to every calendar and address book it syncs. A change from any other device (an event added in Thunderbird, a contact changed by a sharee) sends one message to each subscribed device, about five seconds later; changes within those five seconds are merged into one message. The phone then syncs that collection. A device is not told about its own changes. A shared calendar notifies the owner's and every sharee's devices.

- **Subscriptions** last at most seven days; DAVx⁵ renews them every day. They are listed on **Diagnostics → Push subscriptions** with the push service's host, the expiry, the last push and its status. **Revoke** stops one until the device subscribes again; revoking the device's app password stops it for good. Disabling or deleting a user, removing a share or deleting a collection removes its subscriptions.
- **Per user** at most **Push subscriptions per user** (100 by default); one device uses one per calendar and address book.
- **Include Files in push** offers push on file folders too. No client tested by the project uses it yet.
- **Privacy.** Messages go through the push service (ntfy, or Google for FCM), encrypted for the device. The service sees only an opaque topic and the timing, never names or contents.
- **Security.** The server sends only to `https` push services on public addresses: the address is checked when the message is sent and the connection is pinned to it, with no redirects. An address in the local-use NAT64 prefix `64:ff9b:1::/48` counts as private, because the IPv4 address inside it cannot be read reliably; the well-known prefix `64:ff9b::/96` is judged by the IPv4 address it carries. A self-hosted ntfy on the LAN needs **Allow private networks** (`NEXUSDAV_PUSH_ALLOW_PRIVATE=true`); otherwise its subscriptions are removed with a warning in the log.
- **Delivery.** A push service that is busy or unreachable is tried again after 30 seconds, 2 minutes and 10 minutes. A subscription the push service no longer knows (404 or 410) is removed after a day without success, any other failing one after three days.
- **Log.** Push lines use **Push log level** (`info` by default; `debug` logs every message sent) and show only the push service's host, never its address or keys.

The protocol details (properties, registration, the `/dav/push/<id>` URLs) are in [DAV endpoints](dav-endpoints.md#webdav-push).

### DAV endpoints

Most clients need only the root URL; they discover the rest on their own. Use the other URLs only for clients without discovery. Paths follow the sabre/dav layout.

| Purpose | URL |
|---|---|
| Root (enter this) | `https://dav.example.com/dav/` |
| Principal | `/dav/principals/<username>/` |
| Calendar home | `/dav/calendars/<username>/` |
| Calendars | `/dav/calendars/<username>/<calendar-id>/` |
| Address book home | `/dav/addressbooks/<username>/` |
| Address books | `/dav/addressbooks/<username>/<addressbook-id>/` |
| Files (WebDAV, off until an admin switches it on) | `/dav/files/<username>/` |
| WebDAV-Push registration (only `DELETE`, by the client that registered) | `/dav/push/<id>` |
| Calendar link (read-only ICS subscription, no sign-in; while **Calendar links** is on) | `/ical/<token>.ics` |
| AI agent endpoint (MCP, an agent token only; while **AI agents** is on) | `/mcp` |

Creating a user creates the two homes and, inside them, a default calendar and a default address book (both named `default`). A client signed in with that user's app password discovers them from the root (`current-user-principal`, `calendar-home-set`, `addressbook-home-set`). Another user's homes are not returned. The admin panel can add, edit, and delete calendars and address books. Calendar and address book URLs use the collection identifier, not its display name.

## Protocols and features

### Supported protocols & extensions

The table shows the version in which each item arrives (see [Roadmap](#roadmap)). Version 1 items are built; Version 1.x and later items are planned.

| Protocol / extension | Target version |
|---|---|
| WebDAV, CalDAV, CardDAV | Version 1 |
| Principal / Home Collections | Version 1 |
| Tasks (VTODO) via CalDAV | Version 1 |
| Notes (VJOURNAL) via CalDAV | Version 1 |
| Collection sync (sync-token), provided by sabre/dav | Version 1 |
| Sharing of calendars and address books (read-only or read-write, set up in the admin panel; clients do not create shares) | Version 1.x |
| WebDAV-Push (bitfire draft, on/off in the admin panel, sent by the queue worker; not a sabre/dav plugin) | Version 1.x (0.5.0) |
| CalDAV Scheduling, on-server invitations and free/busy | Version 2 |
| Outbound email (external invitations, notices, reminders, reports) | Version 2.x |
| Files (WebDAV file storage, off until an admin switches it on) | Version 1.x (0.4.0) |
| Managed Attachments | Version 2.x |

Collection sync is enabled through configuration.

### Features (planned)

These are long-term goals for the project. Implementation will be staged. The architecture and framework should be designed to support future features without major rewrites.

- Focused self-hosted DAV server with a modern admin panel, without the weight of a full groupware suite
- Admin interface for users, calendars, address books, shares, permissions and server settings
- Separate user portal for managing personal calendars, contacts, notes (VJOURNAL — limited client support), tasks and files (WebDAV)
- **Multilingual** admin panel (English and Russian since 0.1.2, more as translation files) and user portal (Version 2.x)
- Docker-friendly
- Standards-compliant DAV protocols
- Search across events and contacts
- Import / Export of ICS and VCF (calendars, contacts, tasks and notes)

What each app includes, version by version, is described in [apps](apps/README.md): [Calendar](apps/calendar.md), [Contacts](apps/contacts.md), [Tasks](apps/tasks.md), [Notes](apps/notes.md), [Files](apps/files.md), and the [admin panel](apps/admin.md).

#### Admin panel (long-term)

- User quotas for calendars and contacts (the file quota is built)
- Per-user and server storage statistics (calendars and contacts built: PR 89)
- WebDAV-Push subscriptions (view and manage)
- Health checks (database, disk, queue and email on the Dashboard and Diagnostics). **Released in 2.1.1**

#### Security (long-term)

- Optional 2FA. **Released in 2.2.0** ([Two-factor sign-in](#two-factor-sign-in))
- Audit log of logins and admin actions

#### Calendar (long-term)

- Public read-only calendar links / ICS subscriptions. **Released in 2.2.0**
- Subscribe to an external calendar by URL. A person gives an `https` or `webcal` address; the server keeps a read-only copy of its events for the portal and for CalDAV clients. Released in 2.5.0. See [External calendars](apps/calendar.md#external-calendars).
- Birthdays calendar generated from contacts. **Released in 2.1.0**
- Holidays calendar (the country is selected first). **Released in 2.0.0**
- Custom color for a specific event. **Released in 2.1.0**

#### Contacts (long-term)

- Duplicate detection and merge. **Released in 2.1.0**
- Share a contact by email (requires the Version 2.x mailer)

#### Data (long-term)

- Trash and restore of events, tasks, notes and contacts. **Released in 2.2.0**
- Trash for files in the user portal. **Released in 2.1.0**
- Direct import from Radicale, Baïkal and Nextcloud — Version 2.x
- Editing office documents in the browser — Version 2.x

#### Integration (long-term)

- Webhooks and API tokens for automation
- Access for AI assistants over MCP, with agent tokens. Released in 2.5.0 ([AI agents](#ai-agents))

#### Infrastructure and operations (long-term)

- Automatic backups: local archives with download and restore **released in 2.2.0**; copies to a mounted folder, WebDAV or SFTP **released in 2.2.3**; cloud storage (S3, Backblaze, etc.) later
- A listing in the official TrueNAS SCALE Apps catalog (a Custom App YAML already works today, see the [guide](guide.md#installing-on-truenas-scale))
- Prometheus metrics endpoint. **Released in 2.2.0** ([Prometheus metrics](#prometheus-metrics))
- Maintenance mode and read-only mode for upgrades

#### Accessibility (long-term)

- Mobile-friendly admin panel and user portal (the admin panel's layout is already responsive) — Version 2.x
- Dark mode for the user portal (the admin panel already has a light, dark and system theme switcher) — Version 2.x

Items marked with a version are planned for that release. The others are not assigned to a version yet; they will be added to the [Roadmap](#roadmap) as they are scheduled.

## Backup, restore and upgrade

NexusDAV makes its own backups ([Automatic backups](#automatic-backups)); the manual `pg_dump` and `sqlite3` commands under [Manual backup and upgrade](#manual-backup-and-upgrade) still work and suit a copy taken by the host's own backup tools.

**What to back up**

- The database and the data volume, taken at the same time (or with the application briefly stopped) so they stay consistent. The data volume holds `APP_KEY` (`/data/app.key`) and, with Files on, every user's files in `/data/files`, which can be far larger than the database (see [Files](#files)). Files on a volume of their own (`NEXUSDAV_FILES_PATH`) are backed up with that volume, at the same time; keep `/data/files-volume.id` with the data volume.
- `.env`. It holds `APP_URL`, the database password and the other boot settings. `APP_KEY` is not in it, so keep a separate copy of `/data/app.key`: without it, encrypted values cannot be read after a restore. Those include the WebDAV-Push keys (without them the server makes new ones and devices subscribe again within a day), the SMTP password, the calendar links and the external-calendar addresses. Mail waiting on the queue is encrypted too. Store that copy apart from the backups.

Keep at least three copies on two kinds of storage, with one off-site, and encrypt remote copies. Test a restore on a clean machine regularly.

### Automatic backups

The scheduled task **Back up the server** (`backup`, daily at 03:00 in the server time zone, on the [queue worker](#queue-worker-optional)) writes an archive to the backups folder, `/data/backups` on the data volume (`NEXUSDAV_BACKUP_PATH`), and then deletes the oldest archives beyond **Backups to keep** (Settings → Backups, 7 by default, `NEXUSDAV_BACKUP_KEEP`). Change its time or turn it off on **Scheduled tasks**, or with `NEXUSDAV_SCHEDULE_BACKUP`. The **Backups** switch on Settings (`NEXUSDAV_BACKUP`, on by default) turns backups off as a whole: the task then writes nothing (its history says "No backup: backups are off."), **Back up now** is hidden, and the archives already written stay on the Backups page for download. Without the worker, a host cron with `nexusdav:schedule-run --due` runs it too ([Scheduled tasks](#scheduled-tasks)).

- **What an archive is:** `nexusdav-backup-<date>-<time>.tar.gz` (the time in UTC), an ordinary gzip tar that `tar tzf` can list. It holds `manifest.json` (the NexusDAV version, the database system, the migrations, the row count of each table, and a fingerprint of the app key, never the key) and `database/<table>.jsonl`, one JSON line per row: users, app passwords (hashed, as stored), calendars and their events, tasks and notes, address books and contacts, shares, sync history, properties, holiday, birthday and reminder state, calendar links, external calendars, the item index and trash, file and folder shares, passkeys, push subscriptions and the settings. Sessions, queued jobs, caches, locks, imports in progress, diagnostics and the history of scheduled tasks are left out.
- **Consistent while clients write:** the database is read in one read-only transaction (`REPEATABLE READ` on PostgreSQL, a read transaction on SQLite), so the archive is one moment of the database even while devices sync. Nothing waits for the backup.
- **Files:** with **Include files in backups** on (off by default, `NEXUSDAV_BACKUP_FILES`), the archive also has `files/`: every home and the file trash, without uploads in progress and without symbolic links. Files are read after the database, so a file changed during the run can be newer than the database; a file deleted during the run is left out, and the run's summary says how many. A run stops after 14 minutes, so for a large library leave this off and copy the files folder with its volume (a snapshot, `rsync`, the NAS's replication). While the files volume is unavailable, a run with files writes nothing and ends with the warning "No backup: the file storage is not available."
- **Not in the archive:** `/data/app.key` and `.env`, on purpose: an archive alone cannot decrypt anything. Keep those two apart from the archives.
- **Disk space:** a run stops, with a warning in its history, and leaves nothing behind when the volume would have less free space than **Keep this much free space** (and never less than 256 MB); it checks at the start and every 64 MB. An archive is written as `.part` and renamed when complete, so an archive with its final name is whole. A leftover of a stopped run is removed after a day.
- **Access:** the folder is `0700` and each archive `0600`, owned by the app user. Archives hold every user's data, so treat them like the database.
- **The Backups page** in the admin panel lists the archives, newest first, with their time and size, and **Download** and **Delete** for each. It shows the last run and the next one, and **Back up now** queues a run on the worker. Only admins see the page and can download.
- **Off-site copies:** see [Copy to a folder or server](#copy-to-a-folder-or-server) below, or copy `/data/backups` from the host with the tool you already use (rclone, restic, borg, a NAS replication task). Uploads to S3 or other cloud storage are not built in yet.
- **Log:** `INFO Backup created` (archive name, size, rows, files), `INFO Backup downloaded` and `INFO Backup deleted` (the admin and the archive name), `INFO Backup copied` and `WARNING Backup copy failed` (archive name, target kind, and the reason), `WARNING Backup restored`. No line has the folder, URL, username or password of the target.

**Copy to a folder or server**

**Copy to** (Settings → Backups, `NEXUSDAV_BACKUP_TARGET`, off by default) copies each new archive outside the container after it is written, so it survives the loss of the data volume. The archive in `/data/backups` stays either way.

- **Folder:** a path inside the container that you mount from the host or a NAS share, such as `/backup-target`. NexusDAV never mounts anything and never creates the folder: when the share is not mounted, the copy fails instead of filling the data volume. The folder may not be on the data volume, contain it, or be a symbolic link. With Compose, add a bind mount, for example `- /mnt/nas/nexusdav:/backup-target` under `volumes:`; on TrueNAS, add the dataset as an extra host path. The folder must be writable by the app user (uid 568 in the image).
- **URL:** a WebDAV folder (`https://cloud.example.com/remote.php/dav/files/me/backups/` on Nextcloud, or a NAS's WebDAV share) or an SFTP folder (`sftp://nas.lan/backups`, `sftp://nas.lan:2222/backups`). **Username** and **Password** sign in (Basic auth on WebDAV, a password on SFTP); the password is stored encrypted and never shown again. A URL with a username or password in it is refused. Plain `http://` is allowed only to an address on your own network; loopback, link-local (such as `169.254.169.254`) and multicast addresses are refused, redirects are not followed, no proxy is used and the certificate is verified, so a self-signed certificate fails: use a certificate the container trusts, or `http://` on your own network. With an `http://` URL and a password, a warning under **Password** says that the password is sent unencrypted; the setting is still saved.
- **SFTP host key:** press **Check** once after saving an SFTP URL: it trusts the server's host key and shows its SHA-256 fingerprint (compare it with `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub` on the server). Every later copy to a server with another key fails with "host key changed". When the key changes on purpose, empty **SFTP host key**, save, and press **Check** again. Before the first Check, a copy fails with "host key not checked".
- **Check** uses the saved settings: it writes a small file `.nexusdav-check-…`, finds it in the listing and deletes it.
- **How a copy is written:** as `<archive>.part`, renamed when complete (a WebDAV `MOVE`), with mode `0600` in a folder and on SFTP. Then the oldest archives on the target beyond **Copies to keep on the target** (0, the default, keeps as many as **Backups to keep**) are deleted, with the parts an earlier copy left. Only files named like a backup archive are touched; other files there stay.
- **A failed copy** leaves the local archive and makes the run a warning: "Backup of … written, but the copy failed: <reason>", where the reason is one of not allowed, not reachable, timed out, sign-in refused, no space, folder missing, host key changed, host key not checked, or refused by the target. The Backups page shows **Copy to** and the last copy, and **Needs attention** on the Dashboard lists a failed last copy. The next run copies only its own archive.
- **Restore from a copy:** copy the archive back into the container (`docker compose cp nexusdav-backup-….tar.gz nexusdav:/data/backups/`) and run `nexusdav:restore-backup` with its name, as below.
- A copy is a plain archive, not encrypted. Keep the app key apart from it, and use a target you trust.

**Restore from an archive**

A restore replaces every user, password, app password, calendar, address book, share and setting on the server with those of the archive, and, when the archive has files, every file. It runs from the container shell only, never from the panel:

```bash
docker compose exec -u nexusdav nexusdav php artisan nexusdav:restore-backup nexusdav-backup-20261204-030000.tar.gz
```

1. Give a name from the backups folder, or a path inside the container (copy an archive in with `docker compose cp` first). The command shows the archive's date, version, rows and whether it has files, and asks to continue (`--force` skips the question). It warns when the archive has no files (the current files are kept as they are) and when it was made with another app key: put that key in `/data/app.key` and restart first, or the calendar links, external-calendar addresses, push keys and SMTP password of the archive cannot be read, and two-factor sign-in is turned off for every user who had it (the command prints their usernames afterwards; they sign in with the password and set it up again).
2. It backs up the current state into the backups folder first, so a restore can be undone with another restore (`--no-backup` skips that; when the safety backup fails, nothing is changed).
3. The archive is checked and unpacked beside the target before anything changes. A damaged or incomplete archive, an archive from a newer NexusDAV, one from the other database system (SQLite and PostgreSQL archives are not interchangeable) or one with unexpected entries is refused, and nothing is changed. Unpacking needs room for the whole archive unpacked plus 64 MB on the files volume (`/data/files` or `NEXUSDAV_FILES_PATH`), and a restore is refused while that volume is unavailable; when the room runs out, the restore stops with "Not enough free space to unpack the backup." and nothing is changed.
4. While it runs, DAV, the portal and the panel answer 503 and the worker waits. The database is replaced in one transaction: the tables are recreated at the archive's migrations, filled, and the migrations added since then run, so an archive from an older NexusDAV restores into a newer one. A failure rolls everything back. The files are swapped in afterwards.
5. Afterwards everyone signs in to the panel and the portal again; devices keep working with their app passwords. No restart is needed. Every calendar and address book starts a new sync history: each device's next sync of it gets `DAV:valid-sync-token` and syncs it from scratch once, so no device keeps changes the restore took back or misses the ones made after it. Expect one full sync per collection on every device.

### Manual backup and upgrade

**Manual database backup**

```bash
# PostgreSQL (do not copy the live data directory)
docker compose -f compose.yaml -f compose.postgres.yaml exec postgres pg_dump -U <db-user> -Fc <db-name> > nexusdav.dump

# SQLite. Run inside the app container as nexusdav, so no root-owned file lands next to the
# database. Do not copy the live database file. The image includes the sqlite3 command-line tool.
docker compose -f compose.yaml -f compose.sqlite.yaml exec -u nexusdav nexusdav sqlite3 /data/database/nexusdav.sqlite ".backup '/tmp/nexusdav.sqlite'"
docker compose -f compose.yaml -f compose.sqlite.yaml cp nexusdav:/tmp/nexusdav.sqlite ./nexusdav.sqlite
```

These commands were run against the image. To restore such a copy:

1. Stop the stack.
2. Restore the database and the data volume.
3. Start the stack, log in and sync one client to check.

**Server settings**

Settings changed in the admin panel are stored in the database, so a database backup already contains them. For moving settings between installs, or keeping a copy that is separate from user data, the **Settings backup** section at the bottom of **Configuration** has two buttons (1.6.0):

- **Export settings** downloads `nexusdav-settings-<host>-<date>.json` with the settings of the Settings, Configuration and Email pages, and the [email templates](#email-templates) (`mail_templates`, each with its name, language and text). A setting at its default is written as `null`, so importing the file elsewhere keeps that server's defaults instead of fixing today's. Settings set through environment variables stay in `.env` and are not in the file. Secrets are left out, including the SMTP password, and so are the WebDAV-Push keys, users, calendars and contacts.
- **Import settings** takes such a file (at most 1 MB) and shows what would change, with the current and the new value, before anything is saved. **Apply** saves the changes in one step; the worker picks them up before its next job. Settings that cannot be imported are listed with the reason and skipped: set by the environment on this server, not valid here (for example a language this server does not have), unknown to this version, or **Secure cookies** while the panel is open over plain HTTP. A file that is not a settings file, or that comes from a newer NexusDAV, is refused as a whole.
- **Email templates in the file** replace every saved template on **Apply**; the preview says how many, and skips one this server cannot use (an unknown name or language, or a template that does not read). A file with an empty list removes the saved templates. A file from before the templates, without the list, leaves them as they are.

The log gets an `INFO` line `Settings exported` and a `NOTICE` line `Settings imported` with the admin and the names of the changed settings (never their values), and the number of imported templates.

Export the settings before an upgrade and keep the file with your other backups. It does not replace a database backup: it contains no users, calendars or contacts.

**Upgrade**

1. Back up first.
2. Read the release notes, then change the tag on the `image:` line in `compose.yaml` (for example from `2.2.4` to `2.2.5`). Keep an exact version rather than `latest`, so an upgrade happens only when you choose it.
3. Run `docker compose pull` and `docker compose up -d`, with the same `-f` files as at install. Database migrations run automatically on start. With `compose.build.yaml`, update the checkout instead and run `up -d --build`.
4. Upgrade one minor version at a time; 1.6.0 is the release after 0.5.0, 1.6.1 follows 1.6.0, 2.0.0 follows 1.6.1, 2.0.1 follows 2.0.0, 2.1.0 follows 2.0.1, 2.1.1 follows 2.1.0, 2.1.2 follows 2.1.1, 2.2.1 follows 2.1.2 (2.2.0 has no image), 2.2.3 follows 2.2.1 (there is no 2.2.2), and 2.2.4 follows 2.2.3, and 2.2.5 follows 2.2.4, and 2.2.6 follows 2.2.5, and 2.2.7 follows 2.2.6, and 2.3.0 follows 2.2.7, and 2.4.0 follows 2.3.0, and 2.4.1 follows 2.4.0, and 2.4.2 follows 2.4.1, and 2.4.3 follows 2.4.2, and 2.4.4 follows 2.4.3, and 2.4.5 follows 2.4.4, and 2.4.6 follows 2.4.5, and 2.4.7 follows 2.4.6, and 2.5.0 follows 2.4.7. There is no rollback other than restoring the backup.
5. **Files is off after an upgrade to 0.4.0** until an admin switches it on under **Settings → Files** (see [Files](#files)). The upgrade needs no migration and changes no setting.
6. **WebDAV-Push is off after an upgrade to 0.5.0** until an admin switches it on under **Settings → WebDAV-Push**, and it needs the queue worker (see [WebDAV-Push](#webdav-push)). Set the new image tag on the worker too. The upgrade adds tables for the worker and push; nothing else changes.
7. **Upgrading to 1.6.0** needs no migration and changes no setting. It adds **Settings backup** and **Danger Zone** at the bottom of **Configuration**. Their hand pass (export and import, and a reset with clients, the worker and WebDAV-Push afterwards) passed on 1.6.0+65ad562 on PostgreSQL and SQLite ([admin testing](testing/admin-testing.md#results)).
8. **Upgrading to 1.6.1** is a security and reliability release. It adds the user portal (off by default in 1.6.1; the Portal switch is on **Settings**) and its item index, which is built once at the first start (see the next item). Other changes an admin may notice: a request body over 128 MB, or a chunked body, answers 413 before the password is checked; a factory reset waits up to 30 seconds for requests that are running and then stops with a message; disabling a user or removing admin rights signs that user out; a user can have at most 100 app passwords in use; push resources in the local-use NAT64 prefix `64:ff9b:1::/48` are refused unless **Allow private networks** is on; `nexusdav:prepare` prints a notice while `TRUSTED_PROXIES` is unset.
9. **Upgrading to 2.0.0** completes the user portal and turns it **on by default**. An install where the **User portal** switch was never saved, or is unset in the environment, gets the portal at `/` after the upgrade, and `/` no longer redirects to `/admin`; the admin panel stays at `/admin`. An install whose **Settings** page was saved in 1.x keeps the value it saved there (the page saves every switch, so it is usually off): switch it on under **Settings → User portal**, or set `NEXUSDAV_PORTAL=false` to keep it off for good. Other changes an admin may notice:
   - **Scheduled tasks** (new page and Dashboard card) run the server's maintenance on the queue worker: holiday refresh, temporary files, old diagnostics, push subscriptions and sync history, expired locks, and a weekly file count. Without the worker, call `nexusdav:schedule-run --due` from a host cron ([Scheduled tasks](#scheduled-tasks)). Sync history is no longer pruned inside DAV writes; tokens and their 403 are unchanged.
   - `DB_QUEUE_RETRY_AFTER` defaults to 900 (was 90). If you set it, keep it above 600.
   - **Keep this much free space** (Settings → Files, 1024 MB by default, 0 is off): an upload, a portal upload or an import that would leave less free space answers 507.
   - The portal's **Generate app password** asks for the current password.
   - Migrations add the history of scheduled tasks, the users' working hours and a percent-complete column for tasks; the item index is rebuilt once at the first start (see the next item).
10. **The item index** (Version 2) indexes every calendar object and contact once, at the first start after the upgrade (`nexusdav:index-items`, run by the start-up step). Measured on 50,000 events and contacts: about 9 seconds on SQLite and 30 seconds on PostgreSQL, during which the server is not yet answering; later starts take a fraction of a second. The index is kept current on every write from then on. Run `php artisan nexusdav:index-items` (as `-u nexusdav`) at any time to check it; it is safe to repeat.
11. **Upgrading to 2.0.1** needs no migration and changes no setting. The portal calendar search lists the newest events first, 20 at a time with **Show more**; the Month view fills the height of the other views, and the day headers of Day, Week and Workweek line up with the hours and stay on top while scrolling. Filament, Symfony, league/csv and ws are updated for security advisories. Set the new tag on the worker too: a worker left on an older image than the app logs `The script tried to access a property on an incomplete object` for jobs it does not know (in 2.0.0, `App\Jobs\CountUserStorage`) until it runs the same image. On TrueNAS the worker block has its own `image:` line.
12. **Upgrading to 2.1.0** follows 2.0.1. The start-up migration adds the `birthday_calendars` table. Set the new image tag on the worker too; on TrueNAS the worker block has its own `image:` line. Two new scheduled tasks run on that worker: **Refresh birthday calendars** (daily at 05:00) and **Empty the trash** (daily at 04:30). Other changes an admin may notice:
   - A file or folder deleted by a WebDAV client or the portal is kept in that user's **Trash** for **Keep deleted items for** days (Settings → Files, 30 by default, `NEXUSDAV_TRASH_DAYS`). The portal can restore it. The client still sees a delete, and a push is sent as for a delete. The home itself is still refused. A file replaced by a `MOVE` or `COPY` with overwrite goes to the Trash too. The Trash sits outside the file quota.
   - **Storage quota (GB)** on the user form is now enforced. Empty means no limit. A value already stored starts to apply: an upload or a copy over it answers 507. A move, a smaller replace and a delete still work. Only files count. Calendars and contacts do not.
   - In the portal, a repeating event can be changed for this occurrence, the following ones, or the whole series, and an event can be dragged or moved to another calendar. One event can have its own color. A birthday calendar is built from the contacts the user chooses and is read only for every client. Contacts show a photo or initials, and **Find duplicates** merges cards that share an email, or a phone and a name. On Files, several entries can be moved, copied or deleted together; a folder can be uploaded from the computer and downloaded as a zip.
13. **Upgrading to 2.1.1** follows 2.1.0. Set the new image tag on the worker too; on TrueNAS the worker block has its own `image:` line. The start-up migration adds `portal_imports`, `password_reset_tokens` and `calendar_reminders`, and `users.agenda_mail` (off). Email stays off until **Email → Delivery** (**Configuration → Email** before 2.2.4) is filled in. Two new scheduled tasks run when email is on: **Email daily agendas** (daily at 06:30, off for each user until they turn it on) and **Email the admin summary** (daily at 07:00). Other changes an admin may notice:
   - A portal upload continues after a reload when the same file is chosen again (the same name, size and modified time). A name taken during a long upload is offered **Replace** or **Skip** within ten pieces.
   - A calendar or address-book import over 20 MB runs on the queue worker. The page shows how many items are in so far, and **Cancel** stops it and keeps what was already written. A file of up to 20 MB still finishes while the page waits.
   - On Files, **New** in the sidebar holds **Upload file**, **Upload folder** and **New folder**.
   - The Dashboard shows disk and queue health, and an **Email** status. Diagnostics has a **Mail** list. `GET /health` still checks only the database, so a stopped worker, a full disk or a mail server that is down does not restart the container.
   - With email on, sharing a calendar or an address book emails the sharee, an event can email attendees who have no account here, and an email alarm on an event is sent to the calendar's owner. **Forgot password?** on the sign-in page sends a link. A mail that fails does not undo the change it is about. With email off, none of this is sent.
14. **Upgrading to 2.1.2** follows 2.1.1. Set the new image tag on the worker too; on TrueNAS the worker block has its own `image:` line. There is no migration and no new setting. Other changes an admin may notice:
   - On Files, **View** on one file shows a JPEG, PNG, GIF or WebP, a PDF (up to 20 MB), an MP4 or WebM, or a text file up to 1 MB (including `.md`, `.json`, `.html` and `.svg` as source). **Download** is unchanged. A WebDAV lock does not block viewing, and viewing does not change the file. Office documents are not shown.
   - On Notes, the **Text** field has a formatting toolbar. The stored note is still a `VJOURNAL`; the description holds the markdown source, which a client that shows the description will show as written. **Preview** renders it in the portal.
15. **Upgrading to 2.2.0 (image 2.2.1)** follows 2.1.2. The 2.2.0 image was not published, so use `2.2.1`. Set the new image tag on the worker too; on TrueNAS the worker block has its own `image:` line. The start-up migrations add the `deleted_objects` and `calendar_links` tables and new columns on `users`, `app_passwords`, `calendars`, `addressbooks` and `diagnostic_events`. Other changes an admin may notice:
   - **Automatic backups are on:** the new scheduled task **Back up the server** writes a database archive to `/data/backups` every day at 03:00 and keeps 7 ([Automatic backups](#automatic-backups)). Check that the volume has room for them, or turn the task off on **Scheduled tasks**. The new **Backups** page lists them; `nexusdav:restore-backup` restores one.
   - An event, task, note or contact deleted by a client or in the portal is kept in its owner's **Trash** for **Keep deleted items for** days, as files already were; the portal can restore it. The client still sees a delete, the sync token moves and a push is sent as before. **Empty the trash** now removes those too.
   - **Calendar links** (Settings → Services, off by default) let a user publish a calendar read only at a secret `/ical/` address for subscription without a password.
   - The Dashboard, a user's edit page and the portal's Storage card also show how much space calendars and contacts take.
   - `ADMIN_PASSWORD`, `DB_PASSWORD` and `NEXUSDAV_SMTP_PASSWORD` can come from a file (`DB_PASSWORD_FILE` and so on) for Docker secrets ([Environment variables](#environment-variables)). Nothing changes while no `_FILE` variable is set.
   - **Two-factor sign-in** is off until a user turns it on; it adds two columns on `users` ([Two-factor sign-in](#two-factor-sign-in)).
   - **App password scopes:** a new app password can be limited to calendars, contacts or files; existing app passwords keep all three.
   - A **Not synced** list on Diagnostics shows collections no client has opened; it adds a timestamp column on `calendars` and on `addressbooks`.
   - **Prometheus metrics** at `GET /metrics`, off until `NEXUSDAV_METRICS_TOKEN` is set ([Prometheus metrics](#prometheus-metrics)). `GET /health` is unchanged.
16. **Upgrading to 2.2.3** follows 2.2.1. No migrations; set the new image tag on the worker too. Changes an admin may notice:
   - **Copy to** on Settings → Backups (off by default) copies each archive to a mounted folder, a WebDAV folder or an SFTP folder ([Copy to a folder or server](#copy-to-a-folder-or-server)). For a folder, add the bind mount to `compose.yaml` first. For SFTP, press **Check** once to trust the host key.
   - A **Backups** switch on Settings (`NEXUSDAV_BACKUP`, on) turns automatic backups off as a whole.
   - Diagnostics lists **Failed jobs** of the queue worker.
17. **Upgrading to 2.2.4** follows 2.2.3. One migration adds the `mail_templates` table; set the new image tag on the worker too. Changes an admin may notice:
   - **Email page:** the email settings are no longer on Configuration. They are on the new **Email** page (**Delivery** and **Notices** tabs). Keys, environment variables and locks are unchanged, so nothing needs to be set again.
   - **Email templates** (**Templates** tab) replace the built-in text of a mail with an uploaded Markdown file ([Email templates](#email-templates)). Nothing is uploaded after the upgrade, so every mail keeps its text. Ready-made templates in English and Russian are in `examples/email-templates/` in the repository.
   - The settings file now includes the templates, and its size limit is 1 MB (was 256 KB). Importing a file with the list replaces the saved templates; a file from an older version leaves them unchanged.
18. **Upgrading to 2.2.5** follows 2.2.4. No migrations and no new setting; set the new image tag on the worker too, since the worker sends the mail. A table in an email template (`| Metric | Value |` with a `|---|---|` line) is now a table in the HTML part instead of text, and the HTML part has simple inline styles (headings, borders on tables, a line beside a quote, link colour) with no text or background colour, so it reads in light and dark mail clients. The text part is unchanged. Notes in the portal still show a table as text.
19. **Upgrading to 2.2.6** follows 2.2.5. One migration (a column for the default event length) and no new server setting; set the new image tag on the worker too. Changes a user may notice:
   - A portal table shows an edit or delete at once. Before, a saved note, task or event, or a deleted contact, appeared only after reloading the page by hand: the list of a table read from the item index was fetched before the change and shown again afterwards.
   - The tables in Files, Notes and Tasks start on fewer pages (50, 25 and 25 rows; the choice in the page-size menu is unchanged).
   - The Day, Week and Workweek views of the portal calendar have taller hour rows.
   - **Account** has **Default event length** (15 minutes to 4 hours, 1 hour by default): a new event ends that long after it starts, and in the event dialog moving **Starts** moves **Ends** by the same amount, so the event keeps its length.
20. **Upgrading to 2.2.7** follows 2.2.6. No migrations, no new setting and no new server change; set the new image tag on the worker too. Changes a user may notice:
   - A double-click on an empty spot of a calendar cell opens **New event** there: all day on that day in the Month view and the all-day row, at the clicked time (snapped to 15 minutes) in the Day, Week and Workweek views.

Also in this version, on the maintainer side only: CI runs a browser smoke test (Playwright) over the portal sign-in, calendar import dialog, upload and dashboard flows.

21. **Upgrading to 2.3.0** follows 2.2.7. A hardening release; set the new image tag on the worker too. The start-up migrations create the `file_usage` table, encrypt the stored push resource of each WebDAV-Push subscription, lower-case the stored email of each user (a migration stops with a message if two accounts would then share one email: change one of them first) and add indexes on the user columns of `app_passwords` and `push_subscriptions`. Changes an admin may notice:
   - The container refuses to start with `PUID=0` (root). Set `PUID` and `PGID` to the owner of `/data` (568 by default) and make sure that user owns the data before you upgrade. `PGID=0` starts with a warning.
   - The Trash now counts toward the storage quota. When an upload or a copy needs room, the oldest Trash entries are deleted for good until it fits. The first count after the upgrade runs on the worker; a write that waits for it longer than 10 seconds answers 507 with `Retry-After: 60`.
   - A calendar query that matches more than 10,000 items of one calendar is refused with 507; sync is not limited. A create or move in Files that loses a race to another client answers 412 when the client sent `If-None-Match: *` or `Overwrite: F`.
   - Queued mail is stored encrypted, and password links always use `APP_URL`, whatever host the request came in on.
   - PHP 8.4 or newer is required to install without Docker. The image is unchanged in that respect.
   - The panel and the portal send a stricter `Content-Security-Policy` (`frame-ancestors`, `object-src`, `base-uri` and `form-action`) and, when `APP_URL` starts with `https://`, `Strict-Transport-Security`.
   - The image sets `allow_url_fopen` off and no longer contains Composer. `.env.example` now starts with `APP_ENV=production` and `APP_DEBUG=false`.
   - `NEXUSDAV_RATE_LIMIT_PER_ACCOUNT` limits failed password sign-ins per account (30 an hour by default), and `TRUSTED_PROXIES` defaults to loopback addresses only: set it to the proxy's address if the proxy is not on the same host.
   - Settings → Backups and Email → Delivery warn when a password would be sent unencrypted (an `http://` backup target, or SMTP with encryption None to another server). Nothing is refused.
   - A restore checks free space before it unpacks the archive, and refuses an archive with links, absolute names or too many entries.
   - A portal calendar shows events at their wall-clock hours on a day when the clocks change.
22. **Upgrading to 2.4.0** follows 2.3.0. No migrations and no new panel setting; set the new image tag on the worker too. Changes an admin may notice:
   - The files can be kept on a volume of their own with `NEXUSDAV_FILES_PATH` ([Keeping files on a volume of their own](#keeping-files-on-a-volume-of-their-own)). An install that keeps `/data/files` needs nothing.
   - At the first start, `.nexusdav-files` is written in the files folder and `files-volume.id` in `/data`. From then on the app and the worker refuse to start when the files folder is not the one of this server, and Files answers 503 while it is unavailable.
   - A factory reset and a restore with files work when the files folder is a mount point of its own (a second volume at `/data/files`), and leave `.zfs`, `lost+found` and any other entry that is not NexusDAV's alone. The usage count and the backup skip those too.
   - The reset flag and the restore's work folder no longer sit beside the files folder: the flag is in `/data` (`NEXUSDAV_DATA_PATH`, set by the image), the work folder inside the files folder.
23. **Upgrading to 2.4.1** follows 2.4.0. No migrations, no new panel setting and no change in behavior: the code behind the user portal is reorganized. Set the new image tag on the worker too.
24. **Upgrading to 2.4.2** follows 2.4.1. No migrations and no new panel setting. The image now has the `gd` and `exif` PHP extensions: before, adding a photo to a contact in the portal failed with a server error. The Calendar link dialog stays open after Create link and shows the new link. Set the new image tag on the worker too.
25. **Upgrading to 2.4.3** follows 2.4.2. No migrations and no new panel setting. **View** in Files also shows a Word document (`.docx`, `.docm`) or a spreadsheet (`.xlsx`, `.xlsm`, `.ods`) up to 20 MB, read only and rendered in the browser. Set the new image tag on the worker too.
26. **Upgrading to 2.4.4** follows 2.4.3. One migration: it removes any trashed event, task, note or contact that belongs to no calendar or address book, or to both, then adds a database check so every trashed item belongs to exactly one. A new scheduled task, **Remove old failed jobs** (`NEXUSDAV_SCHEDULE_PRUNE_FAILED_JOBS`, daily at 02:50), deletes failed queue jobs older than 30 days. Notes and Tasks in the portal show at most 5,000 items per view, with a notice when more exist. Wrong passwords for a factory reset are limited like sign-ins and show on Diagnostics. Set the new image tag on the worker too.
27. **Upgrading to 2.4.5** follows 2.4.4. One migration adds `sort_order` and `sort_key` to the item index. The first start rebuilds index rows from before this version, which fills a task's stored order; on a large server the server is not answering during that rebuild, as on the first index. No new panel setting. In the portal, **New task**, **Edit** and a note list one level of subtasks (up to 100) in the same dialog: a title, a due date and a description, reordered with the arrows or the up and down buttons, or deleted, and saved with the parent, or not at all when the parent or a listed subtask changed on another device. The order is written as `X-APPLE-SORT-ORDER` when the list is reordered, or when a subtask is added to a list that already uses that property. Set the new image tag on the worker too.
28. **Upgrading to 2.4.6** follows 2.4.5. No migrations and no new panel setting. Note subtasks are no longer part of the portal. A note's dialog does not list them, and deleting a note does not delete them. Moving a note does not take them along. A task that points at a note moves to another list on its own. In **Edit** and **New task**, the green check in a subtask's header marks it complete, and **Reopen** in the same place undoes that; **Save** writes it. The check stays off for a recurring subtask. Set the new image tag on the worker too.
29. **Upgrading to 2.4.7** follows 2.4.6. No migrations and no new panel setting. Libraries are updated, including Laravel 13.49, Filament 5.12.7, Symfony 8.2.2, Guzzle 8.9, CommonMark 2.12 and Yasumi 2.13. On the next start, each holiday calendar made with an older Yasumi is written again; only events that differ are changed. Set the new image tag on the worker too.
30. **Upgrading to 2.5.0** follows 2.4.7. Set the new image tag on the app and the worker. The start-up migrations add passkeys, external calendars, file and folder shares, and two columns on app passwords (read only, and whether the password is for DAV or for an AI agent). Existing app passwords stay full DAV passwords. Nothing turns itself on: **External calendars** and **AI agents** stay off until an admin enables them. Changes a person may notice:
   - **Passkeys** sign in to the panel and the portal. They work only at the host name of `APP_URL`. DAV clients keep using app passwords.
   - An event, a task, a note and a contact can carry attachments. **Send by email** sends a contact, a task or a note while outbound email is on.
   - **Add external calendar** copies an `https` or `webcal` feed, read only. The worker refreshes it.
   - A file or a folder can be shared with another user in the portal, while Files and Sharing are on. The share is not visible to WebDAV.
   - Clicking a task row opens it. Times in the portal use the user's time zone, and an event keeps the time zones it already uses.
   - With **AI agents** on, a user can create a token for an assistant at `/mcp`.
   - A folder upload stops at 255 folders deep or 4,096 bytes of path.
   - `phpseclib` is 3.0.60. `composer audit --locked` reports no advisories.

**PostgreSQL major version changes** (for example 17 → 18): the official Postgres images changed their data directory layout starting with 18 (a single volume mount, with data stored under a version-specific subdirectory). An existing 17 data volume cannot be reused as-is by an 18 image. `pg_dump` your database first, then either keep using the matching Postgres major version, or follow [upstream's upgrade guidance](https://github.com/docker-library/postgres/issues/37) (`pg_upgrade` or dump-and-restore into a fresh volume) before switching image tags.

**Switching databases:** not supported in Version 1 (see [Database](#database)). Choose before the first start. An automatic backup cannot move a server between SQLite and PostgreSQL either.

### Health check and logging

- **Health check:** `GET /health` is unauthenticated. It returns `{"status":"ok"}` when the application and the database are up, and `{"status":"unavailable"}` with HTTP 503 otherwise. It does not include versions, paths, or SQL. Compose uses it as the container healthcheck. A healthy check is not logged, so the log does not fill with a line every 30 seconds; a failing one is. The admin Dashboard shows the same database check, and also disk, queue and email status (released in 2.1.1). `GET /health` stays the database check, so those other states do not restart the container.
- **Logs:** written to stderr, so `docker compose logs` works. The image sets `LOG_CHANNEL=stderr`. Nothing is written to `storage/logs` inside the container. `LOG_LEVEL` defaults to `debug` when unset. Use `info` or higher in production. Log lines show the time in the server time zone (Configuration).
- **Not synced** (Diagnostics, after **App passwords**; released in 2.2.0): calendars and address books no client has opened within the period, 7, 30, 90 or 365 days (30 when the page opens), with the owner, the type and the last access (**Never** when no client has opened it). Any successful client request inside the collection counts, and so does a check of the whole calendar or contacts list that returns its change tag, which is how Apple Calendar looks for changes; a read of its calendar link counts too. A sharee's sync counts for the owner's collection. The portal does not count, so a calendar made in the portal shows **Never** until a client opens it. Holiday and birthday calendars are listed like any other. The time is recorded at most once a minute per collection and is not a change: clients do not sync again because of it.
- **What is logged:**
  - **One line per request,** with the method, the path without the query string, the status, the signed-in user (DAV or admin panel, otherwise `null`), the client address and the duration. Names below a collection are cut from the path, here and on Diagnostics rows: `/dav/files/ada/Docs/Report.pdf` is kept as `/dav/files/ada/(…)`, a calendar object or a contact as `/dav/calendars/ada/default/(…)` or `/dav/addressbooks/ada/default/(…)`, and a calendar link as `/ical/(…)`. When the DAV server refuses a request with a 4xx status (other than 401 and 404), the line also has a `reason`, for example `"reason":"Validation error in vCard: The supplied value (…) is not a correct DATE-AND-OR-TIME property"` for a contact the server cannot accept. Values from the request body are masked as `(…)` or `"…"`. The level follows the status: `ERROR` for 5xx, `WARNING` for 4xx, and `INFO` for the rest. A 401 is `INFO`, because clients get one on every first contact before they send the password; a rejected password has its own `WARNING` line. For example:

    ```text
    2026-11-01 12:49:55 INFO Request {"method":"REPORT","path":"/dav/calendars/ada/default/","status":207,"user":"ada","ip":"192.168.1.20","duration_ms":5.5} {"request_id":"1d451d2e7b720a2b"}
    ```

    Every line starts with the time and the level, so log viewers such as Dozzle show errors and warnings in their own color and can filter by level. Up to 0.1.4 the line started with `[time] production.INFO:`, which those viewers could not read. Set `LOG_STDERR_FORMATTER` to a Monolog formatter class, for example `Monolog\Formatter\JsonFormatter`, for a different format.

    `/health`, `/up` and a successful `/metrics` scrape get a line only when they fail. A `/metrics` request with a wrong or missing token is a `WARNING` line, not `INFO`, because a scraper always sends its token. Static files (CSS, fonts) are served without PHP and are not logged.
  - **A request ID** on every line written during the request, in the `X-Request-Id` response header, and on the request's Diagnostics row (the **Request ID** column). To see what happened around a DAV error, copy its ID from Diagnostics and search for it: `docker compose logs nexusdav | grep <id>`. A Diagnostics row that counts repeats keeps the ID of the first one.
  - **Unexpected errors** inside a DAV request, with the stack trace. A database error is logged without PostgreSQL's `DETAIL` line, which quotes the values of the refused row, and paths inside the files folder are written as `(…)`.
  - **Rejected logins** (admin or DAV), with source, IP, username, path, status, and reason. They are also stored in `diagnostic_events`. One address gets at most 10 rows per minute; further failures from it are counted on one `many usernames` row and logged once.
  - DAV answers with status 400 or higher (except 401) are stored the same way as `http_error` rows; their request line is the log entry. Both kinds are listed on the admin panel's Diagnostics page and summarised on the Dashboard. A DAV request that sends no credentials is not stored.
  - **Push:** subscriptions registered, renewed and removed, and messages that could not be delivered, at **Push log level**. Only the push service's host is logged.
  - **User portal:** sign-ins and sessions ended by inactivity, at **Portal log level**, with the username only.
  - **Item index:** a warning when a calendar object or contact could not be indexed (with the collection's id and the error type, never the content), and a summary line when `nexusdav:index-items` changed rows.
  - **Backups and trash:** `Backup created` (archive name, size, rows, files), `Backup downloaded` and `Backup deleted` (with the admin), `Backup restored` (`WARNING`), and the portal's `Portal item restored` and `Portal trash entry deleted` with the username. Never an item's content or name.

### Prometheus metrics

`GET /metrics` gives the Dashboard's counts and the health checks in the Prometheus text format (released in 2.2.0). It is off, answering 404 with an empty body, until `NEXUSDAV_METRICS_TOKEN` is set to at least 16 characters (for example `openssl rand -hex 32`); it can come from `NEXUSDAV_METRICS_TOKEN_FILE`.

- **The token** is read from `Authorization: Bearer <token>` only; a token in the query string is ignored. A wrong or missing token answers 401 with `WWW-Authenticate: Bearer` and an empty body, and a `WARNING` request line; it is not a Diagnostics row. Wrong tokens count toward the per-address sign-in limit: over it, even the right token gets 429 with `Retry-After` until the limit clears.
- **No session and no cookie.** During a factory reset or a restore it answers 503, like every route but `/health`. A successful scrape is not logged.
- **With the database down** the scrape still answers 200, with `nexusdav_database_up 0` and without the counts, so Prometheus gets a sample instead of a missing target.
- **No SMTP check:** a scrape never connects to the mail server. `GET /health` is unchanged: no token, the database only, still the container healthcheck.

Every series is a gauge with no label naming a user, a path or an address:

| Series | Value |
| --- | --- |
| `nexusdav_database_up` | 1 when the database answers |
| `nexusdav_disk_up` | 1 when the data volume can be read |
| `nexusdav_disk_low` | 1 when free space is below twice **Keep this much free space**; left out when the volume or the database cannot be read |
| `nexusdav_disk_free_bytes`, `nexusdav_disk_total_bytes` | Free space and size of the data volume; left out when it cannot be read |
| `nexusdav_queue_up` | 1 when the queue worker sent a heartbeat in the last five minutes |
| `nexusdav_queue_waiting`, `nexusdav_queue_failed` | Jobs due and waiting, and failed jobs; left out when the database cannot be read |
| `nexusdav_users`, `nexusdav_disabled_users`, `nexusdav_calendars`, `nexusdav_address_books`, `nexusdav_app_passwords`, `nexusdav_events`, `nexusdav_tasks`, `nexusdav_notes`, `nexusdav_contacts` | The Dashboard's counts, cached for a minute as on the Dashboard; left out when the database is down |
| `nexusdav_backup_last_success_timestamp_seconds` | Unix time of the newest archive in the backups folder; left out when there is none |
| `nexusdav_info{version="…"}` | Always 1; the label is `NEXUSDAV_VERSION` |

A Prometheus scrape job, with the token in a file next to `prometheus.yml`:

```yaml
scrape_configs:
  - job_name: nexusdav
    scheme: https
    metrics_path: /metrics
    authorization:
      type: Bearer
      credentials_file: /etc/prometheus/nexusdav_token
    static_configs:
      - targets: ["dav.example.com"]
```

The worker is not scraped; `nexusdav_queue_up` reports it. A reverse proxy needs no change, but you may limit `/metrics` to the Prometheus host there.
  - **Never logged or stored:** passwords, app password secrets, the `Authorization` header, other request headers, query strings and request bodies, and push service addresses or keys.
- **Rotation:** Compose sets `max-size` `10m` and `max-file` `3`.
- **Caching:** at each start the container caches config, routes, events, views and Filament components (`php artisan optimize`) and serves PHP with OPcache. Changing an environment variable takes a restart, which happens anyway when Compose recreates the container.

## Troubleshooting

| Symptom | Likely cause |
|---|---|
| Client says "401 Unauthorized" | The main password was used instead of an app password, or the app password was revoked. |
| A user is refused for a minute even with the right app password | Someone sent several bad passwords for that username, or one address sent more than 20 bad passwords for any usernames. With `TRUSTED_PROXIES=*` behind a reverse proxy, or with the proxy not listed, every client counts as the proxy's address; list the proxy (see [Environment variables](#environment-variables)). |
| Every log line shows the same client address (the proxy's or a Docker gateway such as `172.18.0.1`), or the panel builds `http://` links behind an HTTPS proxy | The proxy is not in `TRUSTED_PROXIES`, so its `X-Forwarded-*` headers are ignored. The log says `X-Forwarded-For from a peer not in TRUSTED_PROXIES is ignored` with the address to list (see [Reverse proxy](#reverse-proxy-and-well-known)). |
| A user cannot sign in to the portal or the admin panel for up to an hour, from any device, while DAV works | More than **Failed sign-ins per account per hour** (30) wrong passwords or codes were tried for the account from any addresses. With lockout notices on, the user got one mail. Wait for the hour to pass; Diagnostics shows the failed sign-ins and their addresses. |
| Entering only the domain finds nothing | The proxy is not forwarding `/.well-known/caldav` and `/.well-known/carddav` to the app, and it has no fallback redirect. |
| Some operations fail (creating calendars, editing events) | The proxy blocks DAV methods such as `PROPFIND`, `REPORT`, `MKCALENDAR`. |
| Redirects or links use `http://` | `APP_URL` is not the public HTTPS address, or `X-Forwarded-Proto` is not forwarded. |
| The admin panel signs you out right after you sign in | Secure session cookies are on and the panel was opened over plain HTTP. Open it over HTTPS, or set `SESSION_SECURE_COOKIE=false`. Secure cookies are on by default when `APP_URL` starts with `https://`. |
| Large file upload fails | 413 from the app: the file is over Maximum upload size (Settings → Files). 413 from the proxy, a reset connection or a timeout: the proxy's body limit or timeouts are too low (nginx allows 1 MB by default; the files in [docs/proxy](proxy/) allow 128 MB). 507: the data volume is full, or the upload would leave less than **Keep this much free space**. See [Large file uploads](#large-file-uploads-files). |
| `/dav/files/` answers 403 "Files is turned off on this server." | Files is off. Switch it on under **Settings → Files**. |
| A client gets 403 "This app password cannot access files." (or calendars, or contacts) | The app password was generated without that choice. Generate one with it ticked; see [Authentication](#authentication). |
| GNOME Files shows "Operation not supported" after a copy and paste | The copy is complete. Choose **Skip**; Retry makes a second copy (see [Files](#files)). |
| PostgreSQL log shows `ERROR: relation "settings" does not exist` on the first start | Expected on a fresh install, not a fault. The app reads the saved settings at boot, before the migrations have created the table, and falls back to the defaults. The error stops appearing once the migrations have run. |
| The Dashboard says WebDAV-Push is on but the queue worker is not running | The worker is not started, or stopped. Start it (see [Queue worker](#queue-worker-optional)); waiting messages are sent then. Diagnostics shows its last heartbeat. |
| DAVx⁵ does not subscribe (no push subscriptions on Diagnostics) | Push is off, DAVx⁵ has no push service (**Settings → Push**: install ntfy or use FCM), or DAVx⁵ is older than 4.4.10. Sync the account after choosing the push service. |
| Push subscriptions show **Failing** | The push service refused the message; the status shows its answer. A subscription that keeps failing is removed after one to three days. |
| The log says a push subscription was removed because its push service address is not allowed | The push service is on a private network (a LAN ntfy). Turn on **Allow private networks**. |
| You want to know what a status code on Diagnostics means | The (i) button on **Latest DAV errors** lists the codes the server returns, what each means here and what to check. |
| A DAV error is listed on Diagnostics and you need more detail | Search the log for its Request ID: `docker compose logs nexusdav \| grep <id>`. |
| A device may have stopped syncing a calendar or an address book | Check **Diagnostics → Not synced** for the period. A collection on it has had no client request in that time. A collection made in the portal shows **Never** until a client opens it. |
| Tasks or notes are not visible | The client app does not display them (see [Client compatibility](#client-compatibility)). |
| The first contact sync in DAVx5 takes many minutes | DAVx5 saves each contact into Android's contacts storage one at a time, about 0.5 s per contact on a Pixel 7 Pro: roughly 10 minutes for 2,000 contacts. The server's part is a few seconds. Later syncs fetch only changes and are quick. Calendars and other clients (Thunderbird, iPhone, iPad) are not affected ([#1](https://github.com/offsyanka99/NexusDAV/issues/1)). |
| A client reports 503 "The server is busy" during a large import | Many writes arrived at once, and one waited for the database longer than the server retries (about 5 s per try, four tries). Nothing was saved for that item; the client sends it again later (`Retry-After: 5`). It happens mostly on SQLite with many parallel uploads; PostgreSQL handles them better. |
| A client syncs everything again after being offline for a long time | The server keeps the change history for **Keep sync history for (days)** (default 90); older changes are removed by the daily **Remove old sync history** task. A client whose last sync is older gets a 403 `valid-sync-token` and takes a full sync, which ends with exactly the server's data. Raise the setting if clients stay offline longer. |
| An edit made on one device is gone after the other device syncs | Both devices changed the same item. The first to reach the server wins; the server refuses the second write (412 Precondition Failed, listed on Diagnostics) because the item changed after that device last synced. Clients show no message and take the server's version on their next sync. Edit the item again on the second device. |
| A calendar deleted and created again with the same name still shows its old events on an iPad or iPhone | Apple Calendar keeps its local copy when the server refuses its old sync token, and shows those events in the new calendar. The server never receives them again. Remove the calendar account and add it again. DAVx5 and Thunderbird drop the old events themselves ([DAV endpoints](dav-endpoints.md#sync-tokens)). |
| DAVx5 does not use sync tokens for a calendar | **Time range (past days)** is set, even to `0`: DAVx5 then lists the whole calendar on every sync instead. That is correct, only slower for big calendars. Leave the field empty to use sync tokens. |
| A calendar created from an iPad or iPhone has no tasks or notes on the server | The client chooses what a new calendar holds when it creates it, and Apple Calendar asks for events only. Open the calendar under **Edit** on the user's Calendars tab and turn on Tasks and Notes. |
| A calendar or address book deleted and created again with the same name still shows its old name in the client | Clients keep the name they first saw. Refresh the collection list (DAVx5: **Refresh list**) or add the calendar again in Thunderbird. The contents are already the new ones. |
| A calendar query is refused with 507, or the portal says "This period has too many events to show" | More than 10,000 items of one calendar fall in the time range asked for (or the client asked without a range). Choose a shorter range in the client or a shorter view in the portal. Sync (`sync-collection`) is not limited. An expanded query over more than 10 years is refused with 403. |
| Imported contacts do not upload: their PUT answers 415 | The cards are not valid vCards, and the log line's `reason` says why. A common one is `UID MUST NOT appear more than once in a VCARD component` (or `PRODID`): some exports copy a card into a new one and keep both lines. Repair the file ([Migrating from another server](#migrating-from-another-server)), delete the contacts that did not upload in the client, and import the repaired file. |

### Migrating from another server

Export calendars as `.ics` and contacts as `.vcf` from your current server (Radicale, Baïkal, Nextcloud) and keep them as a backup. Import into NexusDAV is planned for Version 2; until then you can import the files through a client that is already connected to NexusDAV.

The server refuses a contact with two `UID` or two `PRODID` lines (415), as CardDAV requires. Exports that were converted by another sabre-based tool can have them: a `UID:sabre-vobject-…` line next to the card's own UID. This command keeps one `PRODID` per card and drops the `sabre-vobject-` UID only when the card has another one, so each card keeps exactly one UID:

```bash
awk '
/^BEGIN:VCARD/ { n = 0; uids = 0 }
{ line[++n] = $0 }
/^UID[;:]/ { uids++ }
/^END:VCARD/ {
  prodid = 0
  for (i = 1; i <= n; i++) {
    if (line[i] ~ /^PRODID[;:]/ && prodid++) continue
    if (uids > 1 && line[i] ~ /^UID:sabre-vobject-/) continue
    print line[i]
  }
  n = 0; next
}
n == 0 { print }
' contacts.vcf > contacts-fixed.vcf
```

## Roadmap

### Version 1 (minimal viable server)

- Minimal admin panel only (no user portal)
- Create and manage users
- Authentication: Argon2id user passwords and app passwords / personal access tokens (for DAVx5, Thunderbird and other clients)
- Rate limiting and brute-force protection for login and DAV (Basic Auth) endpoints
- A simple Diagnostics page in the admin panel: recent failed logins, latest DAV errors and an app password overview
- The app serves `/.well-known/caldav` and `/.well-known/carddav`. Documented proxy fallbacks cover proxies that swallow those paths
- Admin panel creates users and collections (calendars and address books, including collections that hold tasks and notes)
- Events, tasks (VTODO) and notes (VJOURNAL) are written by CalDAV clients
- Basic sync working with DAVx5 (and ideally other clients)
- Core DAV protocols (WebDAV, CalDAV, CardDAV)
- Docker Compose setup: base file + PostgreSQL / SQLite overrides

### Version 1.x

- Basic Sharing and ACL: an admin shares a calendar or address book with another user, read-only or read-write. **Released in 0.3.0**
- WebDAV-Push, with an on/off toggle in the admin panel settings and its subscriptions on the Diagnostics page. **Released in 0.5.0**
- Multilingual admin panel (English and Russian, more as translation files). **Released in 0.1.2**
- Files (WebDAV file storage). **Released in 0.4.0**
- Improved sync reliability
- Export and import of server settings (JSON) on the Configuration page. **Released in 1.6.0**
- Danger Zone: Reset to Default, a factory reset that keeps the admin who runs it. **Released in 1.6.0**

### Version 2

- User portal: Calendar, Contacts, Tasks, Notes, Files, sharing, app passwords and account settings, in English and Russian. **Released in 2.0.0**
- Import / Export (ICS, VCF). **Released in 2.0.0**
- Search across events and contacts. **Released in 2.0.0**
- Holidays calendar. **Released in 2.0.0**
- Scheduled server tasks with a history, and a free-space limit for uploads. **Released in 2.0.0**
- On-server CalDAV scheduling stays later. 2.5.0 does not add it.

### Version 2.x

- Outbound email through an external SMTP server: invitations to people who are not users, reminders, account notices (including login and lockout mail, each with an on/off option), share notices and reports. Replies are not read. **Released in 2.1.1**
- Managed attachments on an event, a task, a note and a contact. **Released in 2.5.0**
- User quotas for files, and a Trash for deleted files. **Released in 2.1.0**
- A color on one event, birthday calendars, and editing a repeating event (this occurrence, the following ones, or all), including drag and a move to another calendar. **Released in 2.1.0**
- Contact photos, and finding and merging duplicate contacts. **Released in 2.1.0**
- Moving, copying or deleting several files, uploading a folder, and downloading a folder as a zip. **Released in 2.1.0**
- A portal upload that continues after a reload, and a queued import for a file over 20 MB. **Released in 2.1.1**
- Read-only view of images, PDFs, video and text files in the portal. **Released in 2.1.2.** Word documents and spreadsheets: **released in 2.4.3** (PR 93)
- A markdown toolbar on a note. The stored note stays a `VJOURNAL`. **Released in 2.1.2**
- Editing a task or a note lists its subtasks in the same dialog. **Released in 2.4.5**
- A note's dialog no longer lists or deletes its subtasks. **Released in 2.4.6**
- Logs / audit trail
- Health checks on the Dashboard and Diagnostics (database, disk, queue and email). **Released in 2.1.1**
- Automatic local backups, with download and restore. **Released in 2.2.0.** Copies to a folder, WebDAV or SFTP **released in 2.2.3**; cloud storage stays later
- Multilingual user portal
- Optional 2FA. **Released in 2.2.0**
- Trash and restore of events, tasks, notes and contacts (**released in 2.2.0**), direct import from Radicale, Baïkal and Nextcloud, and editing office documents in the browser
- Read-only calendar links (ICS subscription without a password). **Released in 2.2.0**
- A mobile-friendly user portal with dark mode, and an admin panel optimised for mobile
- External calendars by URL, read-only app passwords, and access for AI assistants over MCP. Released in 2.5.0
