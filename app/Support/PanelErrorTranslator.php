<?php

namespace App\Support;

use Illuminate\Support\Number;

final class PanelErrorTranslator
{
    public static function translate(string $message): string
    {
        $translated = match ($message) {
            'The last active admin cannot be deleted. Create another active admin first.' => __('The last active admin cannot be deleted. Create another active admin first.'),
            'The last active admin cannot be disabled or demoted. Create another active admin first.' => __('The last active admin cannot be disabled or demoted. Create another active admin first.'),
            'Username, display name, and email are required.' => __('Username, display name, and email are required.'),
            'Username must be lowercase and URL-safe.' => __('Username must be lowercase and URL-safe.'),
            'Display name is required.' => __('Display name is required.'),
            'Email must be a valid email address.' => __('Email must be a valid email address.'),
            'The email has already been taken.' => __('The email has already been taken.'),
            'An admin must have a password.' => __('An admin must have a password.'),
            'An import is already running.' => __('An import is already running.'),
            'The storage quota must be a whole number of bytes.' => __('The storage quota must be a whole number of bytes.'),
            'The user could not be deleted.' => __('The user could not be deleted.'),
            'The principal could not be created.' => __('The principal could not be created.'),
            'Display name is too long.' => __('Display name is too long.'),
            'Color must be #RRGGBB.' => __('Color must be #RRGGBB.'),
            'That collection belongs to another user.' => __('That collection belongs to another user.'),
            'A collection cannot be shared with its owner.' => __('A collection cannot be shared with its owner.'),
            'That user no longer exists.' => __('That user no longer exists.'),
            'That collection no longer exists.' => __('That collection no longer exists.'),
            'That user has no share of this collection.' => __('That user has no share of this collection.'),
            'Access must be read only or read and write.' => __('Access must be read only or read and write.'),
            'A holiday calendar can only be shared read only.' => __('A holiday calendar can only be shared read only.'),
            'A birthday calendar can only be shared read only.' => __('A birthday calendar can only be shared read only.'),
            'An external calendar can only be shared read only.' => __('An external calendar can only be shared read only.'),
            'Choose how often the calendar is refreshed.' => __('Choose how often the calendar is refreshed.'),
            'External calendars are turned off on this server.' => __('External calendars are turned off on this server.'),
            'It was refreshed less than a minute ago. Try again shortly.' => __('It was refreshed less than a minute ago. Try again shortly.'),
            'Choose at least one address book.' => __('Choose at least one address book.'),
            'Choose a contact you can change to keep.' => __('Choose a contact you can change to keep.'),
            'That user cannot be chosen.' => __('That user cannot be chosen.'),
            'Add at most 20 people at a time.' => __('Add at most 20 people at a time.'),
            'The folder is shared with you read only.' => __('The folder is shared with you read only.'),
            'A file is shared read only.' => __('A file is shared read only.'),
            'Choose read only or read and write.' => __('Choose read only or read and write.'),
            'That country or region has no holiday data.' => __('That country or region has no holiday data.'),
            'That language is not available for holiday names.' => __('That language is not available for holiday names.'),
            'Choose at least one holiday type.' => __('Choose at least one holiday type.'),
            'This name is reserved.' => __('This name is reserved.'),
            "Only the owner's calendar can be shared." => __("Only the owner's calendar can be shared."),
            'That collection has no owner.' => __('That collection has no owner.'),
            'App password name must be between 1 and 255 characters.' => __('App password name must be between 1 and 255 characters.'),
            'A user can have at most 100 app passwords in use. Revoke one first.' => __('A user can have at most 100 app passwords in use. Revoke one first.'),
            'Choose at least one of calendars, contacts and files.' => __('Choose at least one of calendars, contacts and files.'),
            'An app password can only be limited to calendars, contacts and files.' => __('An app password can only be limited to calendars, contacts and files.'),
            'This is not a NexusDAV settings file.' => __('This is not a NexusDAV settings file.'),
            'The file is larger than 1 MB.' => __('The file is larger than 1 MB.'),
            'This calendar does not take tasks.' => __('This calendar does not take tasks.'),
            'This calendar does not take notes.' => __('This calendar does not take notes.'),
            'This calendar does not take events.' => __('This calendar does not take events.'),
            'A calendar object must hold exactly one kind of component: VEVENT, VTODO or VJOURNAL.' => __('A calendar object must hold exactly one kind of component: VEVENT, VTODO or VJOURNAL.'),
            'Every component of a calendar object must have one UID.' => __('Every component of a calendar object must have one UID.'),
            'Every component of a calendar object must have the same UID.' => __('Every component of a calendar object must have the same UID.'),
            'A vCard must have one UID.' => __('A vCard must have one UID.'),
            'The UID is empty.' => __('The UID is empty.'),
            'The item is too large.' => __('The item is too large.'),
            'The resource name is not valid.' => __('The resource name is not valid.'),
            'The UID of an item cannot be changed.' => __('The UID of an item cannot be changed.'),
            'Complete a recurring task in a task app.' => __('Complete a recurring task in a task app.'),
            'Only the whole series moves to another calendar.' => __('Only the whole series moves to another calendar.'),
            'That occurrence is not part of the series.' => __('That occurrence is not part of the series.'),
            'This series has no main item. Change it in another app.' => __('This series has no main item. Change it in another app.'),
            'Give the item a date to repeat it.' => __('Give the item a date to repeat it.'),
            'A subtask moves with its parent task.' => __('A subtask moves with its parent task.'),
            'A subtask needs a title.' => __('A subtask needs a title.'),
            'These tasks are still being indexed. Try again once that has finished.' => __('These tasks are still being indexed. Try again once that has finished.'),
            'Give the contact a name, an organisation or an email.' => __('Give the contact a name, an organisation or an email.'),
            'There is not enough free space on the server.' => __('There is not enough free space on the server.'),
            'Your storage quota is full.' => __('Your storage quota is full.'),
            'Your storage is being counted. Try again in a minute.' => __('Your storage is being counted. Try again in a minute.'),
            'The upload is larger than the size it announced.' => __('The upload is larger than the size it announced.'),
            'The upload is not valid.' => __('The upload is not valid.'),
            'The item has no UID.' => __('The item has no UID.'),
            'The file is not an iCalendar file.' => __('The file is not an iCalendar file.'),
            'The file holds no contacts.' => __('The file holds no contacts.'),
            'A line of the file is longer than 10 MB.' => __('A line of the file is longer than 10 MB.'),
            'An item of the file is larger than 16 MB.' => __('An item of the file is larger than 16 MB.'),
            'A folder cannot be moved into itself.' => __('A folder cannot be moved into itself.'),
            'A folder cannot be copied into itself.' => __('A folder cannot be copied into itself.'),
            'The file or folder could not be moved.' => __('The file or folder could not be moved.'),
            'The file or folder could not be copied.' => __('The file or folder could not be copied.'),
            'The folder of the upload is not valid.' => __('The folder of the upload is not valid.'),
            'A file has the name of a folder of the upload.' => __('A file has the name of a folder of the upload.'),
            'The folder could not be created.' => __('The folder could not be created.'),
            'The archive could not be created.' => __('The archive could not be created.'),
            'The photo must be a JPEG, PNG, GIF or WebP image.' => __('The photo must be a JPEG, PNG, GIF or WebP image.'),
            'The photo is larger than 6 MB.' => __('The photo is larger than 6 MB.'),
            'The photo is not a valid image.' => __('The photo is not a valid image.'),
            'The photo is larger than 25 megapixels. Choose a smaller image.' => __('The photo is larger than 25 megapixels. Choose a smaller image.'),
            'The file home cannot be changed this way.' => __('The file home cannot be changed this way.'),
            'The file storage is not available. Ask your administrator.' => __('The file storage is not available. Ask your administrator.'),
            'This name is not allowed.' => __('This name is not allowed.'),
            'This name cannot be used.' => __('This name cannot be used.'),
            'The name is not valid UTF-8.' => __('The name is not valid UTF-8.'),
            'The name contains a control character.' => __('The name contains a control character.'),
            'Another item in this collection has the same UID.' => __('Another item in this collection has the same UID.'),
            'Choose a valid time zone.' => __('Choose a valid time zone.'),
            'An item can have at most 20 attachments.' => __('An item can have at most 20 attachments.'),
            'The attachments of an item can be at most 10 MB together.' => __('The attachments of an item can be at most 10 MB together.'),
            'An attachment can be at most 5 MB.' => __('An attachment can be at most 5 MB.'),
            'The file could not be read.' => __('The file could not be read.'),
            'Choose a file, not a folder.' => __('Choose a file, not a folder.'),
            'That file is no longer in Files.' => __('That file is no longer in Files.'),
            'Email is off on this server.' => __('Email is off on this server.'),
            'Enter a valid email address.' => __('Enter a valid email address.'),
            'The item is larger than 10 MB, too large to send by email.' => __('The item is larger than 10 MB, too large to send by email.'),
            'You can send at most 20 items by email an hour. Try again later.' => __('You can send at most 20 items by email an hour. Try again later.'),
            default => null,
        };

        if (is_string($translated)) {
            return $translated;
        }

        if (preg_match('/^The folder holds more than ([\d,]+) files and folders, too many for one download\.$/', $message, $matches) === 1) {
            return __('The folder holds more than :count files and folders, too many for one download.', ['count' => Number::format((int) str_replace(',', '', $matches[1]))]);
        }

        if (preg_match('/^The password must be at least (\d+) characters\.$/', $message, $matches) === 1) {
            return __('The password must be at least :count characters.', ['count' => $matches[1]]);
        }

        if (preg_match('/^This file comes from a newer NexusDAV \((.*)\)\. Upgrade this server first\.$/', $message, $matches) === 1) {
            return __('This file comes from a newer NexusDAV (:version). Upgrade this server first.', ['version' => $matches[1]]);
        }

        if (preg_match('/^The file is larger than the maximum upload size of (\d+) MB\.$/', $message, $matches) === 1) {
            return __('The file is larger than the maximum upload size of :size MB.', ['size' => $matches[1]]);
        }

        if (preg_match('/^The (resource name|UID) is longer than (\d+) characters\.$/', $message, $matches) === 1) {
            return $matches[1] === 'UID'
                ? __('The UID is longer than :count characters.', ['count' => $matches[2]])
                : __('The resource name is longer than :count characters.', ['count' => $matches[2]]);
        }

        if (preg_match('/^The name is longer than (\d+) bytes\.$/', $message, $matches) === 1) {
            return __('The name is longer than :count bytes.', ['count' => $matches[1]]);
        }

        if (preg_match('/^The value for (.+) is not valid\.$/', $message, $matches) === 1) {
            return __('The value for :name is not valid.', ['name' => $matches[1]]);
        }

        return $message;
    }
}
