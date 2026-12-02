# Plan for Version 2, 2.x and later

This document collects features planned for Version 2 and beyond. The labels are the intended target; release numbers are given when a version ships, as in the [Version 1.x plan](implementation-plan-v1x.md).

Sources: [guide.md](../guide.md), the [apps](../apps/README.md) pages, [admin.md](../apps/admin.md), the design notes under [docs/design](../design), and the items the Version 1.x plan leaves out.

## After 2.0.0: PR 77 to PR 85

These PRs come from the review of PR 51 to PR 63 in the [Version 2 plan](implementation-plan-v2.md#decisions-and-open-questions-from-pr-5163-for-review). They are **after 2.0.0** and are not part of that release. None of them is implemented. Every PR follows the rules of the Version 2 plan: tests on SQLite and PostgreSQL, strings in `lang/en.json` and `lang/ru.json`, and a hand-check section in `docs/testing/portal-testing.md` for what a user sees.

| Order | PR | Milestone | Title | Effort | Needs |
|---|---|---|---|---|---|
| 1 | PR 77 | M19 | Move an event, task or note to another calendar | High | 2.0.0 |
| 2 | PR 78 | M19 | Edit recurring events, tasks and notes | High | 77 |
| 3 | PR 79 | M19 | Drag and drop and resizing in the calendar | High | 78, 69 |
| 4 | PR 80 | M19 | Contact photo: add, change, remove | Medium | 68 |
| 5 | PR 81 | M19 | Files: move, copy and more operations | High | 2.0.0 |
| 6 | PR 82 | M19 | Resume an upload after a reload | Medium | 61 |
| 7 | PR 83 | M19 | Queued import with progress | High | 71, 63 |
| 8 | PR 84 | M19 | Contact groups and duplicates | High | 68 |
| 9 | PR 85 | M19 | Browser smoke tests in CI | Medium | 2.0.0 |

| # | Milestone | Effort | PRs | Depends on |
|---|---|---|---|---|
| M19 | After 2.0.0: editing, files, import and tests | High | 77–85 | 2.0.0 |

## PR 77 — Move an event, task or note to another calendar (Effort: High)

**Scope:** (R3, after 2.0.0)
- The **Calendar** field of the edit form can be changed. A new service moves the object: it **creates it in the target calendar and deletes it from the source under both write locks** (taken in id order, so two moves cannot deadlock), with the same UID, in one transaction; both calendars push. Clients see a delete and a create, as they would from another client.
- The user needs write access to **both** calendars; a holiday calendar and a read share are refused as source and target. The target must hold the kind (tasks and notes).
- A task moves **with its subtasks** (`RELATED-TO` stays valid); a recurring series moves whole, with its exceptions.
- A conflict (the UID already exists in the target) is refused with that reason.

**Tests:** each kind; a series with exceptions; a task tree; a locked object; a read-only target; another user's calendar; push for both; the index rows move; both databases.

## PR 78 — Edit recurring events, tasks and notes (Effort: High)

**Scope:** (R3, after 2.0.0; Decision 14 is replaced)
- Editing a recurring item asks **this occurrence only, this and the following, or all** (as Google and Apple do). This occurrence writes an override (`RECURRENCE-ID`); this and the following ends the series with `UNTIL` and starts a new one with a new UID; all edits the master. Deleting asks the same.
- A **repeat editor** for the rule: daily, weekly (weekdays), monthly (day or weekday), yearly; every N; ends never, on a date, or after N times; exception dates.
- Tasks and notes use the same editor. Only properties the editor writes are written; everything else is kept (rule 13: no conversion beyond what sabre does).
- Needs your approval before it starts: it is the biggest change to the item model since PR 53.

**Tests:** each scope on events, tasks and notes; DST; overrides kept; a series split keeps earlier occurrences; the repeat rule round trip with a client's own rule (unknown parts kept); a client reads the result.

## PR 79 — Drag and drop and resizing in the calendar (Effort: High)

**Scope:** (R2, after 2.0.0)
- **A short spike first:** build the interaction on our own grid (Alpine pointer events, snapping to 15 minutes, touch) or use FullCalendar's MIT packages (`@fullcalendar/core`, `daygrid`, `timegrid`, `interaction`; the scheduler and resource views are paid and stay out). The spike decides on keyboard access, the weight of the dependency, the dark theme and how much glue is left. Adding a dependency needs your approval.
- Move an event to another time or day, and resize its end, through `EventFields` and `CalendarItemStore` (the ETag check, the read-only rules, push). A recurring event uses PR 78's scope question. Keyboard: move and resize with the keys, as an alternative to dragging.

**Tests:** a drop and a resize reach a client; a conflict with a phone's change; a read-only calendar offers no handles; a recurring event asks the scope; keyboard use.

## PR 80 — Contact photo: add, change, remove (Effort: Medium)

**Scope:** (R12, after 2.0.0) An upload field in the contact form (JPEG, PNG, GIF or WebP, up to 5 MB, checked by its bytes), **Remove photo**, written as an embedded photo in the card's own version. Resizing and re-encoding to a smaller JPEG is a conversion (rule 13): decide whether to do it before this PR starts.

**Tests:** add, change and remove on vCard 3.0 and 4.0; the comma fix holds; a refused type and size; the photo in a client.

## PR 81 — Files: move, copy and more operations (Effort: High)

**Scope:** (R14, after 2.0.0) **Move** and **Copy** (a folder into another, never into itself; the name rules; locks; one push per change) with a **Move to…** dialog and drag and drop onto the folder tree. After that, in separate PRs when asked for: multi-select with bulk actions, a preview of images and PDFs, and search in file names. `FileStore::move()` exists and is tested.

**Tests:** as PR 50a for move, plus copy (dead properties follow the file, as in the security review's COPY and MOVE fix), a folder tree copy, a locked source or target, and the push topics.

## PR 82 — Resume an upload after a reload (Effort: Medium)

**Scope:** (Q4, after 2.0.0) The browser keeps the upload id with the file's name, size and last-modified time in `localStorage`; choosing the same file again asks the server (`GET`) and continues. A name taken by another client is checked again every tenth chunk.

**Tests:** a reload in the middle and a resume; a different file with the same name does not resume; an upload older than a day is gone.

## PR 83 — Queued import with progress (Effort: High)

**Scope:** (Q5, after 2.0.0) For a file over about 20 MB, store the upload, queue an import job on the worker (the scheduler's job pattern), and show progress and the result on the page and in a notification; a smaller file keeps the in-request import. Job state needs a table or a cache record; it is reset and pruned like the scheduler's history.

**Tests:** a large import in the background with progress; the page can be closed; a cancelled import; a worker restart in the middle; the result dialog; both databases.

## PR 84 — Contact groups and duplicates (Effort: High)

**Scope:** (Q11, after 2.0.0, with the duplicate detection and merge that the design note already moves to Version 2.x) Groups and categories (`CATEGORIES`, Apple's group cards) shown and editable; duplicates found by name, email and phone, and merged with a choice per field.

## PR 85 — Browser smoke tests in CI (Effort: Medium)

**Scope:** (Q12, after 2.0.0) A small Playwright run in CI on SQLite: sign in, the calendar `...` menu, the upload, the import dialog, and the Dashboard. The image build already has Node.

**With M6 (the translation milestone), not in this list:** Ukrainian holiday text and its test expectations (R1), and more holiday languages (R6).

## Version 2 and 2.x

### User portal

A basic user portal beside the admin panel. A UI draft is in [docs/design/user-portal.md](../design/user-portal.md). People manage their own data there; the admin panel stays the operator's tool.

- Their own calendars, contacts, tasks and notes. The portal is the first NexusDAV screen that edits a note
- Their own file home ([Files](../apps/files.md))
- Their own app passwords, one per device
- Sharing their own calendars and address books with other users on this server
- Their own time zone and language (the `users.timezone` and `users.locale` columns already exist)
- Session settings for the portal, and a portal log level on the Configuration page
- **User dashboard** — a landing page that shows upcoming events, overdue tasks, recently modified files and current quota usage so the user sees what needs attention without navigating into each app.
- Multilingual user portal
- Search across events and contacts

### Calendar and contacts

- Holidays calendar (the country is selected first)
- Custom color for a specific event
- Duplicate contact detection and merge
- Import / Export of ICS and VCF (calendars, contacts, tasks and notes)

### Files and storage
- User quotas
- Trash for files in the user portal
- **In-browser preview** — view images, PDFs, office documents and common video formats directly in the portal without downloading them first.
- **Bulk operations** — select multiple files and download them as a zip, move them, or delete them in one action.

### Notes

- Extend User portal Notes functionality. Give the user the option to choose how to save Notes - as WebDAV notes or as a CalDav. If as a WebDav Notes - the `folder` should be configured in advance in the User settings.
- Add support of Apple Notes

## Version 2.5.x

### Server features

- On-server CalDAV scheduling (invitations and free/busy between users on this server). No outbound email yet
  - A Scheduling on/off switch on the Settings page
  - Room and resource calendars that can be booked through scheduling

### Email and notifications

- Outbound email through an external SMTP server
  - Invitations to people who are not users of this server
  - Notifications and reminders
  - Calendar and address book share notices
  - Account notices (login notifications and account-lockout emails, each can be switched off)
  - System reports
- Replies to emailed invitations are not read or processed
- Password reset can also email a link once SMTP is configured (the shell command from Version 1 still works without mail)

### Attachments and storage

- Managed Attachments, with an on/off switch on the Settings page
- Per-user and server storage statistics for calendars and contacts. File usage (each user's files, and free space on the volume) is already on the admin Dashboard since 0.4.0. `users.quota_bytes` exists and is not enforced.

### Files and data

- Editing office documents in the browser
- Trash and restore of deleted items
- Direct import from Radicale, Baïkal and Nextcloud
- **File versioning** — keep a limited history of previous versions of a file (for example the last N versions or versions from the last 30 days) so a user can restore an earlier copy after an accidental overwrite.
- **Public share links** — generate a link to a file, folder or calendar that can be protected with a password, an expiry date and read-only or download-only access. Useful for sharing with people who do not have an account on the server.
- **Activity / Recent** — a feed of recent changes across the user's own calendars, contacts, tasks and files.
- **Favorites / Starred** — mark files, calendars or contacts as favorites so they appear in a quick-access list.

### Admin and operations

- Audit trail of successful logins and admin actions. Failed logins are already recorded on the Diagnostics page since Version 1
- Fuller health checks (database, disk, queue, SMTP). The WebDAV-Push worker status shipped in 0.5.0 (running or not, last heartbeat, jobs waiting)
- Automatic backups (local + remote: S3, Backblaze, etc.)
- Settings that become secrets (the SMTP password) are left out of the settings file, which shipped in 1.6.0
- Optional two-factor authentication for the admin panel
- **Multi-admin roles** — at least two roles: a full administrator and a user manager who can create and disable users but cannot change server settings, SMTP or backups.
- **Impersonation** — an administrator can open the user portal as a specific user to reproduce a problem, with a clear audit log entry and a visible banner that impersonation is active.
- **Session management** — show the active sessions of a user (device, IP, last activity) and allow an administrator or the user themselves to revoke a session.
- **Passkeys / WebAuthn** — support for passkeys on both the admin panel and the user portal as a stronger alternative or complement to TOTP-based 2FA.
- **Password policy** — optional rules for minimum length, complexity and password lifetime, applied when a user sets or changes their password.

### Accessibility

- A user portal that works well on mobile and has a dark mode
- An admin panel optimised for mobile. Filament's layout is already responsive, and its light, dark and system theme switcher is already on in the admin panel

### Dashboard

- Storage and quota summary
- Extended health, mail queue and backup status

### Diagnostics

- Collections without recent sync (no requests for a configurable period, for example 30 days)
- Quotas and usage per user
- Extended health check
- Mail queue (messages in failed or retrying state)
- Server log filter by username or principal. The Diagnostics tables can already be searched by username since Version 1
- Backups (last successful backup, size, errors)

### Configuration

- Backup and restore of settings shipped in 1.6.0 (Configuration, export and import of the settings JSON). Backup and restore of the server's data (database and files) is not built yet.
- Health check settings
- SMTP settings and the From address used for outbound email

### Calendar
- Public read-only calendar links / ICS subscriptions
- Birthdays calendar generated from contacts
- **Improved VALARM support** — better handling of reminders, including relative alarms and multiple alarms per event.

## Later / not yet assigned to a version

These items appear in the long-term lists of the guide and the app pages, or were left out of Version 1.x, and have not been scheduled to a specific version.

### Calendar
- **Recurrence expansion on the server** — expand recurring events on the server so clients receive individual occurrences instead of having to expand the series themselves. Improves compatibility with simpler clients.

### Contacts

- Share a contact by email (requires the 2.5.x mailer)
- A server-wide, read-only address book listing the users on this server
- **Large address book synchronisation** — `addressbook-multiget` is already served. What is left is fewer round-trips on a large book.

### Tasks and notes

- Scheduling or invitations for tasks
- Turning a task into an event, or the other way around
- Sharing a single note with someone who does not have the whole collection

### Files

- Sharing a file or a folder with another user
- **Storage backends** — an abstraction layer so file storage can use a local filesystem or an S3-compatible object store. Allows the data volume to stay small while files live in external storage.
- **Comments on files** — users can leave comments on a shared file or folder.
- **Tags / labels** — attach free-form tags to files and events for better organisation and search.

### Sharing

- Sharing with groups
- Sharing started from a client (the client sharing protocol)

### Security and accounts

- Single sign-on with OpenID Connect (for example Authentik, Authelia or Keycloak) for the admin panel and the user portal
- Users synced from LDAP
- App password scopes (for example calendars and contacts only, without files)
- Secrets supplied as files (`*_FILE`, for Docker secrets)
- **OAuth2 / device flow** — allow third-party clients to obtain tokens through a standard OAuth2 device or authorisation code flow instead of (or in addition to) app passwords.
- **IP allowlist / geo-restriction** — optional restriction of admin panel or DAV access to specific IP ranges or countries.
- **Antivirus scanning** — scan uploaded files with ClamAV or a similar engine before they become available.
- **Audit log export and retention** — export the audit log as CSV or JSON and configure how long entries are kept.

### Integration

- Webhooks and API tokens for automation
- **Admin API** — a documented JSON API that lets external tools create users, set quotas, list collections and perform other administrative tasks without using the web interface.
- **Webhook signing and retry** — sign webhook payloads and automatically retry failed deliveries.

### Infrastructure and operations

- Prometheus metrics endpoint
- Maintenance mode and read-only mode for upgrades
- **Point-in-time recovery** — more granular backups that allow restoring the database and files to a specific moment rather than only the last full backup.
- **Feature flags** — enable or disable experimental or optional features for individual users or groups without a server restart.
- **Timezone database updates** — a way to update the timezone data used by the server without rebuilding the whole image.

### User portal (later)

- **PWA / basic offline support** — the portal can be installed as a Progressive Web App and can show a limited offline view of the calendar and tasks.
- **Keyboard shortcuts** — common actions in the portal can be triggered from the keyboard.
- **Improved accessibility** — better ARIA labels, screen-reader support and keyboard navigation beyond the basic responsive layout.

### Testing and performance

- More automated client tests in CI, and conformance suites (CalDAVTester, litmus)
- Performance work on large collections
- Hand testing by the project on Apple, macOS and Windows clients

## Notes

- The Version 1.x features (Sharing, WebDAV-Push, the multilingual admin panel, Files and sync reliability) are in the [Version 1.x plan](implementation-plan-v1x.md) and are not repeated here.
- Switching between PostgreSQL and SQLite after install is not planned.
- A web-based admin password reset triggered by an environment variable is deliberately not planned.
