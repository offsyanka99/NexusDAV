<?php

namespace App\Models;

use App\Models\Concerns\BelongsToGeneratedCalendar;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The feed of an external calendar. Its events are a read-only copy that
 * ExternalCalendarService writes. The address is encrypted with APP_KEY.
 *
 * @property int $id
 * @property int $calendar_id
 * @property string $url
 * @property string|null $etag
 * @property string|null $last_modified
 * @property int|null $refresh_minutes
 * @property Carbon|null $last_attempt_at
 * @property Carbon|null $last_success_at
 * @property Carbon|null $next_refresh_at
 * @property string|null $last_error
 * @property int $failures
 */
class ExternalCalendar extends Model
{
    use BelongsToGeneratedCalendar;

    protected $fillable = ['calendar_id', 'url', 'etag', 'last_modified', 'refresh_minutes', 'last_attempt_at', 'last_success_at', 'next_refresh_at', 'last_error', 'failures'];

    protected $hidden = ['url'];

    protected function casts(): array
    {
        return [
            'calendar_id' => 'integer',
            'url' => 'encrypted',
            'refresh_minutes' => 'integer',
            'last_attempt_at' => 'datetime',
            'last_success_at' => 'datetime',
            'next_refresh_at' => 'datetime',
            'failures' => 'integer',
        ];
    }
}
