# Plan for Version 2, 2.x and later

This document collects features planned for Version 2 and beyond. The labels are the intended target; release numbers are given when a version ships, as in the [Version 1.x plan](implementation-plan-v1x.md).

Sources: [guide.md](../guide.md), the [apps](../apps/README.md) pages, [admin.md](../apps/admin.md), the design notes under [docs/design](../design), and the items the Version 1.x plan leaves out.

The PRs planned after 2.0.0 — **PR 77 to PR 85** (M19) and **PR 86 to PR 101** (M20 to M24) — are in the [Version 2.x.x plan](implementation-plan-v2xx.md), which holds their order, scope, tests and **Done when** checks, as the [Version 1.x.x plan](implementation-plan-v1xx.md) does for 1.6.0. A feature line below names its PR when it has one; those PR numbers are the ones of that plan. Read-only file preview and the note markdown toolbar are **PR 104, PR 105, PR 93 and PR 106** (M26) in the [Version 2.1.x plan](implementation-plan-v2.1.x.md). Where that plan restates PR 93, follow it.

## Version 2 and 2.x

### User portal

A basic user portal beside the admin panel. A UI draft is in [docs/design/user-portal.md](../design/user-portal.md). People manage their own data there; the admin panel stays the operator's tool.

- Their own calendars, contacts, tasks and notes. The portal is the first NexusDAV screen that edits a note
- Their own file home ([Files](../apps/files.md))
- Their own app passwords, one per device
- Sharing their own calendars and address books with other users on this server. Built: an admin since 0.3.0, the user in the portal in PR 54 and PR 58. The email to the sharee is PR 97
- Their own time zone and language (the `users.timezone` and `users.locale` columns already exist)
- Session settings for the portal, and a portal log level on the Configuration page
- **User dashboard** — a landing page that shows upcoming events, overdue tasks, recently modified files and current quota usage so the user sees what needs attention without navigating into each app.
- Multilingual user portal
- Search across events and contacts

### Calendar and contacts

- Holidays calendar (the country is selected first)
- Custom color for a specific event (PR 90). **Released in 2.1.0**
- Duplicate contact detection and merge (PR 91). **Released in 2.1.0.** Contact groups and categories are PR 84
- Import / Export of ICS and VCF (calendars, contacts, tasks and notes). A file over 20 MB is imported by the queue worker, with progress on the page (PR 83). **Released in 2.1.1**

### Files and storage
- User quotas for files. **Released in 2.1.0:** the admin sets `users.quota_bytes` in GB on the user form, writes over it are refused (507), and the Files page and the Storage card show a bar. Calendars and contacts do not count
- Trash for files in the user portal (PR 86). **Released in 2.1.0.** Events, tasks, notes and contacts are PR 87
- **In-browser preview** — view images, PDFs, office documents and common video formats directly in the portal without downloading them first. Read-only: the dialog has Close and Download, and viewing does not write the file. Images, PDFs (PR 104), video (PR 105) and text files are **released in 2.1.2**. Office documents are PR 93, in the [Version 2.1.x plan](implementation-plan-v2.1.x.md)
- **Bulk operations** — select several files or folders and copy, move or delete them in one action (PR 102). Uploading a folder from the computer, and downloading one folder as a zip, are PR 103. **Released in 2.1.0.** Downloading a selection of files as a zip has no PR number yet.
- Resume a portal upload after a reload (PR 82). Choosing the same file again continues from the bytes the server kept. **Released in 2.1.1**

### Notes

- A markdown toolbar at the top of the note's **Text** field on New note and Edit (built: PR 106). **Released in 2.1.2.** Bold, italic, underline, strikethrough, a dotted list, a numbered list, heading 1, heading 2, heading 3, a blockquote, a horizontal line, a checkbox, a link and code (inline or a fenced block). The stored note stays a `VJOURNAL`. The portal renders the source. **Preview** opens the rendered note in a dialog over the note.
- **Always-on live preview** of a note, under the **Text** field: the rendered note stays visible while the user types or presses a toolbar button, so a mark or a checkbox shows at once, without opening **Preview**. The source stays in the textarea above it, and `DESCRIPTION` still stores that markdown, so nothing changes for jtx Board and no library is added. The HTML still comes only from `NoteMarkdown` on the server: the page asks for it after a short pause in typing (about 300 to 500 ms) and only shows the latest answer. It writes nothing. Open points: the height of the two panes in the dialog on a phone (stacked, or a Source / Preview switch), and whether it replaces the **Preview** dialog or sits beside it. A true WYSIWYG editor that stores markdown (TipTap with a markdown serializer) was considered and left out: it needs a new dependency and rewrites a client's markdown on every save.
- Extend User portal Notes functionality. Give the user the option to choose how to save Notes - as WebDAV notes or as a CalDav. If as a WebDav Notes - the `folder` should be configured in advance in the User settings.
- Add support of Apple Notes

