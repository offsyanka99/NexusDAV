<?php

namespace App\Services\Dav;

use App\Support\Principals;
use Sabre\DAV\Exception\Forbidden;

/**
 * The top folder of one user's files, /dav/files/<username>/. Its directory
 * is created on first use.
 */
final class FileHome extends FileDirectory
{
    /**
     * @param  array<string, mixed>  $principal
     * @param  (\Closure(): bool)|null  $createOnly
     */
    public function __construct(FileStorage $storage, array $principal, ?\Closure $createOnly = null)
    {
        $uri = (string) ($principal['uri'] ?? '');
        $username = Principals::username($uri) ?? '';

        parent::__construct($storage->ensureHome($username), $uri, $storage, $createOnly);
    }

    public function delete()
    {
        throw new Forbidden('The file home cannot be deleted.');
    }

    public function setName($name)
    {
        throw new Forbidden('The file home cannot be renamed.');
    }
}
