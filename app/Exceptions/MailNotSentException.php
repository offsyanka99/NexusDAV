<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A mail the SMTP server did not take. The message is the class of the
 * transport error only, so failed_jobs holds no host, username or answer.
 */
class MailNotSentException extends RuntimeException {}