## Version 2.x

### Server features

- On-server CalDAV scheduling (invitations and free/busy between users on this server). Outbound email exists (PR 95). PR 98 mails people who have no account and does not deliver a local invitation, free/busy, or a room booking
  - A Scheduling on/off switch on the Settings page
  - Room and resource calendars that can be booked through scheduling

### Email and notifications

- Outbound email through an external SMTP server (PR 95). The SMTP password is a secret and stays out of the settings file. **Released in 2.1.1**
  - Invitations to people who are not users of this server (PR 98). Replies are not read. **Released in 2.1.1**
  - Notifications and reminders (PR 99, `ACTION:EMAIL` on an event). **Released in 2.1.1**
  - Calendar and address book share notices (PR 97). **Released in 2.1.1**
  - Account notices (login notifications and account-lockout emails, each can be switched off) (PR 96). **Released in 2.1.1**
  - System reports (PR 100). **Released in 2.1.1**
- Replies to emailed invitations are not read or processed (PR 98). **Released in 2.1.1**
- Password reset can also email a link once SMTP is configured (the shell command from Version 1 still works without mail) (PR 96). **Released in 2.1.1**

### Attachments and storage

- Managed Attachments, with an on/off switch on the Settings page
- Per-user and server storage statistics for calendars and contacts (PR 89). File usage (each user's files, and free space on the volume) is already on the admin Dashboard since 0.4.0. `users.quota_bytes` exists, is set on the user form and limits the user's files.

### Files and data

- Editing office documents in the browser. Viewing them is PR 93 in the [Version 2.1.x plan](implementation-plan-v2.1.x.md); editing stays here
- Trash and restore of deleted items (files PR 86, **released in 2.1.0**; events, tasks, notes and contacts PR 87)
- Direct import from Radicale, Baïkal and Nextcloud
- **File versioning** — keep a limited history of previous versions of a file (for example the last N versions or versions from the last 30 days) so a user can restore an earlier copy after an accidental overwrite (PR 88)
- **Public share links** — generate a link to a file, folder or calendar that can be protected with a password, an expiry date and read-only or download-only access. Useful for sharing with people who do not have an account on the server.
- **Activity / Recent** — a feed of recent changes across the user's own calendars, contacts, tasks and files.
- **Favorites / Starred** — mark files, calendars or contacts as favorites so they appear in a quick-access list.

### Admin and operations

- Audit trail of successful logins and admin actions. Failed logins are already recorded on the Diagnostics page since Version 1
- Fuller health checks (database, disk, queue, SMTP). Database, disk and queue are PR 94. SMTP is PR 101. The WebDAV-Push worker status shipped in 0.5.0 (running or not, last heartbeat, jobs waiting) and PR 94 reuses it. **Released in 2.1.1**
- A small browser smoke in CI (PR 85): sign-in, the calendar `...` menu, the import dialog, a small upload and the Dashboard, on SQLite. The image smoke test stays the container check.
- Automatic backups (local + remote: S3, Backblaze, etc.)
- Settings that become secrets (the SMTP password) are left out of the settings file, which shipped in 1.6.0. The password itself is PR 95. **Released in 2.1.1**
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

- Storage and quota summary. The storage numbers are PR 89. The file quota is enforced and shown in the Users table. **Released in 2.1.0**
- Extended health, mail queue and backup status. Health is PR 94 and the mail queue is PR 101, **released in 2.1.1**. Backups stay here

### Diagnostics

- Collections without recent sync (no requests for a configurable period, for example 30 days)
- Quotas and usage per user. Usage is PR 89. The file quota is enforced. **Released in 2.1.0**
- Extended health check (PR 94, and SMTP in PR 101). **Released in 2.1.1**
- Mail queue (messages in failed or retrying state) (PR 101). **Released in 2.1.1**
- Server log filter by username or principal. The Diagnostics tables can already be searched by username since Version 1
- Backups (last successful backup, size, errors)

### Configuration

- Backup and restore of settings shipped in 1.6.0 (Configuration, export and import of the settings JSON). Backup and restore of the server's data (database and files) is not built yet.
- Health check settings. PR 94 reuses **Keep this much free space** and the worker status, and adds no new health settings page
- SMTP settings and the From address used for outbound email (PR 95). **Released in 2.1.1**

### Calendar
- Public read-only calendar links / ICS subscriptions
- Birthdays calendar generated from contacts (PR 92). **Released in 2.1.0**
- **Improved VALARM support** — better handling of reminders, including relative alarms and multiple alarms per event. Email alarms (`ACTION:EMAIL`) are PR 99, **released in 2.1.1**; the rest stays here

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
