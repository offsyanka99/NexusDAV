<?php

namespace App\Services;

use App\Exceptions\ResetBusyException;
use RuntimeException;
use Throwable;

/**
 * Requests in flight when a factory reset starts. Every request holds a
 * shared lock on a file next to the reset flag, taken before it checks the
 * flag and kept until it ends. The reset sets the flag, then waits for an
 * exclusive lock: a request that passed the check before the flag has
 * finished before any file or row is touched, and a later one sees the flag.
 *
 * Without the folder of the flag (no file storage yet) requests are not
 * counted, as there is nothing a reset could race with.
 */
class ResetGate
{
    private const NAME = '.nexusdav-requests.lock';

    /** @var resource|null */
    private $held = null;

    public function __construct(private ResetFlag $flag) {}

    /**
     * False while a reset holds the gate.
     */
    public function enter(): bool
    {
        if ($this->held !== null) {
            return true;
        }

        $handle = $this->open();

        if ($handle === null) {
            return true;
        }

        if (! flock($handle, LOCK_SH | LOCK_NB)) {
            fclose($handle);

            return false;
        }

        $this->held = $handle;

        return true;
    }

    public function leave(): void
    {
        if ($this->held === null) {
            return;
        }

        flock($this->held, LOCK_UN);
        fclose($this->held);
        $this->held = null;
    }

    /**
     * Waits until no other request holds the gate. Call after the flag is
     * set. The caller's own request stops counting.
     *
     * @throws ResetBusyException when requests are still running after the wait
     */
    public function drain(): void
    {
        $this->leave();
        $handle = $this->open() ?? throw new RuntimeException('Could not open the request lock.');

        try {
            $deadline = microtime(true) + $this->waitSeconds();

            while (! flock($handle, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) {
                    throw new ResetBusyException('Requests that started before the reset are still running.');
                }

                usleep(100_000);
            }

            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
    }

    public function path(): string
    {
        return dirname($this->flag->path()).'/'.self::NAME;
    }

    protected function waitSeconds(): int
    {
        return 30;
    }

    /**
     * @return resource|null
     */
    private function open()
    {
        try {
            $path = $this->path();
        } catch (Throwable) {
            return null;
        }

        if (! is_dir(dirname($path))) {
            return null;
        }

        $handle = @fopen($path, 'c');

        return $handle === false ? null : $handle;
    }
}
