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

/**
 * PR 104 and 105: View of an image, a PDF, a video or a text file in Files.
 */
class PortalFilePreviewTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01 jpeg";

    private const PNG = "\x89PNG\r\n\x1A\n\x00\x00\x00\x0DIHDR png";

    private const GIF = "GIF89a\x01\x00\x01\x00 gif";

    private const WEBP = "RIFF\x24\x00\x00\x00WEBPVP8 webp";

    private const PDF = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n1 0 obj";

    private const MP4 = "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00isomiso2\x00\x00\x00\x08free";

    private const WEBM = "\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01\x42\xF7\x81\x01\x42\xF2\x81\x04\x42\xF3\x81\x08\x42\x82\x84webm\x42\x87\x81\x04";

    private const AVI = "RIFF\x24\x00\x00\x00AVI LIST\x00\x00\x00\x00";

    private string $root;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/nexusdav-portal-preview-'.bin2hex(random_bytes(6));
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

    public function test_images_and_a_pdf_open_in_view_and_the_route_sends_their_sniffed_type(): void
    {
        $files = [
            'photo.jpg' => [self::JPEG, 'image/jpeg'],
            'photo.png' => [self::PNG, 'image/png'],
            'photo.gif' => [self::GIF, 'image/gif'],
            'photo.webp' => [self::WEBP, 'image/webp'],
            'report.pdf' => [self::PDF, 'application/pdf'],
        ];

        foreach ($files as $name => [$content, $type]) {
            $this->putFile($name, $content);
            $url = route('filament.portal.files.preview', ['path' => $name]);

            Livewire::test(Files::class)
                ->call('selectEntry', $name)
                ->assertActionVisible('preview')
                ->assertActionEnabled('preview')
                ->mountAction('preview')
                ->assertActionMounted('preview')
                ->assertMountedActionModalSeeHtml($type === 'application/pdf' ? 'nexusdavPdfViewer(' : '<img src="'.e($url).'"');

            $response = $this->get('/files/preview?path='.rawurlencode($name))->assertOk();
            $this->assertSame($content, $this->body($response));
            $this->assertSame($type, $response->headers->get('Content-Type'));
            $this->assertStringStartsWith('inline; filename='.$name, (string) $response->headers->get('Content-Disposition'));
            $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
            $this->assertSame("sandbox; frame-ancestors 'none'; object-src 'none'; base-uri 'self'; form-action 'self'", $response->headers->get('Content-Security-Policy'));
        }

        // Download is still an attachment that a browser saves.
        $download = $this->get('/files/download?path=photo.png')->assertOk();
        $this->assertSame('application/octet-stream', $download->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment; filename=photo.png', (string) $download->headers->get('Content-Disposition'));
    }

    public function test_a_renamed_file_and_a_type_outside_the_set_have_no_view(): void
    {
        $this->putFile('page.png', '<html><script>alert(1)</script></html>');
        $this->putFile('clip.avi', self::AVI);
        $this->putFile('clip.txt', self::MP4);
        $this->putFile('tool.jpg', "MZ\x90\x00\x03\x00\x00\x00");
        $this->putFile('picture.bmp', "BM\x36\x00\x00\x00");

        foreach (['page.png', 'clip.avi', 'clip.txt', 'tool.jpg', 'picture.bmp'] as $name) {
            Livewire::test(Files::class)->call('selectEntry', $name)->assertActionHidden('preview');
            $this->get('/files/preview?path='.rawurlencode($name))->assertNotFound();
        }
    }

    public function test_text_html_and_svg_show_as_escaped_text_and_the_route_does_not_serve_them(): void
    {
        $this->putFile('notes.txt', "Line one\nLine <two> & three");
        $this->putFile('page.html', '<html><script>alert(1)</script></html>');
        $this->putFile('icon.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(2)</script></svg>');

        Livewire::test(Files::class)
            ->call('selectEntry', 'notes.txt')
            ->mountAction('preview')
            ->assertMountedActionModalSee("Line one\nLine <two> & three");

        foreach (['page.html' => '<script>alert(1)</script>', 'icon.svg' => '<script>alert(2)</script>'] as $name => $script) {
            Livewire::test(Files::class)
                ->call('selectEntry', $name)
                ->assertActionVisible('preview')
                ->mountAction('preview')
                ->assertMountedActionModalSee($script)
                ->assertMountedActionModalDontSee($script, false);
            $this->get('/files/preview?path='.rawurlencode($name))->assertNotFound();
        }

        $this->get('/files/preview?path=notes.txt')->assertNotFound();
    }

    public function test_json_is_indented_for_view_and_the_file_is_unchanged(): void
    {
        $json = "\u{FEFF}".'{"a":[1,2.50,{}],"b":"x,\"y\":[z]","big":12345678901234567890,"c":{"d":null}}';
        $this->putFile('data.json', $json);
        $this->putFile('broken.json', '{"a":1,');

        $expected = <<<'JSON'
            {
              "a": [
                1,
                2.50,
                {}
              ],
              "b": "x,\"y\":[z]",
              "big": 12345678901234567890,
              "c": {
                "d": null
              }
            }
            JSON;

        Livewire::test(Files::class)
            ->call('selectEntry', 'data.json')
            ->mountAction('preview')
            ->assertMountedActionModalSee($expected);
        Livewire::test(Files::class)
            ->call('selectEntry', 'broken.json')
            ->mountAction('preview')
            ->assertMountedActionModalSee('{"a":1,');

        $this->assertSame($json, file_get_contents($this->root.'/ada/data.json'));
    }

    public function test_a_file_over_the_limit_keeps_download_and_view_does_not_open(): void
    {
        $this->putSparse('big.png', self::PNG, FilePreview::MAX_BYTES + 1);
        $this->putSparse('exact.png', self::PNG, FilePreview::MAX_BYTES);
        $this->putFile('big.txt', str_repeat('a', FilePreview::TEXT_MAX_BYTES + 1));
        $this->putSparse('long.mp4', self::MP4, FilePreview::MAX_BYTES + 1);

        foreach (['big.png', 'big.txt'] as $name) {
            Livewire::test(Files::class)
                ->call('selectEntry', $name)
                ->assertActionVisible('preview')
                ->assertActionDisabled('preview')
                ->assertSee('This file is too large to show here.')
                ->mountAction('preview')
                ->assertActionNotMounted('preview');
        }

        $this->get('/files/preview?path=big.png')->assertNotFound();
        $download = $this->get('/files/download?path=big.png')->assertOk();
        $this->assertSame('application/octet-stream', $download->headers->get('Content-Type'));
        $this->assertSame((string) (FilePreview::MAX_BYTES + 1), $download->headers->get('Content-Length'));

        Livewire::test(Files::class)->call('selectEntry', 'exact.png')->assertActionEnabled('preview');
        $this->get('/files/preview?path=exact.png', ['Range' => 'bytes=0-3'])->assertStatus(206);

        // Video is streamed and has no limit.
        Livewire::test(Files::class)->call('selectEntry', 'long.mp4')->assertActionEnabled('preview');
        $this->get('/files/preview?path=long.mp4', ['Range' => 'bytes=0-3'])->assertStatus(206);
    }

    public function test_another_users_path_a_folder_and_a_missing_path_are_not_found(): void
    {
        $this->user('bob');
        app(FileStorage::class)->ensureHome('bob');
        file_put_contents($this->root.'/bob/secret.png', self::PNG);
        $this->putFile('Docs/photo.png', self::PNG);

        $this->get('/files/preview?path='.rawurlencode('../bob/secret.png'))->assertNotFound();
        $this->get('/files/preview?path=Docs')->assertNotFound();
        $this->get('/files/preview?path=missing.png')->assertNotFound();
        $this->get('/files/preview')->assertNotFound();
        $this->get('/files/preview?path='.rawurlencode('Docs/photo.png'))->assertOk();

        Livewire::test(Files::class)->call('selectEntry', '../bob/secret.png')->assertActionHidden('preview');
        Livewire::test(Files::class)->call('selectEntry', 'Docs')->assertActionHidden('preview');
    }

    public function test_a_locked_file_still_previews_and_view_writes_nothing(): void
    {
        $this->putFile('Docs/photo.png', self::PNG);
        $absolute = $this->root.'/ada/Docs/photo.png';
        touch($absolute, time() - 3600);
        clearstatcache();
        $modified = filemtime($absolute);
        DB::table('locks')->insert(['owner' => 'phone', 'timeout' => 600, 'created' => time(), 'token' => 'opaquelocktoken:'.bin2hex(random_bytes(8)), 'scope' => 1, 'depth' => 0, 'uri' => 'files/ada/Docs/photo.png']);
        DB::table('push_outbox')->delete();

        Livewire::test(Files::class)
            ->call('selectEntry', 'Docs/photo.png')
            ->mountAction('preview')
            ->assertActionMounted('preview')
            ->callMountedAction();
        $this->assertSame(self::PNG, $this->body($this->get('/files/preview?path='.rawurlencode('Docs/photo.png'))->assertOk()));

        clearstatcache();
        $this->assertSame(self::PNG, file_get_contents($absolute));
        $this->assertSame($modified, filemtime($absolute));
        $this->assertSame(0, DB::table('push_outbox')->count(), 'A preview pushes nothing.');
    }

    public function test_a_video_shows_the_player_and_the_route_answers_ranges(): void
    {
        $mp4 = self::MP4.random_bytes(1000);
        $size = strlen($mp4);
        $this->putFile('clip.mp4', $mp4);
        $this->putFile('clip.webm', self::WEBM);

        foreach (['clip.mp4' => 'video/mp4', 'clip.webm' => 'video/webm'] as $name => $type) {
            Livewire::test(Files::class)
                ->call('selectEntry', $name)
                ->mountAction('preview')
                ->assertMountedActionModalSeeHtml(['<video src="'.e(route('filament.portal.files.preview', ['path' => $name])).'"', 'preload="metadata"']);
            $this->assertSame($type, $this->get('/files/preview?path='.$name)->headers->get('Content-Type'));
        }

        $whole = $this->get('/files/preview?path=clip.mp4')->assertOk();
        $this->assertInstanceOf(StreamedResponse::class, $whole->baseResponse, 'The file is streamed, not read into a string.');
        $this->assertSame('bytes', $whole->headers->get('Accept-Ranges'));
        $this->assertSame($mp4, $this->body($whole));

        $middle = $this->get('/files/preview?path=clip.mp4', ['Range' => 'bytes=100-199'])->assertStatus(206);
        $this->assertSame('bytes 100-199/'.$size, $middle->headers->get('Content-Range'));
        $this->assertSame('100', $middle->headers->get('Content-Length'));
        $this->assertSame(substr($mp4, 100, 100), $this->body($middle));

        $tail = $this->get('/files/preview?path=clip.mp4', ['Range' => 'bytes=-10'])->assertStatus(206);
        $this->assertSame(substr($mp4, -10), $this->body($tail));
        $open = $this->get('/files/preview?path=clip.mp4', ['Range' => 'bytes='.($size - 5).'-'])->assertStatus(206);
        $this->assertSame(substr($mp4, -5), $this->body($open));

        $past = $this->get('/files/preview?path=clip.mp4', ['Range' => 'bytes='.$size.'-'])->assertStatus(416);
        $this->assertSame('bytes */'.$size, $past->headers->get('Content-Range'));

        $several = $this->get('/files/preview?path=clip.mp4', ['Range' => 'bytes=0-1,5-6'])->assertOk();
        $this->assertSame($mp4, $this->body($several));
    }

    public function test_an_image_has_a_thumbnail_and_a_double_click_opens_view_or_the_folder(): void
    {
        $this->putFile('Docs/photo.png', self::PNG);
        $this->putFile('notes.txt', 'hello');
        $this->putFile('tool.bin', "MZ\x90\x00");
        $this->putSparse('big.png', self::PNG, FilePreview::MAX_BYTES + 1);
        $thumbnail = '<img src="'.e(route('filament.portal.files.preview', ['path' => 'Docs/photo.png'])).'"';

        Livewire::test(Files::class)
            ->call('selectEntry', 'Docs/photo.png')
            ->assertSeeHtml($thumbnail)
            ->assertSee('More actions');
        Livewire::test(Files::class)->call('selectEntry', 'big.png')->assertDontSeeHtml('/files/preview?path=big.png');
        Livewire::test(Files::class)->call('selectEntry', 'notes.txt')->assertDontSeeHtml('/files/preview?path=');

        Livewire::test(Files::class)
            ->call('openEntry', 'Docs/photo.png')
            ->assertSet('selected', 'Docs/photo.png')
            ->assertActionMounted('preview');
        Livewire::test(Files::class)->call('openEntry', 'notes.txt')->assertActionMounted('preview');
        Livewire::test(Files::class)->call('openEntry', 'tool.bin')->assertSet('selected', 'tool.bin')->assertActionNotMounted('preview');
        Livewire::test(Files::class)->call('openEntry', 'big.png')->assertSet('selected', 'big.png')->assertActionNotMounted('preview');
        Livewire::test(Files::class)->call('openEntry', 'Docs')->assertRedirect(Files::getUrl(['folder' => 'Docs']));
    }

    private function putFile(string $path, string $content): void
    {
        $absolute = $this->root.'/ada/'.$path;
        @mkdir(dirname($absolute), 0775, true);
        file_put_contents($absolute, $content);
    }

    private function putSparse(string $path, string $head, int $size): void
    {
        $handle = fopen($this->root.'/ada/'.$path, 'wb');
        $this->assertIsResource($handle);
        fwrite($handle, $head);
        ftruncate($handle, $size);
        fclose($handle);
    }

    private function body(TestResponse $response): string
    {
        return $response->baseResponse instanceof StreamedResponse ? (string) $response->streamedContent() : (string) $response->getContent();
    }
}
