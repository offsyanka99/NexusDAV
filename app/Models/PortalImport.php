<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One import handed to the queue worker (PR 83). A file over the threshold
 * is stored aside and imported here; the page reads this row for progress
 * and for the result. The summary is a reason code, the exception's class,
 * or a portal message (a translation key). Never a path.
 *
 * @property int $id
 * @property int $user_id
 * @property string $type
 * @property int $collection_id
 * @property string $collection_name
 * @property bool $replace
 * @property string $status
 * @property bool $cancel
 * @property int $bytes
 * @property int $processed
 * @property array<string, mixed>|null $result
 * @property string|null $summary
 * @property CarbonImmutable $queued_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $seen_at
 */
class PortalImport extends Model
{
    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const FINISHED = 'finished';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    public const REASON_STOPPED = 'stopped';

    public const REASON_NEVER_STARTED = 'never-started';

    public const REASON_TIMEOUT = 'timeout';

    /**
     * Rows kept for each user, as the scheduler keeps runs of a task.
     */
    public const KEEP = 30;

    /**
     * A file larger than this is imported by the worker. A file of this size
     * or smaller is imported while the page waits.
     */
    public const QUEUED_FROM = 20 * 1048576;

    public $timestamps = false;

    protected $guarded = [];

    /**
     * Tests set `nexusdav.import.queued_from` to an int. There is no setting.
     */
    public static function queuedFrom(): int
    {
        $configured = config('nexusdav.import.queued_from');

        return is_int($configured) ? $configured : self::QUEUED_FROM;
    }

    public function isFinished(): bool
    {
        return ! in_array($this->status, [self::QUEUED, self::RUNNING], true);
    }

    /**
     * The summary in the reader's language.
     */
    public function summaryText(): ?string
    {
        if ($this->summary === null || $this->summary === '') {
            return null;
        }

        $reason = match ($this->summary) {
            self::REASON_STOPPED => __('The import stopped before it finished.'),
            self::REASON_NEVER_STARTED => __('The worker never started this import.'),
            self::REASON_TIMEOUT => __('The import took longer than its time limit.'),
            default => null,
        };

        if ($reason !== null) {
            return $reason;
        }

        if ($this->status === self::FAILED && preg_match('/^[A-Za-z0-9_]+$/', $this->summary) === 1) {
            return __('Error: :type', ['type' => $this->summary]);
        }

        return __($this->summary);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'replace' => 'boolean',
            'cancel' => 'boolean',
            'bytes' => 'integer',
            'processed' => 'integer',
            'result' => 'array',
            'queued_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'seen_at' => 'immutable_datetime',
        ];
    }
}
