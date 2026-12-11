# User portal testing (2.0.0)

Hand checks for the user portal, one section per app, added by each PR from PR 52 on. The full pass runs before 2.0.0 on a PostgreSQL server and a SQLite server, in the browser, in English and then Russian, in the light and the dark theme. The automated tests cover the same rules; these steps check what a user sees. CI's browser smoke (PR 85) signs in and opens the calendar menu, the import dialog, a small upload and the Dashboard. This list stays the full hand pass.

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
| C7 | The weekly event in Month view | Every occurrence is shown; clicking one shows that date and "Part of a recurring series.", with Edit and Delete |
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
| E10 | **New event** with **Use the calendar color** off and a color of its own. Open it, then **Edit** the title only. Then turn **Use the calendar color** on and save. On the weekly event, **This occurrence only** with another color | The grid, the month cells, the details (beside **When**) and **Upcoming events** use that color; the calendar's row and the sidebar keep the calendar color. The phone reads `COLOR`. The title change keeps it. Clearing paints the calendar color and the phone has no `COLOR`. That one day of the weekly event has its own color; the other days keep the series color |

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

## Calendar: birthday calendar (PR 92)

| ID | Do | Pass |
|---|---|---|
| B1 | Contacts with a birthday: one with a year, one without (`--06-23` from the phone), one on February 29 | Each shows in **Contacts** |
| B2 | **Add birthdays calendar** | The name is "Birthdays", the colour pink, Ada's own address books are ticked; bob's shared book is offered with "(from Bob)". "Created with 3 birthdays"; the cake mark; each is an all-day yearly event "<name>'s birthday", and the one with a year says "Turns N" |
| B3 | Change a birthday on the phone and sync; wait a few seconds | The event moves (the queue worker refreshes the calendar); deleting the birthday removes the event |
| B4 | On the phone, edit or delete a birthday event | Refused; the phone shows the calendar read only |
| B5 | `...` → **Edit details**: tick bob's book | Its birthdays appear; `...` → **Refresh** says "Nothing changed." |
| B6 | `...` → **Share** | Access offers **Read only** only |
| B7 | Admin panel → Scheduled tasks | **Refresh birthday calendars** runs daily at 05:00; **Run now** reports "1 calendar refreshed." |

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
| T13 | On the phone, in jtx Board, a task with several subtasks, some ticked. After a sync, **Edit** in the portal. Rename one, drag one, add one, delete one, **Save**. Sync the phone | The list includes the ticked ones. jtx Board shows the rename, the new subtask and the deletion. Record whether the drag moved the row in jtx Board; it may not, because that app keeps its own order |
| T14 | **Cancel** after a drag and a delete | The phone is unchanged after a sync |
| T15 | While **Edit** is open, tick a subtask on the phone and sync, then **Save** in the portal | "This item was changed on another device." and the phone's tick remains |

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
| N10 | In jtx Board, add two subtasks to a note. Sync. **Edit note** in the portal shows both. Add a third, **Save**, sync | jtx Board shows them under the note |
| N11 | Delete the note in the portal | After a sync, the note and its subtasks are gone from the phone, and they are in the portal Trash |

## Notes: markdown toolbar (PR 106)

