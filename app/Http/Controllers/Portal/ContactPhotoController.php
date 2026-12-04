<?php

namespace App\Http\Controllers\Portal;

use App\Models\User;
use App\Services\Portal\ContactFields;
use App\Services\Portal\ContactPhoto;
use App\Services\Portal\ContactReader;
use App\Services\Portal\Exceptions\PortalException;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The signed-in user's contact photo, as a small JPEG for the list and the
 * forms (PR 80). The address book is looked up again for this user. A missing
 * photo and another user's contact both answer 404.
 */
final class ContactPhotoController
{
    public function __invoke(Request $request, ContactReader $contacts): Response
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);
        $id = filter_var($request->query('addressbook'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $uri = $request->query('uri');
        abort_unless($id !== false && is_string($uri) && $uri !== '', 404);

        try {
            $item = $contacts->get($user, $id, $uri);
        } catch (PortalException) {
            abort(404);
        }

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
