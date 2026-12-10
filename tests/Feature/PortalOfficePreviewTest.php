<?php

namespace Tests\Feature;

use App\Filament\Portal\Files;
use App\Models\User;
use App\Services\Dav\FileStorage;
use App\Services\Portal\FilePreview;
use App\Services\SettingsService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\PortalHelpers;
use Tests\TestCase;
use ZipArchive;

/**
 * PR 93: View of a Word document or a spreadsheet in Files. The browser
 * renders it; the server only confirms the package and serves its bytes.
 */
class PortalOfficePreviewTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private const WORD = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml';

    private const WORD_MACROS = 'application/vnd.ms-word.document.macroEnabled.main+xml';

    private const EXCEL = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml';

    private const EXCEL_MACROS = 'application/vnd.ms-excel.sheet.macroEnabled.main+xml';

    private const POWERPOINT = 'application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml';

    private string $root;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/nexusdav-portal-office-'.bin2hex(random_bytes(6));
        mkdir($this->root);

        config([
            'nexusdav.env_set' => [],
            'nexusdav.files.path' => $this->root,
            'nexusdav.features.push' => true,
            'nexusdav.push.files' => true,
            'app.url' => 'https://dav.example.org',
        ]);
        app(SettingsService::class)->save(['portal' => true, 'files' => true]);
        Filament::setCurrentPanel(Filament::getPanel('portal'));
        $this->fakeDelivery();

        $this->ada = $this->user('ada');
        $this->ada->forceFill(['password' => 'secret-password-1'])->save();
        $this->actingAs($this->ada);
        app(FileStorage::class)->ensureHome('ada');
    }

    protected function tearDown(): void
    {
        (new FileStorage)->deleteTree($this->root);

        parent::tearDown();
    }

    public function test_word_documents_and_spreadsheets_open_in_view_and_the_route_sends_their_type(): void
    {
        $this->putOoxml('letter.docx', self::WORD);
        $this->putOoxml('macros.docm', self::WORD_MACROS);
        $this->putOoxml('budget.xlsx', self::EXCEL);
        $this->putOoxml('macros.xlsm', self::EXCEL_MACROS);
        // LibreOffice and SheetJS do not write [Content_Types].xml first.
        $this->putOoxml('calc.xlsx', self::EXCEL, typesFirst: false);
        $this->putOds('table.ods', 'application/vnd.oasis.opendocument.spreadsheet');

        $files = [
            'letter.docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'macros.docm' => 'application/vnd.ms-word.document.macroEnabled.12',
            'budget.xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'macros.xlsm' => 'application/vnd.ms-excel.sheet.macroEnabled.12',
            'calc.xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'table.ods' => 'application/vnd.oasis.opendocument.spreadsheet',
        ];

        foreach ($files as $name => $type) {
            Livewire::test(Files::class)
                ->call('selectEntry', $name)
                ->assertActionVisible('preview')
                ->assertActionEnabled('preview')
                ->mountAction('preview')
                ->assertActionMounted('preview')
                ->assertMountedActionModalSeeHtml(['nexusdavOfficeViewer(', 'sandbox=""', 'referrerpolicy="no-referrer"']);

            $response = $this->get('/files/preview?path='.rawurlencode($name))->assertOk();
            $this->assertSame(file_get_contents($this->root.'/ada/'.$name), $this->body($response));
            $this->assertSame($type, $response->headers->get('Content-Type'));
            $this->assertStringStartsWith('inline; filename='.$name, (string) $response->headers->get('Content-Disposition'));
            $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->assertSame("sandbox; frame-ancestors 'none'; object-src 'none'; base-uri 'self'; form-action 'self'", $response->headers->get('Content-Security-Policy'));
        }

        Livewire::test(Files::class)->call('openEntry', 'letter.docx')->assertActionMounted('preview');

        $download = $this->get('/files/download?path=letter.docx')->assertOk();
        $this->assertSame('application/octet-stream', $download->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment; filename=letter.docx', (string) $download->headers->get('Content-Disposition'));
    }

    public function test_a_renamed_or_mismatched_file_and_other_office_types_have_no_view(): void
    {
        $this->putFile('tool.docx', "MZ\x90\x00\x03\x00\x00\x00");
        $this->putFile('broken.xlsx', "PK\x03\x04 not a zip");
        $this->putOoxml('sheet.docx', self::EXCEL);
        $this->putOoxml('letter.xlsx', self::WORD);
        $this->putOoxml('slides.pptx', self::POWERPOINT);
        $this->putOoxml('slides.docx', self::POWERPOINT);
        $this->putOds('text.ods', 'application/vnd.oasis.opendocument.text');
        $this->putOds('letter.odt', 'application/vnd.oasis.opendocument.text');
        $this->putZip('plain.xlsx', ['readme.txt' => 'hello']);
        $this->putFile('old.doc', "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1");

        foreach (['tool.docx', 'broken.xlsx', 'sheet.docx', 'letter.xlsx', 'slides.pptx', 'slides.docx', 'text.ods', 'letter.odt', 'plain.xlsx', 'old.doc'] as $name) {
            Livewire::test(Files::class)->call('selectEntry', $name)->assertActionHidden('preview');
            $this->get('/files/preview?path='.rawurlencode($name))->assertNotFound();
        }
    }

    public function test_an_office_file_over_the_limit_keeps_download_and_view_does_not_open(): void
    {
        $this->putOoxml('big.xlsx', self::EXCEL, padding: FilePreview::MAX_BYTES);

        Livewire::test(Files::class)
            ->call('selectEntry', 'big.xlsx')
            ->assertActionVisible('preview')
            ->assertActionDisabled('preview')
            ->assertSee('This file is too large to show here.')
            ->mountAction('preview')
            ->assertActionNotMounted('preview');

        $this->get('/files/preview?path=big.xlsx')->assertNotFound();
        $this->get('/files/download?path=big.xlsx')->assertOk();
    }

    public function test_another_users_document_is_not_found_and_view_writes_nothing(): void
    {
        $this->user('bob');
        app(FileStorage::class)->ensureHome('bob');
        $this->putOoxml('../bob/secret.docx', self::WORD);
        $this->putOoxml('letter.docx', self::WORD);
        $absolute = $this->root.'/ada/letter.docx';
        $content = file_get_contents($absolute);
        touch($absolute, time() - 3600);
        clearstatcache();
        $modified = filemtime($absolute);
        DB::table('push_outbox')->delete();

        $this->get('/files/preview?path='.rawurlencode('../bob/secret.docx'))->assertNotFound();
        Livewire::test(Files::class)->call('selectEntry', '../bob/secret.docx')->assertActionHidden('preview');

        Livewire::test(Files::class)
            ->call('selectEntry', 'letter.docx')
            ->mountAction('preview')
            ->assertActionMounted('preview')
            ->callMountedAction();
        $this->get('/files/preview?path=letter.docx')->assertOk();

        clearstatcache();
        $this->assertSame($content, file_get_contents($absolute));
        $this->assertSame($modified, filemtime($absolute));
        $this->assertSame(0, DB::table('push_outbox')->count(), 'A preview pushes nothing.');
    }

    private function putOoxml(string $path, string $main, bool $typesFirst = true, int $padding = 0): void
    {
        $types = '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Override PartName="/main.xml" ContentType="'.$main.'"/></Types>';
        $entries = [
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>',
            'main.xml' => '<?xml version="1.0" encoding="UTF-8"?><main/>',
        ];

        if ($padding > 0) {
            $entries['media/padding.bin'] = str_repeat("\0", $padding);
        }

        $this->putZip($path, $typesFirst ? ['[Content_Types].xml' => $types] + $entries : $entries + ['[Content_Types].xml' => $types]);
    }

    private function putOds(string $path, string $mimetype): void
    {
        $this->putZip($path, ['mimetype' => $mimetype, 'content.xml' => '<?xml version="1.0" encoding="UTF-8"?><office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0"/>']);
    }

    /**
     * @param  array<string, string>  $entries
     */
    private function putZip(string $path, array $entries): void
    {
        $absolute = $this->root.'/ada/'.$path;
        @mkdir(dirname($absolute), 0775, true);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($absolute, ZipArchive::CREATE | ZipArchive::OVERWRITE));

        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
            $zip->setCompressionName($name, ZipArchive::CM_STORE);
        }

        $zip->close();
    }

    private function putFile(string $path, string $content): void
    {
        file_put_contents($this->root.'/ada/'.$path, $content);
    }

    private function body(TestResponse $response): string
    {
        return $response->baseResponse instanceof StreamedResponse ? (string) $response->streamedContent() : (string) $response->getContent();
    }
}
