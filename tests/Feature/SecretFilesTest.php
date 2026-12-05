<?php

namespace Tests\Feature;

use App\Http\Controllers\MetricsController;
use App\Services\Mail\OutboundMail;
use App\Services\SettingsService;
use App\Support\SecretFiles;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * PR 108: NAME_FILE supplies a secret for Docker secrets.
 */
class SecretFilesTest extends TestCase
{
    private const TOUCHED = [
        'ADMIN_PASSWORD', 'ADMIN_PASSWORD_FILE',
        'DB_PASSWORD', 'DB_PASSWORD_FILE',
        'NEXUSDAV_SMTP_PASSWORD', 'NEXUSDAV_SMTP_PASSWORD_FILE',
        'NEXUSDAV_SMTP_HOST', 'NEXUSDAV_SMTP_HOST_FILE',
        'NEXUSDAV_METRICS_TOKEN', 'NEXUSDAV_METRICS_TOKEN_FILE',
    ];

    private string $directory;

    /**
     * @var array<string, array{env: mixed, server: mixed, getenv: string|false}>
     */
    private array $saved = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/nexusdav-secrets-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0700);

        foreach (self::TOUCHED as $name) {
            $this->saved[$name] = ['env' => $_ENV[$name] ?? null, 'server' => $_SERVER[$name] ?? null, 'getenv' => getenv($name)];
            $this->unset($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $saved) {
            $this->unset($name);

            if ($saved['getenv'] !== false) {
                putenv($name.'='.$saved['getenv']);
            }

            if ($saved['env'] !== null) {
                $_ENV[$name] = $saved['env'];
            }

            if ($saved['server'] !== null) {
                $_SERVER[$name] = $saved['server'];
            }
        }

        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_a_file_supplies_the_database_password_without_one_trailing_newline(): void
    {
        $this->set('DB_PASSWORD_FILE', $this->secret("pass word \t\n"));

        SecretFiles::load();

        $this->assertTrue(getenv('DB_PASSWORD') === "pass word \t", 'DB_PASSWORD is not the file without its last newline.');
        $this->assertTrue(($_ENV['DB_PASSWORD'] ?? null) === "pass word \t");

        $this->refreshApplication();

        $this->assertTrue(config('database.connections.pgsql.password') === "pass word \t", 'The database configuration did not get the password from the file.');
    }

    public function test_only_one_newline_is_removed_and_an_empty_variable_counts_as_unset(): void
    {
        $this->set('ADMIN_PASSWORD', '');
        $this->set('ADMIN_PASSWORD_FILE', $this->secret("secret\r\n\r\n"));

        SecretFiles::load();

        $this->assertTrue(getenv('ADMIN_PASSWORD') === "secret\r\n");
    }

    public function test_both_set_a_missing_file_and_an_empty_file_refuse_without_the_secret(): void
    {
        $cases = [
            'both' => [['DB_PASSWORD' => 'from-env', 'DB_PASSWORD_FILE' => $this->secret('from-file')], 'Both DB_PASSWORD and DB_PASSWORD_FILE are set. Set only one of them.'],
            'both the same' => [['DB_PASSWORD' => 'from-file', 'DB_PASSWORD_FILE' => $this->secret('from-file')], 'Both DB_PASSWORD and DB_PASSWORD_FILE are set. Set only one of them.'],
            'missing' => [['DB_PASSWORD_FILE' => $this->directory.'/none'], 'DB_PASSWORD_FILE points to '.$this->directory.'/none, which is missing, unreadable or empty.'],
            'empty' => [['DB_PASSWORD_FILE' => $empty = $this->secret("\n")], 'DB_PASSWORD_FILE points to '.$empty.', which is missing, unreadable or empty.'],
            'folder' => [['DB_PASSWORD_FILE' => $this->directory], 'DB_PASSWORD_FILE points to '.$this->directory.', which is missing, unreadable or empty.'],
        ];

        foreach ($cases as $case => [$variables, $message]) {
            foreach ($variables as $name => $value) {
                $this->set($name, $value);
            }

            try {
                SecretFiles::load();
                $this->fail($case.': no refusal');
            } catch (RuntimeException $exception) {
                $this->assertSame($message, $exception->getMessage(), $case);
                $this->assertStringNotContainsString('from-file', $exception->getMessage(), $case);
            }

            $this->unset('DB_PASSWORD');
            $this->unset('DB_PASSWORD_FILE');
        }
    }

    public function test_the_file_variable_is_removed_so_loading_again_keeps_the_value(): void
    {
        $path = $this->secret('smtp-secret');
        $this->set('NEXUSDAV_SMTP_PASSWORD_FILE', $path);

        SecretFiles::load();

        $this->assertFalse(getenv('NEXUSDAV_SMTP_PASSWORD_FILE'));
        $this->assertArrayNotHasKey('NEXUSDAV_SMTP_PASSWORD_FILE', $_ENV);
        $this->assertArrayNotHasKey('NEXUSDAV_SMTP_PASSWORD_FILE', $_SERVER);

        SecretFiles::load();

        // As when .env is read again in the same process.
        $this->set('NEXUSDAV_SMTP_PASSWORD_FILE', $path);
        SecretFiles::load();

        $this->assertTrue(getenv('NEXUSDAV_SMTP_PASSWORD') === 'smtp-secret');
        $this->assertFalse(getenv('NEXUSDAV_SMTP_PASSWORD_FILE'));

        $child = new Process([PHP_BINARY, '-r', 'echo getenv("NEXUSDAV_SMTP_PASSWORD_FILE") === false ? "gone" : "there";']);
        $child->run();
        $this->assertSame('gone', $child->getOutput());
    }

    public function test_an_smtp_password_from_a_file_locks_the_field_and_reaches_the_mailer(): void
    {
        $this->set('NEXUSDAV_SMTP_PASSWORD_FILE', $this->secret("smtp secret\n"));

        $this->refreshApplication();
        config(['nexusdav.mail.smtp.username' => 'mailer', 'nexusdav.mail.smtp.host' => 'smtp.example.com']);

        $settings = app(SettingsService::class);
        $this->assertTrue($settings->isLocked('smtp_password'));
        $this->assertSame('NEXUSDAV_SMTP_PASSWORD', $settings->envName('smtp_password'));

        $transport = app(OutboundMail::class)->transport();
        $this->assertInstanceOf(EsmtpTransport::class, $transport);
        $this->assertTrue($transport->getPassword() === 'smtp secret', 'The mailer did not get the password from the file.');
    }

    public function test_the_metrics_token_can_come_from_a_file(): void
    {
        $this->set('NEXUSDAV_METRICS_TOKEN_FILE', $this->secret("metrics-token-from-a-file\n"));

        $this->refreshApplication();

        $this->assertTrue(MetricsController::token() === 'metrics-token-from-a-file', 'The metrics token did not come from the file.');
    }

    public function test_a_variable_that_is_not_a_secret_has_no_file(): void
    {
        $this->set('NEXUSDAV_SMTP_HOST_FILE', $this->secret('smtp.example.com'));

        SecretFiles::load();

        $this->assertFalse(getenv('NEXUSDAV_SMTP_HOST'));
        $this->assertArrayNotHasKey('NEXUSDAV_SMTP_HOST', $_ENV);
    }

    public function test_a_command_with_both_set_stops_at_start(): void
    {
        $process = new Process([PHP_BINARY, 'artisan', 'list'], base_path(), [
            'ADMIN_PASSWORD' => 'from-env-secret',
            'ADMIN_PASSWORD_FILE' => $this->secret('from-file-secret'),
        ]);
        $process->run();

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('Both ADMIN_PASSWORD and ADMIN_PASSWORD_FILE are set.', $process->getErrorOutput());
        $this->assertStringNotContainsString('secret', $process->getOutput().$process->getErrorOutput());
    }

    private function secret(string $contents): string
    {
        $path = $this->directory.'/secret-'.bin2hex(random_bytes(4));
        file_put_contents($path, $contents);

        return $path;
    }

    private function set(string $name, string $value): void
    {
        putenv($name.'='.$value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }

    private function unset(string $name): void
    {
        putenv($name);
        unset($_ENV[$name], $_SERVER[$name]);
    }
}
