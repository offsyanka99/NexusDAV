<?php

namespace App\Services\Portal\Exceptions;

/**
 * A file or folder, or a calendar item or its calendar, a WebDAV client
 * holds a lock on.
 */
final class LockedItem extends PortalException
{
    public function __construct(public readonly bool $forFile = true)
    {
        parent::__construct($forFile ? 'The file is locked.' : 'The item is locked.');
    }

    public function title(): string
    {
        return $this->forFile ? __('Another app is editing this file.') : __('Another app is editing this item.');
    }

    public function body(): string
    {
        return __('Try again when it is done.');
    }
}
