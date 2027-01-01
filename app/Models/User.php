<?php

namespace App\Models;

use App\Services\Dav\DavDataCleaner;
use App\Services\Portal\PortalConfig;
use App\Services\Push\PushSubscriptions;
use App\Services\UserService;
use App\Support\LocaleCatalog;
use App\Support\Principals;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * is_admin, is_active and quota_bytes are not fillable: UserService sets them
 * from its own checked values.
 *
 * @property-read string $principal_uri
 * @property bool $show_week_numbers
 * @property int|null $work_hours_start
 * @property int|null $work_hours_end
 * @property int|null $default_event_minutes
 * @property array<string, mixed>|null $portal_state
 * @property bool $agenda_mail
 */
#[Fillable([
    'username',
    'display_name',
    'email',
    'password',
    'timezone',
    'locale',
])]
#[Hidden(['password', 'app_authentication_secret', 'app_authentication_recovery_codes'])]
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, HasName
{
    public const USERNAME_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,62}$/';

    /** @use HasFactory<UserFactory> */
    use HasFactory, InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery, Notifiable;

    protected static function booted(): void
    {
        static::saving(function (User $user): void {
            if ($user->exists && $user->isDirty('username')) {
                $user->username = $user->getOriginal('username');
            }

            if (! $user->exists && preg_match(self::USERNAME_PATTERN, (string) $user->username) !== 1) {
                throw new InvalidArgumentException('Username must be lowercase and URL-safe.');
            }

            if ($user->is_admin && ! is_string($user->getAttributes()['password'] ?? null)) {
                throw new InvalidArgumentException('An admin must have a password.');
            }
        });

        static::updating(function (User $user): void {
            app(UserService::class)->assertCanSave($user);
        });

        static::deleting(function (User $user): void {
            app(UserService::class)->assertCanDelete($user);
            app(DavDataCleaner::class)->deleteForUser($user);
        });

        static::deleted(function (User $user): void {
            self::forgetSessions($user);
        });

        static::saved(function (User $user): void {
            // A disabled user's devices stop getting push messages; they
            // register again once the user is enabled and syncs.
            if ($user->wasChanged('is_active') && ! $user->is_active) {
                app(PushSubscriptions::class)->forgetUser((int) $user->getKey());
            }

            // Being refused does not end a session, and its idle time keeps
            // moving; enabling or promoting the user again must not bring it
            // back without a new sign-in.
            if (($user->wasChanged('is_active') && ! $user->is_active) || ($user->wasChanged('is_admin') && ! $user->is_admin)) {
                self::forgetSessions($user);
            }

            if (! $user->wasChanged(['display_name', 'email']) && $user->principal()->exists()) {
                return;
            }

            app(UserService::class)->syncPrincipal($user);
        });
    }

    /**
     * The last-admin check runs in the updating hook. Keep the admin lock
     * until this write commits, or a second demotion can pass the same count.
     */
    public function save(array $options = []): bool
    {
        return app(UserService::class)->withAdminLock(
            fn (): bool => parent::save($options) !== false,
        );
    }

    public function delete()
    {
        return app(UserService::class)->withAdminLock(fn () => parent::delete());
    }

    private static function forgetSessions(User $user): void
    {
        if (config('session.driver') === 'database') {
            DB::table((string) config('session.table', 'sessions'))->where('user_id', $user->getKey())->delete();
        }
    }

    /**
     * A blank password must not reach the hasher. Argon2id('') would accept a blank login.
     */
    protected function setPasswordAttribute(mixed $value): void
    {
        if (! is_string($value) || $value === '') {
            $value = null;
        }

        $this->attributes['password'] = $this->castAttributeAsHashedString('password', $value);
    }

    /**
     * DAV and the admin login match the email without case, so it is stored
     * in lower case. users_email_lower_unique backs this in the database.
     */
    protected function setEmailAttribute(mixed $value): void
    {
        $this->attributes['email'] = is_string($value) ? mb_strtolower(trim($value)) : $value;
    }

    /**
     * @return HasOne<Principal, $this>
     */
    public function principal(): HasOne
    {
        return $this->hasOne(Principal::class);
    }

    /**
     * @return HasMany<AppPassword, $this>
     */
    public function appPasswords(): HasMany
    {
        return $this->hasMany(AppPassword::class);
    }

    /**
     * @return HasMany<Passkey, $this>
     */
    public function passkeys(): HasMany
    {
        return $this->hasMany(Passkey::class);
    }

    /**
     * calendarinstances and addressbooks store principals/{username}, not users.id.
     */
    protected function principalUri(): Attribute
    {
        return Attribute::get(fn (): string => Principals::PREFIX.$this->username);
    }

    public static function forPrincipal(string $principalUri): ?self
    {
        $username = Principals::username($principalUri);

        return $username === null ? null : self::query()->where('username', $username)->first();
    }

    /**
     * @return HasMany<CalendarInstance, $this>
     */
    public function calendarInstances(): HasMany
    {
        // Owned calendars only. A calendar shared with this user is also a
        // calendarinstances row of theirs, with access 2 or 3.
        return $this->hasMany(CalendarInstance::class, 'principaluri', 'principal_uri')
            ->where('access', CalendarInstance::OWNER);
    }

    /**
     * @return HasMany<AddressBook, $this>
     */
    public function addressBooks(): HasMany
    {
        return $this->hasMany(AddressBook::class, 'principaluri', 'principal_uri');
    }

    /**
     * admin: active admins. portal: active users with a password, while the
     * Portal switch is on.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return match ($panel->getId()) {
            'admin' => $this->is_admin && $this->is_active,
            'portal' => $this->is_active && $this->hasPassword() && PortalConfig::enabled(),
            default => false,
        };
    }

    /**
     * A password link of this panel may set the password (PR 96). Unlike
     * canAccessPanel(), the portal does not need a password yet: the link
     * is how a new user chooses one.
     */
    public function canSetPasswordOn(string $panel): bool
    {
        return match ($panel) {
            'admin' => $this->is_admin && $this->is_active,
            'portal' => $this->is_active && PortalConfig::enabled(),
            default => false,
        };
    }

    /**
     * The main password is set. It signs in to the portal and the admin
     * panel, never to DAV.
     */
    public function hasPassword(): bool
    {
        $password = $this->getAttributes()['password'] ?? null;

        return is_string($password) && $password !== '';
    }

    /**
     * Two-factor sign-in is on (PR 107). Reads the stored column without
     * decrypting it, so it also works when APP_KEY changed.
     */
    public function hasTwoFactor(): bool
    {
        $secret = $this->getAttributes()['app_authentication_secret'] ?? null;

        return is_string($secret) && $secret !== '';
    }

    /**
     * Turns two-factor sign-in off: the secret and the recovery codes go.
     */
    public function clearTwoFactor(): void
    {
        $this->forceFill([
            'app_authentication_secret' => null,
            'app_authentication_recovery_codes' => null,
        ])->save();
    }

    /**
     * A secret stored under another APP_KEY cannot be read: the sign-in is
     * refused, and the log says which account, never the value.
     */
    public function getAppAuthenticationSecret(): ?string
    {
        try {
            return $this->app_authentication_secret;
        } catch (DecryptException $exception) { // @phpstan-ignore catch.neverThrown (the encrypted cast throws it on read)
            Log::error('Two-factor secret cannot be read with the current APP_KEY', ['username' => $this->username]);

            throw $exception;
        }
    }

    /**
     * The account name the authenticator app shows beside NexusDAV.
     */
    public function getAppAuthenticationHolderName(): string
    {
        return $this->username;
    }

    public function getFilamentName(): string
    {
        if ($this->display_name !== '') {
            return $this->display_name;
        }

        if ($this->username !== '') {
            return $this->username;
        }

        return $this->email;
    }

    /**
     * The users table has no remember_token column. Ignore the value so
     * remember-me does not UPDATE a missing field.
     */
    public function setRememberToken($value): void {}

    public function resolvedTimezone(): string
    {
        $timezone = $this->timezone;

        if (is_string($timezone) && $timezone !== '') {
            return $timezone;
        }

        return (string) config('nexusdav.default_timezone');
    }

    /**
     * The admin panel language: the user's own choice while it is still a
     * shipped language, else the server default, else English.
     */
    public function resolvedLocale(): string
    {
        $catalog = app(LocaleCatalog::class);

        return $catalog->supports($this->locale) ? (string) $this->locale : $catalog->default();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_admin' => 'boolean',
            'is_active' => 'boolean',
            'quota_bytes' => 'integer',
            'collections_provisioned' => 'boolean',
            'show_week_numbers' => 'boolean',
            'work_hours_start' => 'integer',
            'work_hours_end' => 'integer',
            'default_event_minutes' => 'integer',
            'portal_state' => 'array',
            'agenda_mail' => 'boolean',
        ];
    }
}
