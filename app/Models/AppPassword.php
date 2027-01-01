<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $revoked_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $last_used_at
 * @property string|null $scopes
 * @property bool $read_only
 * @property string $kind
 */
#[Fillable([
    'user_id',
    'name',
    'public_id',
    'token_hash',
    'scopes',
    'read_only',
    'kind',
    'revoked_at',
    'expires_at',
    'last_used_at',
])]
#[Hidden(['token_hash'])]
class AppPassword extends Model
{
    public const SCOPE_CALENDARS = 'calendars';

    public const SCOPE_CONTACTS = 'contacts';

    public const SCOPE_FILES = 'files';

    public const SCOPES = [self::SCOPE_CALENDARS, self::SCOPE_CONTACTS, self::SCOPE_FILES];

    /**
     * Signs in to /dav only.
     */
    public const KIND_DAV = 'dav';

    /**
     * An AI agent's token: signs in to /mcp only.
     */
    public const KIND_AGENT = 'agent';

    public function isAgent(): bool
    {
        return $this->kind === self::KIND_AGENT;
    }

    public function accessLabel(): string
    {
        return $this->read_only ? __('Read only') : __('Full access');
    }

    /**
     * The scopes this password grants. A null column grants all three.
     *
     * @return list<string>
     */
    public function grantedScopes(): array
    {
        if ($this->scopes === null || $this->scopes === '') {
            return self::SCOPES;
        }

        return array_values(array_intersect(self::SCOPES, explode(',', $this->scopes)));
    }

    public static function labelFor(string $scope): string
    {
        return match ($scope) {
            self::SCOPE_CALENDARS => __('Calendars'),
            self::SCOPE_CONTACTS => __('Contacts'),
            self::SCOPE_FILES => __('Files'),
            default => $scope,
        };
    }

    /**
     * @return array<string, string>
     */
    public static function choices(): array
    {
        return array_combine(self::SCOPES, array_map(self::labelFor(...), self::SCOPES));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'revoked_at' => 'datetime',
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
            'read_only' => 'boolean',
        ];
    }
}
