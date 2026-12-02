# User portal testing (2.0.0)

Hand checks for the user portal, one section per app, added by each PR from PR 52 on. The full pass runs before 2.0.0 on a PostgreSQL server and a SQLite server, in the browser, in English and then Russian, in the light and the dark theme. The automated tests cover the same rules; these steps check what a user sees.

## Setup

- **User portal** on (Settings → User portal). Two users with a password, `ada` and `bob`, each with DAVx⁵ or Thunderbird signed in with an app password.
- On `ada`'s phone: a few single events this week, a weekly event, an all-day event of three days, and an event with a reminder and an attendee.
- `bob` shares his calendar with `ada` read only (admin panel → Users → bob → Calendars → Share).
- A third user, `cleo`, with a password, and a disabled user `dora`.
- A holiday calendar for `ada`, made in step H1 (or earlier from the console).

## Calendar: view (PR 52)

| ID | Do | Pass |
|---|---|---|
| C1 | As `ada`, open **Calendar** | The sidebar has **New event**, a month calendar, **My calendars** (her calendar and **Holidays** with a sparkle mark) and **Shared with me** (bob's calendar with a lock). The week view shows her events in her calendar's color and bob's in his |
| C2 | **Day**, **Week**, **Workweek**, **Month**; back, forward and **Today** in each | The period title follows; Workweek shows Monday to Friday; Month shows whole weeks; today is marked |
| C3 | Untick bob's calendar, reload the page | His events are gone and stay gone after the reload; the view and the day shown are kept too |
| C4 | Account → **Show week numbers** on, back to Calendar | Week numbers in the month calendar, the Month view and the time grid ("Week 49") |
| C5 | Configuration: **Week starts on** Sunday, **Time format** 12-hour | Weeks start on Sunday everywhere; times read "9:00 AM" |
| C6 | Account → time zone far from the server's | Events move to the new local times, as on the phone in that zone |
| C7 | The weekly event in Month view | Every occurrence is shown; clicking one shows that date and "Recurring: edit in a calendar app.", with no Edit or Delete |
| C8 | A holiday in December | In the holiday calendar's color; its details say "Holiday calendar: read only" and offer no Edit or Delete |
| C9 | Keyboard only: Tab through the sidebar, the view buttons and the events, Enter on an event | Every control can be reached and opened; the focus is visible |
| C10 | Settings → CalDAV off | Calendar is gone from the navigation and `/calendar` answers 404 |

## Calendar: events (PR 53)

| ID | Do | Pass |
|---|---|---|
| E1 | **New event**: a title, tomorrow 10:00 to 11:00, a location and a description, **Create** | "Event created"; the event is in the grid; the phone shows it after a sync with the same time |
| E2 | **New event** with **All day**, from Friday to Sunday | One bar across the three days in the all-day row; the phone shows Friday to Sunday |
| E3 | Open E1, **Edit**: another title and time, **Save** | "Event saved"; the phone shows the change after a sync |
| E4 | Edit the event with the reminder and the attendee in the portal | After a sync the phone still has the reminder and the attendee |
| E5 | Open E1 in the portal's **Edit**, change it on the phone and sync, then **Save** in the portal | "This item was changed on another device. Reload to see the new version." with **Reload**; nothing is overwritten |
| E6 | Open E1, **Delete**, confirm | "Event deleted"; gone from the phone after a sync |
| E7 | An event of bob's shared calendar | Details without Edit or Delete; bob's calendar is not offered under **Calendar** in **New event** |
| E8 | Search "dentist" (an event of hers), then a word only in bob's calendar while it is unticked | The first finds her event and opens it at its date; the second finds nothing |
| E9 | Dashboard | **Upcoming events** lists the next events of the calendars shown, in her time zone |

## Calendar: calendars and sharing (PR 54)

| ID | Do | Pass |
|---|---|---|
| K1 | **New calendar**: "Work", a color, tasks on | "Calendar created"; it is under My calendars; the phone finds it at `/dav/calendars/ada/work/` and offers tasks in it |
| K2 | **New calendar** "Work" again, then "Работа" | Addresses `work-2` and `rabota` |
| K3 | Work's `...` → **Edit details**: another name and color, tasks off | The sidebar and the phone show the new name and color |
| K4 | Work's `...` → **Share**: type "c" | Nothing offered until a second letter; "cl" offers Cleo, never Ada; typing "do" offers nobody (Dora is disabled) |
| K5 | Share Work with Cleo, read and write; change her to read only; remove her | Each change has its message; Cleo's phone shows the calendar, then read only, then not at all |
| K6 | As Cleo, while Work is shared with her: `...` → **Name and color**; then **Leave** | Her name and color change only for her; after Leave the calendar is gone from her portal and phone, and Ada still has it |
| K7 | Work's `...` → **Delete** | The confirmation names how many events, tasks and notes go and how many people lose it; after Delete it is gone from every device |
| K8 | Settings → Sharing off | **Share** and **Shared with me** are gone; on again, they are back with the shares |

## Calendar: holiday calendars (PR 55)

| ID | Do | Pass |
|---|---|---|
| H1 | **Add holiday calendar**: Canada | Region appears; the name reads "Holidays: Canada", the language English; Official holiday is on |
| H2 | Region Quebec | The name follows and the language becomes French; choose Russian, then another region: Russian stays |
| H3 | **Create** with Ontario, English | "Created with N holidays"; the sparkle mark; the phone shows it read only, and a change there is refused |
| H4 | `...` → **Edit details**: region Quebec | "Calendar saved" with "N added, M changed, K removed"; the phone follows after a sync |
| H5 | `...` → **Refresh** | "Nothing changed." |
| H6 | `...` → **Share** | Access offers **Read only** only |
| H7 | Admin panel → Users → Ada → Calendars | The holiday calendar reads "Holidays: Canada (Quebec)" under its name; its Share offers read only |
| H8 | Restart the web container; `docker compose logs app` | A line "Holiday calendars: 0 refreshed, 1 up to date, 0 failed." |
| H9 | `...` → **Delete** | Gone from the portal and the phone |

## Tasks (PR 56)

| ID | Do | Pass |
|---|---|---|
| T1 | On `ada`'s phone (jtx Board): a task "Move house" due next week with a subtask "Pack books"; a task due yesterday; a completed task; a weekly recurring task | After a sync, **Tasks** lists them with "Pack books" indented under "Move house"; yesterday's task has its date in red; the completed one is hidden |
| T2 | **Show completed** on; **List**: another calendar | The completed task appears with **Completed**; only that calendar's tasks are listed |
| T3 | **New task**: a title, **Due at a time** tomorrow 09:00, a description, **Create** | "Task created"; the phone shows it with the same due time |
| T4 | On "Move house", **Add subtask** "Label boxes" | It is indented under "Move house"; jtx Board shows it as a subtask of "Move house" |
| T5 | **Mark complete** on "Label boxes", then **Reopen** | "Task completed", then "Task reopened"; the phone follows each time |
| T6 | **Edit** "Move house": another title and a date without a time | "Task saved"; the phone shows the new title and an all-day due date |
| T7 | **Delete** "Move house" | The confirmation says it has 2 subtasks; after Delete all three are gone from the phone |
| T8 | The recurring task | No Edit, Mark complete or Delete; **Add subtask** works |
| T9 | A task in bob's read-only shared calendar | Listed, with no actions; that calendar is not offered under **List** in **New task** |
| T10 | Account → time zone twelve hours ahead | Tasks due today at an hour already past there turn red |
| T11 | Dashboard | **Overdue tasks** lists the overdue open tasks, oldest first |
| T12 | Settings → Tasks off | Tasks is gone from the navigation and `/tasks` answers 404 |

## Notes (PR 57)

| ID | Do | Pass |
|---|---|---|
| N1 | On `ada`'s phone (jtx Board): a note "Ideas" (no date), a journal entry dated yesterday with an attachment and a category, and a weekly recurring journal entry | After a sync, **Notes** lists them, dated ones newest first and "Ideas" last |
| N2 | **New note**: a title, two lines of text, no date, **Create** | "Note created"; jtx Board shows it under Notes with both lines |
| N3 | **New note** with today's date | jtx Board shows it under Journals on that day |
| N4 | Click the journal entry, change the text and the date, **Save** | "Note saved"; the phone shows the new text and day, and still has the attachment and the category |
| N5 | Open the note in **Edit**, change it on the phone and sync, then **Save** in the portal | "This item was changed on another device." with **Reload** |
| N6 | The recurring entry, and a note in bob's read-only shared calendar | Each opens read only, with no Edit or Delete |
| N7 | Search a word from a note's text; **Calendar** filter on bob's calendar | The note is found; only bob's notes are listed |
| N8 | **Delete** "Ideas" | "Note deleted"; gone from the phone after a sync |
| N9 | Settings → Notes off | Notes is gone from the navigation and `/notes` answers 404 |

## Contacts: address books (PR 58)

| ID | Do | Pass |
|---|---|---|
| A1 | As `ada`, open **Contacts** (bob shares his address book with her read only) | **My address books** has hers, **Shared with me** has bob's with a lock |
| A2 | **New address book**: "Work", a description | "Address book created"; the phone finds it at `/dav/addressbooks/ada/work/` |
| A3 | **New address book** "Work" again, then "Работа" | Addresses `work-2` and `rabota` |
| A4 | Work's `...` → **Edit details**: another name | The sidebar and the phone show the new name |
| A5 | Work's `...` → **Share** with Cleo, read and write; change her to read only; remove her | Each change has its message; Cleo's phone shows the address book, then read only, then not at all |
| A6 | Bob's `...` → **Rename** to "Bob family"; then **Leave** | Only Ada sees "Bob family"; after Leave it is gone from her portal and phone, and bob still has it |
| A7 | Untick an address book, reload | It stays unticked |
| A8 | Work's `...` → **Delete** | The confirmation names how many contacts go and how many people lose it; after Delete it is gone from every device |
| A9 | Settings → Sharing off; then CardDAV off | **Share** and **Shared with me** are gone; with CardDAV off, Contacts is gone and `/contacts` answers 404 |

## Contacts (PR 59)

| ID | Do | Pass |
|---|---|---|
| P1 | On `ada`'s phone: a few contacts, one with a photo, two emails, a phone with a custom label and a birthday; in Thunderbird one contact (vCard 4.0) with a photo | After a sync, **Contacts** lists them by family name with organisation, email and phone |
| P2 | Click the contact with the photo | The details show the photo, every email, phone and address with its type, the birthday and the note |
| P3 | Search a family name, part of an email, and a phone number typed without spaces | Each finds the contact |
| P4 | **New contact**: first and last name, a work email, a mobile phone, a home address, a birthday | "Contact created"; the phone shows every field |
| P5 | Edit the phone's contact: another job title only, **Save** | The phone still shows the photo, the custom label and the birthday |
| P6 | Edit the Thunderbird contact: add a phone | Thunderbird shows the new phone and still the photo |
| P7 | Open a contact in **Edit**, change it on the phone and sync, then **Save** in the portal | "This item was changed on another device." with **Reload**; nothing is overwritten |
| P8 | A contact in bob's read-only shared address book | Details only, no Edit or Delete; bob's address book is not offered in **New contact** |
| P9 | Untick an address book | Its contacts leave the list and stay hidden after a reload |
| P10 | **Delete** a contact | The confirmation asks first; gone from the phone after a sync |

## Files (PR 60)

Setup: Files on (Settings), and `ada`'s WebDAV client (for example a file manager or Cyberduck) on `/dav/files/ada/`.

| ID | Do | Pass |
|---|---|---|
| F1 | Open **Files** | The sidebar has Upload, New folder, the folder tree and Storage with a size and "Counted ..."; the list shows the client's files, folders first |
| F2 | **New folder** "Photos", then click its name | "Folder created"; the breadcrumb reads Files > Photos; the client shows the folder |
| F3 | **Upload** two files into Photos, one of them a photo of a few MB | Each has a progress bar and reads "Uploaded"; "2 files uploaded"; the client shows both, the photo opens |
| F4 | **Upload** one of them again; **Skip**; again, **Replace** | "Already there" with Replace and Skip; Skip leaves the file; Replace uploads it |
| F5 | Settings → Maximum upload size 1 MB; **Upload** a 2 MB file | It is refused in the list before anything is sent |
| F6 | Click a file | The details show type, size and modified, with Download, Rename, Delete |
| F7 | **Download** | The browser saves the file under its name, unchanged |
| F8 | **Rename** it to "Beach é.jpg" | "Renamed"; the client shows the new name |
| F9 | Lock a file in the client (for example open it in LibreOffice over WebDAV), then **Rename** or **Delete** it in the portal | "Another app is editing this file." |
| F10 | Select the Photos folder, **Delete** | The confirmation counts the files and folders inside; after Delete it is gone from the client |
| F11 | **Refresh** under Storage | The size follows the uploads and deletes; the Dashboard's **Storage** card shows the same |
| F12 | Sort by Size and by Modified, both ways | Folders stay first; the files follow the order |
| F13 | Settings → Files off | Files is gone from the navigation and the Dashboard; `/files` answers 404 |

## Files: large uploads (PR 61)

| ID | Do | Pass |
|---|---|---|
| U1 | **Upload** a file of 1 GB (Maximum upload size above it) | The progress bar moves in steps; "Uploaded"; the client's copy has the same checksum (`sha256sum`) |
| U2 | Start a 500 MB upload, turn Wi-Fi off half way, wait for "The connection was lost", turn it on, **Retry** | It goes on from where it stopped, not from 0; the file arrives whole |
| U3 | Start a 500 MB upload, **Cancel** half way | "Cancelled"; nothing in the folder; `/data/files/.uploads/` holds no `upload-chunked-` file |
| U4 | Start an upload, then leave the page | The browser asks before leaving |
| U5 | Behind Cloudflare (if used): **Upload** a 300 MB file | It arrives, though a WebDAV client could not send it |
| U6 | Fill the data volume (a test VM), then upload | "There is not enough free space on the server."; nothing is left in `.uploads` |

## Export (PR 62)

| ID | Do | Pass |
|---|---|---|
| X1 | A calendar with events in two time zones, a task, a note and a recurring event with an override: `...` → **Export ICS** | The browser saves `<name>.ics`; it imports into Thunderbird or Apple Calendar with every item and the right times |
| X2 | Export bob's read-only shared calendar, and a holiday calendar | Each downloads |
| X3 | An address book with a vCard 4.0 contact with a photo (Thunderbird) and a 3.0 one: **Export VCF** | One `<name>.vcf`; it imports into a contacts app with both, the photo included |
| X4 | Name a calendar `Work / "Plans" é` and export it | The file name is safe; it keeps the name in browsers that read it |
| X5 | Export a calendar of a few thousand events | The download starts at once and the server's memory stays flat |
| X6 | Change the number in the address of an export to another user's collection | 404 |
| X7 | Settings → CalDAV off (or CardDAV off) | The app is gone; its export address answers 404 |

## Import (PR 63)

| ID | Do | Pass |
|---|---|---|
| I1 | Export a calendar from another server (Nextcloud, Radicale or Google) with recurring events, exceptions, tasks and time zones; **Import ICS** into a new calendar | The result counts every item as added; the grid and a phone show them at the right times; a recurring event with an exception is one series |
| I2 | **Import ICS** the same file again, Skip | Everything skipped; nothing changes on the phone |
| I3 | Change one event in the file, import with **Replace** | The changed event follows on the phone; the rest are replaced as they were |
| I4 | Import a file with tasks into a calendar without tasks | The tasks are counted as left out |
| I5 | Import a file with a broken item (an event without a UID, a contact with two UID lines) | It is listed with its number, name and reason; the others are added |
| I6 | **Import VCF** an export of Thunderbird's or Apple's contacts with photos | Every contact with its photo; the version of each card kept |
| I7 | A calendar shared read only, and a holiday calendar | No Import in their menu |
| I8 | Import a 100 MB calendar file | It finishes (it may take minutes); the server's memory stays flat |

## Dashboard (PR 64)

| ID | Do | Pass |
|---|---|---|
| D1 | As `ada` with events today, tomorrow and later this week, overdue tasks and some files: open the Dashboard | Three cards side by side on a wide screen, one column on a phone |
| D2 | Upcoming events | Today, Tomorrow and day names, times in her time zone; at most five, then "N more events this week" |
| D3 | Click an event | Calendar opens on that day |
| D4 | Untick a calendar in Calendar, back to the Dashboard | Its events are gone from the card |
| D5 | Overdue tasks | Oldest first, with "N days late"; a task due today at an hour already past says "Earlier today" |
| D6 | Storage → **Refresh** after uploading a file | The size and the count follow |
| D7 | A new user with nothing yet | Each card shows its empty state; Storage links to Files |
| D8 | Settings → Tasks off, then Files off, then CalDAV off | Each card goes with its app; with all three off only the welcome line is left |
| D9 | The same in Russian and in the dark theme | Every text translated, every card readable |

## Results

| Server | Build | Date | Tester | Result |
|---|---|---|---|---|
| PostgreSQL | | | | |
| SQLite | | | | |
