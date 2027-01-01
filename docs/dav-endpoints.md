# sabre/dav endpoints (Version 1)

Base DAV root: `/dav/`

Most clients only need the root URL. They discover principals and collections themselves. The paths below follow the standard sabre/dav layout.

## Core endpoints

| Purpose | Method(s) | Path | Notes |
|---------|-----------|------|-------|
| DAV root | PROPFIND, OPTIONS | `/dav/` | Entry point for clients |
| Principal and principal home | PROPFIND | `/dav/principals/<username>/` | User principal |
| Calendars home | PROPFIND, MKCALENDAR | `/dav/calendars/<username>/` | Home collection for calendars |
| Calendar collection | PROPFIND, REPORT, GET, PUT, DELETE | `/dav/calendars/<username>/<calendar-id>/` | Holds VEVENT, VTODO, VJOURNAL |
| Address books home | PROPFIND, MKCOL | `/dav/addressbooks/<username>/` | Home collection for address books |
| Address book | PROPFIND, REPORT, GET, PUT, DELETE | `/dav/addressbooks/<username>/<addressbook-id>/` | Holds VCARD |
| Files home | PROPFIND, MKCOL, GET, HEAD, PUT, DELETE, COPY, MOVE, LOCK, UNLOCK, PROPPATCH | `/dav/files/<username>/` | Off until an admin switches Files on; see [Files](#files) below |

## Sync and discovery

| Purpose | Method | Path / Header | Notes |
|---------|--------|---------------|-------|
| Collection sync | REPORT | `sync-collection` | Uses sync-token; see [Sync tokens](#sync-tokens) |
| Calendar query | REPORT | `calendar-query` | Filter events. **507** with `DAV:number-of-matches-within-limits` when more than 10,000 objects of the calendar fit the query's component and time range before the full filter; ask for a shorter range or use `sync-collection`. An `expand` (also in `calendar-multiget`) longer than 10 years is **403** |
| Address book query | REPORT | `addressbook-query` | Filter contacts |
| Current user principal | PROPFIND | `current-user-principal` | Discovery |
| Calendar home set | PROPFIND | `calendar-home-set` | Discovery |
| Address book home set | PROPFIND | `addressbook-home-set` | Discovery |

## Well-known (handled by the application or proxy)

| Path | Redirects to |
|------|--------------|
| `/.well-known/caldav` | `/dav/` |
| `/.well-known/carddav` | `/dav/` |

## Version 1 scope

Included in Version 1:

- Principal and home collections
- CalDAV (VEVENT, VTODO, VJOURNAL)
- CardDAV
- Collection sync (sync-token)
- Basic REPORT queries

Not in Version 1 (later):

- Sharing / ACL
- WebDAV-Push (built in Version 1.x, see [WebDAV-Push](#webdav-push) below)
- Scheduling (free/busy, invitations)
- Managed attachments
- Files (WebDAV file storage; it arrived in Version 1.x, see [Files](#files) below)

## Notes

- Creating a user creates that user's calendar home and address book home, and a default calendar and address book inside them (`default`). There is no separate home row. The admin panel can add, edit, and delete further collections.
- A client can create collections in its own homes (`MKCALENDAR` on the calendar home, extended `MKCOL` on the address book home) and delete them. A new calendar offers the components that are switched on; a requested `supported-calendar-component-set` is reduced to those, and refused (403) when none is left.
- Discovery PROPFIND on `/dav/` returns `current-user-principal`. PROPFIND on that principal returns `calendar-home-set` and `addressbook-home-set` for the signed-in user only.
- `sync-collection` works on the homes and on each collection inside them.
- `supported-calendar-component-set` on a calendar is `VEVENT` when CalDAV is on, plus `VTODO` when tasks are on and `VJOURNAL` when notes are on.
- Collection identifiers (`<calendar-id>`, `<addressbook-id>`) are URI tokens, not display names.
- Another user's principal, homes and collections answer **404**, exactly like a username that does not exist, so a signed-in user cannot find out which usernames exist. A write into them fails the same way (404, or 409 when the parent is missing).
- **Service switches** (admin panel Settings page): with CalDAV off, every path under `/dav/calendars/` answers 403 "CalDAV is turned off on this server.", and the principal no longer offers `calendar-home-set`. CardDAV off does the same for `/dav/addressbooks/`. With Tasks or Notes off, `supported-calendar-component-set` leaves out `VTODO` or `VJOURNAL`, so a PUT of that component is refused (403) while existing items stay readable and deletable.
- **App password scopes:** an app password opens calendars, contacts and files, or only those chosen when it was created. A request under `/dav/calendars/`, `/dav/addressbooks/` or `/dav/files/` outside them answers **403** "This app password cannot access calendars." (or contacts, or files); a `COPY` or `MOVE` is checked on its `Destination` too. The answer depends only on that first path segment, so another user's path gets the same 403. `/dav/`, `/dav/principals/` and `/dav/push/` are open to every scope, and any other path under `/dav/` answers sabre's 404 for every password. The principal leaves out `calendar-home-set` without calendars and `addressbook-home-set` without contacts, and a `PROPFIND` of `/dav/` does not list a root the password cannot open. A switched-off service still answers with its own 403 first. A push registration is a `POST` to the collection, so it is refused the same way.
- **Read-only app passwords:** an app password created with **Read only** may send `GET`, `HEAD`, `OPTIONS`, `PROPFIND`, `REPORT` and `POST` (a push registration), and `DELETE` of a push registration (`/dav/push/<id>`). Every other method (`PUT`, `DELETE`, `PROPPATCH`, `MKCOL`, `MKCALENDAR`, `COPY`, `MOVE`, `LOCK`, `UNLOCK`) answers **403** "This app password can only read.", after the scope and service checks. The privileges a client sees are unchanged, so it finds out at its first write.
- **Agent tokens** (for [`/mcp`](#ai-agent-endpoint-mcp)) are refused on `/dav/` with the usual **401**, and Diagnostics records the reason `agent token used`.
- A new calendar gets a `calendar-timezone` for its owner's time zone, or the server time zone from Configuration when the owner has none.
- Client values are checked against the column sizes on both databases: collection and resource names and UIDs at most 200 characters, display names at most 255, `calendar-color` at most 10, `calendar-order` a 32-bit integer, and dead property names at most 255. MKCALENDAR, MKCOL and PUT answer 400 when a value is too long. PROPPATCH answers 207 with 403 for that property and 424 for the others, and changes nothing.
- A request body is limited to PHP's `post_max_size` (128 MB in the image), except a `PUT` into a file home, which has Maximum upload size instead. Over it the answer is **413**, also for a chunked body without `Content-Length`, and before the password is checked. Whether a `PUT` is a file upload is decided after dot segments are resolved: `/dav/files/../calendars/...` is a calendar write.
- Clients should prefer discovery over hard-coded paths.
- All DAV methods required by the protocols must be passed through by the reverse proxy (`PROPFIND`, `REPORT`, `MKCALENDAR`, `MKCOL`, `PUT`, `DELETE`, `MOVE`, `COPY`, etc.). Tested configurations for nginx, Caddy and Traefik are in [docs/proxy](proxy/).
- Every answer carries an `X-Request-Id` header. The same ID is on the request's log lines and on its Diagnostics row.

## Sync tokens

A calendar or address book token is `http://sabre.io/ns/sync/<collection id>-<change number>`, and `getctag` has the same value. The id is the database id of the collection, which is never reused (a restore from a backup keeps new ids above the highest used before it), so a collection that is deleted and created again with the same URI has a different token and ctag even when the change numbers match. Added in PR 14 of the Version 1.x plan.

`sync-collection` answers **403** with `DAV:valid-sync-token` when the token:

- belongs to another collection, for example one deleted and created again with the same URI;
- is ahead of the collection's current change number;
- is older than the change history the collection still keeps (`NEXUSDAV_SYNC_HISTORY_DAYS`, default 90 days);
- was issued before a restore from a backup: the restore moves every collection's change number 100,000 past the highest one before and after it and drops the history below, so a device that synced after the archive was made cannot be taken for one that is up to date;
- is malformed, or has a prefix other than `http://sabre.io/ns/sync/`.

The client then syncs the collection from the start (an empty `sync-token`), as RFC 6578 describes. A token issued by 0.1.3 or earlier is the bare change number. It is accepted while it is not ahead, and the reply carries a token in the new form.

A home's token is a snapshot of its children and their tokens (`home-1.` and base64 JSON). A child that was created again under the same name is reported as changed, so the client goes on to sync it and gets the 403 above.

## Shared calendars

An admin shares a calendar in the panel. The sharee's client finds it in their own calendar home, under a name of its own, usually the owner's calendar name (`default-<owner>` when the sharee already has that name).

- **Read only:** the sharee reads events, tasks and notes. A `PUT`, `DELETE` or `MOVE` of an item is **403**. `current-user-privilege-set` holds `read` and `write-properties`, so DAVx5 and Thunderbird show the calendar as read-only.
- **Read and write:** the sharee creates, changes and deletes items in the owner's calendar. The owner and every other sharee see the change.
- `DAV:owner` is the sharee's own principal; the owner's principal still answers 404 to them.
- The sharee's display name, color and order are their own. Changing them does not change the owner's calendar or its sync token.
- The sync token is the owner's calendar token. On a share, a bare change number from an older token form is refused with 403 `valid-sync-token`.
- `DELETE` of the shared calendar by the sharee removes only their share. The owner's calendar stays.
- Clients cannot share: no sharing plugin is loaded, a sharing `POST` (`share-resource`, CalendarServer `share` or `invite-reply`) is **403**, and no property lists other sharees.
- With **Sharing** off (`NEXUSDAV_SHARING=false`) shared calendars are not listed and their paths answer 404. The shares are kept.

## Items moved in the user portal

The portal moves an event, a task (with its subtasks) or a note to another calendar the user may write (PR 77 of the Version 2.x.x plan). A client sees what it would see if another client had moved it: a delete in the source calendar and a create in the target, with the same `UID`, in one transaction that holds both calendars' locks. Both sync tokens move and both calendars push. The item keeps its name unless the target already has it; then it gets a new one. A move is refused, and nothing changes, when either calendar is read-only or a holiday calendar, the target has an item with the same `UID` or does not take the kind of item, the item changed since it was opened, or a client holds a `LOCK` on the item or on either calendar.

## Deleted items and the trash

A `DELETE` of one event, task, note or contact (PR 87 of the Version 2.x.x plan) answers and syncs exactly as before: 204, the item is gone, the sync token moves, the change shows up as a removal in `sync-collection`, and push is sent. In the same transaction, before the item goes, a copy of it is written to `deleted_objects` for the owner of the calendar or address book, whoever sent the `DELETE` (the owner, a sharee with write access, or the portal). The owner can restore it from the portal's **Trash** until **Keep deleted items for** days pass. A restore is a new create through the backend: a new ETag, the same `UID`, under the old name unless it is taken, one push.

No copy is kept for a `MOVE`, a `DELETE` of a whole calendar or address book (its trash rows go with it), or the server's own rewrites of holiday and birthday calendars. A read-only share and a holiday or birthday calendar still refuse a `DELETE` (403), so they leave nothing in the trash.

## Calendar links (ICS subscriptions)

`GET /ical/<token>.ics` (outside `/dav/`, no sign-in) returns the events of one calendar, read only, for a calendar app that subscribes to a URL. Its owner creates the link in the portal while **Calendar links** is on (Settings, off by default, `NEXUSDAV_CALENDAR_LINKS`). The token is 48 random characters.

| Case | Answer |
|---|---|
| Link exists, owner active and still the owner, Calendar links on | **200** `text/calendar; charset=utf-8`, `Content-Disposition: inline; filename="calendar.ics"`, `ETag`, `Cache-Control: private, max-age=300`, `X-Robots-Tag: noindex, nofollow`, `Referrer-Policy: no-referrer`, `X-Content-Type-Options: nosniff` |
| `If-None-Match` with the current `ETag` | **304** |
| Unknown or replaced token, link turned off, Calendar links or CalDAV off, owner deactivated, calendar deleted | **404**, and the miss counts against the client address like a failed sign-in |
| Too many misses from one address | **429** with `Retry-After` |

- The body is one `VCALENDAR` with `NAME`, `X-WR-CALNAME`, `REFRESH-INTERVAL` and `X-PUBLISHED-TTL` of one hour, each `VTIMEZONE` once, and every `VEVENT` (with its overrides) as stored, without `VALARM`. Tasks and notes are left out. It is streamed, so a large calendar does not build in memory.
- The `ETag` changes with the calendar's sync token, its name and the link, so a poll without a change gets 304.
- The request log carries the path with the token replaced, never the token itself. Only the token's hash is used to look it up.

## AI agent endpoint (MCP)

`POST /mcp` (outside `/dav/`, no session) is the Model Context Protocol endpoint for AI assistants, over Streamable HTTP without streams: every `POST` carries one JSON-RPC 2.0 message and gets one `application/json` answer (202 with no body for a notification). There are no MCP sessions and no server-sent events. Protocol versions `2025-06-18`, `2025-03-26` and `2024-11-05`; `initialize` answers with the client's version when it is one of them. Methods: `initialize`, `ping`, `tools/list`, `tools/call`.

| Case | Answer |
|---|---|
| **AI agents** off (`NEXUSDAV_AI_AGENTS`, off by default) | **404**, whatever the request |
| An `Origin` header whose scheme and host are not `APP_URL`'s | **403** |
| `GET` or `DELETE` | **405** with `Allow: POST` |
| No `Authorization: Bearer <agent token>`, a wrong, revoked or expired token, an app password, or a deactivated user | **401** with `WWW-Authenticate: Bearer realm="NexusDAV"`, counted like a failed sign-in (Diagnostics source **AI agent**) |
| Too many failures from the address or for the token | **429** with `Retry-After` |
| An `MCP-Protocol-Version` header with an unknown version | **400** |
| A signed-in request | **200** with the JSON-RPC answer; a tool's own failure is a result with `isError: true` |

- `tools/list` and `tools/call` offer only the tools the token's scopes (calendars, contacts, files), its access (a read-only token gets no tool that writes) and the service switches allow; any other tool is "Unknown tool".
- A tool reads and writes through the portal's services, as the token's user: their own collections and those shared with them, with the share's access. Every write is a backend write under the collection's lock, so sync tokens, ETags, WebDAV-Push and the Trash behave as for a portal change.
- The request log has the path `/mcp` and the username; a tool call adds a line with the tool's name at **Portal log level**. Arguments and results are never logged.

## Holiday calendars

A holiday calendar is a calendar in its owner's home whose events the server makes from a country's or a region's holidays (see [data-model.md](data-model.md#holiday_calendars)). It offers `VEVENT` only. Each holiday is an all-day event with `TRANSP:TRANSPARENT`, so it does not count as busy. Users add them in the user portal (**Calendar → Add holiday calendar**); the web container extends them to three years ahead at every start (`nexusdav:holidays-refresh`).

- **Read only for every client, the owner too.** A `PUT` or `DELETE` of an event, a `PROPPATCH` of an event, a `MOVE` into or out of the calendar and a `COPY` into it are **403**. `current-user-privilege-set` holds `read` and `write-properties` on the calendar and `read` on its events, so DAVx5 and Thunderbird show it as read-only. A `COPY` of a holiday out into another calendar works: it only reads the holiday.
- The owner can rename it, change its colour and order (`PROPPATCH` of the calendar), and delete it; its holiday settings go with it.
- It can be shared read only. A read-and-write share is refused.
- When the server makes the events again (a new language, region or holiday data), only the events that differ are written, so `sync-collection` reports only them and a refresh without a difference leaves the sync token as it was.

## Birthday calendars

A birthday calendar (PR 92 of the Version 2.x.x plan) is a calendar in its owner's home whose events the server makes from the birthdays (`BDAY`) of the contacts in the address books its owner chose (see [data-model.md](data-model.md#birthday_calendars)). It behaves like a holiday calendar:

- **Read only for every client, the owner too.** A `PUT` or `DELETE` of an event, a `PROPPATCH` of an event, a `MOVE` into or out of it and a `COPY` into it are **403**; `current-user-privilege-set` holds `read` and `write-properties` on the calendar and `read` on its events. It offers `VEVENT` only.
- The owner can rename it, recolour it and delete it; it can be shared read only, and a read-and-write share is refused.
- Each event is all day (`VALUE=DATE`), yearly, `TRANSP:TRANSPARENT`, with the UID `birthday-<address book id>-<contact UID>@nexusdav`, so renaming a card's URI keeps the event. A refresh writes only the events that differ, through the calendar backend under the calendar's lock: `sync-collection` reports only those, a refresh without a difference leaves the sync token as it was, and subscribers get one push per refresh.
- A contact write (`PUT` or `DELETE` of a card, from a client or the portal) and the deletion of an address book queue one refresh of each birthday calendar that reads that book. The card write itself is unchanged.

## External calendars

An external calendar is a calendar in its owner's home whose events the server copies from an iCalendar feed at an `https` address, while **External calendars** is on (see [data-model.md](data-model.md#external_calendars) and [External calendars](apps/calendar.md#external-calendars)). It behaves like a birthday calendar:

- **Read only for every client, the owner too.** A `PUT` or `DELETE` of an event, a `PROPPATCH` of an event, a `MOVE` into or out of it and a `COPY` into it are **403**; `current-user-privilege-set` holds `read` and `write-properties` on the calendar and `read` on its events. It offers `VEVENT` only.
- The owner can rename it, recolour it and delete it; it can be shared read only, and a read-and-write share is refused.
- Each event of the feed (one `UID` with its exceptions) is one object named by the SHA-1 of the `UID`, as the feed wrote it, without its `VALARM`s and with the `VTIMEZONE`s it uses. A refresh writes only the events that differ, ignoring a change of `DTSTAMP` alone, through the calendar backend under the calendar's lock: `sync-collection` reports only those, a refresh without a difference leaves the sync token as it was, and subscribers get one push per refresh.
- Turning **External calendars** off stops the refreshes; the calendar and its events stay readable.

## Shared address books

An admin shares an address book in the panel. The sharee's client finds it in their own address book home, under a name of its own, usually the owner's (`default-<owner>` when the sharee already has that name), and named "<name> (<owner's display name>)".

- **Read only:** the sharee reads contacts with `PROPFIND`, `GET`, `addressbook-query`, `addressbook-multiget` and `sync-collection`. A `PUT`, `DELETE`, `MOVE`, `LOCK` or `PROPPATCH` of a contact is **403**. `current-user-privilege-set` holds `read` and `write-properties` on the address book (for the sharee's own name), so DAVx5 and Thunderbird show it as read-only.
- **Read and write:** the sharee creates, changes and deletes contacts in the owner's address book. The owner and every other sharee see the change, because the contacts and the sync token are the owner's.
- `DAV:owner` is the sharee's own principal; the owner's principal still answers 404 to them. Another user's path to the shared address book answers 404.
- The sync token and the ctag are the owner's address book token, so an owner change reaches the sharee as one incremental change. A bare change number from an older token form is refused with 403 `valid-sync-token`.
- The sharee's address book home lists the share and its sync token follows it: a new share is reported as added, and a removed one as deleted.
- The sharee's display name and description are their own. Changing them does not change the owner's address book or its sync token. Another device of the sharee sees the new name on its next `PROPFIND`, not through a sync.
- `DELETE` of the shared address book by the sharee removes only their share. The owner's address book and contacts stay. DAVx5 and Thunderbird never send it (see the guide's clients section), so a client user stops a share on the device and an admin removes it in the panel.
- Clients cannot share: a sharing `POST` is **403** (same as for calendars).
- With **Sharing** off (`NEXUSDAV_SHARING=false`) shared address books are not listed and their paths answer 404; with **CardDAV** off the whole address book tree is refused. The shares are kept.

## Files

Ordinary WebDAV at `/dav/files/<username>/` (0.4.0). It is off until an admin switches it on in **Settings → Files**.

| Request | Answer |
|---|---|
| Any request, Files off | **403** "Files is turned off on this server." The files are kept |
| Any request with an app password without files | **403** "This app password cannot access files.", for any user's home |
| Any request into another user's home | **404**, as for a username that does not exist. A new name there fails like a name under a missing user (404 or 409). This is decided right after sign-in, before lock tokens are checked |
| `GET`, `HEAD` | The file; `Range` is supported (206, or 416 when the range is past the end). `ETag` and `Last-Modified` come from the file |
| `PUT` | 201 or 204; `If-Match` and `If-None-Match` are honoured (412). A new file takes its name in one step (PR 123): when another request creates that name while the body is written, a `PUT` with `If-None-Match: *` answers **412** and leaves the other file; a `PUT` without it replaces the other file, which goes to the Trash; a folder made there meanwhile is 403. The body is written to a temporary file and renamed into place. **413** when it is over Maximum upload size (checked from `Content-Length`, and by a byte count for a chunked upload); **400** when it ends before its `Content-Length`; **507** when the disk or a quota is full, when the write would go over the user's storage quota (set on the user form; a smaller replace is allowed; the user's Trash is in the quota, and its oldest entries are deleted for good first when that makes room), or when the write would leave less free space than **Keep this much free space** (Settings → Files, 1024 MB by default; checked before the body is written when `Content-Length` gives its size, and again once it is written); **507** with `Retry-After: 60` when the user has a quota, their files have never been counted and the count did not finish within 10 seconds (the worker goes on). A failed upload leaves nothing and keeps the old file |
| `MKCOL` | 201; 405 when the name exists, also when another request takes it while the folder is made; 409 when the parent is missing |
| `PROPFIND` | Depth 0 and 1. Depth `infinity` is answered as depth 1. A folder reports `quota-used-bytes` and `quota-available-bytes`: for a user with a storage quota, the use of their files and their Trash and what is left of the quota (never more than the volume's free space); otherwise those of the whole volume |
| `COPY`, `MOVE` | Files and folder trees inside the home, with `Overwrite` (412 when it is `F` and the name exists, also when another request takes the name while the entry is moved or copied; a move never replaces it) and `Depth`. A rename is a `MOVE`. A folder into itself is 409. Into another home is 409, into another root (`/dav/calendars/`, `/dav/addressbooks/`) is 403. A copy is not an upload and has no size limit, but a `COPY` over the user's storage quota is **507**. A folder `COPY` that fails part way (a full quota, say) leaves no partial copy: the folder it made is deleted outright, not to the trash. A move releases the source's locks and moves its properties |
| `LOCK`, `UNLOCK` | Shared and exclusive, depth 0 and `infinity`. A write without the lock token is **423**; a `LOCK` of a new name creates an empty file |
| `PROPPATCH` | Dead properties, kept in `propertystorage`; they follow a copy or a move and go with a delete |
| `DELETE` | A file, or a folder with everything in it. The file or folder is moved to the owner's trash (`.meta/<username>/trash/`, beside the homes, never listed or reachable over WebDAV), where the user portal restores it, and removed for good after **Keep deleted items for** days (default 30); the response, the sync of other clients and the push are as for a final delete, and its dead properties are kept with it. The destination of a `MOVE` or `COPY` with `Overwrite: T` goes to the trash the same way. A link on disk is removed, never followed. The home itself cannot be deleted (403) |
| A path with `..` (also as `%2e%2e` or an encoded slash), or a NUL byte | **403**. A path that resolves outside `/dav/` is 404 |

- A name has at most 255 bytes, valid UTF-8 and no control characters (**400** otherwise), and is stored in Unicode NFC. A name that is not NFC, or breaks these rules, is not listed when it was put on the disk by something else.
- A symbolic link, a device, a socket or a pipe on the disk is never listed or opened, and a write onto one is refused (**403**).
- The `ACL` method is refused, and there are no sync tokens and no `REPORT` on the file home.
- A write to a file home is not run again after a busy database; it answers **503** with `Retry-After`.
- While the files volume is not available (not mounted, or it holds the files of another server: its `.nexusdav-files` does not match `files-volume.id` in the data folder), every request under `/dav/files/<user>/` answers **503** with `Retry-After: 60`. Calendars and address books are not affected.
- Uploads in progress are in `/data/files/.uploads/`, outside every home. A leftover older than a day is removed by the next upload.

## WebDAV-Push

The bitfire draft (`draft-bitfire-webdav-push-00`, commit `611abe2`), 0.5.0. It is off until an admin switches it on in **Settings → WebDAV-Push**; the queue worker sends the messages.

**Discovery.** With push on, `OPTIONS` lists `webdav-push` in the `DAV` header, and a `PROPFIND` for these properties (namespace `https://bitfire.at/webdav-push`) answers on push-capable collections:

| Collection | `topic` | `supported-triggers` |
|---|---|---|
| A calendar or an address book (owned or shared) | One per collection; the owner and every sharee see the same | `content-update` depth 1, `property-update` depth 0 |
| The calendar home, the address book home | One per home | `content-update` depth 1 (a collection added, removed or renamed) |
| A file folder, with **Include Files in push** on | One per folder path | `content-update` depth 1 |
| The file home, with **Include Files in push** on | One per home | `content-update` depth `infinity` |

`transports` holds `web-push` with the server's `vapid-public-key` (`type="p256ecdsa"`), the same everywhere. Principals, events, cards and files have none of these properties.

**Registration.** A `POST` of a `push-register` body (`Content-Type: application/xml`) to the collection:

| Case | Answer |
|---|---|
| New registration | **201**, `Location: <APP_URL>/dav/push/<id>`, `Expires` (the requested time, at most 7 days and at least 1 hour ahead; 3 days when none was asked for) |
| The same push resource on the same collection again | **204**, the same `Location`, a new `Expires`; the row is updated |
| Push off, a collection that offers no push, or over **Push subscriptions per user** | **403** with `push-not-available` |
| Not an `https` push resource (plain http only with **Allow private networks**), a `content-encoding` other than `aes128gcm`, a key that is not an uncompressed P-256 point, or an auth secret that is not 16 bytes | **403** with `invalid-subscription` |
| No supported trigger left (a depth above the supported one is lowered) | **403** with `no-trigger-supported` (the grammar's name) |
| Another user's collection | **404** |

**Removal.** `DELETE /dav/push/<id>` by the user who registered: **204**. Unknown, expired or another user's id: **404**. Every other method on `/dav/push/` is **405** (`Allow: DELETE`).

**Push-Dont-Notify.** On a write, `*` sends no message for it; quoted registration URLs skip those registrations of the signed-in user. Other users' URLs are ignored.

**Messages.** About five seconds after a change (changes within those seconds are merged), each matching subscription gets a `POST` to its push resource: `Content-Encoding: aes128gcm`, `TTL: 86400`, `Urgency: normal`, `Topic`, and a VAPID `Authorization` with subject `APP_URL`. The body is a `push-message` with the topic, a `content-update` with the collection's current `sync-token`, and a `property-update` when a property changed, each only when the subscription asked for it. A deleted collection sends a last `content-update`.

## Concurrent writes

`PUT`, `DELETE`, `MOVE`, `COPY`, `PROPPATCH`, `MKCOL` and `MKCALENDAR` on a calendar or address book run in one database transaction, and writes to the same collection wait for each other, also when one comes through the owner's path and the other through a sharee's (the lock is the calendar or address book itself) (SQLite: the database write lock; PostgreSQL: a lock per collection). `If-Match` and `If-None-Match` are checked inside that transaction:

- Two clients sending the same `If-Match`: the first one wins, the second gets **412 Precondition Failed** and should fetch the item again. The client does not tell the user; it shows the winning version after its next sync.
- Two creates of the same new item with `If-None-Match: *`: the second gets **412**. Without the header the second replaces the first, as `PUT` normally does.
- The `ETag` returned by `PUT` is the one a later `GET` returns. When the server changes the data (for example it adds a missing `UID` to a vCard), `PUT` returns no `ETag`, and the client fetches the stored version (RFC 4791, 5.3.4).
- A writer waits at most 5 seconds for the lock. If the database is still busy, the server runs the request again, up to three more times after a short random wait. A write that is still refused, and any read that finds the database busy, is answered **503 Service Unavailable** with `Retry-After: 5`; nothing was saved, and the client sends it again later. The 503 is listed on Diagnostics and logged with the request ID. A 500 never shows the exception text, only "Internal server error." and the request ID.
