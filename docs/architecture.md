# Architecture (Version 1)

This document describes how the main components fit together for Version 1. It is intentionally short and practical. See also [data model](data-model.md), [DAV endpoints](dav-endpoints.md) and [admin panel](apps/admin.md).

## Components

| Component | Responsibility |
|-----------|----------------|
| **Laravel** | HTTP routing, authentication, session, admin panel, application settings, user management |
| **Filament** | Admin UI (Dashboard, Users, Settings, Configuration, Diagnostics) at `/admin`, and from Version 2 the user portal at `/`: two panels (`AdminPanelProvider`, `PortalPanelProvider`) with what they share in `PanelSetup` |
| **sabre/dav** | DAV protocol server (WebDAV, CalDAV, CardDAV) |
| **sabre/dav PDO backend** | Storage for calendars, address books, objects and cards |
| **File home** | Files under `/dav/files/<username>/`: sabre's `FSExt` nodes on the data volume (`/data/files`) or a volume of their own (`NEXUSDAV_FILES_PATH`), through `FileStorage` |
| **PostgreSQL / SQLite** | Database |
| **Queue worker** (optional) | The same image in worker mode (`nexusdav-worker`, Compose profile `worker`): `php artisan queue:work` on the database queue, with a heartbeat in `worker_heartbeats`. Sends the WebDAV-Push messages |
| **WebDAV-Push** | `PushPlugin` (discovery, registration, `/dav/push/<id>`) in the sabre server; `PushChanges` records changes after commit into `push_outbox`; the worker's `SendPushMessages` and `DeliverPushMessage` jobs send them through the SSRF guard with `minishlink/web-push` |

## High-level request flow

```
Client (DAVx5, Thunderbird, Apple)
        |
        v
   Reverse proxy (optional)
        |
        v
   Laravel (routes /dav/*)
        |
        +-- Admin panel (/admin) --> Filament --> Laravel models
        |
        +-- User portal (/, Version 2, behind the Portal switch) --> Filament
        |
        +-- DAV requests (/dav/*) --> Auth (app password) --> sabre/dav Server
        |                                     |
        |                                     v
        |                           PDO backend --> Database      (calendars, address books)
        |                           FileStorage --> /data/files   (Files)
        |
        +-- AI agents (/mcp, behind the AI agents switch) --> Auth (agent token) --> McpServer --> portal services
```

### DAV authentication

1. Client sends Basic Auth with username + **app password**.
2. Laravel looks up the user and verifies the app password hash.
3. On success, the request is passed to sabre/dav with the authenticated principal.
4. Main account password is **not** accepted on the DAV endpoint, and neither is an agent token (`app_passwords.kind` `agent`, reason `agent token used`).
5. A read-only app password (`read_only`) gets 403 for every method but `GET`, `HEAD`, `OPTIONS`, `PROPFIND`, `REPORT` and `POST` (push registration), and for `DELETE` but of its own push registration (`DavServerFactory::refuseWriteWhenReadOnly()`).

### Admin panel and user portal authentication

- Separate from DAV.
- Uses the main password of the account (Argon2id). `User::canAccessPanel()`: `admin` for active admins; `portal` for active users with a password while the Portal switch is on.
- Both panels use the `web` guard and one session: one sign-in for both, and signing out of one signs out of both. Each panel has its own idle lifetime, kept as its own last-activity time in the session (`PanelIdleTimeout`, a persistent panel middleware, so Livewire requests count too). `session.lifetime` is the longer of the two while the portal is on (`PanelSessions`).
- With the Portal switch off, `RequirePortal` (first portal middleware) redirects every portal address to `/admin`. Filament's default panel stays `admin`.
- On `/admin`, `AuthenticateAdmin` answers a signed-in user who may not use the panel with an Access denied page (403) and keeps them signed in; signing out still works.
- Two-factor sign-in (PR 107) is Filament's authenticator-app provider, registered on both panels in `PanelSetup` as `App\Filament\Auth\TwoFactorAuthentication` (recoverable, a window of one step). That subclass sends every password in its dialogs through `CurrentPassword` (so a wrong one hits `AuthThrottle`), requires a code to regenerate recovery codes, and signs out the user's other sessions after setup. `Login::authenticate()` counts each code submission in `AuthThrottle` and turns a wrong code into a `Failed` event (reason `bad code` on Diagnostics). The section is on the portal Account page and on the admin page `TwoFactor` (user menu). An admin clears another user's two-factor on `EditUser`, recorded by `DiagnosticEventWriter::recordAccountChange()` (kind `account_change`). DAV is untouched: `DavAuthBackend` checks only the app password.
- Passkeys (released in 2.5.0) are WebAuthn credentials checked by `App\Services\Auth\Passkeys` with web-auth/webauthn-lib: the RP ID is the host of `APP_URL` and the only allowed origin is `APP_URL`'s scheme, host and port; user verification and a discoverable credential are required, attestation is `none`. The options of a ceremony live in the session for 3 minutes and are used once (`pull`), tied to the user for a registration. `passkeys` stores the SHA-256 of the credential ID for the lookup and the credential record (public key, counter) as JSON. The section is the trait `App\Filament\Auth\ManagesPasskeys` on the portal Account page and the admin page `TwoFactor` (Sign-in security); adding one needs the current password (`CurrentPassword`). The browser half is `resources/views/filament/auth/passkey-script.blade.php` (a `BODY_END` render hook of both panels), `passkeys.blade.php` and `passkey-sign-in.blade.php`. `Login::passkeySignIn()` checks `AuthThrottle` (address, then `passkey-<source>`), verifies, fires `Failed` with the branch `passkey` on a refusal (reason `bad passkey`), applies `isUserAllowedToAccessPanel()`, and signs in without the two-factor step, since user verification already is a second factor. An admin removes another user's passkeys on `EditUser` (`recordAccountChange`, reason `passkeys removed`).

### User portal shell (Version 2)

