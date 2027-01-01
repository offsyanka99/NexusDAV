# Calendar

A calendar is a CalDAV collection of events (`VEVENT`). People edit events in a calendar client. NexusDAV stores the collection and syncs it. It is not an office suite and it does not replace the client.

The collection URL looks like `/dav/calendars/<username>/<calendar-id>/`. The address uses the collection identifier, not the display name. Most clients only need the server root, `https://<your-domain>/dav/`, and discover the calendar from there.

## What each version includes

**Version 1.** The admin panel can create a calendar collection for a user, and a CalDAV client can create one for its own user (`MKCALENDAR`). A CalDAV client can create, edit, and delete events in it, including recurring events that the client itself knows how to write. Sync uses the collection sync token. There is no sharing, no scheduling, and no email.

**Version 1.x.** An admin can share a calendar with another user on this server, read-only or read-write (released in 0.3.0). The other user's client shows it in their own calendar home, with its events, tasks and notes; clients do not create shares. A sharee's own name, color and order for the calendar stay on their side, and leaving a share removes only that share. WebDAV-Push can notify a subscribed client when the collection changes. Push uses the bitfire draft `draft-bitfire-webdav-push-00` at commit `611abe2e8a0cdd7570cb936844b6588f7145b27d`, until that project publishes a release. The admin panel turns push on or off for the server. Sync reliability improves in this same version line.

**Version 2.** Users on this server can invite each other and check free/busy. That scheduling stays on the server. It does not send email. The user portal can manage that person's own calendars. Import and export of `.ics` files includes events; export (PR 62) and import with skip or replace (PR 63) are built, from a calendar's `...` menu. Search can find events. A holidays calendar (the country is chosen first) is added. The server part of holiday calendars is built (PR 51): a holiday calendar is read only for every client, its owner included, and can be shared read only; users add them in the portal (PR 55), where they also change and refresh them, and the server moves each one forward to three years ahead at every start.

