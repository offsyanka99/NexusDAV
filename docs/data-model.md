# Data model (Version 1)

Decisions:

- Use the **standard sabre/dav PDO backend** for calendars, address books, objects and cards.
- Keep **users** and **app passwords** in Laravel-managed tables.
- Use a separate **principals** table.
- Store only the **hash** of app passwords.
- Include fields that will be used later (quota, timezone, locale) so the schema does not need breaking changes.

## Laravel-managed tables

### users

| Column | Type | Notes |
|--------|------|-------|
| id | bigint | PK |
| username | string | unique |
| display_name | string | |
| email | string | unique, stored in lower case. A unique index on `lower(email)` (`users_email_lower_unique`) stops two accounts whose emails differ only in case, because DAV and the admin login match the email without case |
| password | string | nullable, Argon2id. Required for admins. Optional for non-admins. Accepted by the admin panel and (Version 2) the user portal sign-in, never on DAV |
| is_admin | boolean | default false |
| is_active | boolean | default true |
| timezone | string | nullable, falls back to server default. The user portal shows times in it (Account page) |
| locale | string | nullable, falls back to server default. The admin panel language since 0.1.2; an unknown code falls back too |
| quota_bytes | bigint | nullable, 0 or null = unlimited. Limits the user's files (Files); set in GB on the user form |
| collections_provisioned | boolean | default false. Set when the default calendar and address book are inserted. A later prepare does not insert those URIs again |
| show_week_numbers | boolean | default false. The user's Show week numbers setting in the portal (Version 2) |
| work_hours_start, work_hours_end | tinyint, nullable | The user's working hours in the portal calendar (0–23 and 1–24). Null: the default, 9 to 17 |
| default_event_minutes | smallint, nullable | The user's **Default event length** on the portal Account page (15, 30, 45, 60, 90, 120, 180, 240). Null or an unknown value: the default, 60. A new event ends this long after it starts |
| portal_state | json | nullable. Per-user UI state of the portal, one object of keys named by the app (`App\Portal\PortalState`, at most 64 KB). The Calendar app keeps `calendar.view` (`day`, `week`, `workweek` or `month`), `calendar.date` (`Y-m-d`) and `calendar.hidden` (the ids of the calendars whose checkbox is off). The Contacts app keeps `contacts.hidden` (the ids of the address books whose checkbox is off). A write re-reads the row under a lock and changes one key, so two requests do not drop each other's keys. Settings with a meaning get their own column instead |
| agenda_mail | boolean | default false. The user's **Daily agenda by email** switch on the portal Account page (PR 100 of the Version 2.x.x plan); the `agenda-mail` task mails only these users |
| app_authentication_secret | text | nullable. The two-factor secret (PR 107), cast `encrypted` with `APP_KEY`. Null: two-factor is off. Saved only after a current code confirmed it |
| app_authentication_recovery_codes | text | nullable. The unused recovery codes, cast `encrypted:array`, each a `Hash::make` hash. A used code is removed |
| created_at | timestamp | |
| updated_at | timestamp | |

### app_passwords

| Column | Type | Notes |
|--------|------|-------|
| id | bigint | PK |
| user_id | bigint | FK → users, cascade delete, indexed |
| name | string | human-readable label (e.g. "Pixel 7") |
| public_id | string | unique, short, used for lookup |
| token_hash | string | SHA-256 hex of the secret only. The plaintext token is not stored |
| scopes | string(64) | nullable. A sorted comma list of `calendars`, `contacts` and `files`, set when the password is created and never changed. Null (every row from before the column was added) means all three |
| read_only | boolean | default false. Set when the password is created and never changed: a read-only password reads, syncs and registers for push; every other write is refused |
| kind | string(16) | default `dav`. `dav` works only on `/dav/`, `agent` (an agent token) only on `/mcp`. Both count toward the 100 in use per user |
| revoked_at | timestamp | nullable. Set on revoke; the row is kept |
| expires_at | timestamp | nullable |
| last_used_at | timestamp | nullable. Updated at most once per 60 seconds |
| created_at | timestamp | |
| updated_at | timestamp | |

### passkeys

Passkeys (WebAuthn credentials) for the panel and portal sign-in (released in 2.5.0). Reset by a factory reset except the admin's rows; in backups.

| Column | Type | Notes |
|--------|------|-------|
| id | bigint | PK |
| user_id | bigint | FK → users, cascade delete, indexed |
| name | string(100) | the user's label, "Passkey" when none is given |
| credential_hash | string(64) | unique. SHA-256 hex of the credential ID, for the lookup at sign-in |
| user_handle | string(100) | base64url of the random 32-byte user handle the passkey carries; one per user, shared by the user's passkeys |
| credential | text | the credential record as JSON (web-auth/webauthn-lib `CredentialRecord`): the public key, the signature counter, transports. No secret |
| last_used_at | timestamp | nullable. Set at each sign-in |
| created_at | timestamp | |
| updated_at | timestamp | |

