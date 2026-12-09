<?php

namespace App\Http\Controllers\Portal;

use App\Services\Portal\ContactFields;
use App\Services\Portal\ContactPhoto;
use App\Services\Portal\ContactReader;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The signed-in user's contact photo, as a small JPEG for the list and the
 * forms (PR 80). The address book is looked up again for this user. A missing
 * photo and another user's contact both answer 404.
 */
final class ContactPhotoController
{
    use FindsContact;

    public function __invoke(Request $request, ContactReader $contacts): Response
    {
        [, $item] = $this->contact($request, $contacts);

        $bytes = ContactFields::photoBytes($item->card());
        $jpeg = is_string($bytes) ? ContactPhoto::avatar($bytes) : null;
        abort_if($jpeg === null, 404);

        return response($jpeg, 200, [
            'Content-Type' => 'image/jpeg',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
            'ETag' => $item->etag,
        ]);
    }
}
