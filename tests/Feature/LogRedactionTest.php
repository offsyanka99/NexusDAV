<?php

namespace Tests\Feature;

use App\Http\Middleware\RequestLog;
use App\Logging\RedactDetails;
use App\Models\DiagnosticEvent;
use App\Services\Dav\FileStorage;
use ErrorException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\TestHandler;
use PDOException;
use RuntimeException;
use Tests\Support\PushHelpers;
use Tests\TestCase;

/**
 * PR 125: file names, item names and the values of a refused row stay out
 * of the logs and Diagnostics.
 */
class LogRedactionTest extends TestCase
{
    use PushHelpers;
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/nexusdav-redact-test-'.bin2hex(random_bytes(6)).'/files';
        config(['nexusdav.files.path' => $this->root, 'nexusdav.features.files' => true]);
    }

    protected function tearDown(): void
    {
        (new FileStorage)->deleteTree(dirname($this->root));

        parent::tearDown();
    }

    public function test_safe_path_keeps_the_collection_and_hides_the_names_below_it(): void
    {
        $this->assertSame('/dav/files/ada/(…)', RequestLog::safePath('/dav/files/ada/Docs/Секрет.pdf'));
        $this->assertSame('/dav/calendars/ada/default/(…)', RequestLog::safePath('/dav/calendars/ada/default/Doctor visit.ics'));
        $this->assertSame('/dav/addressbooks/ada/default/(…)', RequestLog::safePath('/dav/addressbooks/ada/default/card-1.vcf'));
        $this->assertSame('/ical/(…)', RequestLog::safePath('/ical/abcdefabcdefabcdefabcdefabcdefab.ics'));

        foreach (['/dav', '/dav/files/ada', '/dav/files/ada/', '/dav/calendars/ada/default/', '/dav/addressbooks/ada', '/dav/push/12', '/admin/login'] as $path) {
            $this->assertSame($path, RequestLog::safePath($path));
        }
    }

    public function test_file_and_item_names_are_neither_logged_nor_kept_on_diagnostics(): void
    {
        $token = $this->token($this->user('ada'));
        $lines = $this->captureRequestLines();
        $name = rawurlencode('Секрет.pdf');

        $this->dav('PUT', '/dav/files/ada/'.$name, 'ada', $token, [], 'secret')->assertCreated();
        $this->dav('PUT', '/dav/files/ada/Missing/'.$name, 'ada', $token, [], 'secret')->assertNotFound();
        $this->dav('GET', '/dav/calendars/ada/default/doctor-visit.ics', 'ada', $token)->assertNotFound();

        $this->assertSame(
            [[201, '/dav/files/ada/(…)'], [404, '/dav/files/ada/(…)'], [404, '/dav/calendars/ada/default/(…)']],
            array_map(fn (array $line): array => [$line['status'], $line['path']], $lines->lines),
        );
        $this->assertEqualsCanonicalizing(
            ['/dav/files/ada/(…)', '/dav/calendars/ada/default/(…)'],
            DiagnosticEvent::query()->where('kind', DiagnosticEvent::KIND_HTTP_ERROR)->pluck('path')->all(),
        );
        $this->assertStringNotContainsString($name, (string) json_encode([$lines->lines, DiagnosticEvent::query()->get()->toArray()]));
        $this->assertStringNotContainsString('doctor-visit', (string) json_encode([$lines->lines, DiagnosticEvent::query()->get()->toArray()]));
    }

    public function test_a_refused_row_logs_no_detail_values(): void
    {
        $previous = new PDOException("SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"users_email_unique\"\nDETAIL:  Key (email)=(ada.secret@example.com) already exists.");
        $exception = new QueryException('pgsql', 'insert into "users" ("email") values (?)', ['ada.secret@example.com'], $previous, [], 'write', true);
        $handler = $this->captureRecords();

        report($exception);

        $logged = $this->formatted($handler);
        $this->assertStringNotContainsString('ada.secret', $logged);
        $this->assertStringNotContainsString('DETAIL', $logged);

        $record = $handler->getRecords()[0];
        $expected = 'SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint "users_email_unique" (Connection: pgsql, SQL: insert into "users" ("email") values (?))';
        $this->assertSame($expected, $record->message);
        $this->assertInstanceOf(QueryException::class, $record->context['exception']);
        $this->assertSame($expected, $record->context['exception']->getMessage());
        $this->assertSame('SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint "users_email_unique"', $record->context['exception']->getPrevious()?->getMessage());
        $this->assertStringContainsString('DETAIL', $exception->getMessage(), 'The exception itself is not changed.');
    }

    /**
     * The same on the database the suite runs on: PostgreSQL adds a DETAIL
     * line with the duplicate value, SQLite names only the columns.
     */
    public function test_a_real_unique_violation_logs_no_value(): void
    {
        $this->user('ada');
        $handler = $this->captureRecords();

        try {
            DB::table('users')->insert(['username' => 'ada', 'display_name' => 'Twin', 'email' => 'twin.secret@example.com', 'password' => 'x']);
            $this->fail('The insert was not refused.');
        } catch (QueryException $exception) {
            report($exception);
        }

        $logged = $this->formatted($handler);
        $this->assertStringContainsString('SQLSTATE[', $logged);
        $this->assertStringNotContainsString('DETAIL', $logged);
        $this->assertStringNotContainsString('=(ada)', $logged);
        $this->assertStringNotContainsString('twin.secret', $logged);
    }

    public function test_paths_under_the_files_root_are_not_logged(): void
    {
        $handler = $this->captureRecords();
        $file = $this->root.'/ada/Docs/Секрет.pdf';

        report(new ErrorException('fopen('.$file.'): Failed to open stream: Permission denied'));
        Log::warning('Could not write "'.$file.'"', ['target' => $file, 'nested' => ['source' => $file."\nnext line"]]);

        $logged = $this->formatted($handler);
        $this->assertStringNotContainsString('Секрет', $logged);
        $this->assertStringNotContainsString($this->root, $logged);

        [$error, $warning] = $handler->getRecords();
        $this->assertSame('fopen((…)): Failed to open stream: Permission denied', $error->message);
        $this->assertSame($error->message, $error->context['exception']->getMessage());
        $this->assertSame('Could not write "(…)"', $warning->message);
        $this->assertSame(['target' => '(…)', 'nested' => ['source' => "(…)\nnext line"]], $warning->context);
    }

    public function test_the_redacted_copy_keeps_the_class_code_place_and_trace(): void
    {
        $inner = new RuntimeException('read '.$this->root.'/ada/a.txt', 5);
        $outer = new class('write '.$this->root.'/ada/b.txt', 7, $inner) extends RuntimeException
        {
            public readonly string $extra;

            public function __construct(string $message, int $code, RuntimeException $previous)
            {
                parent::__construct($message, $code, $previous);
                $this->extra = 'kept';
            }
        };

        $copy = RedactDetails::exception($outer);

        $this->assertNotSame($outer, $copy);
        $this->assertSame($outer::class, $copy::class);
        $this->assertSame('write (…)', $copy->getMessage());
        $this->assertSame([7, $outer->getFile(), $outer->getLine(), $outer->getTraceAsString()], [$copy->getCode(), $copy->getFile(), $copy->getLine(), $copy->getTraceAsString()]);
        $this->assertSame('kept', $copy->extra);
        $this->assertSame('read (…)', $copy->getPrevious()?->getMessage());
        $this->assertSame(5, $copy->getPrevious()->getCode());
        $this->assertStringContainsString($this->root, $outer->getMessage(), 'The exception itself is not changed.');

        $plain = new RuntimeException('nothing to hide');
        $this->assertSame($plain, RedactDetails::exception($plain));
    }

    public function test_every_writing_channel_is_tapped(): void
    {
        foreach (['single', 'daily', 'monthly', 'slack', 'papertrail', 'stderr', 'syslog', 'errorlog'] as $channel) {
            $this->assertContains(RedactDetails::class, config("logging.channels.$channel.tap"), $channel);
        }
    }

    private function captureRequestLines(): object
    {
        $logged = new \stdClass;
        $logged->lines = [];

        Log::listen(function (MessageLogged $event) use ($logged): void {
            if ($event->message === 'Request') {
                $logged->lines[] = $event->context;
            }
        });

        return $logged;
    }

    private function captureRecords(): TestHandler
    {
        config([
            'logging.channels.capture' => ['driver' => 'monolog', 'handler' => TestHandler::class, 'level' => 'debug', 'tap' => [RedactDetails::class]],
            'logging.default' => 'capture',
        ]);
        Log::forgetChannel('capture');

        $handler = Log::channel('capture')->getLogger()->getHandlers()[0];
        $this->assertInstanceOf(TestHandler::class, $handler);

        return $handler;
    }

    private function formatted(TestHandler $handler): string
    {
        $formatter = new LineFormatter(null, null, true, true, true);

        return implode('', array_map(fn ($record): string => $formatter->format($record), $handler->getRecords()));
    }
}
