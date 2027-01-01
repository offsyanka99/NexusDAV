<?php

namespace App\Services\Auth;

use RuntimeException;

/**
 * A passkey ceremony that did not pass. The message is fixed text for the
 * user; what the browser sent is never part of it. $userId is the account
 * the passkey belongs to, when it was found. $failure is false when nothing
 * was checked (the request expired), so it is not a failed sign-in.
 */
final class PasskeyRejected extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $userId = null, public readonly bool $failure = true)
    {
        parent::__construct($message);
    }
}
