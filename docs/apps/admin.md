# Admin panel

The admin panel is the operator's interface, built with Filament. It manages users, collections, and server settings. It is not the user portal. The user portal is a separate personal interface and arrives in Version 2. Until then, every management task goes through the admin panel.

A person signs in to the admin panel with the admin account. CalDAV and CardDAV clients do not use that password. They use an app password created here.

The first admin is created on first start from `ADMIN_EMAIL` and `ADMIN_PASSWORD`. Remove `ADMIN_PASSWORD` from `.env` after the first login. `APP_KEY` is not in `.env`. It is generated on first start and stored on the data volume.

## After sign-in

Sign-in lands on the **Dashboard**. The Dashboard shows the server at a glance: server status, which services are running, and statistics. Storage numbers are on the Files storage card (since 0.4.0). Database, disk, queue and email health are on **Server status** (released in 2.1.1). Version 1 still opens here, with the status that exists at that point.

A menu links to the other admin pages. The items include **Settings**, **Configuration**, **Users** and **Diagnostics**, plus the other pages described below as they arrive. Whether that menu sits on the left or along the top is not decided yet.

The user menu (top right) has a **User portal** link while the portal is switched on (released in 2.0.0, on by default), and a **Language** item (since 0.1.2). Each admin chooses English or Russian there, or **Server default** to follow the Configuration page. The menu item shows the language in use. A language chosen there always wins over the Configuration page. The login page uses the server default.

### Settings

The Settings page holds system-level controls for services and related options.

