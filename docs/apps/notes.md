# Notes

A note is a CalDAV `VJOURNAL`. Notes are not a separate server. They live in a CalDAV collection, the same kind of collection as a [calendar](calendar.md). The admin panel creates that collection. A client that understands `VJOURNAL` writes the notes.

Few clients do. Apple Notes and Thunderbird do not use `VJOURNAL`, so notes stored here will not appear in those apps.

## What each version includes

**Version 1.** The admin panel can create a collection that accepts notes, and so can a CalDAV client for its own user. A capable CalDAV client can create, edit, and delete notes. Sync uses the collection sync token. The admin panel does not edit the note.

**Version 1.x.** Sharing and WebDAV-Push follow the collection, as they do for [calendars](calendar.md). There is no separate note-sharing model. Notes in a shared calendar are shared with it (released in 0.3.0).

**Version 2.** Import and export of `.ics` files includes notes. The user portal can edit that person's own notes (built: PR 57): a list of the notes of every calendar that holds them, with a calendar filter and search; create, edit and delete a note with a title, text and an optional date. This is the first NexusDAV screen that edits a note. The admin panel still does not.

**Version 2.x.** No note-specific mail. Trash and restore of a deleted note is added (built: PR 87): a note deleted from a client or the portal waits in the owner's **Trash** (`/notes/trash`) for **Keep deleted items for** days. The **Text** field of a new or edited note gains a markdown toolbar (built: PR 106, released in 2.1.2, in the Version 2.1.x plan): bold, italic, underline, strikethrough, lists, headings, a quote, a line, a checkbox, a link and code (inline or a block), and **Preview**. The stored note stays a `VJOURNAL` whose `DESCRIPTION` is the markdown source; the portal renders it, and a read-only note opens rendered.

## Who does what

| Action | CalDAV client | Admin panel | User portal |
|---|---|---|---|
| Create the collection that holds notes | Version 1, for that person's own collections | Version 1 | Version 2 (built: PR 54, in Calendar), for that person's own collections |
| Create and edit notes | Version 1, only if the client supports `VJOURNAL` | No | Version 2 (built: PR 57), in calendars the person may change; recurring ones since PR 78, for one occurrence, the following ones or all |
| Move a note to another calendar | Depends on the client | No | Version 2.x (built: PR 77), from the edit |
| Show the note | The client, when it supports `VJOURNAL` | No | Version 2 (built: PR 57) |
| Format the note text with markdown | The client shows the stored description, marks included | No | Version 2.x (built: PR 106, released in 2.1.2), a toolbar at the top of the Text field. The description stores the source |
| Attach files to a note | Depends on the client; jtx Board shows them | No | Version 2.x (released in 2.5.0): from the computer or a copy from Files, kept in the note as `ATTACH` |
| Send a note by email | Depends on the client | No | Version 2.x (released in 2.5.0): **Send by email**, the note as an `.ics` attachment, while outbound email is on |

The client that is expected to show notes is DAVx⁵ together with jtx Board. Other clients are best effort. Automated tests with vdirsyncer and the python caldav client pass, and DAVx⁵ with jtx Board passed the [client checklist](../testing/client-checklist.md) by hand on 0.1.3 and 0.1.4. See [Client compatibility](../guide.md#client-compatibility).

## Not in the plan yet

- Sync with Apple Notes or Thunderbird
- A note editor in the admin panel
- Sharing one note with someone who is not already shared on the whole collection
