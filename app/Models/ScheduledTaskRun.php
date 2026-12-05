<?php

namespace App\Models;

use App\Services\Backup\BackupTargetFailed;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One run of a scheduled task (PR 71): queued when it is handed to the
 * worker, then running, then a result. The summary is a translation key with
 * its parameters (counts only), one of the runner's REASON_ codes, or the
 * exception's class for a failure.
 *
 * @property int $id
 * @property string $task
 * @property string $trigger
 * @property string $status
 * @property string|null $summary
 * @property array<string, int|float|string>|null $summary_parameters
 * @property CarbonImmutable $queued_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property int|null $duration_ms
 */
class ScheduledTaskRun extends Model
{
    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const OK = 'ok';

    public const WARNING = 'warning';

    public const FAILED = 'failed';

    public const SKIPPED = 'skipped';

    public const TRIGGER_SCHEDULED = 'scheduled';

    public const TRIGGER_CATCH_UP = 'catch-up';

    public const TRIGGER_MANUAL = 'manual';

    public const TRIGGER_START_UP = 'start-up';

    public const KEEP = 30;

    /**
     * Summaries the runner writes itself.
     */
    public const REASON_OVERLAP = 'overlap';

    public const REASON_NEVER_STARTED = 'never-started';

    public const REASON_STOPPED = 'stopped';

    public const REASON_TIMEOUT = 'timeout';

    public const REASON_UNKNOWN_TASK = 'unknown-task';

    public $timestamps = false;

    protected $guarded = [];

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
            self::REASON_OVERLAP => __('Skipped: another run of this task was still going.'),
            self::REASON_NEVER_STARTED => __('The worker never started this run.'),
            self::REASON_STOPPED => __('This run stopped before it finished.'),
            self::REASON_TIMEOUT => __('The run took longer than its time limit.'),
            self::REASON_UNKNOWN_TASK => __('This task no longer exists.'),
            default => null,
        };

        if ($reason !== null) {
            return $reason;
        }

        // A failure keeps only the exception's class (AGENTS.md rule 5).
        if ($this->status === self::FAILED) {
            return __('Error: :type', ['type' => $this->summary]);
        }

        $parameters = $this->summary_parameters ?? [];

        if (isset($parameters['reason']) && is_string($parameters['reason'])) {
            $parameters['reason'] = BackupTargetFailed::label($parameters['reason']);
        }

        return isset($parameters['count']) && is_numeric($parameters['count'])
            ? trans_choice($this->summary, (int) $parameters['count'], $parameters)
            : __($this->summary, $parameters);
    }

    protected function casts(): array
    {
        return [
            'summary_parameters' => 'array',
            'queued_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'duration_ms' => 'integer',
        ];
    }
}
