# Contacts

Contacts are a CardDAV address book. People edit contacts in a contacts client. NexusDAV stores the address book and syncs it.

The address book URL looks like `/dav/addressbooks/<username>/<addressbook-id>/`. The address uses the collection identifier, not the display name. Most clients only need `https://<your-domain>/dav/` and discover the address book from there.

## What each version includes

**Version 1.** The admin panel can create an address book for a user, and a CardDAV client can create one for its own user (extended `MKCOL`). A CardDAV client can create, edit, and delete contacts in it. Sync uses the collection sync token. There is no sharing and no email.

**Version 1.x.** An admin can share an address book with another user on this server, read-only or read-write (released in 0.3.0). The other user's client shows it in their own address book home; clients do not create shares. A read-write sharee changes the owner's contacts for everyone. DAVx5 and Thunderbird cannot delete a shared address book; the sharee switches it off on the device and an admin removes the share in the panel. WebDAV-Push can notify a subscribed client when the address book changes. Push uses the bitfire draft `draft-bitfire-webdav-push-00` at commit `611abe2e8a0cdd7570cb936844b6588f7145b27d`, until that project publishes a release. The admin panel turns push on or off for the server.

**Version 2.** The user portal can manage that person's own address books (built: PR 58) and contacts (built: PR 59): a list of the contacts of the address books shown (display name and email, with the photo or two initials), search, the open contact on the right (photo or initials, details, and Edit, Delete and Export of that one card at the bottom), and create, edit and delete. Edit shows the photo at the top of the form, beside Change photo and Remove photo. A photo can be added, replaced or removed (built: PR 80). One chosen in the form is resized to fit 512 by 512 and saved as a JPEG in the card's own version. A photo already stored stays as it arrived when the form leaves it. An edit keeps every field the portal does not show. Import and export of `.vcf` files is included; export (PR 62) and import with skip or replace (PR 63) are built, from an address book's `...` menu. Search can find contacts.

**Version 2.x.** A file over 20 MB is imported by the queue worker, with progress and **Cancel** on the page and the result in a notification (built: PR 83, released in 2.1.1). A file of up to 20 MB is imported while the page waits. Contact groups and categories can be shown and edited (PR 84). A group is a card in the address book, which is what Apple Contacts and DAVx⁵ sync, and a category is a label on a person, which is what Thunderbird stores. Duplicate contacts can be found and merged (moved from Version 2; built: PR 91). When an address book is shared, the server can email the sharee through the external SMTP server (released in 2.1.1). That notice is outbound only. Trash and restore of a deleted contact (built: PR 87): a contact deleted from a client or the portal waits in the owner's **Trash** (`/contacts/trash`) for **Keep deleted items for** days. A direct import from Radicale, Baïkal or Nextcloud is added.

## Who does what

| Action | CardDAV client | Admin panel | User portal |
|---|---|---|---|
| Create the address book | Version 1, for that person's own address books | Version 1 | Version 2 (built: PR 58), for that person's own address books; a shared one can be renamed for that person |
| Create and edit contacts | Version 1 | No | Version 2 (built: PR 59 and PR 80), in address books the person may change; a new contact is vCard 3.0, an edited one keeps its version; a photo chosen in the form is stored as a JPEG |
| Share the address book with another local user | No. A client shows an address book shared with that user | Version 1.x | Version 2 (built: PR 58), and leave an address book shared with that person |
| Find duplicate contacts and merge them | No | No | Version 2.x (built: PR 91): contacts that share an email, or a phone and a name, in every address book the person can read; the merged card stays in its book, and copies the person cannot change stay |
| Email the sharee about a new share | No | Version 2.x | Version 2.x |
| Restore a deleted contact | No (a delete goes to the owner's Trash) | No | Version 2.x (built: PR 87), from **Trash**, for the person's own address books |
| Attach files to a contact | No; a client usually keeps them but does not show them | No | Version 2.x (released in 2.5.0): from the computer or a copy from Files, kept in the card as `X-NEXUSDAV-ATTACHMENT` |
| Send a contact by email | Depends on the client | No | Version 2.x (released in 2.5.0): **Send by email**, the card as a `.vcf` attachment, while outbound email is on |

Target clients are DAVx⁵, Thunderbird, and Apple Contacts. Automated tests with vdirsyncer and the python caldav client pass, and the [client checklist](../testing/client-checklist.md) passed by hand on 0.1.3 and 0.1.4 with DAVx⁵ and Thunderbird, including contacts with a photo. The native Contacts app on an iPad synced 2,000 contacts on 0.1.4. In DAVx⁵ a first sync of a few thousand contacts takes minutes, on the phone side ([#1](https://github.com/offsyanka99/NexusDAV/issues/1)). See [Client compatibility](../guide.md#client-compatibility).

## Not in the plan yet

These are not assigned to a version:

- Sending one contact to someone by email. That needs the Version 2.x mailer and is still a separate feature
