<?php

namespace App\Http\Controllers\Portal;

use App\Models\User;
use App\Portal\AttachmentForm;
use App\Services\Portal\CalendarItemReader;
use App\Services\Portal\ContactReader;
use App\Services\Portal\Exceptions\PortalException;
use App\Services\Portal\ItemAttachments;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Downloads a file attached to an event, task, note or contact the
 * signed-in user sees: the item is read again for this user, so another
 * user's item answers 404. The file is sent as an attachment of type
 * application/octet-stream, so a browser never renders it; its name is in
 * no log line (the query string is left out).
 */
final class AttachmentDownloadController
{
    public function __invoke(Request $request, CalendarItemReader $calendars, ContactReader $contacts): Response
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);
        $type = $request->query('type');
        $id = filter_var($request->query('collection'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $uri = $request->query('uri');
        $key = $request->query('key');
        abort_unless(in_array($type, [AttachmentForm::CALENDAR, AttachmentForm::CONTACT], true) && $id !== false && is_string($uri) && $uri !== '' && is_string($key) && $key !== '', 404);

        try {
            $document = $type === AttachmentForm::CALENDAR
                ? $calendars->get($user, $id, $uri)->calendar()
                : $contacts->get($user, $id, $uri)->card();
        } catch (PortalException) {
            abort(404);
        }

        $attachment = ItemAttachments::find($document, $key);
        $document->destroy();
        abort_if($attachment === null, 404);

        return response($attachment['bytes'], 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => (string) strlen($attachment['bytes']),
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $attachment['name'], FileDownloadController::fallback($attachment['name'])),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
