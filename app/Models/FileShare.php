<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file or folder of the owner's home shared with another user in the
 * portal (App\Services\Portal\FileShares). The path is relative to the
 * owner's home.
 *
 * @property int $owner_id
 * @property int $sharee_id
 * @property string $path
 * @property string $path_hash
 * @property int $access
 */
#[Fillable([
    'owner_id',
    'sharee_id',
    'path',
    'access',
])]
class FileShare extends Model
{
    public static function hashPath(string $path): string
    {
        return hash('sha256', $path);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function sharee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sharee_id');
    }

    protected static function booted(): void
    {
        static::saving(static function (FileShare $share): void {
            $share->path_hash = self::hashPath($share->path);
        });
    }

    protected function casts(): array
    {
        return [
            'owner_id' => 'integer',
            'sharee_id' => 'integer',
            'access' => 'integer',
        ];
    }
}
