<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Requests that started before a factory reset were still running when it
 * stopped waiting for them. Nothing was changed.
 */
final class ResetBusyException extends RuntimeException {}