**Version 1.**
- Enable or disable CalDAV, CardDAV, Tasks (VTODO) and Notes (VJOURNAL). A service that is off answers 403 on DAV and keeps its data. With Tasks or Notes off, calendars stop offering that component: existing items stay readable and can be deleted, new ones are refused.
- Logging level for the server.
- A field whose environment variable is set (for example `NEXUSDAV_CALDAV` or `LOG_LEVEL`) is read-only, with a lock. The [guide](../guide.md#settings-in-the-admin-panel) lists every variable.

**Version 1.x.**
- Enable or disable Files (Settings, `NEXUSDAV_FILES`; released in 0.4.0) and WebDAV-Push (Settings, `NEXUSDAV_PUSH`; released in 0.5.0), and configure their options. Both are off after an upgrade until an admin turns them on.
- WebDAV-Push options, shown while push is on: Include Files in push, Push subscriptions per user (100), Allow private networks (for a push service on the LAN) and Push log level. The help under the switch says whether the queue worker, which sends the messages, is running.
- Enable or disable Sharing (Settings, `NEXUSDAV_SHARING`; released in 0.3.0).
- See how much space the files take: a Files storage card on the Dashboard with the total size, the number of files, the users who have files and the free space of the volume. The total is counted when an admin clicks Refresh, because walking every file is slow on a large library; opening the Dashboard never does it. The count also adds what users' Trash holds, shown as its own line (PR 86).
- Maximum upload size for Files (Settings, `NEXUSDAV_FILES_MAX_UPLOAD_MB`, 128 MB by default; released in 0.4.0). Per-user disk space limits (quotas) are set on the user form (Version 2.x, built).

**Version 2.**
- **User portal** section (released in 2.0.0): the **User portal** switch (`NEXUSDAV_PORTAL`, on by default; off, `/` and every portal address open the admin panel) and **Portal log level** (`NEXUSDAV_PORTAL_LOG_LEVEL`, Info), shown while the portal is on.
- Enable or disable on-server Scheduling.

**Version 2.x.**
- Enable or disable Managed Attachments.
- **Calendar links** (Services, `NEXUSDAV_CALENDAR_LINKS`, off; built): lets owners publish a calendar at a secret read-only `/ical/` address. Off answers 404 on every link and keeps them.
- **External calendars** (Services, `NEXUSDAV_EXTERNAL_CALENDARS`, off; released in 2.5.0): lets users add a read-only copy of an iCalendar feed at an `https` address ([External calendars](calendar.md#external-calendars)). Off hides **Add external calendar** and stops the refreshes; the calendars stay.
- **AI agents** (Services, `NEXUSDAV_AI_AGENTS`, off; released in 2.5.0): lets users create agent tokens for an AI assistant on `/mcp` ([AI agents](../guide.md#ai-agents)). Off answers 404 on `/mcp` and hides the portal page; the tokens are kept.
- **Keep deleted items for** also covers deleted events, tasks, notes and contacts (PR 87).

### Configuration

The Configuration page holds server-wide preferences.

**Version 1.**
- Server time zone, time format and week start day. The time zone applies to users without their own, to new calendars, and to times shown in the panel.
- Rate limiting settings: failures per username, failures per address, and the window. **Failed sign-ins per account per hour** (`NEXUSDAV_RATE_LIMIT_PER_ACCOUNT`, 30, from 5 to 1000) counts wrong passwords and two-factor codes for one account on the admin panel and the portal from any address; DAV is not affected.
- Session settings: lifetime (minutes of inactivity; the panel then returns to the sign-in page by itself, with a message that stays until closed) and secure cookies. Secure cookies are on by default when `APP_URL` is `https`, and can be turned on only over HTTPS.
- How long failed logins and DAV errors are kept for Diagnostics.
- Changes apply from the next request, with no restart. Locked fields work as on Settings.

**Version 1.x.**
- Default interface language, built in 0.1.2 (`NEXUSDAV_LOCALE`). Each admin can override it from the user menu.
- **Portal session lifetime** (Version 2, `NEXUSDAV_PORTAL_SESSION_LIFETIME`, 480 minutes) under Sessions: inactivity in the user portal before the user is signed out. The portal and the admin panel share one sign-in; each counts its own inactivity, and when either runs out the user is signed out of both.
- **Settings backup** (1.6.0): export the settings of the Settings and Configuration pages as JSON, and import such a file after a preview of what changes. Values that come from the environment and secrets are not exported, and the file has no users, calendars or contacts (see the guide's [Backup, restore and upgrade](../guide.md#backup-restore-and-upgrade)). Since PR 114 the file also has the settings of the Email page and the email templates; importing a file with templates replaces the saved ones, and an older file without them leaves them as they are. The file is at most 1 MB.

**Version 2.x.**
- Backup and restore settings for configuration and data. Built: **Backups** section on Settings with **Backups** on or off (`NEXUSDAV_BACKUP`, on), **Backups to keep** (`NEXUSDAV_BACKUP_KEEP`, 7) and **Include files in backups** (`NEXUSDAV_BACKUP_FILES`, off); the schedule is the **Back up the server** task. **Copy to** (2.2.3, `NEXUSDAV_BACKUP_TARGET`) copies each archive to a mounted folder, a WebDAV URL or an SFTP URL, with username, password (encrypted), the pinned SFTP host key, **Copies to keep on the target** and a **Check** button. A restore runs from the container shell (`nexusdav:restore-backup`), never from the panel.
- Health check settings.
- SMTP settings and the From address used for outbound email. Built (PR 95), on the **Email** page since PR 114 (see below).

On the same page, a **Danger Zone** section (1.6.0) contains **Reset to Default**: a factory reset that deletes every other user, all data and files, and the saved settings, and keeps the admin who runs it. It asks twice: a warning with what is deleted and kept, then the server's name and the admin's password (see the guide's [Danger Zone](../guide.md#danger-zone-reset-to-default)).

### Email

The Email page (PR 114; before it, the **Email** section of Configuration) has three tabs. Setting keys, environment variables and locks are the same as before.

- **Delivery:** **Outbound email**, SMTP server, port, encryption (STARTTLS, TLS or none), username, password (stored encrypted with `APP_KEY`, never shown again, not exported), From address and From name, each lockable by its `NEXUSDAV_*` variable, and **Send a test message** to the signed-in admin, which reports could not connect, sign-in refused or address refused without the host or the server's answer.
- **Notices:** **Sign-in notices** and **Lockout notices** (PR 96, `NEXUSDAV_MAIL_LOGIN` and `NEXUSDAV_MAIL_LOCKOUT`, both off).
- **Templates:** uploaded Markdown templates that replace the built-in text of one kind of mail (ready-made English and Russian ones are in `examples/email-templates/`) (the names and placeholders are in the guide's [Email templates](../guide.md#email-templates)). **Upload template** takes a name, a language (**Any** or one the server has) and a `.md` or `.txt` file, UTF-8, at most 32 KB; a template that does not read is refused with the reason, and one with the same name and language is replaced. Each row has **Preview** (sample values, sends nothing), **Send test** (one message to the signed-in admin, at most five an hour), **Download** and **Remove**. Admins only: a portal user gets 403, like every admin page.

### Users

The Users page lists all accounts. An administrator can search the list by username, display name or email, create a new user, and edit, enable, disable or delete an existing one. The **Storage** column shows how much the user's files take, and with a quota "906.1 KB / 5 GB" (amber from 90%, red when full); "—" until the user's files have been counted once.

**Storage quota (GB)** on the user form limits the user's files (Version 2.x, built). Decimals are allowed (1.5); empty means no limit. Calendars and contacts do not count. A write that would go over it is refused; deleting and moving always work.

Selecting a user shows their basic information together with the calendars and address books that belong to them. **Files storage** shows the Users table's storage text with the quota; **Calendar data** and **Contact data** show the bytes of the calendars and address books the user owns (PR 89; a share counts for its owner only, refreshed every minute). **Portal sign-in** says whether the user can sign in to the user portal: possible, no password, user disabled, or the portal is off. The password help says that the password signs in to the user portal (and admins to the admin panel), never to DAV. From there the administrator can create a new calendar or address book for that user.

Creating a calendar includes choosing a URI, display name, description, a color, and whether the collection holds tasks (VTODO) or notes (VJOURNAL). The color is Filament's color picker: the swatch opens a hue and saturation panel, the field still shows the hex code, and the stored value is `#RRGGBB` (default `#1A73E8`). Creating an address book includes a URI, display name and description.


### Diagnostics

The Diagnostics page shows operational status and recent problems. Its heading gives the last 24 hours' failed logins and DAV errors, the same numbers as the Dashboard's Needs attention card. It helps an administrator see why a client cannot sync or why a notification did not go out. A simple version arrives in Version 1 and grows in later versions.

**Version 1**
- Recent failed login attempts to the admin panel and the DAV endpoint (time, IP, user, reason). From Version 2, also to the user portal (source **User portal**, with the reasons unknown user, bad password, user disabled and no password). Passwords and app password secrets are never stored or shown
- Latest DAV errors (4xx/5xx responses on `/dav/*`, with method, path, status, user and, for rejected logins, the reason such as revoked app password or main password used). An (i) button in the table header opens a list of the status codes the server returns, with what each means here and what to check (in English and Russian). A request without credentials is not an error and is not listed
- A Request ID on each row (shown for DAV errors, optional for failed logins). Searching the container log for it shows that request's log lines, including any error detail
- App passwords across all users (user, device, created, last used, revoked or expired; can be revoked). Since the read-only passwords and agent tokens (released in 2.5.0), also **Access** (Full access or Read only) and **Used by** (Devices (DAV) or AI agent)
- Reasons are stored in English, so log searches work in any language. Since 0.1.2 the page shows them in the admin's language

**Version 1.x**
- WebDAV-Push subscriptions (user, collection, push service host, expiry, last push, status: Delivered, Failing with the push service's answer, No push yet, Expired), filtered by status, with revoke. A revoked subscription comes back when the device subscribes again; revoking its app password stops it. Released in 0.5.0
- The queue worker: running or not, its last heartbeat and the jobs waiting, with a warning while push is on and the worker is not running. Released in 0.5.0

**Version 2.x**
- Collections without recent sync. Built in 2.2.0 (PR 109) as **Not synced**: calendars and address books no client has opened in 7, 30, 90 or 365 days (30 by default), with the owner, the type and the last access or **Never**
- Quotas and usage per user (size of calendars and contacts on the user's page, PR 89; the file quota and file usage are built)
- Extended health check (database, disk, queue, SMTP, WebDAV-Push worker). Database, disk and queue are built: a **Health** card on Diagnostics and the same three entries in the Dashboard's **Server status** (disk OK below twice **Keep this much free space** is Low; queue Running or Not running, with the waiting and failed job counts). **Needs attention** lists low free space (also with Files off) and failed jobs. The queue worker card adds the failed job count, and the **Failed jobs** table below it lists each failed job (time, job, queue and the error with its values hidden) with **Retry** and **Delete**, one or all. SMTP is built as the Dashboard's **Email** entry (Off, OK with when the last mail went out, or Unavailable after a failed **Check**). `GET /health` stays the database only
- Mail queue: built. A **Mail** section lists the mail waiting, waiting to try again, failed and not sent while email was off, by type and recipient domain, with **Retry** and **Delete** on a failed one. **Needs attention** counts failed mail
- User log filter (filter server logs by username or principal)
- Backups (last successful backup, size, errors). Built as the **Backups** page (after Scheduled tasks): the archives with time and size, **Download** and **Delete**, the last and next run, and **Back up now**. A failed run is listed under **Needs attention** like any scheduled task; with a backup target set, the page also shows **Copy to** and the last copy, and a failed last copy is listed under **Needs attention**

### Scheduled tasks (Version 2)

The **Scheduled tasks** page lists the server's maintenance tasks: each one's schedule in words (for example "Every month on day 1 at 03:00"), its last run (result, time, duration and a short summary) and its next run, in the server time zone. **Edit schedule** sets Off, Daily, Weekly, Monthly (day 1 to 28) or a custom cron expression and shows the next run it makes; a schedule set by `NEXUSDAV_SCHEDULE_<TASK>` is locked. **Run now** queues a run for the worker, and **History** shows the last 30 runs. The Dashboard's **Scheduled tasks** card shows the next task due, the last result of each task and a warning when the queue worker is not running; **Needs attention** lists a task whose last run failed.

## What each version includes

**Version 1.**

- Sign in, and reset a lost admin password from the container shell. The reset is logged. It signs out existing sessions and can revoke app passwords. It does not send email.
- Create and disable users. Passwords are stored with Argon2id.
- Create an app password for a user, one per device, for calendars, contacts, files or a mix of them (built in 2.2.0, PR 110), with full access or read only (released in 2.5.0). The main password is not accepted on the DAV endpoint.
- Rate limiting and brute-force protection on the login form and on DAV Basic authentication.
- A simple Diagnostics page: recent failed logins, latest DAV errors and an overview of app passwords. Failed logins and DAV errors are kept for a limited time and then pruned.
- Create collections: calendars and address books, including collections that hold [tasks](tasks.md) or [notes](notes.md).
- It does not edit events, tasks, notes, or contacts. Clients write those.
- Choose the database before the first start, PostgreSQL or SQLite. The panel cannot switch it later.
- Server settings that are not required to boot live in the database. A setting that is also an environment variable stays read-only in the panel, and the environment value wins.

**Version 1.x.**

- Share a calendar or an address book with one or more users on the server, read-only or read-write, from the user's Calendars or Address books tab, see who has it in a table, change or remove shares one by one or in bulk, and see on a user's page what was shared with them (released in 0.3.0). Shares are made in the panel; a client shows the shared collection but does not create shares.
- Turn WebDAV-Push on or off, see whether the queue worker runs (Dashboard, Diagnostics), and view and revoke its subscriptions on the Diagnostics page. The implementation is the bitfire draft named in the [guide requirements](../guide.md#requirements), not a sabre/dav plugin. Released in 0.5.0.
- Use the panel in more than one language: English and Russian, with a language per admin and a server default. More languages can be added as translation files. Released in 0.1.2.
- See that a user's [Files](files.md) home exists, on the user's page, and read in the delete confirmation that the home goes with the user. Released in 0.4.0.

**Version 2.**

- The user portal exists beside the panel. People manage their own calendars, contacts, tasks, notes, and later files there. The admin panel stays the operator's tool.
- On-server scheduling is a server feature. The panel does not become a mail client. Version 2 sends no email.
- Import and export of `.ics` and `.vcf`, and search across events and contacts, are available. Day-to-day editing of a person's own data belongs in the user portal.

**Version 2.x.**

- Outbound email settings for the external SMTP server: invitations to people without an account, reminders, share notices, account notices, reports, and the contacts, tasks and notes users send from the portal (Diagnostics lists them as "Contact, task or note"). Login notifications and account-lockout emails can each be switched off. The panel does not read incoming mail.
- A password reset can also email a link, once SMTP is configured. The shell command from Version 1 still works without mail. Built (PR 96): **Forgot password?** on both sign-in pages, and **Email a sign-in link** when a user is created without a password (see the guide's [Email](../guide.md#email)).
- Storage statistics, an audit log of logins and admin actions, and fuller health checks. (The file quota per user is built. Calendar and contact bytes are built: PR 89, on the Dashboard's Calendars and Contacts cards and the user's page.)
- Optional two-factor authentication for the panel. Built in 2.2.0 (PR 107): each user turns it on for the panel and the portal (**Sign-in security** in the user menu, formerly **Two-factor sign-in**); an admin can turn it off for another user from the user's page, recorded on Diagnostics under **Account changes** (see the guide's [Two-factor sign-in](../guide.md#two-factor-sign-in)).
- Passkeys for the panel and the portal (released in 2.5.0): each user adds them on **Sign-in security** or the portal's Account page and signs in with **Sign in with a passkey**; an admin can remove another user's passkeys from the user's page (**Remove passkeys**, under **Account changes** on Diagnostics). See the guide's [Passkeys](../guide.md#passkeys).
- A layout optimised for mobile. Filament's layout is already responsive, and its light, dark and system theme switcher is already on.

## Who does what

| Action | Admin panel | User portal | DAV client |
|---|---|---|---|
| Create a user | Version 1 | No | No |
| Create a calendar or address book for any user | Version 1 | Version 2, only their own | No |
| Edit an event, contact, task, or note | No | Version 2, only their own | Version 1 |
| Create an app password | Version 1 | Version 2, for their own devices | No |
| Change server settings | Version 1 | No | No |
| Share a collection | Version 1.x | Version 2, their own collections | No. A client shows collections shared with that user |

Health for Version 1 is the unauthenticated `/health` endpoint, which reports that the app and the database are up and does not reveal details. The richer checks inside the panel are Version 2.x.

## Not in the plan yet

- A user portal before Version 2
- Email of any kind before Version 2.x
- Switching PostgreSQL and SQLite after install
- A web page that sets the admin password from an environment flag. Recovery stays the shell command, so a stranger who reaches the site first cannot claim the account
- Webhooks or automation tokens
