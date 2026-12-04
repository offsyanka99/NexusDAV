<?php

namespace Tests\Feature;

use App\Filament\Portal\Notes;
use App\Models\User;
use App\Services\Dav\CollectionService;
use App\Services\Dav\SharingService;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 106: the markdown toolbar, Preview and the rendered read-only note.
 */
class PortalNoteMarkdownTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private const LIST = '/dav/calendars/ada/journal/';

    private User $ada;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        config(['nexusdav.env_set' => []]);
        app(SettingsService::class)->save(['portal' => true]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->travelTo(CarbonImmutable::parse('2026-11-04 09:00', 'UTC'));

        $this->ada = $this->portalUser('ada');
        $this->token = $this->token($this->ada);
        app(CollectionService::class)->createCalendar($this->ada, 'journal', 'Journal', null, '#10B981', false, true);
        $this->actingAs($this->ada);
    }

    public function test_new_edit_and_a_recurring_note_have_the_toolbar_and_the_page_its_script(): void
    {
        $this->putDav(self::LIST.'r.ics', $this->ada, $this->token, $this->journal('r', 'Weekly log', "DTSTART;VALUE=DATE:20261102\r\nRRULE:FREQ=WEEKLY\r\n"))->assertCreated();

        Livewire::test(Notes::class)
            ->assertSeeHtml('window.nexusdavNoteMarkdown')
            ->mountAction(TestAction::make('createNote')->table())
            ->assertMountedActionModalSeeHtml(['x-data="nexusdavNoteMarkdown()"', 'role="toolbar"', 'previewText'])
            ->assertMountedActionModalSee(['Bold', 'Italic', 'Underline', 'Strikethrough', 'Bulleted list', 'Numbered list', 'Heading 1', 'Heading 2', 'Heading 3', 'Quote', 'Horizontal line', 'Checkbox', 'Link', 'Code', 'Preview', 'Link address']);

        Livewire::test(Notes::class)
            ->mountAction(TestAction::make('editNote')->table($this->recordKey('r.ics')))
            ->assertMountedActionModalSeeHtml('role="toolbar"');
    }

    public function test_preview_renders_the_source_escapes_html_and_loads_nothing(): void
    {
        Http::fake();
        $source = "<script>alert(1)</script>\n\n**bold** ++under++\n\n- [ ] task\n\n![cat](https://tracker.example/cat.png)\n\n[x](javascript:alert(1))";

        $component = Livewire::test(Notes::class)
            ->mountAction(TestAction::make('createNote')->table())
            ->fillForm(['title' => 'Draft', 'text' => $source])
            ->mountAction(TestAction::make('previewText')->schemaComponent('text', 'mountedActionSchema0'))
            ->assertMountedActionModalSee('Draft')
            ->assertMountedActionModalSeeHtml(['data-note-preview', '&lt;script&gt;alert(1)&lt;/script&gt;', '<strong>bold</strong>', '<u>under</u>', '<input disabled="" type="checkbox"> task', '<p>cat</p>'])
            ->assertMountedActionModalDontSeeHtml(['<script>alert', '<img', 'javascript:']);

        Http::assertNothingSent();
        $this->assertSame(0, DB::table('item_index')->count(), 'Preview writes nothing.');

        // Closing the preview returns to the note with its text.
        $component->unmountAction()
            ->assertSchemaStateSet(['title' => 'Draft', 'text' => $source])
            ->callMountedAction()
            ->assertHasNoActionErrors();
        $this->assertSame(1, DB::table('item_index')->count());

        Livewire::test(Notes::class)
            ->mountAction(TestAction::make('createNote')->table())
            ->mountAction(TestAction::make('previewText')->schemaComponent('text', 'mountedActionSchema0'))
            ->assertMountedActionModalSee(['Preview', 'Nothing to preview yet.']);
    }

    public function test_a_save_without_a_text_change_keeps_the_description_and_toolbar_source_is_stored(): void
    {
        $description = 'DESCRIPTION;LANGUAGE=en:Line one  \n<b>kept</b>\n- [x] done\n';
        $this->putDav(self::LIST.'n.ics', $this->ada, $this->token, $this->journal('n', 'Plan', $description."\r\n"))->assertCreated();
        $key = $this->recordKey('n.ics');

        Livewire::test(Notes::class)
            ->mountAction(TestAction::make('editNote')->table($key))
            ->assertSchemaStateSet(['text' => "Line one  \n<b>kept</b>\n- [x] done\n"])
            ->fillForm(['title' => 'Plan B'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $body = $this->body($this->dav('GET', self::LIST.'n.ics', 'ada', $this->token));
        $this->assertStringContainsString('SUMMARY:Plan B', $body);
        $this->assertStringContainsString($description."\r\n", $body);

        // The toolbar writes markdown into the text; it is stored as the source.
        Livewire::test(Notes::class)
            ->mountAction(TestAction::make('editNote')->table($key))
            ->fillForm(['text' => "# Plan\n**Bold** ++under++\n- [ ] task\n[site](https://example.org)\n\n"])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $body = $this->body($this->dav('GET', self::LIST.'n.ics', 'ada', $this->token));
        $this->assertStringContainsString('DESCRIPTION:# Plan\n**Bold** ++under++\n- [ ] task\n[site](https://exam', $body);
        $this->assertStringContainsString('BEGIN:VJOURNAL', $body);
        $this->assertStringNotContainsString('<strong>', $body);
    }

    public function test_a_read_only_note_shows_the_rendered_text_without_the_toolbar(): void
    {
        $bob = $this->portalUser('bob');
        app(CollectionService::class)->createCalendar($bob, 'log', 'Bob log', null, '#3366CC', false, true);
        $this->putDav('/dav/calendars/bob/log/b.ics', $bob, $this->token($bob), $this->journal('b', 'Bob entry', "DESCRIPTION:**Hello** <b>raw</b>\\n- [x] done\r\n"))->assertCreated();
        $this->putDav('/dav/calendars/bob/log/e.ics', $bob, $this->token($bob), $this->journal('e', 'Empty entry'))->assertCreated();
        $this->shareCalendar($bob, $this->ada, SharingService::READ, 'log');

        Livewire::test(Notes::class)
            ->mountAction(TestAction::make('viewNote')->table($this->recordKey('b.ics')))
            ->assertMountedActionModalSeeHtml(['data-note-rendered', '<strong>Hello</strong> &lt;b&gt;raw&lt;/b&gt;', '<input checked="" disabled="" type="checkbox"> done'])
            ->assertMountedActionModalDontSeeHtml(['role="toolbar"', 'data-note-preview', '<b>raw</b>']);

        Livewire::test(Notes::class)
            ->mountAction(TestAction::make('viewNote')->table($this->recordKey('e.ics')))
            ->assertMountedActionModalSee('—')
            ->assertMountedActionModalDontSeeHtml(['data-note-rendered', 'role="toolbar"']);
    }

    private function journal(string $uid, string $summary, string $extra = ''): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//jtx//EN\r\nBEGIN:VJOURNAL\r\nUID:$uid\r\nDTSTAMP:20260101T000000Z\r\nSUMMARY:$summary\r\n{$extra}END:VJOURNAL\r\nEND:VCALENDAR\r\n";
    }

    private function recordKey(string $uri): string
    {
        return (string) DB::table('item_index')->where('uri', $uri)->value('id');
    }

    private function body(TestResponse $response): string
    {
        return $response->baseResponse instanceof StreamedResponse ? (string) $response->streamedContent() : (string) $response->getContent();
    }

    private function portalUser(string $username): User
    {
        $user = $this->user($username);
        $user->forceFill(['password' => 'secret-password-1'])->save();

        return $user;
    }
}
