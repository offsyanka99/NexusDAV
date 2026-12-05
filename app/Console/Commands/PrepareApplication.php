<?php

namespace App\Console\Commands;

use App\Http\Controllers\MetricsController;
use App\Models\ScheduledTaskRun;
use App\Models\User;
use App\Services\AuthThrottle;
use App\Services\Scheduling\ScheduledTaskRunner;
use App\Services\Scheduling\Tasks\CleanTemporaryFilesTask;
use App\Support\EnvironmentChecker;
use App\Support\FirstAdminCreator;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class PrepareApplication extends Command
{
    protected $signature = 'nexusdav:prepare';

    protected $description = 'Validate the environment, migrate, and create the first admin if needed';

    public function handle(EnvironmentChecker $checker, FirstAdminCreator $admins): int
    {
        $environment = $this->environment();

        try {
            $checker->assertBootable($environment);
            $this->ensureSqliteDirectory();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line('NexusDAV v'.$this->version());
        $this->line('GitHub: https://github.com/offsyanka99/NexusDAV');

        $migrated = $this->call('migrate', ['--force' => true]);

        if ($migrated !== self::SUCCESS) {
            return $migrated;
        }

        try {
            $adminExists = User::query()->where('is_admin', true)->exists();
            $checker->assertAdminCredentials($environment, $adminExists);

            $admin = $admins->createIfMissing(
                $environment['ADMIN_EMAIL'] ?? null,
                $environment['ADMIN_PASSWORD'] ?? null,
            );

            if ($admin->wasRecentlyCreated) {
                $this->info('Created the first admin account.');
            }
        } catch (QueryException $exception) {
            $this->error($this->queryFailureMessage($exception));

            return self::FAILURE;
        } catch (RuntimeException|InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        // The portal's item index follows every DAV write; this catches up after
        // an upgrade (a new indexer version) or a direct change. A failure is
        // reported and does not stop the start: the hooks keep it current.
        try {
            $this->call('nexusdav:index-items');
        } catch (Throwable $exception) {
            $this->warn('The item index could not be brought up to date ('.$exception::class.'). It is tried again at the next start.');
        }

        // What an import, upload or user deletion stopped half way left behind:
        // the app container's temporary directory is not the worker's.
        try {
            app(ScheduledTaskRunner::class)->runNow(new CleanTemporaryFilesTask, ScheduledTaskRun::TRIGGER_START_UP);
        } catch (Throwable $exception) {
            $this->warn('Temporary files could not be removed ('.$exception::class.').');
        }

        if (AuthThrottle::trustsEveryPeer()) {
            $this->warn('TRUSTED_PROXIES is "*": every peer is trusted, so the brute-force limit cannot tell clients behind a proxy apart and the per-address limit is off. Set it to your reverse proxy\'s address, or leave it unset for the private ranges.');
        }

        if (AuthThrottle::trustsPrivateRangesByDefault()) {
            $this->line('TRUSTED_PROXIES is unset: every peer in a private range may set the client address with X-Forwarded-For. Set it to your reverse proxy\'s address.');
        }

        $metricsToken = config('nexusdav.metrics.token');

        if (is_string($metricsToken) && $metricsToken !== '' && MetricsController::token() === null) {
            $this->warn('NEXUSDAV_METRICS_TOKEN is shorter than '.MetricsController::MIN_TOKEN_LENGTH.' characters, so /metrics stays off.');
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, string|null>
     */
    private function environment(): array
    {
        $names = [
            'APP_URL',
            'DB_CONNECTION',
            'DB_HOST',
            'DB_PORT',
            'DB_DATABASE',
            'DB_USERNAME',
            'DB_PASSWORD',
            'ADMIN_EMAIL',
            'ADMIN_PASSWORD',
        ];

        $environment = [];

        foreach ($names as $name) {
            $environment[$name] = $this->read($name);
        }

        return $environment;
    }

    private function queryFailureMessage(QueryException $exception): string
    {
        $detail = $exception->errorInfo[2] ?? '';

        if (is_string($detail) && preg_match('/constraint "([^"]+)"/', $detail, $matches) === 1) {
            return "Could not create the first admin because of constraint {$matches[1]}.";
        }

        if (is_string($detail) && preg_match('/UNIQUE constraint failed: ([\w.]+)/', $detail, $matches) === 1) {
            return "Could not create the first admin because of unique constraint on {$matches[1]}.";
        }

        return 'Could not create the first admin because the database rejected the insert.';
    }

    private function version(): string
    {
        $version = config('nexusdav.version');

        return is_string($version) && $version !== '' ? $version : 'dev';
    }

    private function read(string $name): ?string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        if (! is_string($value)) {
            return null;
        }

        return $value;
    }

    private function ensureSqliteDirectory(): void
    {
        if (config('database.default') !== 'sqlite') {
            return;
        }

        $database = config('database.connections.sqlite.database');

        if (! is_string($database) || $database === '' || $database === ':memory:') {
            return;
        }

        $directory = dirname($database);

        if (is_dir($directory)) {
            return;
        }

        if (! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Cannot create the SQLite directory [{$directory}].");
        }
    }
}
