# Admin panel — Settings page (UI draft)

This is a design note. The high-level description lives in [admin.md](../apps/admin.md#settings). The Version 1 page was built in PR 6 of the implementation plan; the environment variables and defaults are listed in [Settings in the admin panel](../guide.md#settings-in-the-admin-panel).

## Purpose

The Settings page holds system-level controls for DAV services and related options. An administrator enables or disables services and configures their parameters. Each setting has an environment variable. When it is set, the environment value wins and the field is shown read-only with a lock and "Set by <VARIABLE>" (see [Settings in the admin panel](../guide.md#settings-in-the-admin-panel)).

## Version 1

**Services** section:
- CalDAV on or off (`NEXUSDAV_CALDAV`, default on). When off, paths under `/dav/calendars/` answer 403 and discovery no longer offers the calendar home. Stored data is kept.
- CardDAV on or off (`NEXUSDAV_CARDDAV`, default on). The same for `/dav/addressbooks/`.
- Tasks (VTODO) on or off (`NEXUSDAV_TASKS`, default on). When off, calendars stop listing `VTODO` as supported: no task can be created or changed, existing tasks stay readable and can be deleted. The Tasks checkbox in the calendar form is unavailable.
- Notes (VJOURNAL) on or off (`NEXUSDAV_NOTES`, default on). The same for `VJOURNAL`.
- Sharing on or off (`NEXUSDAV_SHARING`, default on). When off, calendars and address books shared with a user are not listed for them and their paths answer 404; the shares are kept and come back when sharing is turned on. The owner's own collections do not change. The field is locked when the variable is set.

**Logging** section:
- Log level (`LOG_LEVEL`, default `debug`): the least severe message written to the container log. It applies to every log channel except Slack. Use Info or higher in production.

A **Save** button stores the values. A change applies from the next request.

## Version 1.x

- Keep sync history for, in days (`NEXUSDAV_SYNC_HISTORY_DAYS`, default `90`). Change rows older than this are deleted by the daily **Remove old sync history** scheduled task (Version 2; before, on a later DAV write). A client whose token is older than the rows still kept is told to sync that collection from the start.
- Enable or disable Sharing (default on; nothing is shared until an admin creates a share)
- Enable or disable Files (`NEXUSDAV_FILES`, default off after an upgrade). While Files is off, `/dav/files/` answers 403 and the files are kept. Built in 0.4.0, in its own **Files** section below Services.
  When enabled, the following field becomes available:
  - Maximum upload size (`NEXUSDAV_FILES_MAX_UPLOAD_MB`, default 128, 1 to 102400 MB). It applies to uploads to `/dav/files/` only. A larger upload is refused with 413. Above 128 MB the reverse proxy's body limit has to be raised too (see the guide's [large file uploads](../guide.md#large-file-uploads-files)). The saved value is kept while Files is off.
  - Keep deleted items for, in days (`NEXUSDAV_TRASH_DAYS`, default `30`, range 1 to 3650; PR 86). A deleted file or folder stays in its owner's Trash for this long, then the daily **Empty the trash** scheduled task removes it. It is shown with the Files settings and is the one retention for every kind of trash.
  - Keep this much free space, in MB (`NEXUSDAV_FILES_MIN_FREE_MB`, default `1024`, `0` is off; Version 2). A file `PUT`, a portal upload or a piece of one, and a portal import that would leave less free space on the volume answer 507 and leave nothing behind.
  Both fields are locked when their variable is set.
- Enable or disable WebDAV-Push (`NEXUSDAV_PUSH`, default off after an upgrade). Built in 0.5.0, in its own **WebDAV-Push** section below Files. The help under the switch says whether the queue worker, which sends the messages, is running.
  When enabled, the following fields become available:
  - Include Files in push (`NEXUSDAV_PUSH_FILES`, default off): file folders offer push too, while Files is on
  - Push subscriptions per user (`NEXUSDAV_PUSH_MAX_SUBSCRIPTIONS`, default 100, 1 to 10000)
  - Allow private networks (`NEXUSDAV_PUSH_ALLOW_PRIVATE`, default off): push services on plain http or private addresses, such as ntfy on the LAN
  - Push log level (`NEXUSDAV_PUSH_LOG_LEVEL`, default `info`)
  Each is locked when its variable is set. The saved options are kept while push is off. Push uses the same `/dav/` URLs as sync, so there is no separate push URL setting.

File storage is on the data volume, so it has no path setting. Per-user quotas, trash and deleted-user file retention are not part of Version 1.x; quotas are Version 2.x and set per user on the user form, not here (see [Files](../apps/files.md)). See also [WebDAV-Push](../guide.md#requirements).

## Version 2

- **User portal** section (PR 48 of the Version 2 plan):
  - User portal (`NEXUSDAV_PORTAL`, default on since 2.0.0; off before). Help: "Lets every active user with a password sign in at the server's address to manage their own calendars, contacts, tasks, notes and files. Off: the address opens the admin panel."
  - Portal log level (`NEXUSDAV_PORTAL_LOG_LEVEL`, default `info`), shown while the portal is on: the least severe portal line that is logged (sign-ins, sessions ended by inactivity, later changes and imports). Lines name the user, never what they entered
- Enable or disable on-server Scheduling

## Version 2.x

- Enable or disable Managed Attachments
- **Calendar links** in Services, after Sharing (`NEXUSDAV_CALENDAR_LINKS`, default off). Lets an owner publish a calendar at a secret read-only `/ical/<token>.ics` address. Off: every link answers 404 and is kept.
- **Keep deleted items for** also keeps deleted events, tasks, notes and contacts (PR 87); its help names them.
- **Backups** section, last on the page:
  - Backups to keep (`NEXUSDAV_BACKUP_KEEP`, default `7`, 1 to 365): the newest archives kept in the backups folder after each run.
  - Include files in backups (`NEXUSDAV_BACKUP_FILES`, default off): the archive also holds `/data/files`. The help says to copy the volume instead for a large library.
  The schedule is the **Back up the server** task on Scheduled tasks; the folder is `NEXUSDAV_BACKUP_PATH` (`/data/backups` in the image) and not a panel setting.

## Notes

- Session, time zone, rate limiting, diagnostics retention and (later) SMTP settings live on the [Configuration](admin-configuration.md) page, not here.
- Diagnostics related to WebDAV-Push subscriptions appear on the [Diagnostics](../apps/admin.md#diagnostics) page.
- Changes take effect without a restart unless the documentation for a specific option says otherwise.
- The service switches are shown on the [Dashboard](admin-dashboard.md) Services card.
