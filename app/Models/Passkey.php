<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $user_id
 * @property string $name
 * @property string $credential_hash
 * @property string $user_handle
 * @property string $credential
 * @property Carbon|null $last_used_at
 * @property Carbon|null $created_at
 */
#[Fillable([
    'user_id',
    'name',
    'credential_hash',
    'user_handle',
    'credential',
    'last_used_at',
])]
#[Hidden(['credential'])]
class Passkey extends Model
{
    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
        ];
    }
}