### principals

| Column | Type | Notes |
|--------|------|-------|
| id | bigint | PK |
| user_id | bigint | FK → users, unique, cascade delete |
| uri | string | unique, `principals/{username}` |
| display_name | string | |
| email | string | |
| created_at | timestamp | |
| updated_at | timestamp | |

### settings

Values saved on the admin panel's Settings, Configuration and Email pages. Boot settings (database, `APP_URL`, the first admin) stay in the environment. `SettingsService` puts the saved values into config at every boot, after config (cached or not) is loaded. A setting whose environment variable is set ignores its row. The saved values are cached in Laravel's file cache (`NEXUSDAV_SETTINGS_CACHE_STORE`, default `file`), so a DAV request does not read this table; saving clears that cache.

| Column | Type | Notes |
|--------|------|-------|
| id | bigint | PK |
| key | string(100) | unique, for example `caldav`, `files`, `files_max_upload_mb` or `session_lifetime` |
| value | text | JSON |
| created_at | timestamp | |
| updated_at | timestamp | |

### mail_templates

Uploaded email templates (PR 114), saved on the Email page. A template replaces the built-in text of one kind of mail; for a recipient the row in their language is used, then the row for any language. A new upload with the same name and language replaces the row. The rows are in the settings file and in database backups; a factory reset empties the table.

| Column | Type | Notes |
|--------|------|-------|
| id | bigint | PK |
| name | string(64) | Which mail, for example `template_admin_summary` or `template_daily_agendas` |
| locale | string(16) | `en`, `ru`, or empty for any language (empty, not NULL, so the unique index holds). The settings file writes empty as `null` |
| body | text | The Markdown, at most 32 KB, with an optional first line `Subject: …` |
| created_at | timestamp | |
| updated_at | timestamp | |

Unique on (`name`, `locale`).

### password_reset_tokens

Password links sent by email (PR 96), through Laravel's password broker. One row per address; a new link replaces the row. A link expires after 60 minutes and its row is removed when it is used, when the user's email or password changes, and when the user is deleted. A factory reset empties the table.

| Column | Type | Notes |
|--------|------|-------|
| email | string | PK, the user's email (lower case) |
| token | string | The token, hashed. The link carries the token itself |
| created_at | timestamp | nullable. A link is refused 60 minutes after this |

### scheduled_task_runs

One run of a scheduled task (Version 2, PR 71). The last 30 rows of each task are kept; a factory reset empties the table.

| Column | Type | Notes |
|--------|------|-------|
| id | bigint | PK |
| task | string(64) | The task's key, for example `holidays-refresh`. Index with `id` |
| trigger | string(16) | `scheduled`, `catch-up`, `manual` (Run now or `nexusdav:schedule-run --task`) or `start-up` |
| status | string(16) | `queued`, `running`, `ok`, `warning`, `failed` or `skipped` (another run of the task still held its lock) |
| summary | string(255) | nullable. An English translation key (counts only), one of the runner's reason codes, or the exception's class for a failure. Never a name, path or value |
| summary_parameters | json | nullable. The key's parameters (counts) |
| queued_at | timestamp | When the run was queued or started by hand. A task is due when its latest scheduled time is after this |
| started_at, finished_at | timestamp | nullable |
| duration_ms | int | nullable |

### portal_imports

One queued import of a calendar or an address book (PR 83). A file larger than 20 MB is stored at `.meta/<username>/imports/<id>/body` on the files volume; this table holds the progress. The last 30 finished rows of each user are kept. A row that is still queued or running is kept. A factory reset empties the table. Deleting the user deletes the rows, and the user's `.meta` directory goes with the home.

| Column | Type | Notes |
|--------|------|-------|
| id | bigint | PK |
| user_id | bigint | FK → users, cascade delete. Index with `id` |
| type | string(32) | `calendar` or `addressbook` |
| collection_id | bigint | The calendar or address book id. No foreign key: the collection may already be gone |
| collection_name | string(255) | The name at the time the import was queued |
| replace | boolean | default false. Replace items whose UID is already there |
| status | string(16) | `queued`, `running`, `finished`, `failed` or `cancelled` |
| cancel | boolean | default false. Set when the user asks to stop a running import |
| bytes | int | Size of the file |
| processed | int | Items written so far. Default 0 |
| result | json | nullable. The import counts (`ImportResult`) |
| summary | string(255) | nullable. A reason code (`stopped`, `never-started`, `timeout`), the exception's class, or a portal message (a translation key). Never a path |
| queued_at | timestamp | |
| started_at, finished_at, seen_at | timestamp | nullable. `seen_at` is when the user has been shown the result |

