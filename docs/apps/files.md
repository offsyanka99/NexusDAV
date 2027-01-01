# Files

Files is ordinary WebDAV storage for a user's own documents and other files. It is not CalDAV, and it is not a shared drive. The name in the product is Files. The home URL is `/dav/files/<username>/`.

There is no Files feature in Version 1. Calendars, contacts, tasks, and notes do not need it. Files was added in 0.4.0.

## What each version includes

**Version 1.** Nothing. A client that looks for `/dav/files/` will not find a file home.

**Version 1.x.** Each user has a private file home. A WebDAV client can upload, download, rename, move, and delete files and folders there. The admin panel shows that a user's home exists, and turns Files on or off and sets the maximum upload size (Files is off after an upgrade until an admin turns it on). Released in 0.4.0. See the [guide](../guide.md#files) for the URL, the clients and the backup. The user's app passwords also work for the file home; there are no per-service app password scopes. This version does not include sharing a file or a folder with another user.

**Version 2.** The user portal can manage that person's own files (built: PR 60). **New** in the sidebar opens **Upload file**, **Upload folder** and **New folder**. The page can browse with a folder tree, upload (in chunks, up to Maximum upload size, with progress, cancel and retry; built: PR 61), download, create folders, rename and delete, and see how much space the files take. Move and copy are in the portal too (built: PR 81): **Move to…** and **Copy to…** on the selected file or folder, and a drag onto the folder tree moves it. A folder is never moved or copied into itself. Several entries of the open folder can be checked and moved, copied or deleted at once (built: PR 102). A folder can be uploaded from the computer with its folders, and downloaded as a zip (built: PR 103); a big upload shows one summary with an overall bar above a scrolling list. A delete goes to a **Trash** that the user can restore from or empty (built: PR 86). The admin panel remains the operator's view, not a file editor.

**Version 2.x.** Choosing the same file again after a reload continues an upload that was still in progress (built: PR 82, released in 2.1.1), when the name, the size and the modified time still match. A name another client takes meanwhile is reported within ten pieces, and **Replace** and **Skip** still apply. A different size or a newer modified time starts a new upload, and the earlier partial stays until the daily cleanup. A storage quota per user (built): the admin sets it in GB on the user form, empty for no limit. Only files count. An upload or a copy that would go over it is refused (507 for a WebDAV client, a notification in the portal); a smaller replace, a move and a delete always work. The portal's Files page and the Storage card show a bar with "1% used of 5 GB", amber from 90% and red when full, and a WebDAV client sees the quota in `quota-available-bytes`. Under the files, the Storage box and card also list **Calendar data** and **Contact data**, the bytes of the user's own calendars and address books, which do not count toward the quota (built: PR 89). A file can be viewed in the portal without downloading it first, read-only (built: PR 104 and PR 105, and text files, released in 2.1.2): **View** on the details of one file shows a JPEG, PNG, GIF, WebP or PDF up to 20 MB, an MP4 or WebM of any size with the browser's player, and a text file (`.txt`, `.md`, `.json`, `.csv`, `.log`, `.xml`, `.yaml`, `.html`, `.svg`, source code and similar) up to 1 MB as plain text, JSON indented. The first bytes must match the name's extension, so a renamed file gets no **View**. A Word document (`.docx`, `.docm`) or a spreadsheet (`.xlsx`, `.xlsm`, `.ods`) up to 20 MB is rendered in the browser, read-only and without macros (built: PR 93): a document as pages, a spreadsheet one sheet at a time with a tab per sheet and at most 1,000 rows and 100 columns of a sheet. Editing a file in the browser stays later. A file or a folder can be shared with another account on the server (released in 2.5.0): **Share** in the **⋯** menu of the details, a file read only, a folder read only or read and write. The other user opens it on **Shared with me** in the portal, downloads it, and with read and write uploads, makes folders, renames and deletes inside the folder; their changes are the owner's files, with the owner's quota and Trash. A share is for the portal only: the sharee's WebDAV clients and agents do not see it.

## Who does what

| Action | WebDAV client | Admin panel | User portal |
|---|---|---|---|
| Upload and download files | Version 1.x | No | Version 2 (built: PR 60 and PR 61), uploads in chunks up to Maximum upload size; continuing one after a reload (built: PR 82, released in 2.1.1); a whole folder up and down as a zip (built: PR 103) |
| Create folders, rename, move, copy, delete | Version 1.x | No | Version 2 (built: PR 60 and PR 81); several at once (built: PR 102) |
| Restore a deleted file or folder, or delete it for good | No (a delete goes to the Trash) | No | Version 2.x (built: PR 86), kept 30 days by default (**Keep deleted items for**) |
| Search files and folders by name, in every folder | Depends on the client | No | Version 2.x, at most 500 matches |
| View an image, a PDF, a video or a text file | No | No | Version 2.x (built: PR 104 and PR 105, and text files, released in 2.1.2), read-only, from the details of one file |
| View a Word document or a spreadsheet | No | No | Version 2.x (built: PR 93), read-only, up to 20 MB; presentations and `.odt` are not shown |
| Share a file or a folder with another user | No | No | Version 2.x (released in 2.5.0): a file read only, a folder read only or read and write; the sharee opens it in the portal only |
| See that a user's file home exists | No | Version 1.x | Version 2, their own home only |
| Set a storage quota | No | Version 2.x (built), per user in GB | No; the bar shows it |

One upload can be as large as **Maximum upload size** on the Settings page: 128 MB by default, up to 102400 MB (100 GB). Uploads are streamed to disk, so a large file does not need memory. The reverse proxy must allow the same size and long enough timeouts, Cloudflare passes at most 100 MB on its Free and Pro plans, and the data volume needs free space for the whole file. See [Large file uploads](../guide.md#large-file-uploads-files).

## Not in the plan yet

- Opening a shared file or folder from the sharee's WebDAV client. A file share is in the portal only
- Calendar managed attachments. Those belong to an event and are [Version 2.x of Calendar](calendar.md), not the file home
- Sync tokens on the file home. Collection sync in Version 1 is for CalDAV and CardDAV collections
