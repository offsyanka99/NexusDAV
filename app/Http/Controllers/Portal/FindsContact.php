<?php

namespace App\Http\Controllers\Portal;

use App\Models\User;
use App\Services\Portal\ContactReader;
use App\Services\Portal\Exceptions\PortalException;
use App\Services\Portal\StoredItem;
use Filament\Facades\Filament;
use Illuminate\Http\Request;

/**
 * The signed-in user's contact named by the addressbook and uri query
 * parameters, looked up again for this user. Another user's contact answers 404.
 */
trait FindsContact
{
    /**
     * @return array{User, StoredItem}
     */
    private function contact(Request $request, ContactReader $contacts): array
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);
        $id = filter_var($request->query('addressbook'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $uri = $request->query('uri');
        abort_unless($id !== false && is_string($uri) && $uri !== '', 404);

        try {
            return [$user, $contacts->get($user, $id, $uri)];
        } catch (PortalException) {
            abort(404);
        }
    }
}
