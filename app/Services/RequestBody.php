<?php

namespace App\Services;

use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;

/**
 * A request body copied into php://temp, which moves to disk past 2 MB, and
 * capped at post_max_size whatever Content-Length says. A chunked body has
 * no Content-Length, so Laravel's ValidatePostSize never refuses it; this
 * cap does. The copy becomes the request's content, so later readers and a
 * replayed DAV write use it instead of php://input.
 */
class RequestBody
{
    private const ATTRIBUTE = 'nexusdav.request_body';

    private const CHUNK = 1048576;

    /**
     * @return resource
     *
     * @throws PostTooLargeException
     */
    public function buffer(Request $request): mixed
    {
        $buffered = $request->attributes->get(self::ATTRIBUTE);

        if (is_resource($buffered)) {
            rewind($buffered);

            return $buffered;
        }

        $max = $this->maxBytes();
        $source = $request->getContent(true);
        $copy = fopen('php://temp', 'r+b');

        if ($copy === false) {
            throw new \RuntimeException('Could not open a temporary stream for the request body.');
        }

        $size = 0;

        while (! feof($source)) {
            $chunk = fread($source, self::CHUNK);

            if ($chunk === false || $chunk === '') {
                break;
            }

            $size += strlen($chunk);

            if ($max > 0 && $size > $max) {
                fclose($copy);

                throw new PostTooLargeException('The POST data is too large.');
            }

            fwrite($copy, $chunk);
        }

        rewind($copy);
        (function () use ($copy): void {
            $this->content = $copy;
        })->call($request);
        $request->attributes->set(self::ATTRIBUTE, $copy);

        return $copy;
    }

    /**
     * PHP's post_max_size in bytes; 0 means no limit.
     */
    public function maxBytes(): int
    {
        $value = trim((string) ini_get('post_max_size'));

        if (is_numeric($value)) {
            return (int) $value;
        }

        $number = (int) $value;

        return match (strtoupper(substr($value, -1))) {
            'K' => $number * 1024,
            'M' => $number * 1048576,
            'G' => $number * 1073741824,
            default => $number,
        };
    }
}
