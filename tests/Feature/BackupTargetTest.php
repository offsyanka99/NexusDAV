<?php

namespace Tests\Feature;

use App\Filament\Pages\Backups as BackupsPage;
use App\Filament\Pages\Settings;
use App\Filament\Widgets\AttentionWidget;
use App\Models\ScheduledTaskRun;
use App\Models\Setting;
use App\Models\User;
use App\Services\Backup\Backups;
use App\Services\Backup\BackupTargetFailed;
use App\Services\Backup\BackupTargets;
use App\Services\Backup\SftpConnector;
use App\Services\Push\PushEndpoint;
use App\Services\Push\PushEndpointGuard;
use App\Services\Push\PushEndpointRefused;
use App\Services\Push\PushResolver;
use App\Services\Scheduling\ScheduledTaskRunner;
use App\Services\Scheduling\Tasks\BackupTask;
use App\Services\SettingsService;
use App\Services\SettingsTransfer;
use App\Support\SecretFiles;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\PhpseclibV3\UnableToEstablishAuthenticityOfHost;
use League\Flysystem\UnableToWriteFile;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

/**
 * PR 112: each backup archive is copied to a folder, a WebDAV folder or an
 * SFTP folder outside the container.
 */
class BackupTargetTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'target-secret-pw';

    private const HOST_KEY = 'SHA256:q2Q1rZr0b1a9u9wq9JcQ3o2YVtZrLx7Hc2iX3s1wQ0E';

    private string $base;

    private string $target;

    /**
     * @var list<string>
     */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/nexusdav-target-test-'.bin2hex(random_bytes(6));
        $this->target = $this->base.'/target';
        mkdir($this->target, 0700, true);
        config(['nexusdav.files.path' => $this->base.'/files', 'nexusdav.backup.files' => false]);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->base));

        $this->app->instance(PushResolver::class, new class implements PushResolver
        {
            public function addresses(string $host): array
            {
                return match ($host) {
                    'dav.example.com', 'nas.example.com' => ['192.168.1.20'],
                    'public.example.com' => ['93.184.216.34'],
                    'evil.example.com' => ['127.0.0.1'],
                    default => [],
                };
            }
        });

        Log::listen(function (MessageLogged $event): void {
            $this->logged[] = $event->message.' '.json_encode($event->context);
        });
    }

    public function test_the_settings_have_variables_labels_and_a_secret_password(): void
    {
        $definitions = SettingsService::definitions();

        $this->assertSame('NEXUSDAV_BACKUP_TARGET', $definitions['backup_target']['env']);
        $this->assertSame(['off', 'folder', 'url'], $definitions['backup_target']['options']);
        $this->assertSame('NEXUSDAV_BACKUP_TARGET_HOST_KEY', $definitions['backup_target_host_key']['env']);
        $this->assertTrue($definitions['backup_target_password']['secret']);
        $this->assertContains('NEXUSDAV_BACKUP_TARGET_PASSWORD', SecretFiles::NAMES);

        foreach (['backup_target', 'backup_target_path', 'backup_target_url', 'backup_target_username', 'backup_target_password', 'backup_target_host_key', 'backup_target_keep'] as $key) {
            $this->assertNotSame($key, app(SettingsTransfer::class)->label($key));
        }

        $this->actingAs($this->admin());

        Livewire::test(Settings::class)
            ->fillForm(['backup_target' => 'url', 'backup_target_url' => 'https://dav.example.com/backups/', 'backup_target_username' => 'nexus', 'backup_target_password' => self::PASSWORD])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSet('data.backup_target_password', null)
            ->assertDontSee(self::PASSWORD);

        $this->assertStringNotContainsString(self::PASSWORD, (string) Setting::query()->where('key', 'backup_target_password')->value('value'));
        $this->assertSame(self::PASSWORD, config('nexusdav.backup.target.password'));
    }

    public function test_a_password_sent_over_plain_http_is_warned_about(): void
    {
        $warning = 'The password is sent unencrypted over http://.';
        $this->actingAs($this->admin());

        Livewire::test(Settings::class)
            ->fillForm(['backup' => true, 'backup_target' => 'url', 'backup_target_url' => 'http://dav.example.com/backups/'])
            ->assertDontSee($warning)
            ->fillForm(['backup_target_password' => self::PASSWORD])
            ->assertSee($warning)
            ->fillForm(['backup_target_url' => 'https://dav.example.com/backups/'])
            ->assertDontSee($warning)
            ->fillForm(['backup_target_url' => ' HTTP://dav.example.com/backups/'])
            ->assertSee($warning)
            ->fillForm(['backup_target_url' => 'http://dav.example.com/backups/'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSee($warning);

        $this->assertSame('http://dav.example.com/backups/', config('nexusdav.backup.target.url'));
        $this->assertSame(self::PASSWORD, config('nexusdav.backup.target.password'));

        // A saved password counts too.
        Livewire::test(Settings::class)
            ->assertSee($warning)
            ->fillForm(['backup_target_url' => 'https://dav.example.com/backups/'])
            ->assertDontSee($warning);
    }

    public function test_the_target_fields_ask_password_managers_to_stay_out(): void
    {
        $this->actingAs($this->admin());

        Livewire::test(Settings::class)
            ->fillForm(['backup' => true, 'backup_target' => 'url'])
            ->assertSeeHtml('data-bwignore')
            ->assertSeeHtml('data-protonpass-ignore');
    }

    public function test_the_form_refuses_a_url_with_credentials_and_a_folder_on_the_data_volume(): void
    {
        $this->actingAs($this->admin());

        Livewire::test(Settings::class)
            ->fillForm(['backup_target' => 'url', 'backup_target_url' => 'https://me:pw@dav.example.com/'])
            ->call('save')
            ->assertHasFormErrors(['backup_target_url']);

        Livewire::test(Settings::class)
            ->fillForm(['backup_target' => 'url', 'backup_target_url' => 'ftp://nas.example.com/'])
            ->call('save')
            ->assertHasFormErrors(['backup_target_url']);

        foreach (['relative/path', '/data/elsewhere', (string) config('nexusdav.backup.path'), $this->base.'/files/x', '/'] as $path) {
            Livewire::test(Settings::class)
                ->fillForm(['backup_target' => 'folder', 'backup_target_path' => $path])
                ->call('save')
                ->assertHasFormErrors(['backup_target_path']);
        }

        symlink($this->target, $this->base.'/link');
        $this->assertNotNull(BackupTargets::pathProblem($this->base.'/link'));
        $this->assertNull(BackupTargets::pathProblem($this->target));
        $this->assertSame('off', config('nexusdav.backup.target.type'));
    }

    public function test_a_folder_copy_is_private_and_only_older_archives_are_pruned(): void
    {
        $this->settings(['backup_target' => 'folder', 'backup_target_path' => $this->target, 'backup_target_keep' => 2]);

        foreach (['nexusdav-backup-20200101-000000.tar.gz', 'nexusdav-backup-20200102-000000.tar.gz', 'notes.txt', 'nexusdav-backup-20200103-000000.tar.gz.part'] as $name) {
            file_put_contents($this->target.'/'.$name, 'x');
        }

        $run = $this->runBackup();

        $this->assertSame(ScheduledTaskRun::OK, $run->status, (string) $run->summaryText());
        $name = app(Backups::class)->all()[0]['name'];
        $this->assertStringContainsString('written and copied', (string) $run->summaryText());
        $this->assertSame(1, $run->summary_parameters['remote'] ?? null);
        $this->assertSame(['nexusdav-backup-20200102-000000.tar.gz', $name, 'notes.txt'], $this->targetFiles());
        $this->assertSame(0600, fileperms($this->target.'/'.$name) & 0777);
        $this->assertFileEquals((string) app(Backups::class)->path($name), $this->target.'/'.$name);
        $this->assertLogged('Backup copied');
        $this->assertNothingSecretLogged();
    }

    public function test_a_missing_folder_fails_the_copy_but_keeps_the_archive_and_needs_attention(): void
    {
        $this->settings(['backup_target' => 'folder', 'backup_target_path' => $this->base.'/not-mounted']);

        $run = $this->runBackup();

        $this->assertSame(ScheduledTaskRun::WARNING, $run->status);
        $this->assertStringContainsString('but the copy failed: folder missing', (string) $run->summaryText());
        $this->assertCount(1, app(Backups::class)->all());
        $this->assertDirectoryDoesNotExist($this->base.'/not-mounted');
        $this->assertLogged('Backup copy failed');
        $this->assertNothingSecretLogged();

        $this->actingAs($this->admin());
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(BackupsPage::class)->assertSee('Copy to: Folder.')->assertSee('Last copy failed: folder missing.');
        Livewire::test(AttentionWidget::class)->assertSee('The last backup was not copied to the backup target');
    }

    public function test_backups_turned_off_copy_nothing(): void
    {
        $this->settings(['backup' => false, 'backup_target' => 'folder', 'backup_target_path' => $this->target]);

        $this->runBackup();

        $this->assertSame([], $this->targetFiles());
    }

    public function test_check_writes_and_deletes_a_probe_in_the_folder(): void
    {
        $this->settings(['backup_target' => 'folder', 'backup_target_path' => $this->target]);
        $this->actingAs($this->admin());

        Livewire::test(Settings::class)
            ->callAction($this->checkAction())
            ->assertNotified('The backup target works');

        $this->assertSame([], $this->targetFiles());
        $this->assertLogged('Backup target checked');
    }

    public function test_webdav_puts_a_part_moves_it_and_prunes_with_basic_auth(): void
    {
        $this->settings(['backup_target' => 'url', 'backup_target_url' => 'https://dav.example.com/remote.php/dav/files/me/backups', 'backup_target_username' => 'nexus', 'backup_target_password' => self::PASSWORD, 'backup_target_keep' => 1]);
        $old = 'nexusdav-backup-20200101-000000.tar.gz';

        Http::fake(function (Request $request) use ($old) {
            return match ($request->method()) {
                'PROPFIND' => Http::response('<?xml version="1.0"?><d:multistatus xmlns:d="DAV:">'
                    .'<d:response><d:href>/remote.php/dav/files/me/backups/</d:href></d:response>'
                    .'<d:response><d:href>/remote.php/dav/files/me/backups/'.$old.'</d:href></d:response>'
                    .'<d:response><d:href>/remote.php/dav/files/me/backups/'.$this->newest().'</d:href></d:response>'
                    .'<d:response><d:href>/remote.php/dav/files/me/backups/other.txt</d:href></d:response>'
                    .'</d:multistatus>', 207),
                default => Http::response('', 201),
            };
        });

        $run = $this->runBackup();

        $this->assertSame(ScheduledTaskRun::OK, $run->status, (string) $run->summaryText());
        $name = $this->newest();
        $base = 'https://dav.example.com/remote.php/dav/files/me/backups/';
        $sent = Http::recorded()->map(fn (array $pair): string => $pair[0]->method().' '.$pair[0]->url())->all();
        $this->assertSame(['PUT '.$base.$name.'.part', 'MOVE '.$base.$name.'.part', 'PROPFIND '.$base, 'DELETE '.$base.$old], $sent);

        $put = Http::recorded()->first()[0];
        $this->assertSame('Basic '.base64_encode('nexus:'.self::PASSWORD), $put->header('Authorization')[0]);
        $this->assertSame($base.$name, Http::recorded()->get(1)[0]->header('Destination')[0]);
        $this->assertNothingSecretLogged();
    }

    public function test_webdav_refusals_map_to_fixed_reasons_and_redirects_are_not_followed(): void
    {
        $this->settings(['backup_target' => 'url', 'backup_target_url' => 'https://dav.example.com/backups/', 'backup_target_username' => 'nexus', 'backup_target_password' => self::PASSWORD]);

        Http::fakeSequence()
            ->push('', 401)
            ->push('', 507)
            ->push('', 409)
            ->push('', 302, ['Location' => 'http://169.254.169.254/']);
        $sent = 0;

        foreach (['sign-in refused', 'no space', 'folder missing', 'refused by the target'] as $reason) {
            $run = $this->runBackup();

            $this->assertSame(ScheduledTaskRun::WARNING, $run->status);
            $this->assertStringContainsString('the copy failed: '.$reason.'.', (string) $run->summaryText());
            $this->assertCount(++$sent, Http::recorded());
        }

        $this->assertNothingSecretLogged();
    }

    public function test_the_guard_allows_a_private_target_and_refuses_local_and_metadata_addresses(): void
    {
        $guard = app(PushEndpointGuard::class);

        $endpoint = $guard->checkBackupTarget('http://dav.example.com:8080/backups');
        $this->assertSame(['http', 'dav.example.com', 8080, '192.168.1.20'], [$endpoint->scheme, $endpoint->host, $endpoint->port, $endpoint->address]);
        $this->assertSame(22, $guard->checkBackupTarget('sftp://10.0.0.5/backups')->port);
        $this->assertSame(443, $guard->checkBackupTarget('https://public.example.com/')->port);

        foreach ([
            'https://127.0.0.1/', 'https://[::1]/', 'https://169.254.169.254/latest/', 'https://[fe80::1]/', 'sftp://0.0.0.0/',
            'https://[::ffff:127.0.0.1]/', 'https://224.0.0.1/', 'https://evil.example.com/', 'http://public.example.com/',
            'https://me:pw@dav.example.com/', 'ftp://dav.example.com/', 'smb://dav.example.com/share',
        ] as $url) {
            try {
                $guard->checkBackupTarget($url);
                $this->fail($url.' was allowed');
            } catch (PushEndpointRefused) {
                $this->addToAssertionCount(1);
            }
        }

        $this->settings(['backup_target' => 'url', 'backup_target_url' => 'https://169.254.169.254/latest/']);
        Http::fake();

        $run = $this->runBackup();

        $this->assertStringContainsString('the copy failed: not allowed.', (string) $run->summaryText());
        Http::assertNothingSent();
    }

    public function test_sftp_check_trusts_the_host_key_then_copies_to_the_pinned_address(): void
    {
        $connector = $this->fakeSftp();
        $this->settings(['backup_target' => 'url', 'backup_target_url' => 'sftp://nas.example.com:2222/srv/backups', 'backup_target_username' => 'nexus', 'backup_target_password' => self::PASSWORD]);

        $run = $this->runBackup();
        $this->assertStringContainsString('the copy failed: host key not checked.', (string) $run->summaryText());
        $this->assertSame([], $this->targetFiles());

        $this->actingAs($this->admin());
        Livewire::test(Settings::class)
            ->callAction($this->checkAction())
            ->assertNotified('The backup target works')
            ->assertSet('data.backup_target_host_key', self::HOST_KEY);

        $this->assertSame(self::HOST_KEY, config('nexusdav.backup.target.host_key'));
        $this->assertSame([], $this->targetFiles());
        $before = array_column(app(Backups::class)->all(), 'name');

        $run = $this->runBackup();

        // Both runs can fall in the same second, so the second archive is found by difference.
        $copied = array_values(array_diff(array_column(app(Backups::class)->all(), 'name'), $before));
        $this->assertSame(ScheduledTaskRun::OK, $run->status, (string) $run->summaryText());
        $this->assertCount(1, $copied);
        $this->assertSame($copied, $this->targetFiles());
        $this->assertSame(0600, fileperms($this->target.'/'.$copied[0]) & 0777);
        $this->assertContains('192.168.1.20:2222 /srv/backups nexus '.self::HOST_KEY, $connector->opened);
        $this->assertNothingSecretLogged();
    }

    public function test_sftp_with_a_changed_host_key_fails_the_copy(): void
    {
        $this->fakeSftp();
        $this->settings(['backup_target' => 'url', 'backup_target_url' => 'sftp://nas.example.com/srv/backups', 'backup_target_username' => 'nexus', 'backup_target_password' => self::PASSWORD, 'backup_target_host_key' => 'SHA256:another']);

        $run = $this->runBackup();

        $this->assertSame(ScheduledTaskRun::WARNING, $run->status);
        $this->assertStringContainsString('the copy failed: host key changed.', (string) $run->summaryText());
        $this->assertSame([], $this->targetFiles());
    }

    public function test_every_reason_has_a_translation(): void
    {
        app()->setLocale('ru');

        foreach ([BackupTargetFailed::NOT_ALLOWED, BackupTargetFailed::NOT_REACHABLE, BackupTargetFailed::TIMED_OUT, BackupTargetFailed::SIGN_IN, BackupTargetFailed::NO_SPACE, BackupTargetFailed::FOLDER_MISSING, BackupTargetFailed::HOST_KEY_CHANGED, BackupTargetFailed::HOST_KEY_UNKNOWN, BackupTargetFailed::REFUSED] as $reason) {
            $this->assertNotSame($reason, BackupTargetFailed::label($reason));
        }
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function settings(array $values): void
    {
        app(SettingsService::class)->save($values);
    }

    private function runBackup(): ScheduledTaskRun
    {
        return app(ScheduledTaskRunner::class)->runNow(new BackupTask, ScheduledTaskRun::TRIGGER_SCHEDULED);
    }

    private function newest(): string
    {
        return app(Backups::class)->all()[0]['name'] ?? 'none';
    }

    /**
     * @return list<string>
     */
    private function targetFiles(): array
    {
        $files = array_values(array_diff(scandir($this->target) ?: [], ['.', '..']));
        sort($files);

        return $files;
    }

    private function checkAction(): TestAction
    {
        return TestAction::make('checkBackupTarget')->schemaComponent('backupTargetActions', 'form');
    }

    private function admin(): User
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return User::factory()->create(['username' => 'root', 'is_admin' => true, 'is_active' => true]);
    }

    private function assertLogged(string $message): void
    {
        $this->assertNotEmpty(array_filter($this->logged, fn (string $line): bool => str_starts_with($line, $message.' ')), $message.' was not logged');
    }

    private function assertNothingSecretLogged(): void
    {
        foreach ($this->logged as $line) {
            foreach ([self::PASSWORD, 'nexus"', 'example.com', '192.168.1.20', $this->base] as $secret) {
                $this->assertStringNotContainsString($secret, $line);
            }
        }
    }

    /**
     * An SFTP server backed by the target folder, with a fixed host key.
     */
    private function fakeSftp(): object
    {
        $connector = new class(new Filesystem(new LocalFilesystemAdapter($this->target)), self::HOST_KEY) extends SftpConnector
        {
            /**
             * @var list<string>
             */
            public array $opened = [];

            public function __construct(private FilesystemOperator $folder, private string $key) {}

            public function fingerprint(PushEndpoint $endpoint): string
            {
                return $this->key;
            }

            public function filesystem(PushEndpoint $endpoint, string $root, string $username, string $password, string $hostKey): FilesystemOperator
            {
                $this->opened[] = $endpoint->address.':'.$endpoint->port.' '.$root.' '.$username.' '.$hostKey;

                if ($hostKey === $this->key) {
                    return $this->folder;
                }

                $refused = Mockery::mock(FilesystemOperator::class);
                $refused->shouldReceive('writeStream')->andThrow(UnableToWriteFile::atLocation('x.part', '', UnableToEstablishAuthenticityOfHost::becauseTheAuthenticityCantBeEstablished($endpoint->address)));

                return $refused;
            }
        };
        $this->app->instance(SftpConnector::class, $connector);

        return $connector;
    }
}
