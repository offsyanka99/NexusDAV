# Tasks

A task is a CalDAV `VTODO`. Tasks are not a separate server and not a separate protocol. They live in a CalDAV collection, the same kind of collection as a [calendar](calendar.md). The admin panel creates that collection. A client that understands `VTODO` writes the tasks.

## What each version includes

**Version 1.** The admin panel can create a collection that accepts tasks, and so can a CalDAV client for its own user. A capable CalDAV client can create, edit, complete, and delete tasks. Sync uses the collection sync token. The admin panel does not edit the task.

**Version 1.x.** Sharing and WebDAV-Push follow the collection. A shared calendar shares the tasks stored in it (released in 0.3.0), with the access of the share. Push uses the same bitfire draft as calendars, and the admin panel is where the server-wide switch lives. See [Calendar](calendar.md).

**Version 2.** Import and export of `.ics` files includes tasks. The user portal can manage that person's own tasks (built: PR 56): a list of the tasks of every calendar that holds them, with subtasks, filters and overdue marks; create, edit, complete, reopen and delete; and an **Overdue tasks** card on the Dashboard. Recurring tasks are edited and deleted for one occurrence, the following ones or all (PR 78), and completed in a client. Search across apps in this version covers events and contacts; the portal's Tasks page has its own search over its tasks.

**Version 2.x.** No task-specific mail. A reminder email belongs to a calendar event alarm, described in [Calendar](calendar.md). Trash and restore of a deleted task is added (built: PR 87): a task deleted from a client or the portal waits in the owner's **Trash** (`/tasks/trash`) for **Keep deleted items for** days. Deleting a task with subtasks puts each of them in the Trash.

## Who does what

| Action | CalDAV client | Admin panel | User portal |
|---|---|---|---|
| Create the collection that holds tasks | Version 1, for that person's own collections | Version 1 | Version 2 (built: PR 54, in Calendar), for that person's own collections |
| Create and edit tasks | Version 1, if the client supports `VTODO` | No | Version 2 (built: PR 56), with subtasks, in lists the person may change; editing a task includes its subtasks (released in 2.4.5); recurring ones since PR 78 (completed in a client) |
| Move a task to another list | Depends on the client | No | Version 2.x (built: PR 77), from **Edit**, with its subtasks; a subtask moves only with its parent |
| Show the task list | The client, or a companion app | No | Version 2 (built: PR 56), with subtasks, a list filter, completed ones on request and overdue marks |
| Attach files to a task | Depends on the client; jtx Board shows them | No | Version 2.x (released in 2.5.0): from the computer or a copy from Files, kept in the task as `ATTACH` |
| Send a task by email | Depends on the client | No | Version 2.x (released in 2.5.0): **Send by email**, the task as an `.ics` attachment, while outbound email is on |

How clients show tasks:

- **DAVx⁵** syncs the data and does not display it. A tasks app is required. **jtx Board** is the recommended free option.
- **Thunderbird** is a target for tasks.
- **Apple** shows them in Reminders, not in Calendar.

Automated tests with vdirsyncer and the python caldav client pass. DAVx⁵ with jtx Board and Thunderbird passed the [client checklist](../testing/client-checklist.md) by hand on 0.1.3 and 0.1.4 (a task created, then completed). Apple Reminders has not been tried yet. See [Client compatibility](../guide.md#client-compatibility).

## Not in the plan yet

- A task editor in the admin panel
- Scheduling or invitations for tasks
- Turning a task into an event, or the other way around