### diagnostic_events

Rejected logins (`kind` `auth_failed`) and DAV answers with status 400 or higher other than 401 (`kind` `http_error`, source `dav`, reason the HTTP status text). A DAV request with no `Authorization` header is not stored. Mail that was not sent because email is off (`kind` `mail_not_sent`, source `mail`, one row per user, reason and hour, `repeat_count` the number of messages; `ip`, `path` and `method` empty, status 0). A change an admin made to another user's account (`kind` `account_change`, source `admin`, PR 107): one row per change, `username` the user, `actor` the admin, reason `two-factor cleared` or `passkeys removed`; `path` and `method` empty, status 0, `bucket` the epoch second. There is no foreign key: the username may not match an account.

| Column | Type | Notes |
|--------|------|-------|
| id | bigint | PK |
| occurred_at | timestamp | Time of the first event in this repeat window |
| source | string | `admin`, `portal`, `dav` or `mail` |
| kind | string | `auth_failed`, `http_error`, `mail_not_sent` or `account_change` |
| ip | string | Throttle address. The immediate peer, unless that peer is an explicitly configured proxy, in which case it is the forwarded client. A catch-all trusted-proxy list does not use `X-Forwarded-For`. Empty when the request has no peer |
| username | string | Canonical username when the account exists, otherwise the attempted login |
| actor | string | nullable. `account_change` only: the username of the admin who made the change |
| public_id | string | nullable. App password public id only. The secret is not stored |
| request_id | string(64) | nullable. Request ID of the row's first event, the same as its `X-Request-Id` header and log lines. Null when written outside a request |
| method | string | HTTP method |
| path | string | Path without the query string |
| status | smallint | 401 for a rejected DAV login, 422 for a rejected admin login, the answer's status for `http_error` |
| reason | string | DAV: unknown user, bad secret, revoked, expired, user disabled, or main password used. Admin: unknown user, bad password, bad code (a wrong two-factor or recovery code), bad passkey (a refused passkey; the username is empty when the passkey is unknown), or panel refused. Portal: the same, plus user disabled and no password. `many usernames` on the summary row (see below). Not returned to the client |
| repeat_count | integer | How many matching failures share this row |
| bucket | integer | Epoch time divided by 60. The same source, kind, IP, username, path, reason, and bucket are one row |

One address gets at most 10 rows per bucket (`diagnostics.max_rows_per_address`). Further failures from it in that bucket are counted on one summary row with username and path `*` and reason `many usernames`, and only that row's first failure is logged. `http_error` rows have their own limit per address and their own summary row, with reason `many requests`. They get no log line of their own; the request's log line has the same request ID. Repeats in the same minute share a row. The minute is an epoch bucket, so two failures a few seconds apart can be two rows when they cross a bucket boundary. Rows older than 30 days (`config/nexusdav.php`, `diagnostics.retention_days`) are deleted when a new row is written, and at most once per hour. Nothing schedules that delete.

### worker_heartbeats