**Version 2.x.** A file over 20 MB is imported by the queue worker, with progress and **Cancel** on the page and the result in a notification (built: PR 83, released in 2.1.1). A file of up to 20 MB is imported while the page waits. An event can have its own color (built: PR 90): the form stores RFC 7986 `COLOR` as `#RRGGBB`, **Use the calendar color** removes it, and the grid, the month and the details paint that color when it is a hex color. The sidebar swatch stays the calendar's color. Outbound email can invite someone who does not have an account here, and can send reminders (released in 2.1.1). Mail goes through an external SMTP server. NexusDAV does not read the reply, so an emailed accept or decline does not update the event. People who have an account still respond through CalDAV. Managed attachments can store files that belong to an event. Trash and restore of a deleted event (built: PR 87): a deleted event, from a client or the portal, waits in the owner's **Trash** (`/calendar/trash`) for **Keep deleted items for** days. A read-only calendar link (built): the owner publishes a calendar at a secret `/ical/<token>.ics` address that any calendar app can subscribe to without an account; events only, without reminders; off until an admin turns on **Calendar links**. A direct import from Radicale, Baïkal or Nextcloud is added. Until the import exists, a connected client can import an `.ics` file. Subscribing to an external calendar by URL is released in 2.5.0; off until an admin turns on **External calendars** ([External calendars](#external-calendars)).

## Who does what

| Action | CalDAV client | Admin panel | User portal |
|---|---|---|---|
| Create, edit and delete the calendar collection | Version 1, for that person's own calendars | Version 1 | Version 2 (built: PR 54), for that person's own calendars |
| See the calendars in a Day, Week, Workweek or Month view | Version 1 | No | Version 2 (built: PR 52), with every occurrence of a recurring event |
| Create, edit and delete events | Version 1 | No | Version 2 (built: PR 53), in calendars the person may change; recurring events since PR 78: this occurrence, this and the following, or all, with a repeat editor |
| Give one event its own color | Version 1, when the client stores `COLOR` | No | Version 2.x (built: PR 90). A hex color on the event, or the calendar color. The sidebar swatch stays the calendar's |
| Move an event to another calendar | Version 1, if the client can | No | Version 2.x (built: PR 77), from **Edit**, between calendars the person may change |
| Drag an event to another time or day, drag its end | Depends on the client | No | Version 2.x: the Day, Week and Workweek views, with the keys too (built: PR 79a); the all-day row and the Month view, to another day (built: PR 79b) |
| Search events | Depends on the client | No | Version 2 (built: PR 53), in the calendars shown |
| Share the calendar with another local user | No. A client shows a calendar shared with that user | Version 1.x | Version 2 (built: PR 54), and leave a calendar shared with that person |
| Add a holiday calendar for a country or region | No. A client shows it read only | No; the Calendars tab marks one | Version 2 (built: PR 55) |
| Add a birthday calendar built from contacts | No. A client shows it read only | No; the Calendars tab marks one | Version 2.x (built: PR 92), from the person's own address books and those shared with them that they choose |
| Invite another user on this server | Version 2 | No | Version 2 |
| Invite someone who has no account | Version 2.x, by email | No | Version 2.x |
| Turn WebDAV-Push on or off | No | Version 1.x | No |
| Restore a deleted event | No (a delete goes to the owner's Trash) | No | Version 2.x (built: PR 87), from **Trash**, for the person's own calendars |
| Publish a read-only link for subscription | No; an app can subscribe to the link | **Calendar links** on or off | Version 2.x (built), from the calendar's `...` menu: create, replace, turn off |
| Subscribe to an external calendar by its URL | No. A client shows the copy read only; a subscription a client stores itself is not fetched | **External calendars** on or off; the Calendars tab marks one | Version 2.x (released in 2.5.0): add, edit, refresh. [External calendars](#external-calendars) |
| Attach files to an event | Depends on the client | No | Version 2.x (released in 2.5.0): from the computer or a copy from Files, kept in the event as `ATTACH` (5 MB per file, 10 MB per event). See the guide's **Attachments** |

Target clients for events are DAVx⁵, Thunderbird, and Apple Calendar. Automated tests with vdirsyncer and the python caldav client pass, and the [client checklist](../testing/client-checklist.md) passed by hand on 0.1.3 and 0.1.4 with DAVx⁵ and Thunderbird, including recurring events with exceptions, offline edits, and a calendar deleted and created again with the same name (fixed in 0.1.4). Apple Calendar has not been tried yet. See [Client compatibility](../guide.md#client-compatibility).

## External calendars

Released in 2.5.0. Off until an admin turns on **External calendars** (Settings → Services, `NEXUSDAV_EXTERNAL_CALENDARS`).

A person adds a calendar that is published somewhere else by giving its address. The address is an `https` or `webcal` URL of an iCalendar feed. NexusDAV fetches that feed and keeps a read-only copy of its events. The portal shows the copy with the person's own calendars. A CalDAV client syncs it as a read-only calendar on this server.

A calendar link is the opposite. It publishes a calendar that already lives here, so another app can subscribe. An external calendar brings a feed in.

The `calendarsubscriptions` table does not meet this requirement. A CalDAV client can store a subscription URL there, and the server returns no events for it.

What a person can do:

- Add one from the portal (**Add external calendar** under **My calendars**), with a URL, a name, a color and how often it is refreshed: every hour, 6 hours (the default), day or week.
- See its events in the portal, read only, and show or hide it like another calendar. It has a globe mark.
- Change its name, its color, its URL and the interval (**Edit details**, which also says how the last refresh went), and ask for a refresh (**Refresh**, at most once a minute).
- Share it with another user on this server, read only.
- Remove it. That deletes the local copy and leaves the remote feed as it is.

What the server does:

- Fetches the feed when the calendar is added (nothing is added when that fails), again on a schedule (the **Refresh external calendars** task, hourly, fetches those whose interval has passed), and when the person refreshes it.
- Updates the local events to match the feed. An event the feed no longer has is removed from the copy. An event changed only in its `DTSTAMP` is left as it is, so clients do not sync it again. Each change syncs and is pushed like any other.
- Keeps the last successful copy when a fetch fails, stores only the reason, and says that the refresh failed. It tries again after the interval, and less often while the feed keeps failing, at least once a day.
- Fetches only `https` addresses (`webcal` and `webcals` mean `https`) that resolve to public addresses, checks each redirect the same way (at most 5), and connects to the address it checked. A private, loopback or reserved address is refused whatever the push setting **Allow private networks** says.
- Refuses a feed over 20 MB, one that is not iCalendar, and one with more than 20,000 events. Sends `If-None-Match` and `If-Modified-Since`, so an unchanged feed costs one short answer.
- Copies only `VEVENT`s with a start, without their alarms, with the time zones they use. Each event is stored at `<sha1 of its UID>.ics`; a recurring event stays one object with its exceptions.
- Stores the URL encrypted with the app key, and never writes it to a log, Diagnostics or the settings file.
- Does not change the remote feed, and does not send mail for these events.
- Refuses every write from a client (403), the owner's too.

Not part of this requirement:

- A feed that asks for a password.
- Writing an edit back to the remote calendar.
- Tasks and notes from the feed. Only events.
- Sharing the external calendar with write access.

## Not in the plan yet

These are not assigned to a version:

- A public page that shows a calendar in the browser (the read-only link is an `.ics` feed for calendar apps)

NexusDAV does not run chat, and it does not edit office documents inside a calendar.
