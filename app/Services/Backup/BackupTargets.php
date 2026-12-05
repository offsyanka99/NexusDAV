<?php

namespace App\Services\Backup;

use App\Services\Push\PushEndpoint;
use App\Services\Push\PushEndpointGuard;
use App\Services\Push\PushEndpointRefused;
use App\Services\Push\PushEndpointUnresolved;
use App\Services\Scheduling\ScheduledTaskRunner;
use App\Services\Scheduling\Tasks\BackupTask;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * The copy of each backup archive to a folder or URL outside the container
 * (PR 112). The settings are checked again here, as an environment
 * variable never passes the form.
 */
class BackupTargets
{
    public function __construct(
        private PushEndpointGuard $guard,
        private SftpConnector $sftp,
        private SettingsService $settings,
    ) {}

    /**
     * off, folder, webdav or sftp.
     */
    public function kind(): string
    {
        return match (config('nexusdav.backup.target.type')) {
            'folder' => 'folder',
            'url' => str_starts_with(strtolower($this->url()), 'sftp:') ? 'sftp' : 'webdav',
            default => 'off',
        };
    }

    /**
     * @throws BackupTargetFailed when the settings are not allowed
     */
    public function current(): ?BackupTarget
    {
        return match ($this->kind()) {
            'folder' => $this->folder(),
            'webdav' => new WebDavTarget($this->url(), $this->endpoint(), $this->username(), $this->password()),
            'sftp' => $this->sftpTarget(),
            default => null,
        };
    }

    /**
     * Copies the archive, then deletes the copies beyond the number to keep
     * and the parts an earlier copy left. Only backup archive names are
     * touched. Returns the number of copies deleted.
     *
     * @throws BackupTargetFailed
     */
    public function copy(BackupTarget $target, string $local, string $name): int
    {
        try {
            $target->put($local, $name);
            $names = $target->names();
            $archives = array_values(array_filter($names, fn (string $file): bool => preg_match(Backups::PATTERN, $file) === 1));
            usort($archives, fn (string $a, string $b): int => strcmp($b, $a));
            $deleted = 0;

            foreach (array_slice($archives, $this->keep()) as $old) {
                $target->delete($old);
                $deleted++;
            }

            foreach ($names as $file) {
                if (str_ends_with($file, '.part') && preg_match(Backups::PATTERN, substr($file, 0, -5)) === 1) {
                    $target->delete($file);
                }
            }

            return $deleted;
        } catch (BackupTargetFailed $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new BackupTargetFailed(BackupTargetFailed::REFUSED);
        }
    }

    /**
     * Writes a small file with the saved settings, finds it in the listing
     * and deletes it. On the first SFTP check, trusts the server's host key
     * and returns its fingerprint.
     *
     * @throws BackupTargetFailed
     */
    public function check(): ?string
    {
        $trusted = null;

        if ($this->kind() === 'sftp' && $this->hostKey() === '') {
            $trusted = $this->sftp->fingerprint($this->endpoint());
            $this->settings->save(['backup_target_host_key' => $trusted]);
            config(['nexusdav.backup.target.host_key' => $trusted]);
        }

        $target = $this->current() ?? throw new BackupTargetFailed(BackupTargetFailed::NOT_ALLOWED);
        $probe = '.nexusdav-check-'.bin2hex(random_bytes(6));
        $local = tempnam(sys_get_temp_dir(), 'nexusdav-check-');

        if ($local === false || file_put_contents($local, "NexusDAV backup target check\n") === false) {
            throw new BackupTargetFailed(BackupTargetFailed::REFUSED);
        }

        try {
            $target->put($local, $probe);

            if (! in_array($probe, $target->names(), true)) {
                throw new BackupTargetFailed(BackupTargetFailed::REFUSED);
            }

            $target->delete($probe);
        } catch (BackupTargetFailed $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new BackupTargetFailed(BackupTargetFailed::REFUSED);
        } finally {
            @unlink($local);
        }

        return $trusted;
    }

    public function keep(): int
    {
        $keep = (int) config('nexusdav.backup.target.keep');

        return max(1, $keep > 0 ? $keep : (int) config('nexusdav.backup.keep'));
    }

