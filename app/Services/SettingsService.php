<?php

namespace App\Services;

use App\Models\Setting;
use App\Services\Scheduling\CronSchedule;
use App\Services\Scheduling\ScheduledTasks;
use App\Support\LocaleCatalog;
use App\Support\PanelSessions;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Settings changed on the Settings and Configuration pages.
 *
 * Each setting maps to one config key and one environment variable. The
 * config files read that variable, so it wins whenever it is set, and the
 * panel shows the field as locked. Otherwise a saved value replaces the
 * config default in apply(), which runs at every boot after config (cached
 * or not) is loaded. Saved values are cached outside the database, so a DAV
 * request does not query them; saving clears that cache.
 */
final class SettingsService
{
    public const LOG_LEVELS = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];

    /**
     * `secret` keeps a setting out of the settings file (SettingsTransfer),
     * and its saved value is encrypted with APP_KEY. A `string` or `email`
     * setting is at most `max` characters (255 by default).
     * The schedules of scheduled tasks are not listed here: see definitions().
     *
     * @var array<string, array{config: string, env: string, type: string, default?: mixed, min?: int, max?: int, options?: list<string>, secret?: bool}>
     */
    public const DEFINITIONS = [
        'caldav' => ['config' => 'nexusdav.features.caldav', 'env' => 'NEXUSDAV_CALDAV', 'type' => 'bool', 'default' => true],
        'carddav' => ['config' => 'nexusdav.features.carddav', 'env' => 'NEXUSDAV_CARDDAV', 'type' => 'bool', 'default' => true],
        'tasks' => ['config' => 'nexusdav.features.tasks', 'env' => 'NEXUSDAV_TASKS', 'type' => 'bool', 'default' => true],
        'notes' => ['config' => 'nexusdav.features.notes', 'env' => 'NEXUSDAV_NOTES', 'type' => 'bool', 'default' => true],
        'sharing' => ['config' => 'nexusdav.features.sharing', 'env' => 'NEXUSDAV_SHARING', 'type' => 'bool', 'default' => true],
        'calendar_links' => ['config' => 'nexusdav.features.calendar_links', 'env' => 'NEXUSDAV_CALENDAR_LINKS', 'type' => 'bool', 'default' => false],
        'external_calendars' => ['config' => 'nexusdav.features.external_calendars', 'env' => 'NEXUSDAV_EXTERNAL_CALENDARS', 'type' => 'bool', 'default' => false],
        'ai_agents' => ['config' => 'nexusdav.features.ai_agents', 'env' => 'NEXUSDAV_AI_AGENTS', 'type' => 'bool', 'default' => false],
        'files' => ['config' => 'nexusdav.features.files', 'env' => 'NEXUSDAV_FILES', 'type' => 'bool', 'default' => false],
        'files_max_upload_mb' => ['config' => 'nexusdav.files.max_upload_mb', 'env' => 'NEXUSDAV_FILES_MAX_UPLOAD_MB', 'type' => 'int', 'min' => 1, 'max' => 102400, 'default' => 128],
        'push' => ['config' => 'nexusdav.features.push', 'env' => 'NEXUSDAV_PUSH', 'type' => 'bool', 'default' => false],
        'push_files' => ['config' => 'nexusdav.push.files', 'env' => 'NEXUSDAV_PUSH_FILES', 'type' => 'bool', 'default' => false],
        'push_max_subscriptions' => ['config' => 'nexusdav.push.max_subscriptions', 'env' => 'NEXUSDAV_PUSH_MAX_SUBSCRIPTIONS', 'type' => 'int', 'min' => 1, 'max' => 10000, 'default' => 100],
        'push_allow_private' => ['config' => 'nexusdav.push.allow_private', 'env' => 'NEXUSDAV_PUSH_ALLOW_PRIVATE', 'type' => 'bool', 'default' => false],
        'push_log_level' => ['config' => 'nexusdav.push.log_level', 'env' => 'NEXUSDAV_PUSH_LOG_LEVEL', 'type' => 'choice', 'options' => self::LOG_LEVELS, 'default' => 'info'],
        'default_locale' => ['config' => 'nexusdav.default_locale', 'env' => 'NEXUSDAV_LOCALE', 'type' => 'locale', 'default' => 'en'],
        'log_level' => ['config' => 'logging.channels.stderr.level', 'env' => 'LOG_LEVEL', 'type' => 'choice', 'options' => self::LOG_LEVELS, 'default' => 'debug'],
        'timezone' => ['config' => 'nexusdav.default_timezone', 'env' => 'NEXUSDAV_TIMEZONE', 'type' => 'timezone', 'default' => 'UTC'],
        'time_format' => ['config' => 'nexusdav.time_format', 'env' => 'NEXUSDAV_TIME_FORMAT', 'type' => 'choice', 'options' => ['24', '12'], 'default' => '24'],
        'week_start' => ['config' => 'nexusdav.week_start', 'env' => 'NEXUSDAV_WEEK_START', 'type' => 'int', 'min' => 0, 'max' => 6, 'default' => 1],
        'rate_limit_max_attempts' => ['config' => 'nexusdav.rate_limit.max_attempts', 'env' => 'NEXUSDAV_RATE_LIMIT_MAX_ATTEMPTS', 'type' => 'int', 'min' => 1, 'max' => 100, 'default' => 5],
        'rate_limit_per_address' => ['config' => 'nexusdav.rate_limit.max_attempts_per_address', 'env' => 'NEXUSDAV_RATE_LIMIT_PER_ADDRESS', 'type' => 'int', 'min' => 1, 'max' => 1000, 'default' => 20],
        'rate_limit_per_account' => ['config' => 'nexusdav.rate_limit.max_attempts_per_account', 'env' => 'NEXUSDAV_RATE_LIMIT_PER_ACCOUNT', 'type' => 'int', 'min' => 5, 'max' => 1000, 'default' => 30],
        'rate_limit_decay_seconds' => ['config' => 'nexusdav.rate_limit.decay_seconds', 'env' => 'NEXUSDAV_RATE_LIMIT_DECAY_SECONDS', 'type' => 'int', 'min' => 10, 'max' => 3600, 'default' => 60],
        'session_lifetime' => ['config' => 'nexusdav.admin.session_lifetime', 'env' => 'SESSION_LIFETIME', 'type' => 'int', 'min' => 5, 'max' => 10080, 'default' => 120],
        'portal' => ['config' => 'nexusdav.portal.enabled', 'env' => 'NEXUSDAV_PORTAL', 'type' => 'bool', 'default' => true],
        'portal_log_level' => ['config' => 'nexusdav.portal.log_level', 'env' => 'NEXUSDAV_PORTAL_LOG_LEVEL', 'type' => 'choice', 'options' => self::LOG_LEVELS, 'default' => 'info'],
        'portal_session_lifetime' => ['config' => 'nexusdav.portal.session_lifetime', 'env' => 'NEXUSDAV_PORTAL_SESSION_LIFETIME', 'type' => 'int', 'min' => 5, 'max' => 10080, 'default' => 480],
        'session_secure_cookie' => ['config' => 'session.secure', 'env' => 'SESSION_SECURE_COOKIE', 'type' => 'bool'],
        'diagnostics_retention_days' => ['config' => 'nexusdav.diagnostics.retention_days', 'env' => 'NEXUSDAV_DIAGNOSTICS_RETENTION_DAYS', 'type' => 'int', 'min' => 1, 'max' => 365, 'default' => 30],
        'files_min_free_mb' => ['config' => 'nexusdav.files.min_free_mb', 'env' => 'NEXUSDAV_FILES_MIN_FREE_MB', 'type' => 'int', 'min' => 0, 'max' => 1048576, 'default' => 1024],
        'trash_days' => ['config' => 'nexusdav.trash.days', 'env' => 'NEXUSDAV_TRASH_DAYS', 'type' => 'int', 'min' => 1, 'max' => 3650, 'default' => 30],
        'notification_seconds' => ['config' => 'nexusdav.notifications.seconds', 'env' => 'NEXUSDAV_NOTIFICATION_SECONDS', 'type' => 'int', 'min' => 0, 'max' => 300, 'default' => 6],
        'sync_history_days' => ['config' => 'nexusdav.sync_history.retention_days', 'env' => 'NEXUSDAV_SYNC_HISTORY_DAYS', 'type' => 'int', 'min' => 1, 'max' => 3650, 'default' => 90],
        'backup' => ['config' => 'nexusdav.backup.enabled', 'env' => 'NEXUSDAV_BACKUP', 'type' => 'bool', 'default' => true],
        'backup_keep' => ['config' => 'nexusdav.backup.keep', 'env' => 'NEXUSDAV_BACKUP_KEEP', 'type' => 'int', 'min' => 1, 'max' => 365, 'default' => 7],
        'backup_files' => ['config' => 'nexusdav.backup.files', 'env' => 'NEXUSDAV_BACKUP_FILES', 'type' => 'bool', 'default' => false],
        'backup_target' => ['config' => 'nexusdav.backup.target.type', 'env' => 'NEXUSDAV_BACKUP_TARGET', 'type' => 'choice', 'options' => ['off', 'folder', 'url'], 'default' => 'off'],
        'backup_target_path' => ['config' => 'nexusdav.backup.target.path', 'env' => 'NEXUSDAV_BACKUP_TARGET_PATH', 'type' => 'string', 'max' => 1000, 'default' => ''],
        'backup_target_url' => ['config' => 'nexusdav.backup.target.url', 'env' => 'NEXUSDAV_BACKUP_TARGET_URL', 'type' => 'string', 'max' => 1000, 'default' => ''],
        'backup_target_username' => ['config' => 'nexusdav.backup.target.username', 'env' => 'NEXUSDAV_BACKUP_TARGET_USERNAME', 'type' => 'string', 'default' => ''],
        'backup_target_password' => ['config' => 'nexusdav.backup.target.password', 'env' => 'NEXUSDAV_BACKUP_TARGET_PASSWORD', 'type' => 'string', 'secret' => true, 'default' => ''],
        'backup_target_host_key' => ['config' => 'nexusdav.backup.target.host_key', 'env' => 'NEXUSDAV_BACKUP_TARGET_HOST_KEY', 'type' => 'string', 'max' => 100, 'default' => ''],
        'backup_target_keep' => ['config' => 'nexusdav.backup.target.keep', 'env' => 'NEXUSDAV_BACKUP_TARGET_KEEP', 'type' => 'int', 'min' => 0, 'max' => 365, 'default' => 0],
        'mail' => ['config' => 'nexusdav.mail.enabled', 'env' => 'NEXUSDAV_MAIL', 'type' => 'bool', 'default' => false],
        'smtp_host' => ['config' => 'nexusdav.mail.smtp.host', 'env' => 'NEXUSDAV_SMTP_HOST', 'type' => 'string', 'default' => ''],
        'smtp_port' => ['config' => 'nexusdav.mail.smtp.port', 'env' => 'NEXUSDAV_SMTP_PORT', 'type' => 'int', 'min' => 1, 'max' => 65535, 'default' => 587],
        'smtp_encryption' => ['config' => 'nexusdav.mail.smtp.encryption', 'env' => 'NEXUSDAV_SMTP_ENCRYPTION', 'type' => 'choice', 'options' => ['none', 'tls', 'starttls'], 'default' => 'starttls'],
        'smtp_username' => ['config' => 'nexusdav.mail.smtp.username', 'env' => 'NEXUSDAV_SMTP_USERNAME', 'type' => 'string', 'default' => ''],
        'smtp_password' => ['config' => 'nexusdav.mail.smtp.password', 'env' => 'NEXUSDAV_SMTP_PASSWORD', 'type' => 'string', 'secret' => true, 'default' => ''],
        'mail_from_address' => ['config' => 'nexusdav.mail.from.address', 'env' => 'NEXUSDAV_MAIL_FROM_ADDRESS', 'type' => 'email', 'default' => ''],
        'mail_from_name' => ['config' => 'nexusdav.mail.from.name', 'env' => 'NEXUSDAV_MAIL_FROM_NAME', 'type' => 'string', 'max' => 100, 'default' => 'NexusDAV'],
        'mail_login' => ['config' => 'nexusdav.mail.login', 'env' => 'NEXUSDAV_MAIL_LOGIN', 'type' => 'bool', 'default' => false],
        'mail_lockout' => ['config' => 'nexusdav.mail.lockout', 'env' => 'NEXUSDAV_MAIL_LOCKOUT', 'type' => 'bool', 'default' => false],
    ];

    private const CACHE_KEY = 'nexusdav.settings.v1';

    /**
     * DEFINITIONS and the schedule of each scheduled task (type `cron`),
     * which is derived from the task (ScheduledTasks::settingDefinitions()).
     *
     * @return array<string, array{config: string, env: string, type: string, default?: mixed, min?: int, max?: int, options?: list<string>, secret?: bool}>
     */
    public static function definitions(): array
    {
        return self::DEFINITIONS + ScheduledTasks::settingDefinitions();
    }

    /**
     * @var array<string, mixed>|null
     */
    private ?array $stored = null;

    /**
     * The config value of each setting from before a saved value was laid
     * over it, so removing the saved value brings the environment's or the
     * config file's value back in a process that keeps running (the worker).
     *
     * @var array<string, mixed>
     */
    private array $baseline = [];

    /**
     * Current value, after the environment and saved values are applied.
     */
    public function get(string $key): mixed
    {
        $definition = $this->definition($key);

        return $this->normalize($definition, config($definition['config'])) ?? ($definition['default'] ?? null);
    }

    public function isLocked(string $key): bool
    {
        $set = config('nexusdav.env_set', []);

        return is_array($set) && in_array($this->definition($key)['env'], $set, true);
    }

    public function envName(string $key): string
    {
        return $this->definition($key)['env'];
    }

    /**
     * Saves the given values. Locked and unknown keys are ignored, so a
     * forged request cannot override the environment.
     *
     * @param  array<string, mixed>  $values
     */
    public function save(array $values): void
    {
        $writes = [];

        foreach ($values as $key => $raw) {
            if (! isset(self::definitions()[$key]) || $this->isLocked($key)) {
                continue;
            }

            $value = $this->normalize(self::definitions()[$key], $raw);

            if ($value === null) {
                throw new InvalidArgumentException('The value for '.$key.' is not valid.');
            }

            $writes[$key] = $value;
        }

        foreach ($writes as $key => $value) {
            Setting::query()->updateOrCreate(['key' => $key], ['value' => $this->encode($key, $value)]);
        }

        $this->forget();
        $this->apply();
    }

    /**
     * Replaces saved values in one transaction: a value is saved, null
     * deletes the saved value so the default applies again. The cache is
     * cleared only after the commit, so no other request caches the old
     * values again in between. Locked and unknown keys are ignored.
     *
     * @param  array<string, mixed>  $values
     */
    public function replace(array $values): void
    {
        $writes = [];
        $deletes = [];

        foreach ($values as $key => $raw) {
            if (! isset(self::definitions()[$key]) || $this->isLocked($key)) {
                continue;
            }

            if ($raw === null) {
                $deletes[] = $key;

                continue;
            }

            $value = $this->normalize(self::definitions()[$key], $raw);

            if ($value === null) {
                throw new InvalidArgumentException('The value for '.$key.' is not valid.');
            }

            $writes[$key] = $value;
        }

        DB::transaction(function () use ($writes, $deletes): void {
            foreach ($writes as $key => $value) {
                Setting::query()->updateOrCreate(['key' => $key], ['value' => $this->encode($key, $value)]);
            }

            if ($deletes !== []) {
                Setting::query()->whereIn('key', $deletes)->delete();
            }
        });

        $this->forget();
        $this->apply();
    }

    /**
     * Whether a value is saved for the setting, whatever it is.
     */
    public function isSaved(string $key): bool
    {
        $this->definition($key);

        return array_key_exists($key, $this->stored());
    }

    /**
     * The setting's fixed default, or null when it has none (Secure cookies
     * follows APP_URL).
     */
    public function defaultValue(string $key): mixed
    {
        return $this->definition($key)['default'] ?? null;
    }

    /**
     * The value in its stored form, or null when it is not valid here.
     */
    public function normalizeValue(string $key, mixed $raw): mixed
    {
        return $this->normalize($this->definition($key), $raw);
    }

    /**
     * Puts saved values into config for this request. Values that come from
     * the environment are only normalized. A value that is not valid falls
     * back to the default.
     */
    public function apply(): void
    {
        $stored = $this->stored();

        foreach (self::definitions() as $key => $definition) {
            $value = null;

            if (! $this->isLocked($key) && array_key_exists($key, $stored)) {
                $value = $this->normalize($definition, ($definition['secret'] ?? false) ? $this->decrypt($stored[$key]) : $stored[$key]);
            }

            if ($value !== null) {
                if (! array_key_exists($key, $this->baseline)) {
                    $this->baseline[$key] = config($definition['config']);
                }
            } elseif (array_key_exists($key, $this->baseline)) {
                config([$definition['config'] => $this->baseline[$key]]);
                unset($this->baseline[$key]);
            }

            $value ??= $this->normalize($definition, config($definition['config']));
            $value ??= $definition['default'] ?? null;

            if ($value === null) {
                continue;
            }

            config([$definition['config'] => $value]);

            if ($key === 'log_level') {
                $this->applyLogLevel((string) $value);
            }

            // queue:work prints its job lines in this zone, like the log lines
            // (ContainerLineFormatter). The application stays in UTC.
            if ($key === 'timezone') {
                config(['queue.output_timezone' => (string) $value]);
            }
        }

        config(['session.lifetime' => PanelSessions::sessionLifetime()]);
    }

    public function forget(): void
    {
        $this->stored = null;

        try {
            $this->cache()->forget(self::CACHE_KEY);
        } catch (Throwable) {
            // A missing cache directory must not stop a save.
        }
    }

    /**
     * Reads the saved values from the database again, past the cache, and
     * applies them. The queue worker does this before each job: its cache
     * is in its own container, so a save in the panel never clears it, and
     * its process outlives many saves.
     */
    public function reload(): void
    {
        try {
            $this->stored = $this->readDatabase();
        } catch (Throwable) {
            return;
        }

        $this->apply();
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(): array
    {
        if ($this->stored !== null) {
            return $this->stored;
        }

        try {
            $values = $this->cache()->rememberForever(self::CACHE_KEY, fn (): array => $this->readDatabase());
        } catch (Throwable) {
            // Before the first migration the table does not exist yet.
            return [];
        }

        return $this->stored = $values;
    }

    /**
     * @return array<string, mixed>
     */
    private function readDatabase(): array
    {
        $values = [];

        foreach (Setting::query()->pluck('value', 'key') as $key => $json) {
            $values[(string) $key] = json_decode((string) $json, true);
        }

        return $values;
    }

    /**
     * The stored JSON of a value. A secret is stored encrypted, so the
     * database, a backup of it and the settings cache never hold it plain.
     */
    private function encode(string $key, mixed $value): string
    {
        if (self::definitions()[$key]['secret'] ?? false) {
            $value = Crypt::encryptString((string) $value);
        }

        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    /**
     * Null when the value cannot be read, as after APP_KEY changed.
     */
    private function decrypt(mixed $stored): ?string
    {
        if (! is_string($stored)) {
            return null;
        }

        try {
            return Crypt::decryptString($stored);
        } catch (DecryptException) {
            return null;
        }
    }

    private function cache(): Repository
    {
        $store = config('nexusdav.settings_cache_store', 'file');

        return Cache::store(is_string($store) && $store !== '' ? $store : 'file');
    }

    private function applyLogLevel(string $level): void
    {
        $channels = config('logging.channels', []);

        if (! is_array($channels)) {
            return;
        }

        foreach ($channels as $name => $channel) {
            if ($name !== 'slack' && is_array($channel) && array_key_exists('level', $channel)) {
                config(['logging.channels.'.$name.'.level' => $level]);
            }
        }
    }

    /**
     * @return array{config: string, env: string, type: string, default?: mixed, min?: int, max?: int, options?: list<string>, secret?: bool}
     */
    private function definition(string $key): array
    {
        $definitions = self::definitions();

        if (! isset($definitions[$key])) {
            throw new InvalidArgumentException('Unknown setting '.$key.'.');
        }

        return $definitions[$key];
    }

    /**
     * @param  array{config: string, env: string, type: string, default?: mixed, min?: int, max?: int, options?: list<string>, secret?: bool}  $definition
     */
    private function normalize(array $definition, mixed $raw): mixed
    {
        switch ($definition['type']) {
            case 'bool':
                if (is_bool($raw)) {
                    return $raw;
                }

                return is_scalar($raw) ? filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null;

            case 'int':
                if (is_string($raw) && preg_match('/^\s*-?\d{1,9}\s*$/', $raw) === 1) {
                    $raw = (int) $raw;
                }

                if (! is_int($raw)) {
                    return null;
                }

                if ($raw < ($definition['min'] ?? PHP_INT_MIN) || $raw > ($definition['max'] ?? PHP_INT_MAX)) {
                    return null;
                }

                return $raw;

            case 'choice':
                if (! is_scalar($raw)) {
                    return null;
                }

                $raw = strtolower(trim((string) $raw));

                return in_array($raw, $definition['options'] ?? [], true) ? $raw : null;

            case 'timezone':
                return is_string($raw) && in_array($raw, timezone_identifiers_list(), true) ? $raw : null;

            case 'cron':
                return CronSchedule::normalize($raw);

            case 'locale':
                $locale = is_string($raw) ? trim($raw) : '';

                return app(LocaleCatalog::class)->supports($locale) ? $locale : null;

            case 'string':
            case 'email':
                if (! is_string($raw) && ! is_int($raw)) {
                    return null;
                }

                // A password keeps its spaces.
                $raw = ($definition['secret'] ?? false) ? (string) $raw : trim((string) $raw);

                if (preg_match('/[\x00-\x1F\x7F]/', $raw) === 1 || mb_strlen($raw) > ($definition['max'] ?? 255)) {
                    return null;
                }

                if ($definition['type'] === 'email' && $raw !== '' && filter_var($raw, FILTER_VALIDATE_EMAIL) === false) {
                    return null;
                }

                return $raw;
        }

        return null;
    }
}
