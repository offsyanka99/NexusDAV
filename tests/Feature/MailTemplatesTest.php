<?php

namespace Tests\Feature;

use App\Filament\Pages\Configuration;
use App\Filament\Pages\Email;
use App\Jobs\SendMail;
use App\Models\ScheduledTaskRun;
use App\Models\User;
use App\Services\Mail\AccountMail;
use App\Services\Mail\Invitations;
use App\Services\Mail\MailMessage;
use App\Services\Mail\MailTemplates;
use App\Services\Scheduling\ScheduledTaskRunner;
use App\Services\Scheduling\Tasks\AdminReportTask;
use App\Services\Scheduling\Tasks\AgendaMailTask;
use App\Services\SettingsService;
use App\Services\SettingsTransfer;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Livewire;
use Symfony\Component\Mime\Address;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 114: uploaded Markdown templates that replace the built-in text of a
 * mail, and the Email page that manages them.
 */
class MailTemplatesTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private const PASSWORD = 'smtp-s3cret-Pa55';

    protected function setUp(): void
    {
        parent::setUp();

        config(['nexusdav.env_set' => []]);
        app(SettingsService::class)->save([
            'portal' => true,
            'mail' => true,
            'smtp_host' => 'smtp.example.com',
            'smtp_password' => self::PASSWORD,
            'mail_from_address' => 'dav@example.com',
        ]);
        Bus::fake([SendMail::class]);
        $this->travelTo(CarbonImmutable::parse('2026-11-04 05:30', 'UTC'));
    }

    public function test_a_saved_summary_template_becomes_the_mail_and_without_one_the_text_is_unchanged(): void
    {
        $root = $this->admin();
        app(SettingsService::class)->save(['files_min_free_mb' => 0]);

        app(ScheduledTaskRunner::class)->runNow(new AdminReportTask, ScheduledTaskRun::TRIGGER_MANUAL);
        $builtIn = $this->mails(AdminReportTask::TYPE)[0];
        $this->assertSame('Daily server summary', $builtIn->subject);
        $this->assertStringStartsWith('In the last 24 hours:', $builtIn->text);
        $this->assertNull($builtIn->html);

        $this->templates()->save(MailTemplates::ADMIN_SUMMARY, '', "Subject: Server, {{hours}} hours\n# Summary\n\nNew users: {{new_users}}. Free space: {{disk}}.\n");
        app(ScheduledTaskRunner::class)->runNow(new AdminReportTask, ScheduledTaskRun::TRIGGER_MANUAL);

        $mail = $this->mails(AdminReportTask::TYPE)[1];
        $this->assertSame($root->email, $mail->to);
        $this->assertSame('Server, 24 hours', $mail->subject);
        $this->assertSame("# Summary\n\nNew users: 1. Free space: OK.\n", $mail->text);
        $this->assertStringContainsString('>Summary</h1>', (string) $mail->html);
    }

    public function test_the_agenda_repeats_its_events_and_leaves_out_an_empty_tasks_section(): void
    {
        $ada = $this->user('ada');
        $ada->forceFill(['agenda_mail' => true, 'display_name' => 'Ada'])->save();
        $token = $this->token($ada);
        $this->putDav('/dav/calendars/ada/default/a.ics', $ada, $token, $this->item('a', 'Standup', 'DTSTART:20261105T090000Z'))->assertCreated();
        $this->putDav('/dav/calendars/ada/default/b.ics', $ada, $token, $this->item('b', 'Holiday', 'DTSTART;VALUE=DATE:20261104'))->assertCreated();

        $this->templates()->save(MailTemplates::DAILY_AGENDA, '', implode("\n", [
            'Subject: Agenda for {{name}}',
            '{{#events}}',
            '## Events',
            '{{/events}}',
            '{{#events}}',
            '- {{day}} {{time}} {{title}}',
            '{{/events}}',
            '{{#tasks}}',
            '## Tasks',
            '{{/tasks}}',
            '{{#tasks}}',
            '- {{title}} ({{due}})',
            '{{/tasks}}',
            '{{^tasks}}',
            'No overdue tasks.',
            '{{/tasks}}',
            '',
        ]));

        app(ScheduledTaskRunner::class)->runNow(new AgendaMailTask, ScheduledTaskRun::TRIGGER_MANUAL);

        $mail = $this->mails(AgendaMailTask::TYPE)[0];
        $this->assertSame('Agenda for Ada', $mail->subject);
        $this->assertSame(
            "## Events\n- Wednesday, Nov 4, 2026 All day Holiday\n- Thursday, Nov 5, 2026 09:00 Standup\nNo overdue tasks.\n",
            $mail->text,
        );
        $this->assertStringNotContainsString('Tasks', $mail->text);
    }

    public function test_a_template_that_does_not_read_is_refused_and_the_saved_one_stays(): void
    {
        $templates = $this->templates();
        $templates->save(MailTemplates::LOCKOUT, '', 'Locked: {{username}}');

        foreach ([
            'Hello {{password}}' => '{{password}} is not a placeholder of this email.',
            "{{#events}}\nx" => '{{events}} is not a placeholder of this email.',
            'Hello {{{username}}}' => 'Triple braces and {{& are not allowed: every value is inserted as text.',
            'Hello {{& username}}' => 'Triple braces and {{& are not allowed: every value is inserted as text.',
            'Hello {{username' => 'A {{ is not closed.',
            'Hello {{ user-name }}' => 'Only {{name}}, {{#list}}, {{^list}} and {{/list}} may stand between double braces.',
        ] as $body => $message) {
            try {
                $templates->save(MailTemplates::LOCKOUT, '', $body);
                $this->fail('Expected: '.$message);
            } catch (InvalidArgumentException $exception) {
                $this->assertSame($message, $exception->getMessage());
            }
        }

        $this->assertSame('{{#events}} is not closed.', $templates->problem(MailTemplates::DAILY_AGENDA, "{{#events}}\n- {{title}}\n"));
        $this->assertSame('Sections cannot be nested.', $templates->problem(MailTemplates::DAILY_AGENDA, '{{#events}}{{#tasks}}{{/tasks}}{{/events}}'));
        $this->assertSame('The subject line cannot have a section.', $templates->problem(MailTemplates::DAILY_AGENDA, "Subject: {{#events}}x{{/events}}\nBody"));
        $this->assertSame('This is not a template name.', $templates->problem('template_unknown', 'x'));
        $this->assertSame('The template is larger than 32 KB.', $templates->problem(MailTemplates::LOCKOUT, str_repeat('x', MailTemplates::MAX_BYTES + 1)));
        $this->assertSame('The template is not UTF-8 text.', $templates->problem(MailTemplates::LOCKOUT, "\xC3\x28"));
        $this->assertSame(['Locked: {{username}}'], DB::table('mail_templates')->pluck('body')->all());
    }

    public function test_a_password_or_new_account_template_must_keep_the_link(): void
    {
        $message = 'This template must contain {{url}}: it is the only link of the mail.';

        $this->assertSame($message, $this->templates()->problem(MailTemplates::PASSWORD_RESET, 'Hello {{username}}'));
        $this->assertSame($message, $this->templates()->problem(MailTemplates::NEW_ACCOUNT, "Subject: {{url}}\nHello"));
        $this->assertNull($this->templates()->problem(MailTemplates::PASSWORD_RESET, '[Set a new password]({{url}})'));
    }

    public function test_the_subject_is_one_line_and_the_html_has_no_markup_from_a_value(): void
    {
        $this->templates()->save(MailTemplates::REMINDER, '', "Subject: Soon: {{title}}\n# {{title}}\n\n![Logo](https://evil.test/logo.png)\n\n{{description}}\n\n**{{where}}**\n");

        $message = $this->templates()->apply(new MailMessage('reminder', 'ada@example.com', 'Built-in', 'Built-in text'), MailTemplates::REMINDER, 'en', [
            'title' => "Plan\nthe <script>alert(1)</script>",
            'when' => '2099-01-01 10:00',
            'where' => '*Room* [4](https://evil.test)',
            'description' => "Line one\n<img src=x onerror=alert(1)>",
        ]);

        $this->assertSame('Soon: Plan the <script>alert(1)</script>', $message->subject);
        $this->assertSame(
            "# Plan the <script>alert(1)</script>\n\n![Logo](https://evil.test/logo.png)\n\nLine one\n<img src=x onerror=alert(1)>\n\n***Room* [4](https://evil.test)**\n",
            $message->text,
        );

        $html = (string) $message->html;
        $this->assertStringStartsWith('<!DOCTYPE html>', $html);
        $this->assertStringContainsString('>Plan the &lt;script&gt;alert(1)&lt;/script&gt;</h1>', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('href="https://evil.test"', $html);
        $this->assertStringContainsString('<strong>*Room* [4](https://evil.test)</strong>', $html);
    }

    public function test_a_table_in_a_template_becomes_a_styled_html_table_and_a_value_cannot_add_a_cell(): void
    {
        $this->templates()->save(MailTemplates::ADMIN_SUMMARY, '', implode("\n", [
            '# Server summary',
            '',
            '| Metric | Value |',
            '|---|--:|',
            '| New users | **{{new_users}}** |',
            '| Free disk space | {{disk}} |',
            '',
            '> Automated report.',
        ]));

        $message = $this->templates()->apply(new MailMessage('admin-report', 'ada@example.com', 'Built-in', 'Built-in text'), MailTemplates::ADMIN_SUMMARY, 'en', [
            'new_users' => 2, 'failed_signins' => 0, 'failed_jobs' => 0, 'disk' => 'low | <b>x</b>', 'hours' => 24,
        ]);

        $html = (string) $message->html;
        $this->assertStringNotContainsString('| Metric |', $html);
        $this->assertStringContainsString('<table style="margin:0 0 16px;border-collapse:collapse">', $html);
        $this->assertMatchesRegularExpression('~<th style="[^"]*border:1px solid #9ca3af[^"]*text-align:left">Metric</th>~', $html);
        $this->assertMatchesRegularExpression('~<th style="[^"]*text-align:right" align="right">Value</th>~', $html);
        $this->assertMatchesRegularExpression('~<td style="[^"]*text-align:right" align="right">low \| &lt;b&gt;x&lt;/b&gt;</td>~', $html);
        $this->assertSame(4, substr_count($html, '<td '));
        $this->assertMatchesRegularExpression('~<blockquote style="[^"]*border-left:3px solid #9ca3af~', $html);
        $this->assertMatchesRegularExpression('~<h1 style="[^"]+">Server summary</h1>~', $html);
        $this->assertStringNotContainsString('<b>', $html);
    }

    public function test_an_invitation_with_a_template_keeps_its_calendar_part(): void
    {
        $ada = $this->user('ada');
        $this->templates()->save(MailTemplates::INVITATION, '', "Subject: {{organizer}}: {{title}} ({{kind}})\n# {{title}}\n\nWhen: {{when}}\n");

        $this->putDav('/dav/calendars/ada/default/plan.ics', $ada, $this->token($ada), $this->invite())->assertCreated();

        $mail = $this->mails(Invitations::TYPE)[0];
        $this->assertStringEndsWith(': Planning (new)', $mail->subject);
        $this->assertSame('REQUEST', $mail->method);
        $this->assertStringContainsString("METHOD:REQUEST\r\n", (string) $mail->calendar);

        $raw = $mail->toEmail(new Address('dav@example.com'))->toString();
        $this->assertStringContainsString('multipart/alternative', $raw);
        $this->assertMatchesRegularExpression('/Content-Type: text\/plain;\s+charset=utf-8/', $raw);
        $this->assertMatchesRegularExpression('/Content-Type: text\/html;\s+charset=utf-8/', $raw);
        $this->assertMatchesRegularExpression('/Content-Type: text\/calendar;\s+charset=utf-8;\s+method=REQUEST/', $raw);
    }

    public function test_the_recipients_language_comes_first_then_any_language(): void
    {
        $en = $this->user('ada');
        $en->forceFill(['locale' => 'en'])->save();
        $ru = $this->user('bob');
        $ru->forceFill(['locale' => 'ru'])->save();
        $this->templates()->save(MailTemplates::PASSWORD_RESET, 'en', "Subject: English reset\n{{url}}");
        $this->templates()->save(MailTemplates::PASSWORD_RESET, '', "Subject: Any reset\n{{url}}");

        app(AccountMail::class)->passwordLink($en, 'https://dav.example.com/link');
        app(AccountMail::class)->passwordLink($ru, 'https://dav.example.com/link');

        $mails = $this->mails(AccountMail::PASSWORD_LINK);
        $this->assertSame(['English reset', 'Any reset'], [$mails[0]->subject, $mails[1]->subject]);
        $this->assertSame('https://dav.example.com/link', $mails[1]->text);
        $this->assertStringContainsString('href="https://dav.example.com/link"', (string) $mails[1]->html);
    }

    public function test_the_page_uploads_previews_downloads_and_removes_a_template(): void
    {
        $this->actingAs($this->admin());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->get('/admin/email?tab=templates')->assertOk()->assertSee('No templates');

        Livewire::test(Email::class)
            ->set('tab', Email::TEMPLATES)
            ->callAction(TestAction::make('uploadTemplate')->table(), data: [
                'name' => MailTemplates::LOCKOUT,
                'locale' => 'any',
                'file' => UploadedFile::fake()->createWithContent('lockout.md', "Subject: Locked\nHello {{nobody}}"),
            ])
            ->assertNotified('Could not save the template');
        $this->assertSame(0, DB::table('mail_templates')->count());

        Livewire::test(Email::class)
            ->set('tab', Email::TEMPLATES)
            ->callAction(TestAction::make('uploadTemplate')->table(), data: [
                'name' => MailTemplates::LOCKOUT,
                'locale' => 'any',
                'file' => UploadedFile::fake()->createWithContent('lockout.html', 'Hello {{username}}'),
            ])
            ->assertNotified('Could not save the template');

        Livewire::test(Email::class)
            ->set('tab', Email::TEMPLATES)
            ->callAction(TestAction::make('uploadTemplate')->table(), data: [
                'name' => MailTemplates::LOCKOUT,
                'locale' => 'ru',
                'file' => UploadedFile::fake()->createWithContent('lockout.md', "Subject: Locked for {{minutes}} minutes\n# Hello {{username}}"),
            ])
            ->assertNotified('Template saved');

        $id = (int) DB::table('mail_templates')->value('id');
        $this->assertSame('ru', DB::table('mail_templates')->value('locale'));

        Livewire::test(Email::class)
            ->set('tab', Email::TEMPLATES)
            ->assertSee('Lockout notice')
            ->mountAction(TestAction::make('preview')->table($id))
            ->assertMountedActionModalSee('Locked for 15 minutes')
            ->assertMountedActionModalSeeHtml('>Hello ada</h1>');
        Bus::assertNotDispatched(SendMail::class);

        Livewire::test(Email::class)
            ->set('tab', Email::TEMPLATES)
            ->callAction(TestAction::make('download')->table($id))
            ->assertFileDownloaded('template_lockout.ru.md');

        Livewire::test(Email::class)
            ->set('tab', Email::TEMPLATES)
            ->callAction(TestAction::make('remove')->table($id))
            ->assertNotified('Removed');
        $this->assertSame(0, DB::table('mail_templates')->count());
    }

    public function test_send_test_goes_only_to_the_signed_in_admin_five_times_an_hour(): void
    {
        $this->admin('other');
        $root = $this->admin();
        $this->actingAs($root);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->templates()->save(MailTemplates::SHARE, '', "Subject: {{owner}} shared {{name}}\nAccess: {{access}}");
        $id = (int) DB::table('mail_templates')->value('id');

        for ($i = 0; $i < Email::TESTS_PER_HOUR; $i++) {
            Livewire::test(Email::class)
                ->set('tab', Email::TEMPLATES)
                ->callAction(TestAction::make('sendTest')->table($id))
                ->assertNotified('Test message queued');
        }

        Livewire::test(Email::class)
            ->set('tab', Email::TEMPLATES)
            ->callAction(TestAction::make('sendTest')->table($id))
            ->assertNotified('Too many test messages');

        $mails = $this->mails('template-test');
        $this->assertCount(Email::TESTS_PER_HOUR, $mails);
        $this->assertSame([$root->email], array_values(array_unique(array_map(fn (MailMessage $mail): string => $mail->to, $mails))));
        $this->assertSame('Ada Lovelace (ada) shared Work', $mails[0]->subject);
        $this->assertSame('Access: read only', $mails[0]->text);
        $this->assertStringStartsWith('<!DOCTYPE html>', (string) $mails[0]->html);

        $this->travel(61)->minutes();
        Livewire::test(Email::class)
            ->set('tab', Email::TEMPLATES)
            ->callAction(TestAction::make('sendTest')->table($id))
            ->assertNotified('Test message queued');
    }

    public function test_the_settings_file_carries_the_templates_and_an_import_replaces_them(): void
    {
        $this->actingAs($this->admin());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->templates()->save(MailTemplates::LOCKOUT, 'ru', 'Locked: {{username}}');

        $export = app(SettingsTransfer::class)->export();
        $this->assertSame([['name' => MailTemplates::LOCKOUT, 'locale' => 'ru', 'body' => 'Locked: {{username}}']], $export['mail_templates']);
        $this->assertStringNotContainsString(self::PASSWORD, json_encode($export, JSON_THROW_ON_ERROR));

        // A file from before PR 114 has no list: the templates stay.
        Livewire::test(Configuration::class)
            ->callAction($this->backupAction('importSettings'), data: ['file' => $this->file(null)])
            ->assertMountedActionModalDontSee('Email templates')
            ->callMountedAction();
        $this->assertSame(1, DB::table('mail_templates')->count());

        Livewire::test(Configuration::class)
            ->callAction($this->backupAction('importSettings'), data: ['file' => $this->file([
                ['name' => MailTemplates::SIGN_IN, 'locale' => null, 'body' => 'Signed in: {{username}}'],
                ['name' => MailTemplates::SIGN_IN, 'locale' => 'xx', 'body' => 'Unknown language'],
                ['name' => MailTemplates::PASSWORD_RESET, 'locale' => null, 'body' => 'No link'],
            ])])
            ->assertMountedActionModalSee('1 email template replaces the saved ones.')
            ->assertMountedActionModalSee('2 email templates cannot be used on this server and are skipped.')
            ->callMountedAction()
            ->assertNotified('Settings imported');

        $this->assertSame([[MailTemplates::SIGN_IN, '', 'Signed in: {{username}}']], DB::table('mail_templates')->get()
            ->map(fn (object $row): array => [$row->name, $row->locale, $row->body])->all());

        // An empty list removes every template.
        Livewire::test(Configuration::class)
            ->callAction($this->backupAction('importSettings'), data: ['file' => $this->file([])])
            ->assertMountedActionModalSee('The file has no email templates: the saved ones are removed.')
            ->callMountedAction();
        $this->assertSame(0, DB::table('mail_templates')->count());
    }

    private function templates(): MailTemplates
    {
        return app(MailTemplates::class);
    }

    private function admin(string $username = 'root'): User
    {
        $user = $this->user($username);
        $user->forceFill(['is_admin' => true, 'email' => $username.'@example.org', 'password' => 'correct horse battery'])->save();

        return $user;
    }

    /**
     * @return list<MailMessage>
     */
    private function mails(string $type): array
    {
        return Bus::dispatched(SendMail::class, fn (SendMail $job): bool => $job->message->type === $type)
            ->map(fn (SendMail $job): MailMessage => $job->message)->values()->all();
    }

    private function backupAction(string $name): TestAction
    {
        return TestAction::make($name)->schemaComponent('settingsBackup', 'content');
    }

    /**
     * @param  list<mixed>|null  $templates
     */
    private function file(?array $templates): UploadedFile
    {
        $file = [
            'format' => 'nexusdav-settings',
            'format_version' => 1,
            'app_version' => '2.2.4',
            'exported_at' => '2026-11-01T18:00:00Z',
            'settings' => ['caldav' => null],
        ];

        if ($templates !== null) {
            $file['mail_templates'] = $templates;
        }

        return UploadedFile::fake()->createWithContent('settings.json', (string) json_encode($file, JSON_THROW_ON_ERROR));
    }

    private function item(string $uid, string $summary, string $when): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\nBEGIN:VEVENT\r\nUID:{$uid}\r\nDTSTAMP:20260101T000000Z\r\n"
            ."{$when}\r\nSUMMARY:{$summary}\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    private function invite(): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\nBEGIN:VEVENT\r\nUID:plan\r\nDTSTAMP:20260101T000000Z\r\n"
            ."DTSTART:20990101T100000Z\r\nDURATION:PT1H\r\nSUMMARY:Planning\r\nLOCATION:Room 4\r\nORGANIZER:mailto:ada@example.com\r\n"
            ."ATTENDEE:mailto:carol@outside.test\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    }
}
