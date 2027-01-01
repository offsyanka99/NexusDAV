<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $occurred_at
 * @property string $source
 * @property string $kind
 * @property string $ip
 * @property string $username
 * @property string|null $public_id
 * @property string|null $request_id
 * @property string $method
 * @property string $path
 * @property int $status
 * @property string $reason
 * @property int $repeat_count
 * @property int $bucket
 * @property string|null $actor
 */
#[Fillable([
    'occurred_at',
    'source',
    'kind',
    'ip',
    'username',
    'public_id',
    'request_id',
    'method',
    'path',
    'status',
    'reason',
    'repeat_count',
    'bucket',
    'actor',
])]
class DiagnosticEvent extends Model
{
    public const SOURCE_ADMIN = 'admin';

    public const SOURCE_DAV = 'dav';

    public const SOURCE_PORTAL = 'portal';

    public const SOURCE_MAIL = 'mail';

    /**
     * The AI agent endpoint, /mcp.
     */
    public const SOURCE_AGENT = 'agent';

    public const KIND_AUTH_FAILED = 'auth_failed';

    public const KIND_HTTP_ERROR = 'http_error';

    /**
     * Mail that was not sent because outbound email is off (PR 98): one row
     * per user, reason and hour, counting the messages.
     */
    public const KIND_MAIL_NOT_SENT = 'mail_not_sent';

    /**
     * An admin changed another user's account (PR 107): username is the
     * account, actor the admin.
     */
    public const KIND_ACCOUNT_CHANGE = 'account_change';

    public const REASON_TWO_FACTOR_CLEARED = 'two-factor cleared';

    public const REASON_PASSKEYS_REMOVED = 'passkeys removed';

    public const REASON_INVITATIONS_MAIL_OFF = 'invitations: email off';

    public const REASON_REMINDERS_MAIL_OFF = 'reminders: email off';

    /**
     * "Forgot password?" and the set-password page over their limit (PR 120).
     */
    public const REASON_PASSWORD_LINK_LIMIT = 'password-link: too many';

    public const REASON_PASSWORD_SET_LIMIT = 'password-set: too many';

    /**
     * The factory-reset password confirmation over its limit (L-5).
     */
    public const REASON_FACTORY_RESET_LIMIT = 'factory-reset: too many';

    /**
     * Summary row for one address once it passed diagnostics.max_rows_per_address in a window.
     */
    public const REASON_MANY_USERNAMES = 'many usernames';

    /**
     * Summary row for DAV errors from one address past the same limit.
     */
    public const REASON_MANY_REQUESTS = 'many requests';

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'status' => 'integer',
            'repeat_count' => 'integer',
            'bucket' => 'integer',
        ];
    }
}