One row per queue worker container (optional, see the guide's [Queue worker](guide.md#queue-worker-optional)), written by the worker about once a minute. The app reads it through `WorkerStatus`: running while the newest heartbeat is at most five minutes old, stale after that, never seen without a row. A row that has not been written for a day is removed by the next heartbeat of another worker.

| Column | Type | Notes |
|--------|------|-------|
| id | bigint | PK |
| worker | string(100) | unique, the container's host name |
| version | string(100) | nullable, the image version |
| started_at | timestamp | when this `queue:work` process started |
| beat_at | timestamp | indexed, the last heartbeat |
| last_probe | string(64) | nullable, the token of the last probe job it ran (`nexusdav:worker-status --probe`) |

The queue itself is Laravel's `jobs` and `failed_jobs` tables, which exist since Version 1.

### push_subscriptions

One row per WebDAV-Push registration: a push resource on one DAV path. Registering the same push resource on the same path again updates the row.

| Column | Type | Notes |
|--------|------|-------|
| id | bigint | PK |
| registration | string(32) | unique, the id in the registration URL `/dav/push/<id>` |
| user_id | bigint | FK `users.id`, cascade on delete, indexed |
| app_password_id | bigint | nullable, FK `app_passwords.id`, cascade on delete, indexed |
| scope | char(64) | unique, SHA-256 of the path and the push resource |
| path | text | the DAV path registered on, for example `calendars/bob/team-ada` |
| topic | string(32) | indexed, the collection's topic; a shared collection has one topic |
| push_resource | text | the push service URL, encrypted with `APP_KEY` (PR 127; older rows are encrypted by the migration). Only its host is logged or shown |
| public_key, auth_secret | text | the client's p256dh key and auth secret, encrypted with `APP_KEY` |
| content_update_depth, property_update_depth | string(8) | nullable: `0`, `1` or `infinity`; null when that trigger was not granted |
| properties | text | nullable, JSON list of the properties a property update asked for |
| expires_at | timestamp | indexed, the granted expiry (at most 7 days) |
| removed_at | timestamp | nullable: the collection was deleted; the row gets that last message, then goes |
| last_success_at, last_failure_at, last_failure | timestamp, timestamp, string(255) | delivery results (PR 37) |
| created_at, updated_at | timestamp | |

Revoking or deleting the app password, disabling or deleting the user, and removing the share the path came through delete the rows. Expired rows, and retired rows older than an hour, are deleted by the daily **Remove expired push subscriptions** scheduled task (Version 2); a user's expired rows also go when the user registers.

### push_outbox

The push merge window: at most one row per topic, written when a change commits and taken about five seconds later by the queued `SendPushMessages` job. Changes in between update the row.

| Column | Type | Notes |
|--------|------|-------|
| id | bigint | PK |
| topic | string(32) | unique |
| source | string(64) | nullable, `calendar:<id>` or `addressbook:<id>`: the sync token in the message is read from it |
| content_depth | tinyint | nullable: the smallest content depth the changes need (0 the collection itself, 1 a member, 2 deeper); null for none |
| property_update | boolean | a property of the collection changed |
| skip | text | JSON list of the registrations every change in the window asked not to notify (`Push-Dont-Notify`) |
| created_at, updated_at | timestamp | |

The VAPID key pair and the push topic key are rows `push.vapid` and `push.topic_key` of `settings`, encrypted with `APP_KEY`.

### item_index

The user portal's list and search index (Version 2, Decision 9 of the Version 2 plan): one row per calendar object or contact, derived from the sabre rows, which stay the source of truth. `CalendarBackend` and `AddressBookBackend` write it on every create, update and delete of an object, inside the write's transaction and lock, so DAV clients, the portal and server-side writes all keep it current; `nexusdav:index-items` (run by `nexusdav:prepare`) catches up after an upgrade and removes rows whose object was deleted outside the backends. A row belongs to the calendar or address book, not to a user's instance, so a shared calendar has one set of rows; which rows a user sees comes from their calendars and address books.

| Column | Type | Notes |
|--------|------|-------|
| id | bigint | PK |
| calendar_id | bigint | nullable, FK `calendars.id`, cascade on delete |
| addressbook_id | bigint | nullable, FK `addressbooks.id`, cascade on delete. Exactly one of the two is set (a CHECK on PostgreSQL, triggers on SQLite) |
| uri | string(200) | the object's URI; unique per collection (`calendar_id, uri` and `addressbook_id, uri`) |
| kind | string(16) | `event`, `task`, `note` or `contact` |
| uid | string(200) | nullable. Indexed with `addressbook_id` so a contact UID is found without reading every card |
| title | string(255) | nullable: summary, note title or contact display name (`FN`) |
| sort_name | string(255) | nullable, contacts: family then given name from `N`, else `FN`, lower case |
| organization, email | string(255) | nullable, contacts: the first `ORG` part, the first email |
| phone | string(64) | nullable, contacts: the first phone |
| starts_at, ends_at | datetime | nullable: an event's start and end, a note's date. UTC; all-day and floating values are the wall-clock time stored as UTC |
| all_day, floating | boolean | the start (for a task, the due date) is a date, or a time without a zone |
| due_at, completed_at | datetime | nullable, tasks |
| status | string(32) | nullable, `STATUS` in upper case |
| parent_uid | string(200) | nullable, tasks: `RELATED-TO` with `RELTYPE=PARENT` (the default) |
| sort_order | bigint | nullable, tasks: `X-APPLE-SORT-ORDER` when it is a whole number that fits in 64 bits |
| sort_key | bigint | nullable, tasks: `sort_order`, else `CREATED` in seconds since 2001-01-01 00:00 UTC, else null |
| recurring | boolean | the object holds a series or overrides |
| search_text | text | nullable, lower case: the item's text fields, and for contacts every email and phone, plus each phone's digits, before the note, so a long note is what the 4,000-character cap cuts |
| etag | string(64) | the ETag of the object the row was built from (as in `calendarobjects` and `cards`) |
| indexer_version | smallint | `ItemIndexer::VERSION`; 0 for an object that could not be parsed (kept by its URI and retried) |

### holiday_calendars

The holiday settings of a calendar whose events the server makes from the [Yasumi](https://www.yasumi.dev) library (PR 51 of the Version 2 plan, the server part of PR 41). The calendar itself is a normal `calendars` row with its owner's `calendarinstances` row, offering `VEVENT` only; its events are `calendarobjects` written through the calendar backend, so they move the sync token, reach WebDAV-Push and are in `item_index` like a client's write. Clients and the user portal can read them but not change them. The portal's Add holiday calendar dialog creates one.

| Column | Type | Notes |
|--------|------|-------|
| id | bigint | PK |
| calendar_id | bigint | unique, FK to `calendars.id`, deleted with the calendar |
| region | string(16) | ISO 3166 code: a country (`CA`) or a region (`CA-ON`) |
| locale | string(16) | the language of the names, a Yasumi locale such as `fr_CA` |
| types | text | JSON list of the holiday types it holds, as Yasumi names them: `official`, `observance`, `season`, `bank`, `other` |
| from_year, to_year | smallint | the years it holds; a refresh moves `to_year` to three years ahead and keeps the past |
| data_version | string(64) | the Yasumi version and the generator version that made the events |
| refreshed_at | timestamp | nullable, the last refresh |
| created_at, updated_at | timestamp | `created_at` is also each event's `DTSTAMP` |

Each holiday is one all-day event. Its UID is `holiday-<calendar id>-<year>-<holiday key>@nexusdav` (the key in lower case, other characters as `-`, at most 60 characters), and its object URI is the UID with `.ics`. The UID stays the same when the region or the language changes, so a refresh writes only the events that differ.

### birthday_calendars

The settings of a calendar whose events the server makes from contacts' birthdays (PR 92 of the Version 2.x.x plan). As for `holiday_calendars`, the calendar is a normal `calendars` row with its owner's instance, offering `VEVENT` only, and its events are `calendarobjects` written through the calendar backend.

| Column | Type | Notes |
|--------|------|-------|
| id | bigint | PK |
| calendar_id | bigint | unique, FK to `calendars.id`, deleted with the calendar |
| addressbook_ids | text | JSON list of the `addressbooks.id` values it reads; one the owner can no longer read is skipped |
| last_refreshed_at | timestamp | nullable, the last refresh |
| created_at, updated_at | timestamp | |

Each contact with a birthday is one all-day yearly event. Its UID is `birthday-<address book id>-<contact UID>@nexusdav`, and its object URI is the SHA-1 of the UID with `.ics`.

### external_calendars

The feed of an external calendar: a calendar whose events the server copies from an iCalendar feed at an `https` address (`ExternalCalendarService`, while **External calendars** is on, `NEXUSDAV_EXTERNAL_CALENDARS`). As for `birthday_calendars`, the calendar is a normal `calendars` row with its owner's instance, offering `VEVENT` only, read only for every client, and its events are `calendarobjects` written through the calendar backend under the DAV write lock. Nothing in this row is logged.

| Column | Type | Notes |
|--------|------|-------|
| id | bigint | PK |
| calendar_id | bigint | unique, FK to `calendars.id`, deleted with the calendar |
| url | text | the feed's address (`webcal` stored as `https`), encrypted with the app key; unreadable after a change of key, and then the refresh fails until the owner enters it again |
| etag | string(255) | nullable, the feed's last `ETag`, sent as `If-None-Match` |
| last_modified | string(100) | nullable, the feed's last `Last-Modified`, sent as `If-Modified-Since` |
| refresh_minutes | unsigned int | nullable (then 360): 60, 360, 1440 or 10080 |
| last_attempt_at | timestamp | nullable, the last fetch |
| last_success_at | timestamp | nullable, the last fetch that succeeded (a 304 included) |
| next_refresh_at | timestamp | nullable, indexed; when the scheduled task fetches it next. After a failure, the interval or 60 minutes doubled per failure in a row, whichever is longer, at most a day |
| last_error | string(100) | nullable, a fixed reason code (`status 404`, `too large`, `not a calendar`, …), never text from the remote server; null after a success |
| failures | unsigned int | failures in a row, 0 after a success |
| created_at, updated_at | timestamp | |

Each event of the feed (one UID, with its exceptions) is one object. Its object URI is the SHA-1 of the UID with `.ics`, so a refresh writes only the events that differ.

### calendar_reminders

The next email reminder of each `ACTION:EMAIL` alarm of an event (PR 99 of the Version 2.x.x plan). The calendar backend replaces an event's rows after each write; each row has a delayed `SendReminder` job in `jobs`. The job deletes its row before it mails the calendar's owner, then adds the row of the alarm's next send in a series. A job whose row is gone or has another `fire_at` does nothing. No title, address or event text is stored here.

| Column | Type | Notes |
|--------|------|-------|
| id | bigint | PK |
| calendar_id | bigint | FK to `calendars.id`, deleted with the calendar |
| object_uri | string(200) | the event's `calendarobjects.uri` |
| alarm | smallint | the alarm's place among the event's email alarms |
| fire_at | timestamp | UTC, when the mail is due |
| starts_at | timestamp | UTC, the start of the occurrence it is for |

Unique on (`calendar_id`, `object_uri`, `alarm`).

### deleted_objects

The trash of events, tasks, notes and contacts (PR 87 of the Version 2.x.x plan). `ItemTrash` writes a row in the transaction of a DAV `DELETE` of one object or a portal delete, before the backend removes the object; a `MOVE`, a whole-collection delete and the server's rewrites of holiday and birthday calendars write none. A restore writes `body` back through the store and deletes the row; the daily **Empty the trash** task deletes rows older than `trash_days`.

| Column | Type | Notes |
|--------|------|-------|
| id | bigint | PK |
| user_id | bigint | FK to `users.id`, the owner of the collection (whose Trash shows it), deleted with the user |
| actor_id | bigint | nullable, FK to `users.id`, who deleted it (the owner or a sharee); null when that user is deleted |
| kind | string(16) | `event`, `task`, `note` or `contact` |
| calendar_id | bigint | nullable, FK to `calendars.id`, deleted with the calendar |
| addressbook_id | bigint | nullable, FK to `addressbooks.id`, deleted with the address book |
| uri | string(200) | the object's URI in the collection |
| uid | string(200) | nullable, the `UID` |
| title | string(255) | nullable, the summary or the contact's name, for the list |
| body | blob / bytea | the stored iCalendar or vCard text, as in `calendardata` / `carddata` |
| etag | string(64) | nullable, the ETag at deletion |
| deleted_at | timestamp | |

Indexed on (`user_id`, `kind`, `deleted_at`) and on `deleted_at`. Exactly one of `calendar_id` and `addressbook_id` is set (a CHECK on PostgreSQL, triggers on SQLite).

### calendar_links

Read-only calendar links (ICS subscriptions): one secret address per calendar, `/ical/<token>.ics`, served by `CalendarFeedController` without a sign-in while **Calendar links** is on (`calendar_links`, `NEXUSDAV_CALENDAR_LINKS`).

| Column | Type | Notes |
|--------|------|-------|
| id | bigint | PK |
| calendar_id | bigint | unique, FK to `calendars.id`, deleted with the calendar |
| user_id | bigint | FK to `users.id`, the owner who made it, deleted with the user |
| token_hash | string(64) | unique, SHA-256 of the token; the lookup key |
| token | text | the token encrypted with the app key, so the owner can copy the link again; unreadable after a change of key, and then a new link is needed |
| last_used_at | timestamp | nullable, the last request, updated at most every 15 minutes |
| created_at, updated_at | timestamp | |

A new link overwrites the token of the row, so the old token stops answering. A link answers only while its user is active and still owns the calendar.

### file_usage

The space each user's files take, for the storage quota (PR 122). `FileUsage` fills a row with a whole count of the home and the Trash; `FileStorage` and `FileTrash` add every change since, and `FileQuota` reserves the bytes of a write with one conditional `UPDATE` (`bytes + trash_bytes + ? <= quota`) before a byte is written, so two writes cannot both take the last room. Not in a backup and emptied by a factory reset: the first count fills it again.

| Column | Type | Notes |
|--------|------|-------|
| user_id | bigint | PK, FK to `users.id`, deleted with the user |
| bytes, files | bigint | the files of the home: the last count plus the changes since |
| trash_bytes, trash_files | bigint | what the Trash holds, from the manifests; in the quota |
| pending_bytes, pending_files | bigint | the changes made while a count runs; set to 0 when one starts and added to its result |
| counted_at | timestamp | nullable, the last whole count; null until one has finished, and then the quota is not checked against the row |
| updated_at | timestamp | nullable, the last change |

A count that does not finish in its time budget leaves the row as it was.

### file_shares

A file or a folder of one user's file home shared with another user in the portal (`FileShares`, while Files and Sharing are on; released in 2.5.0). The sharee opens it on **Shared with me** only, never through WebDAV or an agent. In a backup; emptied by a factory reset.

| Column | Type | Notes |
|--------|------|-------|
| id | bigint | PK, the share's id in the portal's addresses |
| owner_id | bigint | FK to `users.id`, deleted with the user |
| sharee_id | bigint | FK to `users.id`, deleted with the user |
| path | text | the entry's path in the owner's home, in NFC |
| path_hash | string(64) | SHA-256 of `path`, for the unique key (`owner_id`, `path_hash`, `sharee_id`), since a path can be longer than an index allows |
| access | smallint | 2 read only, 3 read and write (a folder only), as `SharingService` |
| created_at, updated_at | timestamp | |

The path follows a rename or a move of the entry or a folder above it, from the portal, an agent or a WebDAV `MOVE`; deleting the entry deletes its shares and those of everything in it, and a restore from the Trash does not bring them back.

## sabre/dav storage tables

Laravel migrations create these tables. sabre/dav 4.7.1 only ships SQL examples and creates nothing itself. The standard PDO backends read and write them through Laravel's PDO connection.

sabre's own `principals`, `groupmembers` and `users` tables are **not** created. Identity stays in the Laravel tables above. `App\Services\Dav\PrincipalBackend` reads `principals`.

| Table | Purpose |
|-------|---------|
| `calendars` | One row per calendar. `components` lists `VEVENT`, `VTODO` and `VJOURNAL` |
| `calendarinstances` | A user's view of a calendar. `principaluri` is `principals/{username}`. `access` 1 is the owner; 2 (read) and 3 (read and write) are a calendar shared with that user, with `share_href` the same principal and `share_invitestatus` 2 (accepted) |
| `calendarobjects` | Events, tasks and notes. `calendardata` is the iCalendar body |
| `calendarchanges` | Sync-collection change log for a calendar |
| `calendarsubscriptions` | A URL a CalDAV client stored as a subscription. The server does not fetch it, and it holds no events. [External calendars](apps/calendar.md#external-calendars) are normal calendars with a row in `external_calendars` |
| `schedulingobjects` | Scheduling inbox objects. Unused in Version 1, present so the PDO backend can load |
| `addressbooks` | One row per address book. `principaluri` is `principals/{username}`, the owner |
| `addressbookinstances` | An address book shared with a user, one row per sharee (not a sabre table). `addressbookid` is the owner's book, `principaluri` and `share_href` the sharee, `access` 2 or 3, `uri` and `displayname` the sharee's own. Cards and the change log stay on the book. |
| `cards` | Contacts. `carddata` is the vCard body |
| `addressbookchanges` | Sync-collection change log for an address book |
| `propertystorage` | Dead WebDAV properties, keyed by `path` and `name` |
| `locks` | WebDAV locks, keyed by `uri` |

Files (0.4.0) use `propertystorage` and `locks` too, with the path `files/<username>/<path>`; deleting a user removes them. The file content is not in the database: it is on disk, at `/data/files/<username>/` (config `nexusdav.files.path`, `NEXUSDAV_FILES_PATH`; 2.4.0 lets it be a volume of its own). Files needed no migration. The root also holds `.nexusdav-files`, an id that matches `files-volume.id` in the data folder (config `nexusdav.data_path`, `NEXUSDAV_DATA_PATH`), so a volume that is not mounted is not taken for an empty one (PR 141). The trash (PR 86) is on disk too, at `<files>/.meta/<username>/trash/<id>/` (`data`, `manifest.json`, `properties.json`), outside the home and inside the quota (`file_usage.trash_bytes`); the dead properties of a trashed item are kept in its `properties.json` and put back in `propertystorage` on restore. It added no table and no migration; the setting `trash_days` (`NEXUSDAV_TRASH_DAYS`) is a row of `settings`.

Column types follow sabre's SQLite and PostgreSQL scripts for the installed 4.7.1 schema, with four deliberate differences:

- `calendardata`, `carddata` and `propertystorage.value` are `blob` on SQLite and `bytea` on PostgreSQL. PDO may return `bytea` as a stream or a `\x` hex literal. The backends turn that back into the original string before a client reads it.
- `calendars.components` is `varchar(255)`. sabre's PostgreSQL script uses `varchar(21)`, which cannot store `VEVENT,VTODO,VJOURNAL`.
- `calendarchanges` and `addressbookchanges` have `created_at`, filled by the database when sabre inserts the row. `calendars.synctoken_min` and `addressbooks.synctoken_min` are the oldest token number that collection can still answer: one past the newest change number that was deleted. Rows older than the sync-history setting are deleted by the daily **Remove old sync history** scheduled task, in batches (Version 2; before, on a later DAV write), and a token below that number gets `valid-sync-token`. A restore from a backup sets `synctoken` and `synctoken_min` of every collection to 100,000 past the highest change number before and after it, so every earlier token gets `valid-sync-token`.
- Unix-time columns are `bigint` on PostgreSQL: `calendarobjects.firstoccurence`, `lastoccurence` and `lastmodified`, `lastmodified` on `cards`, `calendarsubscriptions` and `schedulingobjects`, and `locks.created`. sabre's script uses 32-bit `integer`, which rejects any event after 19 January 2038. SQLite integers are already 64-bit. `locks.owner` is `text` on PostgreSQL, because sabre stores the client's LOCK owner element as sent.
- `calendarinstances` is unique on (`calendarid`, `share_href`) on both engines: one share per sharee and calendar. sabre's PostgreSQL script has (`principaluri`, `share_href`) instead, which allowed one share per person on the whole server; a migration replaced it.
- Child rows have foreign keys. Deleting a calendar deletes its instances, objects and changes. Deleting an address book deletes its cards, changes and shares. A principal is stored as a URI string, so those rows are not a foreign key. `DavDataCleaner` deletes them when the user is deleted, including locks and property storage under `principals/{username}`, `calendars/{username}` and `addressbooks/{username}`.

`calendars.last_accessed_at` and `addressbooks.last_accessed_at` (nullable timestamps, added in 2.2.0 by PR 109) are the last time a client opened the collection, for **Not synced** on Diagnostics. They are set after a successful DAV request inside the collection, a Depth 1 `PROPFIND` of the home that returned the collection's `getctag` or `sync-token`, or a read of the calendar's link, at most once a minute, as a statement of their own after the request's transaction. A sharee's request sets the owner's row. They are not a change: the sync token, the ctag and the change log stay, and no push is sent. The portal does not set them. Null means no client has opened it since.

When a user is created in the admin panel:

1. Insert into `users`.
2. Insert into `principals` (`uri = principals/{username}`).
3. Insert a default calendar and a default address book, both with URI `default`, and set `users.collections_provisioned`. The calendar display name is `Calendar` and its color is `#1A73E8`. The address book display name is `Contacts`. `calendars.components` is `VEVENT`, plus `VTODO` when tasks are on and `VJOURNAL` when notes are on. The rows use `insertOrIgnore` on `(principaluri, uri)`.

The calendar home (`calendars/{username}`) and the address book home (`addressbooks/{username}`) are not rows. sabre serves them from the principal. Each home's names come from two tables, which must not share a name: `calendarinstances` and `calendarsubscriptions`, and `addressbooks` and `addressbookinstances` (`HomeNamespace`). The admin panel lists collections through Eloquent models and creates, updates, and deletes them through the sabre PDO backends. Deleting a collection also removes its property storage and locks, the same path `DavDataCleaner` uses for the user's home. Deleting the user deletes the principal, which removes the homes, and also deletes the app passwords and the user's sabre rows: their collections with every share of them, and the shares they received. Deleting a collection removes its shares too, with the locks and properties each sharee kept under their own path. The panel lists only owned calendars (`access` 1). `nexusdav:prepare` claims `collections_provisioned` once for users who have never had the defaults, including the first admin. Deleting the default calendar or address book stays deleted across a later prepare.

## Relationships

```
users 1—— 1 principals
users 1—— * app_passwords
users 1—— * passkeys
principals 1—— * calendarinstances   (principaluri)
principals 1—— * addressbooks        (principaluri, the owner)
principals 1—— * addressbookinstances (principaluri, the sharee)
calendars 1—— * calendarinstances
calendars 1—— * calendarobjects
calendars 1—— * calendarchanges
calendars 1—— 0..1 holiday_calendars
calendars 1—— 0..1 birthday_calendars
calendars 1—— 0..1 external_calendars
calendars 1—— * calendar_reminders
calendars 1—— 0..1 calendar_links
calendars 1—— * deleted_objects
addressbooks 1—— * cards
addressbooks 1—— * addressbookchanges
addressbooks 1—— * addressbookinstances
addressbooks 1—— * deleted_objects
users 1—— * deleted_objects       (user_id, the owner)
users 1—— 0..1 file_usage
users 1—— * file_shares           (owner_id, and sharee_id)
```

## Notes

- App passwords are shown once, as a single token `{public_id}.{secret}`. Only the SHA-256 hash of the secret is stored. Lookup uses `public_id`, then `hash_equals`.
- Revocation sets `revoked_at` and keeps the row. `expires_at` is optional.
- Quota, timezone and locale are present from Version 1 so later features do not require schema changes.
- The sabre table names and columns match sabre/dav 4.7.1 except for the differences listed above.
- New calendars include `VTODO` when tasks are on and `VJOURNAL` when notes are on (`config/nexusdav.php`). Both are on by default. `VEVENT` is always included.
- Attachments added in the portal are stored inside the item, not in a table: an event, task or note gets `ATTACH;VALUE=BINARY;ENCODING=BASE64;FMTTYPE=…;FILENAME=…` (RFC 5545), a contact `X-NEXUSDAV-ATTACHMENT` (vCard has no attachment property): `VALUE=BINARY;ENCODING=b;MEDIATYPE=…` in vCard 3.0, a `data:` URI with `VALUE=URI` in vCard 4.0. An `ATTACH` with a URI is listed as a link and kept. Limits: 5 MB per file, 10 MB and 20 files per item (`ItemAttachments`), so an item stays under the 16 MB import limit.
- Automatic backups write the tables in `Backups::TABLES` as JSON Lines into an archive under `/data/backups` (see the guide's [Automatic backups](guide.md#automatic-backups)); the tables in `Backups::SKIPPED` (sessions, queues, caches, locks, imports in progress, diagnostics, the task history) are not saved. A guard test fails when a new table is in neither list, and every saved table needs an `id` column.
