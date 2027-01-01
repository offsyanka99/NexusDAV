<?php

namespace App\Services\Portal\Exceptions;

use App\Support\PanelErrorTranslator;

/**
 * A contact, task or note that was not sent by email: email is off, the
 * hourly limit is reached, or the item is too large for a mail.
 */
final class NotSent extends PortalException
{
    public function title(): string
    {
        return __('The email was not sent.');
    }

    public function body(): string
    {
        return PanelErrorTranslator::translate($this->getMessage());
    }
}