| ID | Do | Pass |
|---|---|---|
| NM1 | **New note**: select a word and press each toolbar button once, then again; repeat in Russian | Each adds its mark (`**`, `*`, `++`, `~~`, `- `, `1. `, `# `, `## `, `### `, `> `, `---`, `- [ ] `, `[label](url)`, `` ` ``) and the second press removes it (a checkbox switches to `[x]` and back); each button has a tooltip in the current language |
| NM2 | Heading 1 on a `## ` line; Ctrl+B, Ctrl+I, Ctrl+U, Ctrl+K in the text; Ctrl+Z after a button | The line becomes `# `; the keys do bold, italic, underline and open the link field; undo takes the mark back |
| NM3 | **Link** with `javascript:alert(1)`, then with `https://example.org` and nothing selected | The first is refused with "Only http, https and mailto links can be added." and nothing is inserted; the second inserts `[https://example.org](https://example.org)` |
| NM4 | A text with a heading, a list, a checkbox, a link, `<b>x</b>` and `![cat](https://example.org/cat.png)`: **Preview** | The heading, the list, the checkbox and the link are rendered; `<b>x</b>` is shown as text; the image is its label and the browser's network log has no request for it; the link opens in a new tab |
| NM4a | Paste a few lines of indented code, select them all, **Code**, then **Preview**; press **Code** again on the fenced lines | The lines are wrapped in ```` ``` ```` lines; Preview shows a code block with every line and its indentation, `**` inside it stays text; the second press removes the fences |
| NM5 | **Create**, then sync jtx Board | jtx Board shows the source, including `**` and `++` |
| NM6 | In jtx Board, write a note with two trailing spaces and a trailing blank line; in the portal change only its title and **Save** | The text on the phone is unchanged |
| NM7 | A note with marks in bob's read-only shared calendar | It opens rendered, with no toolbar and no Preview |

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
| P1 | On `ada`'s phone: a few contacts, one with a photo, two emails, a phone with a custom label and a birthday; in Thunderbird one contact (vCard 4.0) with a photo | After a sync, **Contacts** lists them by family name. Each row is the photo or two initials, the display name and the email. The first contact is open on the right |
| P2 | Click the contact with the photo | The right side shows that contact: the photo, then every email, phone and address with its type, the birthday and the note, and **Edit**, **Delete** and **Export** at the bottom |
| P3 | Search a family name, part of an email, and a phone number typed without spaces | Each finds the contact |
| P4 | **New contact**: first and last name, a work email, a mobile phone, a home address, a birthday | "Contact created"; the phone shows every field |
| P5 | Edit the phone's contact: another job title only, **Save** | The phone still shows the photo, the custom label and the birthday |
| P6 | Edit the Thunderbird contact: add a phone | Thunderbird shows the new phone and still the photo |
| P7 | Open a contact in **Edit**, change it on the phone and sync, then **Save** in the portal | "This item was changed on another device." with **Reload**; nothing is overwritten |
| P8 | A contact in bob's read-only shared address book | Details and **Export** only, no Edit or Delete; **Export** downloads that one card; bob's address book is not offered in **New contact** |
| P9 | Untick an address book | Its contacts leave the list and stay hidden after a reload |
| P10 | **Delete** a contact | The confirmation asks first; gone from the phone after a sync |

## Duplicate contacts (PR 91)

| ID | Do | Pass |
|---|---|---|
| D1 | On `ada`'s phone: "Grace Hopper" with `grace@example.com`; in the portal, a second "G. Hopper" with `GRACE@example.com`, a work email and a job title; in her other address book a "Grace Hopper" with the phone `+44 20 7946 0958`, and one more with `020 7946 0958` | **Find duplicates** under **New contact** lists the two with the email as one group and the two with the phone and name as another |
| D2 | Two contacts with the same name only, and two with the same phone only | Not listed |
| D3 | **Merge** on the first group | The newest card is chosen under **Keep**; **Name** and **Job title** offer each value; both emails are ticked, the shared one once |
| D4 | Keep the phone's card, take the portal card's name, untick nothing, **Merge** | "Contact merged"; the group is gone; after a sync the phone has one Grace with both emails, the job title, and its own custom label and photo |
| D5 | Bob shares a book read only with a "Grace Hopper" `grace@example.com` that has a note; **Merge** that group | The dialog says it is also in a book Ada cannot change; after **Merge**, Ada's card has the note and bob still has his |
| D6 | Open **Merge**, change one of the cards on the phone and sync, then **Merge** | "This item was changed on another device." with **Reload**; nothing is merged |

## Contact photo (PR 80)

| ID | Do | Pass |
|---|---|---|
| PH1 | **New contact**: a name and a photo from the phone (a picture larger than 512 px) | The form says the photo will be resized to fit 512 by 512 and saved as a JPEG. "Contact created"; the list shows the photo beside the name and email; the open contact shows the photo; the phone shows an upright JPEG, at most 512 px on a side |
| PH2 | **Edit**: choose another photo, and press **Remove photo** as well, **Save** | The new photo replaces the old one. The phone shows the new JPEG |
| PH3 | **Edit**: **Remove photo**, **Save** | The photo is gone here and on the phone |
| PH4 | **Edit** a contact that already has a photo from the phone: change the job title only | The phone still shows that same photo |
| PH5 | Choose a PDF or a text file as the photo | "This could not be saved." The photo must be a JPEG, PNG, GIF or WebP image |
| PH6 | **Edit** a contact that already has a photo, then one that does not | Both photos are the same size at the top of the form, above the name. With a photo: beside **Change photo** and **Remove photo**. Without: beside **Add photo**. **Remove photo** is a button; pressing it again before Save puts the photo back |

## Files (PR 60)

Setup: Files on (Settings), and `ada`'s WebDAV client (for example a file manager or Cyberduck) on `/dav/files/ada/`.

| ID | Do | Pass |
|---|---|---|
| F1 | Open **Files** | The sidebar has **New**, the folder tree and Storage with a size and "Counted ..."; **New** opens Upload file, Upload folder and New folder; the list shows the client's files, folders first |
| F2 | **New** → **New folder** "Photos", then click its name | "Folder created"; the breadcrumb reads Files > Photos; the client shows the folder |
| F3 | **New** → **Upload file**: two files into Photos, one of them a photo of a few MB | Each has a progress bar and reads "Uploaded"; "2 files uploaded"; the client shows both, the photo opens |
| F4 | **New** → **Upload file** for one of them again; **Skip**; again, **Replace** | "Already there" with Replace and Skip; Skip leaves the file; Replace uploads it |
| F5 | Settings → Maximum upload size 1 MB; **New** → **Upload file** for a 2 MB file | It is refused in the list before anything is sent |
| F6 | Click a file | The details show type, size and modified, with Download, Move to…, Copy to…, Rename, Delete |
| F7 | **Download** | The browser saves the file under its name, unchanged |
| F8 | **Rename** it to "Beach é.jpg" | "Renamed"; the client shows the new name |
| F9 | Lock a file in the client (for example open it in LibreOffice over WebDAV), then **Rename** or **Delete** it in the portal | "Another app is editing this file." |
| F10 | Select the Photos folder, **Delete** | The confirmation counts the files and folders inside; after Delete it is gone from the client |
| F11 | **Refresh** under Storage | The size follows the uploads and deletes; the Dashboard's **Storage** card shows the same |
| F11a | In the admin panel, set the user's **Storage quota (GB)** to a little above the used space; open **Files** | A bar under Storage with "N% used of X GB" (amber from 90%, red when full); an upload over the quota is refused with "Your storage quota is full."; deleting a file frees room at once; the Dashboard's Storage card shows the same bar |
| F12 | Sort by Size and by Modified, both ways | Folders stay first; the files follow the order |
| F13 | Settings → Files off | Files is gone from the navigation and the Dashboard; `/files` answers 404 |

## Files: large uploads (PR 61)

| ID | Do | Pass |
|---|---|---|
| U1 | **New** → **Upload file** for a file of 1 GB (Maximum upload size above it) | The progress bar moves in steps; "Uploaded"; the client's copy has the same checksum (`sha256sum`) |
| U2 | Start a 500 MB upload, turn Wi-Fi off half way, wait for "The connection was lost", turn it on, **Retry** | It goes on from where it stopped, not from 0; the file arrives whole |
| U3 | Start a 500 MB upload, **Cancel** half way | "Cancelled"; nothing in the folder; `/data/files/.uploads/` holds no `upload-chunked-` file |
| U4 | Start an upload, then leave the page | The browser asks before leaving |
| U5 | Behind Cloudflare (if used): **New** → **Upload file** for a 300 MB file | It arrives, though a WebDAV client could not send it |
| U6 | Fill the data volume (a test VM), then upload | "There is not enough free space on the server."; nothing is left in `.uploads` |
| U7 | Start an upload larger than one chunk (about 8 MB). When the browser asks before leaving, reload, then choose that same file again | The progress continues from the bytes already sent; the file arrives whole |
| U8 | Start an upload, reload, and choose a file with the same name and a different size or a newer modified time | A new upload starts from the beginning |
| U9 | During an upload of more than ten pieces, a client puts the same name in that folder | Within ten pieces the row offers **Replace** and **Skip**. **Replace** finishes over that file. **Skip** leaves it and removes the partial |

## Files: move and copy (PR 81)

| ID | Do | Pass |
|---|---|---|
| MV1 | Select a file, **Move to…** Photos | "Moved"; the client shows it in Photos and no longer in the old folder |
| MV2 | Select a file, **Copy to…** the file home (or another folder) | "Copied"; both copies are there and open |
| MV3 | Drag a file onto a folder in the sidebar | It moves there, the same as **Move to…** |
| MV4 | Drag a folder onto itself, or **Move to…** a folder inside it | "A folder cannot be moved into itself."; nothing moves |
| MV5 | Copy a file a client has locked. Then move a file into a folder that client has locked | The copy arrives. The move says "Another app is editing this file." |
| MV6 | Open a folder, then move that folder into another | The page follows the folder to its new place |

## Files: several items (PR 102)

| ID | Do | Pass |
|---|---|---|
| MS1 | Check two files and a folder | The right side shows "3 items selected", "2 files, 1 folder", Move to…, Copy to…, Delete |
| MS2 | **Copy to…** another folder | "3 items copied"; the client shows all three there |
| MS3 | **Move to…** the checked folder's own subfolder | The checked folder and its subfolders are not in the list |
| MS4 | Check a file a client has locked and another file, then **Delete** | One is deleted; the notification names the locked one, which stays checked |
| MS5 | Drag one of the checked rows onto a folder in the sidebar | All checked entries move |
| MS6 | Tick the header checkbox, then click a row | Everything is checked; the click selects only that row |

## Files: folder upload and download (PR 103)

| ID | Do | Pass |
|---|---|---|
| FU1 | **New** → **Upload folder** with a nested folder (Chrome, Firefox, Safari) | Every file arrives under the same folders; the client shows them |
| FU2 | Upload the same folder again | The folders are reused; each file asks Replace or Skip |
| FU3 | Choose a folder with more than 10,000 files | The limit is shown; nothing is queued |
| FU4 | Select a folder, **Download** | A `<folder>.zip` with the folders, empty ones included; it opens on Windows and macOS |
| FU5 | Download a folder with a non-ASCII name | The zip and the names inside it are right |
| FU6 | After FU4, look in `/data/files/.uploads/` | No `upload-archive-*` file is left |
| FU7 | Drag two files and a nested folder from the desktop onto the Files page (Chrome, Firefox, Safari) | A dashed "Drop files or folders to upload them here" box shows while dragging; no browser question; every file arrives in the open folder under the same folders |
| FU8 | Drag a folder with more than 10,000 files onto the page | The limit is shown; nothing is queued |
| FU9 | Drag a file row onto a folder in the tree | It moves as before; no upload box appears |

## Files: Trash (PR 86)

| ID | Do | Pass |
|---|---|---|
| FT1 | Delete a file in the portal | It leaves the list and shows in **Trash** with the folder it was in, the time and the size |
| FT2 | Delete a file and a folder with a WebDAV client | Both show in **Trash**; the client does not list `.meta` |
| FT3 | **Restore** a file | It is back in its folder with its content; a client sees it |
| FT4 | Delete a file, create another with the same name, **Restore** | The dialog asks for another name and stays open until one is free |
| FT5 | Restore a folder whose parent was deleted | The parent is made again and the folder is whole |
| FT6 | **Delete for good** a row | It is gone from **Trash** and the Storage line falls |
| FT7 | Set **Keep deleted items for** to 1, age a trash item by two days, **Run now** on Empty the trash | The item is removed and the summary counts it |
| FT8 | Look at the quota bar after deleting a large file | The bar falls; the Trash line shows the size |

## Files: View (PR 104 and PR 105)

| ID | Do | Pass |
|---|---|---|
| FV1 | Select a photo (JPEG, PNG, GIF, WebP), **View** | It opens in the dialog; **Close** and Escape close it |
| FV2 | **View** a multi-page PDF (Chromium, Firefox, Safari) | Every page shows and scrolls; a link in the PDF does nothing |
| FV3 | Rename an executable or an HTML file to `.png`, select it | No **View**; **Download** works |
| FV4 | **Download** from the dialog | The file matches the original |
| FV5 | A PNG over 20 MB, a text file over 1 MB | **View** is disabled with "This file is too large to show here."; **Download** works |
| FV6 | **View** an MP4 and a WebM (Chromium, Firefox); drag the playhead | It plays and moves to the later moment |
| FV7 | Select an AVI | **Download** only |
| FV8 | **View** a `.txt`, a `.json`, an `.html` and an `.svg` in light and dark | Text in a monospace box; JSON indented; HTML and SVG shown as source, nothing runs |
| FV9 | Lock a file from a WebDAV client, **View** it | It opens; the client keeps the lock; the file is unchanged |
| FV10 | Select a photo, then a text file, then a folder | The photo shows a thumbnail that opens **View**; each shows **View** or **Open**, **Download** and **⋯** on one row; **⋯** has **Move to…**, **Copy to…**, **Rename** and **Delete** (red) |
| FV11 | Double-click a photo, a text file, an AVI and a folder | The photo and the text open in **View**; the AVI is only selected; the folder opens |

## Files: View of office documents (PR 93)

| ID | Do | Pass |
|---|---|---|
| FO1 | **View** a `.docx` from Word and one from LibreOffice (Chromium, Firefox, Safari) | Pages with text, tables and pictures; the layout is close to the original |
| FO2 | **View** a `.docx` with a picture linked from a website, with the browser's network log open | The picture does not show; no request leaves for that site |
| FO3 | **View** a `.docm` and an `.xlsm` with macros | The text and the cells show; no macro runs |
| FO4 | **View** an `.xlsx` with three sheets, then an `.ods` with one sheet | Tabs above the frame for the `.xlsx`; each tab shows its sheet; no tabs for the `.ods` |
| FO5 | **View** a sheet with 5,000 rows | The first 1,000 rows; the line "Only the first 1,000 rows and 100 columns of this sheet are shown." |
| FO6 | Select a `.pptx`, an `.odt`, a `.doc` and an executable renamed to `.docx` | **Download** only |
| FO7 | An `.xlsx` over 20 MB | **View** is disabled with "This file is too large to show here."; **Download** works |
| FO8 | **View** a `.docx` in dark mode, then **Download** it | White pages that read well; the download matches the original |

## Files: upload list

| ID | Do | Pass |
|---|---|---|
| UL1 | **New** → **Upload folder** with several hundred files | One summary with an overall bar; the rows scroll in a box of about ten, the file list stays in view |
| UL2 | Cancel one row, then let the rest finish | The summary shows the final count and the failed row stays visible |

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
| I9 | **Import ICS** or **Import VCF** a file larger than 20 MB, with the queue worker running | The page says the import has started and shows how many items are in so far. Leaving the page is fine. **Cancel** stops it and keeps what was already imported. When it finishes, the result opens on Calendar or Contacts and in a notification. With the worker stopped, it waits until the worker runs |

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

## Move to another calendar (PR 77)

Setup: `ada` has a second calendar "Work" with tasks and notes on, and bob shares his calendar with her read and write.

| ID | Do | Pass |
|---|---|---|
| M1 | Open a single event, **Edit**: another title and **Calendar** "Work", **Save** | "Event moved"; it has Work's color; after a sync the phone has it only in Work, with the new title and its reminder |
| M2 | **Edit** the event again; **Calendar** lists only calendars she may change | Her calendars and bob's read-and-write one; not the holiday calendar or a read-only share |
| M3 | Move an event into bob's calendar | Bob's phone shows it after a sync; Ada's portal shows it in bob's color |
| M4 | **Edit** "Move house" (with subtasks) in **Tasks**: **List** "Work" | "Task moved"; the task and its subtasks are under Work, still a tree, in the portal and in jtx Board |
| M5 | **Edit** a subtask | **List** cannot be changed and says "A subtask moves with its parent task." |
| M6 | **Edit** a note: **Calendar** "Work" | "Note moved"; jtx Board shows it in Work |
| M7 | Open an event in **Edit**, change it on the phone and sync, then move it in the portal | "This item was changed on another device." with **Reload**; nothing moved |
| M8 | Make an event on the phone in Work with the same UID as one in her calendar (import the same `.ics` into both), then move the one in her calendar to Work | "This item already exists in this collection."; nothing moved |

## Recurring events, tasks and notes (PR 78)

Setup: `ada`'s time zone is Europe/Berlin; on her phone a daily event "Stand-up" at 09:00 from a week before the change to summer time to a week after, with one day deleted and one moved to 12:00.

| ID | Do | Pass |
|---|---|---|
| R1 | Open one occurrence, **Edit**, **This occurrence**: another title and 10:00 | "Event saved"; only that day changed, here and on the phone |
| R2 | Open an occurrence after the change, **Edit**, **All occurrences**: 10:00 | Every day moves to 10:00 local time on both sides of the change; the moved day stays at 12:00; the deleted day stays deleted |
| R3 | Open an occurrence in the middle, **Edit**, **This and the following**: another title | The days before keep the old title, the rest have the new one; the phone shows two series |
| R4 | **Delete** an occurrence with **This occurrence**, then another with **This and the following** | The day goes, then the rest of the series; the phone follows |
| R5 | **New event** with **Repeat** weekly on Monday and Wednesday, every 2 weeks, after 10 times | The grid and the phone show ten occurrences on those days |
| R6 | An event from a phone repeating on the last weekday of the month: **Edit**, change only the title, **All occurrences** | **Repeats** reads "Custom rule (set in another app)"; the phone still shows the last weekday of each month |
| R7 | R2's series: **Edit**, **All occurrences**, **Repeats** weekly on Friday | The dialog warns about the occurrence changed on its own; after Save "1 changed occurrence was removed." |
| R8 | A weekly task in jtx Board with a subtask: **Edit**; the **Occurrence** reads the next one; **This occurrence**, a new due date | Only that occurrence moves in jtx Board |
| R9 | The same task: another **Occurrence**, **This and the following**, a new title | jtx Board shows two series; the subtask stays under the first |
| R10 | A weekly journal entry: **Edit** one occurrence's text | jtx Board shows the text on that day only |
| R11 | Russian, dark theme: the dialogs of R1, R5 and R8 | Every text translated; weekday names in Russian |

## Calendar: drag, resize and keys (PR 79a)

| ID | Do | Pass |
|---|---|---|
| G1 | Week view: drag a single event to the next day, half an hour later | It snaps to 15 minutes while moving; "Event saved"; the phone shows the new day and time; the details did not open |
| G2 | Drag the bottom edge of an event down | The end moves in 15-minute steps; the phone shows the new end |
| G3 | Drag an occurrence of the weekly event | The dialog asks This occurrence, This and the following or All occurrences; each does what R1 to R3 do |
| G4 | Change an event on the phone and sync, then drag it in the portal without reloading | "This item was changed on another device." with **Reload**; nothing is overwritten |
| G5 | An event of bob's read-only calendar and a holiday | No move cursor and no handle; dragging does nothing |
| G6 | Keyboard only: Tab to an event, Down twice, Right, Enter; then Shift+Down, Escape | Saved half an hour later on the next day; then nothing changes; a screen reader reads the move before Enter |
| G7 | A touch screen: drag an event with a finger; scroll the grid from an empty place | The event moves; the grid scrolls |
| G8 | Dark theme, Russian | The dragged event stays readable; the screen reader text is in Russian |
| G9 | Week view: drag the all-day event of three days by its middle day to the next day | All three days move one day on; the phone shows it |
| G10 | Month view: drag a timed event to a day of the next week | It keeps its time of day; the phone shows the new day |
| G11 | Month view, keyboard: focus an event, Down, Left, Enter | Saved six days later; the screen reader reads "Moving by +6 days" first |

## Search field in the page heading

| ID | Do | Pass |
|---|---|---|
| S1 | Open Calendar, Contacts, Tasks, Notes and Files in turn; then the Dashboard | Each has one search field at the right of its heading, the same place and width, reading **Search events**, **Search contacts**, **Search tasks**, **Search notes** and **Search files**; the lists have no second search box; the Dashboard has none |
| S2 | A phone-width window | The field is under the heading, as wide as the page |
| S3 | Files, inside a folder: search a word of a file two folders deeper | "Search results in all files"; the file is listed with its folder under its name; clicking it shows its details; emptying the field shows the folder again |
| S4 | Files: search one letter in a home with more than 500 files | "Not every match is shown. Type more of the name." |
| S5 | Tasks on page 2, then type a search | The list goes back to page 1 |
| S6 | Russian, dark theme | The labels are translated; the field is readable |

## Results

| Server | Build | Date | Tester | Result |
|---|---|---|---|---|
| PostgreSQL | | | | |
| SQLite | | | | |