    /**
     * The copy of the last finished backup run while a target is set: the
     * failure reason, or null for a copy that was written.
     *
     * @return array{at: CarbonImmutable, reason: string|null}|null
     */
    public function lastCopy(): ?array
    {
        if (! config('nexusdav.backup.enabled') || $this->kind() === 'off') {
            return null;
        }

        $run = app(ScheduledTaskRunner::class)->lastFinished(new BackupTask);

        if ($run === null || $run->finished_at === null) {
            return null;
        }

        $parameters = $run->summary_parameters ?? [];

        if (! isset($parameters['remote']) && ! isset($parameters['reason'])) {
            return null;
        }

        return ['at' => $run->finished_at, 'reason' => isset($parameters['reason']) ? (string) $parameters['reason'] : null];
    }

    /**
     * Why a folder may not be used, or null.
     */
    public static function pathProblem(string $path): ?string
    {
        if (! str_starts_with($path, '/') || preg_match('#(^|/)\.\.?(/|$)#', $path) === 1) {
            return __('Enter an absolute path, such as /backup-target.');
        }

        $real = realpath($path);
        $resolved = rtrim($real === false ? $path : $real, '/');

        if (is_link(rtrim($path, '/'))) {
            return __('The folder may not be a symbolic link.');
        }

        foreach (['/data', (string) config('nexusdav.backup.path'), (string) config('nexusdav.files.path')] as $inside) {
            $inside = rtrim(realpath($inside) ?: $inside, '/');

            // The folder may be neither inside one of these nor contain one.
            if ($inside !== '' && ($resolved === '' || str_starts_with($resolved.'/', $inside.'/') || str_starts_with($inside.'/', $resolved.'/'))) {
                return __('The folder is on the data volume. Choose a folder mounted from outside the container.');
            }
        }

        return null;
    }

    /**
     * Why a URL may not be used, or null. The network checks wait for the
     * copy, when the name is resolved.
     */
    public static function urlProblem(string $url): ?string
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http', 'sftp'], true) || ($parts['host'] ?? '') === '') {
            return __('Enter an https://, http:// or sftp:// address.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return __('Put the username and password in their own fields, not in the URL.');
        }

        return null;
    }

    private function folder(): FolderTarget
    {
        $path = (string) config('nexusdav.backup.target.path');

        if (self::pathProblem($path) !== null) {
            throw new BackupTargetFailed(BackupTargetFailed::NOT_ALLOWED);
        }

        return new FolderTarget(rtrim($path, '/'));
    }

    private function sftpTarget(): SftpTarget
    {
        $endpoint = $this->endpoint();

        if ($this->hostKey() === '') {
            throw new BackupTargetFailed(BackupTargetFailed::HOST_KEY_UNKNOWN);
        }

        if ($this->username() === '') {
            throw new BackupTargetFailed(BackupTargetFailed::SIGN_IN);
        }

        $root = rawurldecode((string) parse_url($this->url(), PHP_URL_PATH));

        return new SftpTarget($this->sftp->filesystem($endpoint, $root, $this->username(), $this->password(), $this->hostKey()));
    }

    private function endpoint(): PushEndpoint
    {
        if (self::urlProblem($this->url()) !== null) {
            throw new BackupTargetFailed(BackupTargetFailed::NOT_ALLOWED);
        }

        try {
            return $this->guard->checkBackupTarget($this->url());
        } catch (PushEndpointRefused) {
            throw new BackupTargetFailed(BackupTargetFailed::NOT_ALLOWED);
        } catch (PushEndpointUnresolved) {
            throw new BackupTargetFailed(BackupTargetFailed::NOT_REACHABLE);
        }
    }

    private function url(): string
    {
        return trim((string) config('nexusdav.backup.target.url'));
    }

    private function username(): string
    {
        return (string) config('nexusdav.backup.target.username');
    }

    private function password(): string
    {
        return (string) config('nexusdav.backup.target.password');
    }

    private function hostKey(): string
    {
        return trim((string) config('nexusdav.backup.target.host_key'));
    }
}
