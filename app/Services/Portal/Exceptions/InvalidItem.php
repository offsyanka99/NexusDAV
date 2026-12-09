<?php

namespace App\Services\Portal\Exceptions;

use App\Support\PanelErrorTranslator;
use Sabre\DAV\Exception as DavException;

/**
 * Data the CalDAV or CardDAV rules refuse, a component the calendar does
 * not take, or a name the file rules refuse. The message is sabre's (or
 * ours, in the same style), shown as the body.
 */
final class InvalidItem extends PortalException
{
    /**
     * FileStorage speaks sabre's exceptions (a refused name, the upload
     * limit, a full disk); the portal shows their message.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $operation
     * @return TResult
     */
    public static function fromDav(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (DavException $exception) {
            throw new self($exception->getMessage(), 0, $exception);
        }
    }

    public function title(): string
    {
        return __('This could not be saved.');
    }

    public function body(): string
    {
        return PanelErrorTranslator::translate($this->getMessage());
    }
}
