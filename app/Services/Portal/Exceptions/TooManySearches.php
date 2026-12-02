<?php

namespace App\Services\Portal\Exceptions;

/**
 * The sharee search was used more than its limit allows (PR 67), so it
 * cannot be used to list every user of a large server.
 */
final class TooManySearches extends PortalException
{
    public function __construct()
    {
        parent::__construct('Too many searches.');
    }

    public function title(): string
    {
        return __('Too many searches.');
    }

    public function body(): string
    {
        return __('Wait a moment and try again.');
    }
}
