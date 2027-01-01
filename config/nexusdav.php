<?php

use App\Services\AuthThrottle;
use App\Services\Scheduling\ScheduledTasks;
use App\Services\SettingsService;

/*
| Settings that the admin panel can change (Settings and Configuration pages)
| read their environment variable here. When that variable is set, it wins
| and the panel shows the field as locked; otherwise a value saved in the
| panel replaces the default at boot (SettingsService::apply()).
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Version
    |--------------------------------------------------------------------------
    |
    | Shown on the Dashboard. The image sets NEXUSDAV_VERSION at build time.
    |
    */

    'version' => env('NEXUSDAV_VERSION', 'dev'),

    /*
    |--------------------------------------------------------------------------
    | Prometheus metrics
    |--------------------------------------------------------------------------
    |
    | GET /metrics answers only when the token has at least 16 characters and
    | the scrape sends it as a Bearer token. Not a panel setting.
    |
    */

    'metrics' => [
        'token' => env('NEXUSDAV_METRICS_TOKEN', ''),
    ],

    /*
    |--------------------------------------------------------------------------
    | Server time
    |--------------------------------------------------------------------------
    |
    | default_timezone applies when a user's timezone column is null. It is
    | also the zone for new calendars and the display zone of the admin panel.
    | time_format is "24" or "12". week_start is 0 (Sunday) to 6 (Saturday).
    |
    */

    'default_timezone' => env('NEXUSDAV_TIMEZONE', 'UTC'),

    'time_format' => env('NEXUSDAV_TIME_FORMAT', '24'),

    'week_start' => env('NEXUSDAV_WEEK_START', 1),

    'default_locale' => env('NEXUSDAV_LOCALE', 'en'),

    /*
    |--------------------------------------------------------------------------
    | Trusted proxies
    |--------------------------------------------------------------------------
    |
    | Peers whose X-Forwarded-* headers are believed. Unset or blank means
    | the loopback only; a reverse proxy in another container or on another
    | machine must be listed (address or CIDR range, comma separated).
    | "*" trusts every peer; the limiter then cannot tell real client
    | addresses apart, so the per-address limit is turned off.
    |
    */

    'trusted_proxies' => (static function (): string {
        $value = env('TRUSTED_PROXIES');

        if (! is_string($value) || trim($value) === '') {
            return AuthThrottle::DEFAULT_TRUSTED_PROXIES;
        }

        return trim($value);
    })(),

    /*
    |--------------------------------------------------------------------------
    | DAV features
    |--------------------------------------------------------------------------
    |
    | Read by DavServerFactory. CalDAV and CardDAV decide which roots and
    | plugins are loaded. Tasks (VTODO) and notes (VJOURNAL) decide which
    | calendar components a calendar may hold. Sharing decides whether a
    | sharee's copy is listed. Calendar links decides whether an owner may
    | publish a calendar at a secret /ical/ address. Files decides whether
    | /dav/files/ is served. Push decides whether WebDAV-Push is advertised
    | and accepts registrations. AI agents decides whether /mcp answers agent
    | tokens. External calendars decides whether a user may add a calendar
    | that the server copies from an https feed. All are on by default except
    | Calendar links, External calendars, Files, Push and AI agents, which an
    | admin switches on.
    |
    */

    'features' => [
        'caldav' => env('NEXUSDAV_CALDAV', true),
        'carddav' => env('NEXUSDAV_CARDDAV', true),
        'tasks' => env('NEXUSDAV_TASKS', true),
        'notes' => env('NEXUSDAV_NOTES', true),
        'sharing' => env('NEXUSDAV_SHARING', true),
        'calendar_links' => env('NEXUSDAV_CALENDAR_LINKS', false),
        'external_calendars' => env('NEXUSDAV_EXTERNAL_CALENDARS', false),
        'files' => env('NEXUSDAV_FILES', false),
        'push' => env('NEXUSDAV_PUSH', false),
        'ai_agents' => env('NEXUSDAV_AI_AGENTS', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | WebDAV-Push
    |--------------------------------------------------------------------------
    |
    | docs/design/webdav-push.md. files offers push on file folders too.
    | max_subscriptions is per user. allow_private lets a push resource be
    | plain http or on a private network (a self-hosted push service on the
    | LAN). log_level is the lowest level of push log lines.
    |
    */

    'push' => [
        'files' => env('NEXUSDAV_PUSH_FILES', false),
        'max_subscriptions' => env('NEXUSDAV_PUSH_MAX_SUBSCRIPTIONS', 100),
        'allow_private' => env('NEXUSDAV_PUSH_ALLOW_PRIVATE', false),
        'log_level' => env('NEXUSDAV_PUSH_LOG_LEVEL', 'info'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Data folder
    |--------------------------------------------------------------------------
    |
    | Shared by the web container and the queue worker: the reset flag, the
    | request lock and the id of the files volume (files-volume.id) are kept
    | here. The image sets /data. Empty: the folder that holds files.path.
    |
    */

    'data_path' => env('NEXUSDAV_DATA_PATH', ''),

    /*
    |--------------------------------------------------------------------------
    | Files
    |--------------------------------------------------------------------------
    |
    | Each user's file home is a directory under path, created on first use.
    | The image sets /data/files on the data volume; it is not a panel setting.
    | max_upload_mb limits one upload to /dav/files/ (Settings page).
    | min_free_mb is the free space a file write or an import must leave on
    | the volume; below it the write answers 507. 0 turns the check off.
    |
    */

    'files' => [
        'path' => env('NEXUSDAV_FILES_PATH', storage_path('app/files')),
        'max_upload_mb' => env('NEXUSDAV_FILES_MAX_UPLOAD_MB', 128),

        'min_free_mb' => env('NEXUSDAV_FILES_MIN_FREE_MB', 1024),
    ],

    /*
    |--------------------------------------------------------------------------
    | Trash
    |--------------------------------------------------------------------------
    |
    | days is how long a deleted file or folder stays in the owner's trash
    | before the daily empty-trash scheduled task removes it (Settings page).
    |
    */

    'trash' => [
        'days' => env('NEXUSDAV_TRASH_DAYS', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Backups
    |--------------------------------------------------------------------------
    |
    | Archives written by the backup scheduled task. The
    | image sets /data/backups on the data volume; it is not a panel setting.
    | enabled turns backups on or off, keep is how many archives are kept,
    | files whether the file storage is included (Settings page). target is
    | where each archive is copied as well (PR 112): off, a folder mounted
    | into the container, or a WebDAV or SFTP URL.
    |
    */

    'backup' => [
        'enabled' => env('NEXUSDAV_BACKUP', true),
        'path' => env('NEXUSDAV_BACKUP_PATH', storage_path('app/backups')),
        'keep' => env('NEXUSDAV_BACKUP_KEEP', 7),
        'files' => env('NEXUSDAV_BACKUP_FILES', false),
        'target' => [
            'type' => env('NEXUSDAV_BACKUP_TARGET', 'off'),
            'path' => env('NEXUSDAV_BACKUP_TARGET_PATH', ''),
            'url' => env('NEXUSDAV_BACKUP_TARGET_URL', ''),
            'username' => env('NEXUSDAV_BACKUP_TARGET_USERNAME', ''),
            'password' => env('NEXUSDAV_BACKUP_TARGET_PASSWORD', ''),
            'host_key' => env('NEXUSDAV_BACKUP_TARGET_HOST_KEY', ''),
            'keep' => env('NEXUSDAV_BACKUP_TARGET_KEEP', 0),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Rate limiting
    |--------------------------------------------------------------------------
    |
    | Counted per IP and username. Failures from one address do not block
    | that username from a different address. max_attempts_per_address
    | counts failures from one address across all usernames; it applies only
    | when TRUSTED_PROXIES is an explicit list, not "*". max_attempts_per_account
    | counts failed admin and portal sign-ins of one account from any address
    | in an hour; DAV does not use it.
    |
    */

    'rate_limit' => [
        'max_attempts' => env('NEXUSDAV_RATE_LIMIT_MAX_ATTEMPTS', 5),
        'max_attempts_per_address' => env('NEXUSDAV_RATE_LIMIT_PER_ADDRESS', 20),
        'max_attempts_per_account' => env('NEXUSDAV_RATE_LIMIT_PER_ACCOUNT', 30),
        'decay_seconds' => env('NEXUSDAV_RATE_LIMIT_DECAY_SECONDS', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Diagnostics
    |--------------------------------------------------------------------------
    |
    | Rejected logins are stored in diagnostic_events. Expired rows are
    | deleted when a new row is written, at most once per prune interval.
    | The container has no scheduler. One address gets at most
    | max_rows_per_address rows per collapse window; further failures from it
    | are counted on one "many usernames" row.
    |
    */

    'diagnostics' => [
        'retention_days' => env('NEXUSDAV_DIAGNOSTICS_RETENTION_DAYS', 30),
        'collapse_seconds' => 60,
        'max_rows_per_address' => 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | Admin panel
    |--------------------------------------------------------------------------
    |
    | session_lifetime is the minutes without activity in /admin before the
    | signed-in user is signed out (Configuration, Sessions).
    |
    */

    'admin' => [
        'session_lifetime' => env('SESSION_LIFETIME', 120),
    ],

    /*
    |--------------------------------------------------------------------------
    | User portal
    |--------------------------------------------------------------------------
    |
    | docs/design/user-portal.md. enabled is the Portal switch (on since 2.0.0): off, every
    | portal address redirects to /admin. log_level is the lowest level of
    | portal log lines. session_lifetime is the minutes without activity in
    | the portal before the user is signed out. Both panels share one session,
    | which lives for the longer of the two lifetimes while the portal is on.
    |
    */

    'portal' => [
        'enabled' => env('NEXUSDAV_PORTAL', true),
        'log_level' => env('NEXUSDAV_PORTAL_LOG_LEVEL', 'info'),
        'session_lifetime' => env('NEXUSDAV_PORTAL_SESSION_LIFETIME', 480),
    ],

    /*
    |--------------------------------------------------------------------------
    | Admin panel notifications
    |--------------------------------------------------------------------------
    |
    | Seconds before a success or info message closes by itself. 0 keeps it
    | until the admin closes it. Errors and warnings always stay.
    |
    */

    'notifications' => [
        'seconds' => env('NEXUSDAV_NOTIFICATION_SECONDS', 6),
    ],

    /*
    |--------------------------------------------------------------------------
    | Sync history
    |--------------------------------------------------------------------------
    |
    | Change rows for calendars and address books older than the retention
    | are deleted by the prune-sync-history scheduled task, in batches. A
    | client whose token is older than the rows still kept is told to sync
    | again.
    |
    */

    'sync_history' => [
        'retention_days' => env('NEXUSDAV_SYNC_HISTORY_DAYS', 90),
        'prune_batch' => 1000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Outbound email
    |--------------------------------------------------------------------------
    |
    | One SMTP account sends every mail, from the queue worker. Encryption is
    | "none" (plain, no STARTTLS), "tls" (implicit TLS, usually port 465) or
    | "starttls" (STARTTLS required, usually port 587). The password set in
    | the panel is stored encrypted with APP_KEY.
    |
    */

    'mail' => [
        'enabled' => env('NEXUSDAV_MAIL', false),
        'smtp' => [
            'host' => env('NEXUSDAV_SMTP_HOST'),
            'port' => env('NEXUSDAV_SMTP_PORT', 587),
            'encryption' => env('NEXUSDAV_SMTP_ENCRYPTION', 'starttls'),
            'username' => env('NEXUSDAV_SMTP_USERNAME'),
            'password' => env('NEXUSDAV_SMTP_PASSWORD'),
            'timeout' => 15,
        ],
        'from' => [
            'address' => env('NEXUSDAV_MAIL_FROM_ADDRESS'),
            'name' => env('NEXUSDAV_MAIL_FROM_NAME', 'NexusDAV'),
        ],
        'login' => env('NEXUSDAV_MAIL_LOGIN', false),
        'lockout' => env('NEXUSDAV_MAIL_LOCKOUT', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Panel settings
    |--------------------------------------------------------------------------
    |
    | env_set lists the environment variables of panel settings that are
    | set, so those fields stay read-only. settings_cache_store keeps the
    | saved values out of the database on each request; saving clears it.
    |
    */

    'env_set' => array_values(array_filter(
        array_column(SettingsService::definitions(), 'env'),
        static function (string $name): bool {
            $value = env($name);

            return $value !== null && $value !== '';
        },
    )),

    /*
    | The schedule of each scheduled task (PR 71): a five-field cron
    | expression in the server time zone, or "off". The keys and variables
    | (NEXUSDAV_SCHEDULE_<TASK>) are derived from App\Services\Scheduling\
    | ScheduledTasks; the default is the task's own.
    */
    'schedules' => array_map(
        static fn (array $definition): mixed => env($definition['env']),
        ScheduledTasks::settingDefinitions(),
    ),

    'settings_cache_store' => env('NEXUSDAV_SETTINGS_CACHE_STORE', 'file'),

];
