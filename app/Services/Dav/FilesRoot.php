<?php

namespace App\Services\Dav;

use App\Services\FilesVolume;
use Sabre\DAVACL\AbstractPrincipalCollection;
use Sabre\DAVACL\PrincipalBackend\BackendInterface;

/**
 * /dav/files/. Lists and opens only the signed-in user's home: the principal
 * backend reports every other principal as missing, so another user's home
 * answers 404 like an unknown name.
 */
final class FilesRoot extends AbstractPrincipalCollection
{
    /**
     * @param  (\Closure(): bool)|null  $createOnly  true when the request must not replace a name (If-None-Match: *, or a COPY with Overwrite: F)
     */
    public function __construct(BackendInterface $principalBackend, private FileStorage $storage, string $principalPrefix = 'principals', private ?\Closure $createOnly = null)
    {
        parent::__construct($principalBackend, $principalPrefix);
    }

    public function getName()
    {
        return 'files';
    }

    /**
     * @param  array<string, mixed>  $principalInfo
     *
     * @throws FilesUnavailable when the files volume is not mounted
     */
    public function getChildForPrincipal(array $principalInfo)
    {
        if (! app(FilesVolume::class)->available()) {
            throw new FilesUnavailable;
        }

        return new FileHome($this->storage, $principalInfo, $this->createOnly);
    }
}
