<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The read-only link of one calendar, made by its owner (CalendarLinks).
 *
 * @property int $id
 * @property int $calendar_id
 * @property int $user_id
 * @property string $token_hash
 * @property string $token
 * @property Carbon|null $last_used_at
 * @property Carbon|null $created_at
 */
class CalendarLink extends Model
{
    protected $fillable = ['calendar_id', 'user_id', 'token_hash', 'token', 'last_used_at'];

    protected $hidden = ['token', 'token_hash'];

    protected function casts(): array
    {
        return [
            'calendar_id' => 'integer',
            'user_id' => 'integer',
            'token' => 'encrypted',
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
