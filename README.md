# NexusDAV

[![CI](https://github.com/offsyanka99/NexusDAV/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/offsyanka99/NexusDAV/actions/workflows/ci.yml)
[![Security audit](https://github.com/offsyanka99/NexusDAV/actions/workflows/audit.yml/badge.svg?branch=main)](https://github.com/offsyanka99/NexusDAV/actions/workflows/audit.yml)
[![Release](https://img.shields.io/github/v/release/offsyanka99/NexusDAV)](https://github.com/offsyanka99/NexusDAV/releases/latest)
[![Container image](https://img.shields.io/badge/ghcr.io-nexusdav-blue?logo=docker)](https://github.com/offsyanka99/NexusDAV/pkgs/container/nexusdav)
![PHP 8.4](https://img.shields.io/badge/PHP-8.4-777BB4?logo=php&logoColor=white)
![Laravel 13](https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white)
[![License: MIT](https://img.shields.io/github/license/offsyanka99/NexusDAV)](LICENSE)
[![Buy Me a Coffee](https://img.shields.io/badge/Buy%20Me%20a%20Coffee-hummersoft-FFDD00?logo=buymeacoffee&logoColor=black)](https://buymeacoffee.com/hummersoft)

![NexusDAV logo](docs/images/NexusDAV_new_logo.jpg)

**Self-hosted CalDAV / CardDAV / WebDAV server** with an admin panel and a web portal for every user. Calendars, contacts, tasks, notes and files in one container, built on [sabre/dav](https://sabre.io/), Laravel and Filament.

**How is it different?** Unlike Radicale, Baïkal and standalone sabre/dav, NexusDAV comes with a full admin panel built on Filament and a user portal for every user; unlike Nextcloud, it stays focused on calendars, contacts, tasks, notes and files instead of being a full groupware suite.

## Status

The current release is **2.5.0**. Images for amd64 and arm64 are published as `ghcr.io/offsyanka99/nexusdav`. NexusDAV is for a homelab or a small team that wants those collections in one place.

A few limits matter before you install:

- PostgreSQL or SQLite is chosen at the first start and stays that way.
- Files stay off until an admin turns them on under **Settings → Files**.
- Email is off until an admin sets up an SMTP account under **Email → Delivery**. NexusDAV runs no mail server and reads no incoming mail.
- Notes show up in few clients. The one the project uses is DAVx⁵ with jtx Board.
- DAVx⁵, Thunderbird, and Apple Calendar and Contacts have been used with it. The client table is in the [guide](docs/guide.md#client-compatibility).

## Features

### DAV server

- **CalDAV** for events, tasks (`VTODO`) and notes (`VJOURNAL`); **CardDAV** for contacts; **WebDAV** file storage.
- Sync tokens, recurring events with exceptions, and discovery through `/.well-known/caldav` and `/.well-known/carddav`.
- **Sharing** of calendars and address books with other users, read-only or read-write.
- **WebDAV-Push**: a client is told when a collection changes, so it syncs without polling.
- **App passwords**, one per device, optionally limited to calendars, contacts or files. The account password is not accepted on `/dav`.
- **Read-only calendar links**: an owner publishes a calendar as an `.ics` subscription at a secret address, with no account needed.

### User portal

Each person signs in at the server's address, in English or Russian, and works with their own data:

- **Calendar** with Day, Week, Workweek and Month views, repeating events (this occurrence, the following ones, or all), drag and drop, a color per event, holiday calendars, birthday calendars built from contacts, and `.ics` import and export.
- **Contacts** with photos, groups and categories, search, duplicate detection and merge, and `.vcf` import and export.
- **Tasks** with subtasks edited in the same dialog, filters and overdue marks, and **Notes** with a markdown toolbar.
- **Files** with resumable upload, folders, move, copy, zip download, a quota, a read-only view of images, PDFs, video and text files, and sharing a file or a folder with another account (read only, or read and write for a folder).
- **Trash** for files, events, tasks, notes and contacts, with restore.
- **Attachments** on events, tasks, notes and contacts, from the computer or copied from Files, kept in the item so synced apps get them too.
- Sharing, app passwords, two-factor sign-in with an authenticator app, passkeys, and search across events and contacts.

### Admin panel

- Users, their calendars and address books, shares, and server settings (each setting also has an environment variable).
- A **Dashboard** with counts and health checks (database, disk, queue, email), and **Diagnostics** with push subscriptions, app passwords, account changes and **Not synced**, the collections no client has opened lately.
- **Automatic backups** every night, with download and **Back up now**; restore from the container shell. Export and import of settings, and a factory reset.
- **Scheduled tasks** with a history, run by the queue worker.
- **Outbound email** through your SMTP account: invitations, reminders, share notices, account notices, reports, and contacts, tasks and notes a user sends from the portal.
- English and Russian.

### Security and operations

- Every query is scoped to the owner or an explicit share; another user's path answers 404, never 403.
- Optional two-factor sign-in and passkeys; app-password clients are not affected.
- A login throttle, and no passwords, secrets or request bodies in the logs.
- Secrets from files (`*_FILE`) for Docker secrets, `GET /health` for container health, and a request log with an ID on every line.
- **Prometheus metrics** at `GET /metrics`, off until a token is set.
- Runs as a Docker container (PostgreSQL or SQLite) or as a TrueNAS SCALE Custom App.

Setup, configuration, backup and the roadmap are in the [guide](docs/guide.md).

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

   `ADMIN_PASSWORD` must be at least 12 characters. For PostgreSQL also set `DB_PASSWORD`. `APP_KEY` is generated on first start and stored on the data volume. Remove `ADMIN_PASSWORD` after the first login.

3. Start the server (pick one database; do not change it later):

   ```bash
   # PostgreSQL (recommended for production)
   docker compose -f compose.yaml -f compose.postgres.yaml up -d

   # or SQLite (simple deployments and development)
   docker compose -f compose.yaml -f compose.sqlite.yaml up -d
   ```

   To build the image from the checkout instead, add `-f compose.build.yaml` last and `--build`.

   **TrueNAS SCALE:** install as a Custom App instead of running Compose by hand — see [docs/truenas/custom-app.sqlite.yaml](docs/truenas/custom-app.sqlite.yaml) or [docs/truenas/custom-app.postgres.yaml](docs/truenas/custom-app.postgres.yaml), explained in the [guide](docs/guide.md#installing-on-truenas-scale).

4. Open the admin panel at `http://localhost:8080/admin` (or your `APP_URL`) and create a user. That user gets a default calendar and address book; add more from the user page. Events, tasks and notes are written by a CalDAV client, not in the admin panel.

5. Put it behind an HTTPS reverse proxy: ready-to-use files for Caddy, nginx and Traefik are in [docs/proxy](docs/proxy/), explained in the [guide](docs/guide.md#reverse-proxy-and-well-known).

6. Connect a client with that user's **app password**, not the account password. Client steps and DAV URLs are in the [guide](docs/guide.md#client-setup-and-compatibility).

Lost the admin password? With email on, **Forgot password?** on the sign-in page sends a link. The shell command in the [guide](docs/guide.md#resetting-the-admin-password) works with email off.

## Documentation

- [Guide](docs/guide.md) — requirements, configuration, clients, backup, troubleshooting and roadmap
- [Apps](docs/apps/README.md) — what Calendar, Contacts, Tasks, Notes, Files and the admin panel include
- [Architecture](docs/architecture.md) — how Laravel, Filament and sabre/dav fit together
- [Data model](docs/data-model.md) — tables and relationships
- [DAV endpoints](docs/dav-endpoints.md) — sabre/dav paths and behavior

## Contributing

Bug reports, client compatibility reports, documentation fixes and code contributions are welcome. Please read [CONTRIBUTING.md](CONTRIBUTING.md) before opening a pull request.

## Security

Please do not report security vulnerabilities through public issues. See [SECURITY.md](SECURITY.md) for how to report them privately.

## License

MIT. Copyright (c) 2026 HummerSoft. See [LICENSE](LICENSE).