- **Apps:** each app (Dashboard, Calendar, Tasks, Notes, Contacts, Files) is one `App\Portal\PortalApp` class in `app/Portal/Apps`, with its id, label, icon, order, the settings it needs and its pages. `PortalApps` finds them; the panel registers their pages, the top navigation shows each visible app's first page, and a page of an app whose setting is off answers 404. A new app is a registry class and its pages, with no change to the provider.
- **Pages** extend `App\Portal\PortalPage` (access and navigation from the registry). A page that returns a `searchLabel()` gets the shared search field in its heading (`PortalPage::getHeader()`, view `filament/portal/page-header`), bound to the table search or to the property `searchProperty()` names; Calendar adds its results list under it. Files searches the whole home with `FileStore::search()`. Dates use `PortalTime` (the user's time zone, the server's time format and week start, ISO week numbers); Filament's own date columns follow the user's zone through `FilamentTimezone`.
- **Dashboard cards** extend `App\Portal\DashboardCard`; an app lists them, and the Dashboard shows those of the visible apps in order.
- **UI state** goes into `users.portal_state` through `PortalState` (at most 64 KB, keys such as `calendar.view`). `put()` and `forget()` re-read the column under a row lock inside a transaction and write that one key back, so two overlapping requests of the same user keep each other's keys. On PostgreSQL the row lock serializes them. On SQLite `lockForUpdate()` is ignored and the IMMEDIATE transaction is the lock. The write updates only this column, so the account's save hooks are not run. `get()` reads the user it is given.
- **Data layer** (`app/Services/Portal`, PR 50a): the portal reads and writes the same data as a DAV client, through the same backends (Decision 8).
  - `PortalCollections` lists the calendars and address books a user sees as `CollectionRef` values (the collection's id, the user's instance, name, color, components, access) from `getCalendarsForUser()` and `getAddressBooksForUser()`, so the Sharing, CalDAV, CardDAV, Tasks and Notes switches apply as on DAV. `readOnlyReasons()` is the one rule for "read-only": a read-only share, or a holiday calendar (the `nexusdav-holiday` key of the calendar info, from PR 51). Every lookup by id checks the user again; another user's id is `NotFound`, like a missing one.
  - `CalendarItemStore` and `ContactStore` share one write pipeline: look the collection up for the user, refuse a read-only one, then one transaction holding the lock a DAV write takes (`DavWriteLock::lockCalendar()` / `lockAddressBook()`; on SQLite the transaction's own write lock), the ETag check (`ChangedElsewhere`), CalDAV/CardDAV validation with sabre's repair (`ItemValidator`; a component the calendar does not take, a second UID in the collection), and the write through `CalendarBackend` or `AddressBookBackend`, which moves the sync token and records WebDAV-Push. `batch()` writes many items under one lock, matched by UID (skip, replace or fail), and reports refused items one by one; push merges into one message per topic.
  - `CalendarItemReader` and `ContactReader` return one item with its ETag, or a cursor over a collection read in chunks. `ItemEditor` changes the properties a form edits and keeps the rest.
  - `FileStore` works in the user's file home through `FileStorage` (name rules, links, upload limit), refuses a path a WebDAV client locked (`LockedItem`) or one that leaves the home (both checked by `FileHomePaths`), and pushes as the DAV plugin does. A delete (and the destination of an overwrite) goes through `FileTrash` (PR 86): the item is moved, not copied, to `<files path>/.meta/<username>/trash/<id>/` as `data`, `manifest.json` (name, folder, type, size, file count, time) and `properties.json` (the dead properties, exported by `PropertyStorageBackend::export()`); `restore()` moves it back and imports the properties (locks are not restored), `purge()` removes what is older than `trash_days`. `.meta` is beside the homes, so it is never reachable over WebDAV, and `FileUsage` skips it and counts it separately (`trash_bytes`). The trash is inside the quota (PR 122): `discard()` moves the bytes from `file_usage.bytes` to `trash_bytes`, a restore moves them back through the quota check, and `forget()` and `purge()` take them off.
  - Refusals are `PortalException`s; `PortalErrors` turns them into translated notifications (`PortalPage::notifyFailure()`).
- **Item index** (PR 50b, Decision 9): `item_index` holds one row per calendar object and contact for lists and search (`App\Models\ItemIndex` and its scopes: `visibleTo()`, `ofKind()`, `search()`, `dueBetween()`, `overlapping()`). `CalendarBackend` and `AddressBookBackend` call `ItemIndexer` on every create, update and delete of an object, inside the write's transaction and lock, in a savepoint, so a failure is logged and never fails the write; an object that cannot be parsed keeps a version-0 row. `nexusdav:index-items` (run by `nexusdav:prepare`, `IndexBackfill`) indexes what is missing or older, re-reading each object's ETag under the collection lock before it writes, and removes rows of objects deleted outside the backends.
- **Calendar reader** (PR 50b): `CalendarReader` returns the `Occurrence`s of the visible calendars in a time range, from sabre's calendar-query and vobject's `expand()` in the user's time zone. A range longer than a year (`MAX_RANGE_DAYS`, 366 calendar days) is refused. At most `MAX_OCCURRENCES` (2,000) are returned, the earliest; once that many are kept, later objects are expanded only up to that last start. `truncated` is set when some were left out by that cap, or when a series passed `RECURRENCE_LIMIT` (100,000). vobject counts instances from the series' DTSTART and its own ceiling is 3,500, so a daily event older than about 9.6 years, or an hourly one older than about 146 days, would otherwise vanish from every later range. The reader raises `Settings::$maxRecurrences` to 100,000 for the candidate query and for `expand()` only, then restores it (CalDAV still uses 3,500). A series that still passes 100,000 contributes no occurrences and is reported through `truncated`; the query is finished from the stored first and last occurrence so the other events in that calendar remain. The candidate query is one day wider on each side, because sabre stores floating and all-day times as if they were UTC. A calendar with more than `CalendarBackend::MAX_CANDIDATES` candidates in the range contributes no occurrences and sets `tooMany`; the page then asks for a shorter view.
- **Calendar query limits** (PR 124): sabre's calendar-query reads every object its SQL prefilter leaves (component type, and a VEVENT time range on the stored first and last occurrence) and checks each in PHP, walking recurrences. `CalendarBackend::calendarQuery()` counts that prefilter first, bounded at `MAX_CANDIDATES + 1`, and throws `TooManyCandidates` (507 with `DAV:number-of-matches-within-limits`) above 10,000. `sync-collection` and `calendar-multiget` read by name and are not limited. A `report` listener in `DavServerFactory`, ahead of the CalDAV plugin, refuses an `expand` longer than `MAX_EXPAND_YEARS` (10) with 403. `DavController` records the reason of a 507 as it does for a 4xx.
- **Calendar app** (PR 52 and PR 53): `App\Filament\Portal\Calendar` with its Blade views in `resources/views/filament/portal/calendar`. `App\Portal\Calendar\CalendarGrid` works out the days of the Day, Week, Workweek and Month views (weeks from the server's week start, ISO week numbers) and places the `CalendarReader` occurrences: timed events by their minutes, overlapping ones side by side, all-day and multi-day ones in the row on top. The grid is a custom Livewire view, not a FullCalendar plugin (the spike of PR 52: the Filament 5 plugin bundles FullCalendar's non-MIT premium code). `EventFields` maps the event form to a VEVENT through `ItemEditor`: form times are UTC (Filament's pickers show the user's zone), a time zone the event already uses (TZID) and floating times are kept, other new times are written in UTC, all-day ends are exclusive. Every action looks the calendar up again among the user's shown calendars and reads the event through `CalendarItemReader`; writes go through `CalendarItemStore`, so a read-only share and a holiday calendar are refused there. Search uses `item_index` (events of the calendars shown). `App\Portal\Cards\UpcomingEventsCard` is the Calendar app's Dashboard card. Managing calendars (PR 54 and PR 55) is `App\Portal\Calendar\ManagesCalendars` on the page and `PortalCalendars` below it (create, edit and delete through `CollectionService`; a sharee's own name and color on their instance; holiday calendars through `HolidayCalendarService`); the calendar URI is made from the name.
- **Tasks app** (PR 56): `App\Filament\Portal\Tasks` is a Filament table over arrays (`->records()`), not a model query. `PortalTasks` reads the tasks of the user's calendars that hold tasks from `item_index`, orders them as a tree by `parent_uid` (`RELATED-TO`, parent type) and works out overdue in the user's zone; `TaskFields` maps the form to a VTODO through `ItemEditor` (due date with or without a time, complete and reopen, a subtask's `RELATED-TO;RELTYPE=PARENT`). Every action looks the list up again and reads the task through `CalendarItemReader`; writes go through `CalendarItemStore`. Editing a task writes the parent and its subtasks through `CalendarItemStore::saveTree()` in one transaction. Deleting a task deletes its subtasks first (`PortalTasks::descendants()`). `App\Portal\Cards\OverdueTasksCard` is the Tasks app's Dashboard card. Tasks and Notes read at most `MAX_ITEMS` (5,000) rows per view (L-17), chosen in SQL (open tasks by earliest due; notes newest first), then ordered in PHP, because all-day and floating dates depend on the viewer's zone and titles sort with `mb_strtolower`; `capped()` tells the page to say so.
- **Notes app** (PR 57): `App\Filament\Portal\Notes`, the same kind of table as Tasks. `PortalNotes` reads the notes of the user's calendars that hold notes from `item_index`; `NoteFields` maps title, text and an optional date to a VJOURNAL through `ItemEditor`. Reads go through `CalendarItemReader`, writes through `CalendarItemStore`. The Text field's markdown toolbar (PR 106) is Alpine in `resources/views/filament/portal/notes/`; it edits the source in the textarea, and **Preview** and the read-only view are rendered on the server by `NoteMarkdown`.
- **Contacts app** (PR 58, the address books): `App\Filament\Portal\Contacts` with its Blade view in `resources/views/filament/portal/contacts`. `App\Portal\Contacts\ManagesAddressBooks` on the page and `PortalAddressBooks` below it create, edit and delete address books through `CollectionService` and rename a received share on the sharee's instance (`AddressBookBackend::updateShare()`); Share and Leave are `ManagesShares` and `PortalSharing`, as in Calendar. The checkboxes are `contacts.hidden` in `portal_state`. The contact list (PR 59) is the `item_index` rows of the ticked address books, paged in the query, shown as a narrow list (display name and email, with the photo or two initials) beside the open contact; `ContactFields` maps the form to a vCard through `ItemEditor`, writing only what changed and keeping unchanged emails, phones and addresses with their parameters. Reads go through `ContactReader`, writes through `ContactStore`. `ItemEditor::serialize()` writes URI values (a 4.0 photo's `data:` URI) without sabre's comma escaping. A photo uploaded in the portal (PR 80) goes through `ContactPhoto` first: EXIF orientation applied, metadata stripped, fitted inside 512 by 512, transparency flattened onto white, stored as a JPEG. The list, the open contact and the edit form show it through `contacts/photo` (`ContactPhotoController`), a small JPEG. **Export** on that contact downloads the card as stored through `contacts/card` (`ContactCardController`). A photo the form does not replace or remove stays byte for byte. **Find duplicates** (PR 91) opens `App\Filament\Portal\ContactsDuplicates` (`contacts/duplicates`): `ContactDuplicates` groups the `item_index` rows of every readable address book (a shared email, or a shared phone and name; union-find, so pairs chain) without opening a card, and `ContactMerge` reads the cards of one group again for the user (`ContactReader`), builds the merged card from the kept one with `ContactFields` and `ItemEditor`, saves it with `ContactStore::update()`, then deletes the writable copies with `ContactStore::deleteMany()`, one address book at a time in id order. The form carries the ETags it was opened with, so a card changed since then refuses the merge.
- **Export** (PR 62): `Export ICS` and `Export VCF` in the `...` menus link to `calendar/export` and `contacts/export` of the portal panel (`App\Http\Controllers\Portal\CollectionExportController`); `CollectionExport` streams the collection through the readers in chunks (one `VCALENDAR` with each `VTIMEZONE` once, or the cards as stored).
- **Import** (PR 63): `Import ICS` and `Import VCF` (`App\Portal\Import\ManagesImports` on the Calendar and Contacts pages) take the file through Livewire's temporary uploads; `App\Services\Portal\Import\CollectionImport` splits it as a stream (`ICalendarSplitter` spools each UID's components to a temporary folder and adds the time zones they use; `VCardSplitter` hands on each card) and writes with the stores' batches, 100 items each. A file of up to 20 MB is imported while the page waits. A larger file (PR 83) is copied to `.meta/<username>/imports/<id>/body` and imported by `RunPortalImport` on the worker (`portal_imports`): the page shows how many items are in so far, **Cancel** stops the job, and the result opens on the page and in a notification.
- **Dashboard** (PR 64): the cards of the visible apps (`App\Portal\Cards`: `UpcomingEventsCard`, `OverdueTasksCard`, `StorageCard`), each a lazy Livewire widget whose body is a Blade view in `resources/views/filament/portal/cards`; `DashboardCard::emptyState()` draws an empty card. `Calendar` opens the day in `?day=`.
- **Files app** (PR 60 and PR 61): `App\Filament\Portal\Files` with its Blade view in `resources/views/filament/portal/files`: a Filament table over `FileStore::list()` of the folder in `?folder=`, a folder tree, and a details panel for the selected entry; every action goes through `FileStore`, which applies the WebDAV name rules, locks, the upload limit and push. Move and copy (PR 81) are `FileStore::move()` and `FileStore::copy()`: the same lock, name and dead-property rules as WebDAV, one push for a copy (the destination) and a push for both paths of a move. **Move to…** and **Copy to…** are on the details panel; a drag onto the folder tree moves. Several entries (PR 102) are checked through a checkbox column bound to `Files::$checked`; the selection actions run each outermost checked entry through the same `FileStore` methods and report refusals per entry. Uploads are sent in 8 MB chunks by the page's uploader to `App\Http\Controllers\Portal\FileUploadController` (`files/uploads` routes), and `ChunkedUploads` appends them in the file storage's uploads folder (`FileStorage::appendChunk()`) and places the file through `FileStore::placeUpload()`. The page stores open uploads in `localStorage` (`nexusdav.portal.uploads`) and continues a matching file from the bytes `GET` reports (PR 82). Every tenth accepted chunk, and again before the file is placed, the server checks the name, the lock, the quota and the free space; a name taken meanwhile is `409` and **Replace** finishes over that file. A folder upload (PR 103) sends each file's relative folder, which `FileStore::uploadFolder()` checks and creates first. Downloads are streamed by `App\Http\Controllers\Portal\FileDownloadController` on the portal panel's `files/download` route, with the path in the query string; a folder is zipped by `FolderArchive::archive()` into a temporary file in the uploads folder that is removed once sent. **View** (PR 104, PR 105 and PR 93) is `Files::previewAction()`: `App\Services\Portal\FilePreview` takes the kind from the name's extension and confirms it from the first 8 KB (JPEG, PNG, GIF and WebP up to 20 MB, PDF up to 20 MB, MP4 and WebM without a limit, and text files of known extensions up to 1 MB that are UTF-8 without NUL bytes), or for a Word document or a spreadsheet up to 20 MB from the zip's `[Content_Types].xml` (the main part's type: Word or Excel, with or without macros) or ODF `mimetype` (a spreadsheet), read with `ZipArchive`. Images, PDF, video and office documents are streamed by `App\Http\Controllers\Portal\FilePreviewController` on `files/preview` (inline, the sniffed type, `nosniff`, `private, no-store`, `Content-Security-Policy: sandbox`, one byte range answered with 206); it answers 404 for any other file, so it never serves a page. A PDF is drawn on canvases by PDF.js (`pdfjs-dist`, Apache-2.0, `resources/js/portal/pdf.js`, loaded only when a PDF is opened) without a text or annotation layer. A Word document or a spreadsheet is rendered in the browser by `resources/js/portal/office.js` (loaded only when one is opened): docx-preview (Apache-2.0) builds a document in a document without a browsing context, without altChunk HTML, with its images as `data:` URLs; SheetJS (`xlsx`, Apache-2.0, from cdn.sheetjs.com) reads a workbook without formulas, HTML or VBA, and its cell values become table text, the first 1,000 rows and 100 columns of each visible sheet (`FilePreview::SHEET_MAX_ROWS` and `SHEET_MAX_COLUMNS`). Scripts, frames, forms, links and every `src` that is not a `data:` image are removed, and the result goes into an `<iframe sandbox="" srcdoc>` whose page carries `Content-Security-Policy: default-src 'none'; img-src data:; style-src 'unsafe-inline'; font-src data:`, so nothing in the file runs, reaches the portal or loads from elsewhere. Text is read by `FilePreview::text()` and escaped into the dialog; JSON is indented with every value kept as written. View never writes the file and takes no lock. `FileUsage::scanUser()` counts one user's files for the Storage card (`App\Portal\Cards\StorageCard` on the Dashboard). Between counts, `FileStorage` records every write, copy and delete in a home in the user's `file_usage` row (PR 122; `FileUsage::changeUser()`), and `FileQuota::reserve()` takes the bytes of a write from `users.quota_bytes` with one conditional `UPDATE` before a byte is written (507, `InsufficientStorage`) and gives back what a failed write did not use, so DAV and portal writes are both covered and two writes cannot both take the last room. When the room is missing and an empty Trash would make it, the oldest Trash entries are deleted first. A count sets `pending_*` to 0 when it starts and adds the changes made while it ran to its result; one that does not finish leaves the row as it was. Before a user's first whole count, the first write with a quota counts in the request; when that does not finish it answers 507 with `Retry-After` (`StorageCounting`) and queues the count, which gets a longer budget in the worker. The row is in the database, so clearing the cache changes nothing; it is not in a backup and is counted again after a restore. `FileDirectory::getQuotaInfo()` reports the quota to WebDAV clients.
- **Sharing in the portal** (PR 54): `App\Portal\Sharing\ManagesShares` gives a page the Share dialog and Leave for any `CollectionRef` (calendars now, address books in PR 58), and `PortalSharing` checks every call again for the signed-in user (owner to share, sharee to leave, Sharing on) before it calls `SharingService`. The user search (Decision 4) compares in PHP, because SQLite folds only ASCII case.
- **File shares** (released in 2.5.0): `App\Services\Portal\FileShares` keeps `file_shares` rows (owner, sharee, the path in the owner's home, access) and looks every share up again for the signed-in user; another user's share id is `NotFound`. The owner's Share dialog is the `App\Portal\Files\SharesFiles` trait on `Files`, using `PortalSharing`'s user search and throttle. The sharee's page is `App\Filament\Portal\SharedFiles` (`/files/shared`, `?share=` and a path relative to the share), which resolves every path with `FileShares::resolve()` (no `..`, no leaving the share, writes only with read and write) and then calls `FileStore` as the owner, so the owner's quota, locks, Trash and push apply. Downloads (`files/download?share=`) and chunked uploads (`files/uploads/start?share=`; `ChunkedUploads` stores the share id and checks it again on every chunk) take the same route. `FileStore`'s rename, move and delete, and the sabre `afterMove` and `afterUnbind` listeners in `DavServerFactory`, move or remove the shares of an entry and everything under it, so a share follows the entry whoever changed it. The sharee never reaches the owner's home through `/dav` or `/mcp`.
- **Holiday calendars** (PR 51): `App\Services\Holidays` (`HolidayCatalog`, `HolidayEvents`, `HolidayCalendarService`) makes the events of a country's or region's holidays from Yasumi and writes them through `CalendarBackend` under the calendar's write lock, so sync tokens, WebDAV-Push and `item_index` follow as for a client's write. `CalendarBackend::getCalendarsForUser()` sets the `nexusdav-holiday` key in the calendar info; `CalendarNode` then gives everyone read on its events, and `PortalCollections` gives it the read-only reason "holiday calendar". The portal creates, edits and refreshes them (PR 55); `nexusdav:holidays-refresh`, run by the web container after `nexusdav:prepare`, extends their range and remakes those of an older data version.
- **Birthday calendars** (PR 92): `App\Services\Birthdays` (`BirthdayEvents`, `BirthdayCalendarService`) makes one yearly all-day event per contact birthday of the chosen address books (`birthday_calendars`) and writes only the difference through `CalendarBackend` under the calendar's write lock, as holiday calendars do. The calendar info carries `nexusdav-birthday`; `CalendarNode` makes it read only like a holiday calendar, `SharingService` refuses a read-and-write share, and `PortalCollections` gives the reason "birthday calendar". `AddressBookBackend` queues `RefreshBirthdayCalendar` (unique per calendar until it runs, after the commit) for each birthday calendar reading a book whose cards change; the scheduled task `birthdays-refresh` refreshes them all daily. The portal adds, edits and refreshes them from `ManagesCalendars`.
- **External calendars:** `App\Services\External`. `FeedFetcher` fetches a feed through `FeedTransport` (`CurlFeedTransport`: https only, pinned with `CURLOPT_RESOLVE` to the address `PushEndpointGuard::checkFeed()` allowed, public addresses only whatever **Allow private networks** says, no proxy, no automatic redirects, a 20 MB cap while reading); it follows at most 5 redirects itself, checking each, and sends `If-None-Match` / `If-Modified-Since`. `FeedEvents` turns the feed into one object per UID (the `VEVENT`s with a `DTSTART`, `VALARM` removed, the `VTIMEZONE`s they use, at most 20,000), named by the SHA-1 of the UID. `ExternalCalendarService` creates the calendar (fetch first, then the calendar and its `external_calendars` row in one transaction), refreshes it under the calendar's write lock through `GeneratedCalendar::sync()` (the same difference writer as birthday calendars; a change only in `DTSTAMP` is not a change), records a failure as a fixed `FeedFailed` reason with a backoff, and `refreshDue()` serves the scheduled task `external-calendars-refresh`. The calendar info carries `nexusdav-external`, so `CalendarNode` makes it read only and `SharingService` refuses a read-and-write share. The URL is an encrypted cast; no log line or Diagnostics row carries it. The portal dialogs are in `ManagesCalendars` (`PortalCalendars::createExternal()`, `updateExternal()`, `refreshExternal()`).
- **AI agents (MCP):** `App\Http\Controllers\McpController` serves `POST /mcp` outside the web middleware (no session, no cookie): 404 while `nexusdav.features.ai_agents` is off, 403 for a foreign `Origin`, 405 for other methods. `App\Services\Agents\AgentAuth` accepts only `Authorization: Bearer <agent token>` (an `app_passwords` row of kind `agent`, checked by `AppPasswordService`), with `AuthThrottle` and `diagnostic_events` (source `agent`) like DAV. `McpServer` speaks JSON-RPC 2.0 (`initialize`, `ping`, `tools/list`, `tools/call`; one answer per POST, no streams). `AgentTools` lists the tools of `CalendarTools`, `TaskTools`, `NoteTools`, `ContactTools` and `FileTools` that the token's scopes, its `read_only` flag and the service settings allow. The tools call the portal services (`PortalCollections`, `CalendarItemStore`, `ContactStore`, `FileStore`), so ownership, shares, read-only rules, the write lock, push and the Trash apply as in the portal. A tool call is logged with the username and the tool name only. The portal page is `App\Filament\Portal\AgentAccess`.
- **Item trash** (PR 87): `App\Services\Dav\ItemTrash` keeps a copy of an event, task, note or contact in `deleted_objects` before the backend deletes it, in the same transaction. It is armed only for a DAV `DELETE` (a `beforeMethod:DELETE` listener that sets the acting user) and for the portal stores' deletes (`ItemTrash::keeping()`); `CalendarBackend::deleteCalendarObject()` and `AddressBookBackend::deleteCard()` call it, so a `MOVE`, a collection delete and the holiday and birthday rewrites leave nothing. `App\Services\Portal\TrashedItems` lists, restores (through `CalendarItemStore` / `ContactStore`, so the UID check, the read-only rule, the lock and push apply) and forgets the owner's rows; the pages are `CalendarTrash`, `TasksTrash`, `NotesTrash` and `ContactsTrash` on `App\Portal\ItemTrashPage`. `EmptyTrashTask` purges both `FileTrash` and `ItemTrash`.
- **Calendar links** (ICS subscriptions): `App\Services\Portal\CalendarLinks` creates, replaces and removes the one link of a calendar its owner holds (`calendar_links`: a SHA-256 hash to find the token, and the token encrypted with the app key to show it again), resolves a token (the setting, an active owner, still the owner) and streams the feed from `CalendarItemReader` (events only, each `VTIMEZONE` once, `VALARM` removed). `App\Http\Controllers\CalendarFeedController` serves `GET /ical/{token}.ics` outside the panels and outside `/dav/`, with `AuthThrottle` on misses, an `ETag` from the sync token and 304; `RequestLog` replaces the token in the path. The dialog is `calendarLink` in `ManagesCalendars`.
- **Automatic backups:** `App\Services\Backup`. `BackupWriter` dumps `Backups::TABLES` as JSON Lines in one read-only transaction, then streams a tar.gz (`TarWriter`, no extension beyond zlib) with `manifest.json`, `database/` and, when **Include files in backups** is on, `files/`; it checks free space as it writes, writes `.part` and renames. `Backups` lists, prunes, names and validates archives. `BackupRestorer` checks and unpacks an archive (`TarReader`, refusing links, `..`, unknown entries and anything that does not match the manifest), then, behind the `ResetGate` (503 for requests, the worker paused), drops and recreates the tables at the archive's migrations, fills them and runs the later migrations in one transaction, resets the PostgreSQL sequences, moves every calendar's and address book's change number and `synctoken_min` 100,000 past the highest before and after the restore (so every earlier token is refused) and keeps their ids above the highest used, and swaps the files in. `BackupTask` (`backup`) is the scheduled task, `nexusdav:restore-backup` the only way to restore, the admin page `App\Filament\Pages\Backups` lists, downloads (`BackupDownloadController` on an authenticated admin route) and deletes. The copy to a target (PR 112): `BackupTargets` builds a `BackupTarget` from the settings, checking them again at run time (`FolderTarget`; `WebDavTarget` over the Laravel HTTP client, pinned to the address `PushEndpointGuard::checkBackupTarget()` allowed, no redirects, no proxy; `SftpTarget` over league/flysystem-sftp-v3, opened by `SftpConnector` with the pinned host key), copies the archive as `.part` and renames it, and prunes archive names only. Every failure is a `BackupTargetFailed` with a fixed reason, which is all the log and the run summary carry.
- **Assets:** the portal has its own Filament theme, built by Vite. The image's `assets` stage (Node) builds it from the `vendor` directory of the PHP stage and the final image copies `public/build`. The admin panel keeps Filament's prebuilt styles.
- Rate limiting and brute-force protection apply to both login and DAV Basic Auth. The limit is IP plus username, so failures from one address do not block that username from another. The address is the immediate peer. `X-Forwarded-For` counts only when that peer is an explicitly configured proxy (the loopback unless `TRUSTED_PROXIES` lists others), not when every address is trusted. `TrustProxies` logs a notice, once an hour per peer, when an unlisted peer sends `X-Forwarded-For`. A DAV login by email and by username for the same account share the lock once the user is known. Rejected credentials are stored in `diagnostic_events`.

## Directory structure (suggested)

```
app/
  Filament/                 # Admin resources (Users, Settings, etc.)
    Auth/                   # Login (admin) and PortalLogin (email or username)
    Portal/                 # user portal pages (Version 2): Dashboard, the app pages, Account, AppPasswords
  Portal/                   # the portal shell: PortalApp, PortalApps, PortalPage, DashboardCard, PortalTime, PortalState
    Apps/                   # one registry class per app
    Calendar/               # CalendarGrid (the views' layout), ManagesCalendars (the calendar actions)
    Sharing/                # ManagesShares: the Share dialog and Leave, for any collection
    Cards/                  # Dashboard cards of the apps
  Models/                   # User, AppPassword, Principal, DiagnosticEvent
  Services/
    Dav/
      DavServerFactory.php  # sabre tree, auth, and owner-only DAVACL
      DavAuthBackend.php    # app-password Basic auth; the principal is principals/{username}
      OwnerOnlyPrincipalBackend.php  # listing and search show only the caller
      PrincipalBackend.php  # reads the Laravel principals table
      CalendarBackend.php   # sabre PDO calendars on Laravel's connection
      AddressBookBackend.php
      DavDataCleaner.php    # removes a user's sabre rows on delete, and one collection's properties and locks
      CollectionService.php # admin create, edit, and delete of calendars and address books
      SharingService.php    # share, change access, unshare; lists sharees, received shares and every instance
      CalendarNode.php      # a calendar in a home, owned or shared: privileges from the share's access
      AddressBookNode.php   # a shared address book: privileges from the share, name and leaving on the sharee's row
      AddressBookHome.php   # builds the shared node for a share and sabre's node for an owned book
      CardDavPlugin.php     # sabre's CardDAV plugin without the HEAD crash
      HomeNamespace.php     # one set of names per home across its two tables, and the lock writers take
      FilesRoot.php         # /dav/files/: one FileHome per principal, only the signed-in user's
      FileHome.php          # the top folder of a user's files, created on first use
      FileDirectory.php     # a folder: name rules, no links, moves and renames inside the home
      FileResource.php      # a file: uploads written to a temporary file, then renamed into place
      FileStorage.php       # the disk: names in NFC, uploads and the upload limit, 507, deletes that never follow a link
      FileTrash.php         # the per-user trash under .meta: discard, list, restore, purge (PR 86)
      UploadTooLarge.php    # 413
      Push/
        PushPlugin.php      # webdav-push in OPTIONS, the push properties, push-register POST, DELETE /dav/push/<id>, Push-Dont-Notify, file events
        PushRegisterParser.php  # the push-register body: the Web Push subscription, triggers, expiry
    Push/
      PushConfig.php        # the push settings and the push log level
      PushKeys.php          # VAPID key pair and topic key, made on first use, encrypted in settings
      PushTopics.php        # topics (HMAC of the collection) and which nodes offer push
      PushSubscriptions.php # register, renew, unregister, limits, expiry, cleanup paths
      PushChanges.php       # the one place write paths report changes; queued after commit
      PushQueue.php         # the 5-second merge window in push_outbox
      PushMessage.php       # the push-message body with the current sync token
      PushEndpointGuard.php # SSRF guard: https, public addresses only, resolved once
      PushHttpClient.php    # PSR-18 client on curl, pinned to the checked address, no redirects
      WebPushSender.php     # encrypts (aes128gcm) and signs (VAPID), returns a PushResult
    Portal/
      PortalConfig.php      # the Portal switch
      PortalLog.php         # portal log lines at the Portal log level
      PortalCollections.php # the user's calendars and address books (CollectionRef), read-only reasons
      WritePipeline.php     # lookup, read-only check, transaction and collection lock for every item write
      ItemValidator.php     # CalDAV / CardDAV validation and repair, components, UIDs
      CalendarItemStore.php # events, tasks and notes through CalendarBackend; batches
      ContactStore.php      # vCards through AddressBookBackend; batches
      CalendarItemReader.php, ContactReader.php  # one item with its ETag, or a chunked cursor
      ItemEditor.php        # edits a parsed item, keeping what a form does not edit
      FileStore.php         # the file home: list, folders, write, read, rename, move, delete
      FileHomePaths.php     # a portal path to an entry inside the user's home, or NotFound (rule 1)
      FolderArchive.php     # a folder as a zip for download
      FilePreview.php       # what View shows: kind from the extension, confirmed by the first bytes; text for the dialog
      NoteMarkdown.php      # a note's markdown to HTML (Markdown/: the allowed subset, ++underline++); HTML escaped, http/https/mailto links only
      PortalErrors.php      # refusals (Exceptions/) as translated notifications
      CalendarReader.php    # occurrences of a time range, recurring events expanded (Occurrence, OccurrenceList)
      RecurringSeries.php   # edits one, following or all occurrences of a series; SeriesTime: occurrence keys and wall-clock times
      Index/                # item_index: ItemIndexer (backend hooks), one indexer per kind, IndexBackfill
    WorkerStatus.php        # the queue worker's heartbeat: running, stale or never seen
    UserService.php         # Create user + principal + default calendar and address book
    AuthThrottle.php        # IP plus username limit for admin login and DAV
    DiagnosticEventWriter.php  # stores rejected logins and DAV errors with their request ID; pruneExpired() for the daily task
  Jobs/
    SendPushMessages.php    # closes a topic's merge window, one delivery per subscription
    DeliverPushMessage.php  # sends one message; retry, backoff and removal
    SendMail.php            # one queued mail; retries after 1, 5, 15 and 60 minutes
    SendReminder.php        # an email reminder at its time (PR 99)
  Services/Mail/
    OutboundMail.php        # SMTP settings, queue(), send(), check(), sendTest(); the transport is built per mail
    MailMessage.php         # one mail: type, recipient, subject, text, optional HTML and iCalendar parts
    AccountMail.php, ShareMail.php, Invitations.php, Reminders.php  # the mail kinds (PR 96 to PR 99)
    MailTemplates.php       # uploaded templates (PR 114): names, placeholders, lookup by language, apply(), import and export
    MailTemplate.php        # the only place that fills a template: {{name}}, {{#list}}, {{^list}}; values escaped for the HTML part
    MailQueue.php           # the mail jobs on the queue for Diagnostics: counts, rows, retry, delete (PR 101)
  Http/
    Controllers/
      HealthController.php  # /health
      MetricsController.php # /metrics: off without a token of 16+ characters (404), Bearer only, AuthThrottle; body from Services/PrometheusMetrics
      DavController.php     # /dav/*; hands the signed-in DAV user to RequestLog
    Middleware/
      RequestLog.php        # first global middleware: request ID, X-Request-Id, one log line per request; safePath() cuts names below a collection
      TrustProxies.php      # trusted proxies from config at request time
      ValidatePostSize.php  # post_max_size for every body but an upload to /dav/files/ (normalized path); a body without Content-Length is copied with the cap (RequestBody)
      SecurityHeaders.php   # admin panel headers
      SetPanelLocale.php    # the signed-in user's language in both panels
      PanelIdleTimeout.php  # each panel's own idle lifetime in the shared session
      RequirePortal.php     # the Portal switch: off, portal addresses redirect to /admin
      AuthenticateAdmin.php # /admin: Access denied for a signed-in user who is not an admin
  Providers/Filament/
    PanelSetup.php          # colors, middleware, language action, session timeout script, notification duration
    AdminPanelProvider.php  # /admin, Filament's default panel
    PortalPanelProvider.php # / (Version 2), and the reserved slugs
routes/
  web.php                   # No routes: / is the portal panel. /dav and /.well-known are registered in bootstrap/app.php, outside the web group
config/
  nexusdav.php              # Feature flags, defaults
```

## Key Version 1 flows

### 1. Create user

1. Admin fills the form in Filament.
2. `UserService` creates a record in `users`.
3. Creates a record in `principals` (`uri = principals/{username}`).
4. That principal is the calendar home `calendars/{username}` and the address book home `addressbooks/{username}`. sabre builds both from the principal, so there is no home row. The same transaction adds a default calendar and a default address book (`default`). `PrincipalBackend` does not insert a second principal.
5. The admin panel can already issue an app password, and can add, edit, and delete that user's calendars and address books. Writes go through the sabre backends. `/dav/` accepts an app password with the username or the email and resolves it to `principals/{username}`. The account password is not accepted. An admin using the panel can manage another user's collections. A DAV client, including an admin's, still cannot read another user's data.

### 2. Create calendar / address book

1. Admin opens a user and creates, edits, or deletes a calendar or address book.
2. `CollectionService` calls the sabre backend. A new calendar's components follow the tasks and notes flags. Delete uses that backend, then `DavDataCleaner` for the collection's property storage and locks.
3. The collection is available to that user's DAV clients only.

### 3. Client sync (DAVx5)

1. Client discovers `/.well-known/caldav` → `/dav/`.
2. Authenticates with app password.
3. Discovers principal and home sets.
4. Uses `sync-collection` REPORT for incremental sync.
5. Events, tasks and notes are stored by the PDO backend.

### 4. Share a calendar or address book (Version 1.x)

1. An admin shares in the panel; the panel calls `SharingService`, which writes one share row per sharee (`calendarinstances` for a calendar, `addressbookinstances` for an address book) under a lock on the sharee's home so names do not clash. Items and the change log stay on the owner's collection.
2. The sharee's client lists its home. `CalendarBackend` and `AddressBookBackend` add the shares to the home listing (left out when Sharing is off), and `CalendarHome` and `AddressBookHome` build `CalendarNode` and `AddressBookNode` for them.
3. A share's node takes its privileges from the share's access, never from `DAV:owner` (the sharee's own principal); sabre's `DAVACL` enforces them. The sharee's name, color and order are on their own row, and a `DELETE` of the shared collection removes only that row and its locks and properties.
4. A sharee's write goes to the owner's collection, so the owner's sync token moves and every other sharee gets the change in their next `sync-collection`. `DavWriteLock` keys the write lock on the collection, so a write through the owner's path and one through a sharee's path wait for each other.
5. A sync token is the owner's collection token, and a bare change number is refused on a share.

### 5. Upload and manage files (Version 1.x)

1. `DavServerFactory` loads `FilesRoot` only when Files is on. When it is off, a request under `/dav/files/` is refused with 403 before anything else, and the files stay on disk.
2. After sign-in, a request into another user's home answers 404 before sabre checks lock tokens, which are stored by path, and a `COPY` or `MOVE` into one answers 409. The same check covers calendars and address books. A `COPY` or `MOVE` between `/dav/files/` and the other roots is refused with 403.
3. For a `PUT` to a file home, the factory sets the limits (Maximum upload size from `Content-Length`, a byte count for a chunked upload) and `DavController` passes `php://input` to sabre as a stream, so a large file is never held in memory. A file write is not run again after a busy database, because disk changes are not rolled back with a transaction. Whether a request is a file upload is decided on the path sabre serves, after dot segments (`DavServerFactory::requestPath()`). Every other body is copied by `RequestBody` into `php://temp` with the `post_max_size` cap (413 past it, whatever `Content-Length` says) before sabre authenticates, and that copy is what a replayed write reads again.
4. `FileResource` writes the body to a temporary file in `/data/files/.uploads/` and renames it into place, so a failed upload leaves nothing and an overwritten file keeps its content. A full disk is a 507. A new name is taken in one step (PR 123): `FileDirectory::createFile()` places the file with a hard link (or an empty file created exclusively where the volume has none), and a `MOVE`, a rename and an `MKCOL` use `moveToFreeName()` and `makeNewDirectory()`, so a name another request took after sabre's check is never replaced unseen. A `PUT` with `If-None-Match: *`, a `COPY` with `Overwrite: F` and every `MOVE` answer 412 then, an `MKCOL` 405; a plain `PUT` or `COPY` replaces the other file and puts it in the Trash. `DavServerFactory` hands the file nodes a closure that reads those headers from the request.
5. A download is sent in 1 MB chunks, and a range answer stops after its `Content-Length`.
6. Locks and dead properties are sabre's `locks` and `propertystorage` rows, keyed by the path `files/<username>/...`. A move moves the properties and releases the locks; deleting a file or a user removes both. Deleting a user also deletes the home, after the deletion commits. A path delete matches the path and what is below it exactly (`PathTree`), so on SQLite, whose `LIKE` ignores case, `docs` does not take the rows of `Docs/...`. If the properties of a file `COPY` or `MOVE` fail, the file change is undone (`DavServerFactory::keepFileWithProperties()`), so bytes and properties stay together.

### 6. The queue worker (Version 1.x)

1. `docker/entrypoint.sh` takes a role from its first argument or `NEXUSDAV_ROLE`: `app` (the default: migrations, the first admin, FrankenPHP) or `worker`. The worker needs the app's `/data/app.key` and starts after the app is healthy; it caches the config and runs `queue:work` as `nexusdav` in a loop, so the hourly restart (`--max-time`) and the memory limit do not restart the container. SIGTERM lets the running job finish.
2. `RecordWorkerHeartbeat` listens to the worker's `WorkerStarting` and `Looping` events (found by Laravel's listener discovery) and writes the heartbeat at most once a minute; an idle worker loops every three seconds. A failure to write is logged and never stops the worker.
3. `WorkerStatus` reads the newest heartbeat. `nexusdav:worker-status` prints it and is the worker container's health check; `--probe` queues `WorkerProbe` and waits for a worker to run it (the image smoke test uses it).

### 6a. Scheduled tasks (Version 2)

1. A task is a class extending `App\Services\Scheduling\ScheduledTask` (key, label, description, default schedule, timeout, `run()` returning a `TaskOutcome` with counts only), listed in `ScheduledTasks::TASKS`. Its schedule is a panel setting derived from it: `SettingsService::definitions()` adds `schedule_<key>` (type `cron`, environment variable `NEXUSDAV_SCHEDULE_<KEY>`, config `nexusdav.schedules.*`), so the environment lock and the settings file work as for any setting.
2. `CronSchedule` validates an expression (five fields, the minute a single number, a day of the month 1 to 28) and gives the previous and next times in the server time zone.
3. `DispatchScheduledTasks` listens to the worker's `Looping` event next to the heartbeat and, at most once a minute and not during a factory reset, calls `ScheduledTaskRunner::dispatchDue()` under a cache lock. A task is due when its latest scheduled time is after its last queued run: on time it is `scheduled`, otherwise `catch-up`, once. A task whose run is queued or running is not queued again; a queued run older than a day or a running one past its timeout is marked failed so the task is not blocked for ever.
4. Each run is a `scheduled_task_runs` row (queued, running, then ok, warning, failed or skipped) and a `RunScheduledTask` job: one try, the task's timeout, `failOnTimeout`. `ScheduledTaskRunner::execute()` takes a cache lock per task, runs it, records the outcome and duration, and keeps the last 30 rows per task. A failure stores and logs the exception's class only. The queue's `retry_after` (900) is above every timeout.
5. `nexusdav:schedule-run --due` does the same in its own process for a host cron; `--task` runs one task now (trigger `manual`, like **Run now** in the panel).
6. The tasks (`app/Services/Scheduling/Tasks`): `holidays-refresh` (also at each app start, `nexusdav:holidays-refresh --start-up`), `birthdays-refresh`, `external-calendars-refresh` (`ExternalCalendarService::refreshDue()`, which fetches nothing while external calendars are off), `clean-temporary-files` (`TemporaryFiles`; also in `nexusdav:prepare`; also an import file left under `.meta/<username>/imports` after a day), `prune-diagnostics`, `prune-push-subscriptions`, `prune-sync-history` (`SyncHistoryPruner::pruneAll()`), `clean-expired-records` (expired `locks`, stale `push_outbox`), `prune-failed-jobs` (`failed_jobs` older than 30 days), `empty-trash` (`FileTrash::purge()` after `trash_days`), `count-file-storage`, `agenda-mail` and `admin-report` (both skipped while outbound email is off). No DAV write, diagnostic write or push job prunes any more.
7. The admin page `ScheduledTasks` and the Dashboard's `ScheduledTasksWidget` read the same runner; `AttentionWidget` counts tasks whose last finished run failed.

### 7. WebDAV-Push (Version 1.x)

1. With push on, `PushPlugin` adds `webdav-push` to `OPTIONS` and the `transports`, `topic` and `supported-triggers` properties to calendars, address books, their homes and (optionally) file folders. A topic is an HMAC of the collection, so a shared collection has one topic for the owner and every sharee.
2. DAVx5 `POST`s a `push-register` body. `PushSubscriptions` stores the push resource and the client's keys (encrypted), grants at most seven days, and answers 201 (or 204 when renewed) with the registration URL `/dav/push/<id>`.
3. A write calls `PushChanges` from the backend (`addChange`, creating or deleting a collection), from `SharingService`, from user deletion, or from the file events. After the transaction commits, `PushQueue` opens or joins the topic's five-second window in `push_outbox` and queues `SendPushMessages`.
4. In the worker, `SendPushMessages` takes the window, reads the current sync token and queues one `DeliverPushMessage` per matching subscription, skipping those named in `Push-Dont-Notify`.
5. `DeliverPushMessage` sends through `WebPushSender`: `PushEndpointGuard` checks the push resource and resolves its host once, and `PushHttpClient` connects only to that address. The answer records a success, retries (429, 5xx, network errors: after 30 s, 2 min, 10 min) or removes a dead subscription.

## Integration points

| Concern | Owner |
|---------|-------|
| User accounts, app passwords, principals | Laravel |
| Calendar / address book objects | sabre/dav PDO backend |
| Files | `FileStorage` and the `FSExt` nodes, on the data volume at `/data/files` or a volume of their own (`NEXUSDAV_FILES_PATH`); only locks and properties are in the database. Deleted items wait in `<files>/.meta/<username>/trash/` (PR 86). `FilesVolume` compares the root's `.nexusdav-files` with `files-volume.id` in the data folder (`NEXUSDAV_DATA_PATH`); while they differ, `/dav/files/` answers 503 and nothing acts on the files (PR 141). The reset flag and gate are in the data folder too |
| Feature flags (enable/disable CalDAV, etc.) | `settings` table, applied to config at boot by `SettingsService`; the environment wins. `DavServerFactory` reads them |
| Health check | `/health` and the Dashboard share `App\Support\DatabaseHealth`; disk and queue are in `ServerHealth`, and the Dashboard's Email entry is `HealthEntries::email()`. `/health` ignores SMTP |
| Prometheus metrics | `GET /metrics` (`MetricsController`, outside the web middleware: no session, no cookie) renders `PrometheusMetrics` from `ServerHealth`, `ServerCounts` (its one-minute cache) and `Backups::all()`. Each source that fails leaves out its own series; with the database down the answer is 200 with `nexusdav_database_up 0`. The throttle lives in the database cache, so its failure is ignored. No SMTP connection |
| Outbound email | One external SMTP account through `OutboundMail`; every mail but the test message is a `SendMail` job, encrypted with `APP_KEY` on the queue. A log line has the type and the recipient's domain only |
| Logging | Laravel, to stderr (`LOG_CHANNEL=stderr` in the image). `RequestLog` writes one line per request (method, path, status, user, address, duration) and adds the request ID to every line through Laravel's `Context`. Rejected logins and DAV errors are also stored in `diagnostic_events` with that ID. Both keep the path from `RequestLog::safePath()`: the part below a file home, a calendar or an address book becomes `(…)`, and so does a calendar link's token. Every writing channel has the `App\Logging\RedactDetails` tap, which removes PostgreSQL's `DETAIL` line and paths under the files folder from messages, context strings and exceptions; an exception is replaced by a copy with the same class, code, file, line and trace |
| Container image | `ghcr.io/offsyanka99/nexusdav`, amd64 and arm64, built by `.github/workflows/release.yml` from a `v*` tag. `compose.yaml` pins the version; `compose.build.yaml` builds locally |
| Reverse proxy | Tested files for Caddy, nginx and Traefik in [docs/proxy](proxy/) |
| Push services | Any Web Push service (ntfy, FCM through a UnifiedPush gateway) chosen by the client; reached only by the worker, through the SSRF guard |
| External calendar feeds | Any public `https` address a user gives; fetched by `FeedFetcher` through the SSRF guard, from the portal request (add, refresh) or the worker (scheduled task) |
| AI assistants | Any MCP client with an agent token, on `/mcp` |

## What is intentionally out of Version 1

- User portal
- Sharing by clients and a full ACL (an admin shares calendars and address books in Version 1.x; clients cannot create shares)
- Scheduling
- Email
- Files (WebDAV file storage; built in Version 1.x, off until an admin switches it on)
- WebDAV-Push (built in Version 1.x, off until an admin switches it on)
- Managed attachments

These will be added later without changing the core request flow above.

## Notes

- The architecture is designed so that sabre/dav remains the source of truth for DAV data.
- Laravel owns identity and application-level settings. sabre's PDO backends share Laravel's connection. SQLite uses WAL and a 5 second busy timeout, and the database file must be on a local filesystem.
- `DavController` runs sabre once per request, inside a write transaction for `PUT`, `DELETE`, `MOVE`, `COPY`, `PROPPATCH`, `MKCOL` and `MKCALENDAR` (`DavWriteLock`), and keeps the request body so it can run again when the database was busy (`BusyDatabase`: SQLite locked, PostgreSQL serialization failure, deadlock or lock timeout). After three retries the answer is 503 with `Retry-After`. See [DAV endpoints](dav-endpoints.md#concurrent-writes).
- `DavServerFactory` is the only place that builds the sabre tree and loads CalDAV, CardDAV, sync, authentication and owner-only `DAVACL`. Nodes that do not implement `IACL` are readable by an authenticated user and not writable, so a lock of a calendar or address-book root cannot block another user's object. Feature flags in `config/nexusdav.php` decide which protocol plugins and roots load. The HTML browser plugin is not loaded. `DavController` serves `/dav/*`.
- All Version 1 features should be implementable without rewriting the layering described here.
