<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Dav\FileStorage;
use App\Services\FilesVolume;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\FileHomePaths;
use App\Services\Portal\FileStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Normalizer;
use Tests\Support\PortalHelpers;
use Tests\TestCase;

/**
 * PR 147: FileHomePaths keeps every portal file path inside the user's home
 * (rule 1).
 */
class FileHomePathsTest extends TestCase
{
    use PortalHelpers, RefreshDatabase;

    private string $root;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = (string) config('nexusdav.files.path');
        config(['nexusdav.features.files' => true]);
        $this->ada = $this->user('ada');
    }

    public function test_a_path_that_leaves_the_home_is_not_found(): void
    {
        mkdir(dirname($this->root).'/outside', 0775, true);
        $this->paths()->existing($this->ada, '');
        mkdir($this->root.'/ada/Docs');

        foreach (['..', '.', '../outside', 'Docs/..', 'Docs/../..', './Docs', '/Docs', '/', "Docs\0", "Do\0cs/x"] as $path) {
            $this->assertRefused(NotFound::class, fn () => $this->paths()->existing($this->ada, $path));
        }

        $this->assertSame('Docs', $this->paths()->existing($this->ada, 'Docs/')['relative']);
    }

    public function test_a_path_through_a_symbolic_link_is_not_found(): void
    {
        mkdir(dirname($this->root).'/outside', 0775, true);
        file_put_contents(dirname($this->root).'/outside/secret.txt', 'outside');
        $this->paths()->existing($this->ada, '');
        symlink(dirname($this->root).'/outside', $this->root.'/ada/link');
        symlink(dirname($this->root).'/outside/secret.txt', $this->root.'/ada/secret.txt');

        foreach (['link', 'link/secret.txt', 'secret.txt'] as $path) {
            $this->assertRefused(NotFound::class, fn () => $this->paths()->existing($this->ada, $path));
        }
    }

    public function test_a_file_in_the_middle_of_a_path_is_not_found(): void
    {
        $this->paths()->existing($this->ada, '');
        file_put_contents($this->root.'/ada/a.txt', 'a');

        $this->assertSame('a.txt', $this->paths()->existing($this->ada, 'a.txt')['relative']);
        $this->assertRefused(NotFound::class, fn () => $this->paths()->existing($this->ada, 'a.txt/b.txt'));
    }

    public function test_an_nfd_name_resolves_to_its_nfc_entry(): void
    {
        $nfc = "Caf\u{00E9}";
        $this->paths()->existing($this->ada, '');
        mkdir($this->root.'/ada/'.$nfc);

        $target = $this->paths()->existing($this->ada, (string) Normalizer::normalize($nfc, Normalizer::FORM_D));

        $this->assertSame($nfc, $target['relative']);
        $this->assertSame($this->root.'/ada/'.$nfc, $target['absolute']);
        $this->assertSame('files/ada/'.$nfc, $target['dav']);
    }

    public function test_files_off_is_not_found(): void
    {
        config(['nexusdav.features.files' => false]);

        $this->assertRefused(NotFound::class, fn () => $this->paths()->existing($this->ada, ''));
        $this->assertDirectoryDoesNotExist($this->root.'/ada');
    }

    public function test_an_unavailable_volume_is_refused(): void
    {
        $this->assertTrue(app(FilesVolume::class)->available());
        (new FileStorage)->deleteTree($this->root);
        mkdir($this->root);

        $refused = $this->assertRefused(InvalidItem::class, fn () => $this->paths()->existing($this->ada, ''));

        $this->assertSame(FileStore::UNAVAILABLE, $refused->getMessage());
        $this->assertDirectoryDoesNotExist($this->root.'/ada');
    }

    public function test_the_home_itself_is_not_a_child(): void
    {
        $this->assertRefused(InvalidItem::class, fn () => $this->paths()->existingChild($this->ada, ''));
    }

    public function test_dav_paths_stay_under_the_users_files(): void
    {
        $home = $this->paths()->existing($this->ada, '');
        mkdir($this->root.'/ada/Docs');

        $this->assertSame('files/ada', $home['dav']);
        $this->assertSame('files/ada/Docs', $this->paths()->existing($this->ada, 'Docs')['dav']);
        $this->assertSame('files/ada/Docs/new.txt', $this->paths()->target($this->ada, $this->paths()->existing($this->ada, 'Docs'), 'new.txt')['dav']);
        $this->assertSame('files/ada/Docs', $this->paths()->parentOf($this->ada, $this->paths()->target($this->ada, $this->paths()->existing($this->ada, 'Docs'), 'new.txt'))['dav']);
        $this->assertSame('files/ada/Docs', $this->paths()->davPath($this->ada, 'Docs'));
    }

    private function paths(): FileHomePaths
    {
        return app(FileHomePaths::class);
    }
}
