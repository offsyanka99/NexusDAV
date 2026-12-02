<?php

namespace App\Http\Controllers\Portal;

use App\Models\User;
use App\Services\Portal\CollectionExport;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\Exceptions\PortalException;
use App\Services\Portal\PortalLog;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Downloads a calendar (.ics) or an address book (.vcf) the signed-in user
 * sees (PR 62), streamed from CollectionExport and named after the
 * collection. The id is looked up again for the user; another user's id
 * answers 404. The portal session applies; no name is in the address.
 */
final class CollectionExportController
{
    public function calendar(Request $request, CollectionExport $export): StreamedResponse
    {
        return $this->send($request, $export, CollectionRef::CALENDAR, 'ics', 'text/calendar');
    }

    public function addressBook(Request $request, CollectionExport $export): StreamedResponse
    {
        return $this->send($request, $export, CollectionRef::ADDRESS_BOOK, 'vcf', 'text/vcard');
    }

    private function send(Request $request, CollectionExport $export, string $type, string $extension, string $mime): StreamedResponse
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);
        $id = filter_var($request->query('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($id === false, 404);

        try {
            $ref = $export->collection($user, $type, $id);
            $parts = $type === CollectionRef::CALENDAR ? $export->calendar($user, $id) : $export->addressBook($user, $id);
        } catch (PortalException) {
            abort(404);
        }

        PortalLog::info('Portal collection exported', ['username' => $user->username, 'type' => $type]);

        return new StreamedResponse(static function () use ($parts, $export, $user, $type): void {
            foreach ($parts as $part) {
                echo $part;
            }

            // The file is a streamed link, so this can only reach the user's next page.
            if ($export->skipped > 0) {
                PortalLog::log('warning', 'Portal export left items out', ['username' => $user->username, 'type' => $type, 'skipped' => $export->skipped]);
                Notification::make()->warning()->title(trans_choice(':count item could not be exported.|:count items could not be exported.', $export->skipped, ['count' => $export->skipped]))->send();
            }
        }, 200, [
            'Content-Type' => $mime.'; charset=utf-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, self::name($ref, $extension), self::fallback($ref, $extension)),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private static function name(CollectionRef $ref, string $extension): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', ' ', $ref->name));

        return ($name === '' ? $ref->uri : mb_substr($name, 0, 100)).'.'.$extension;
    }

    private static function fallback(CollectionRef $ref, string $extension): string
    {
        $slug = Str::slug(Str::ascii($ref->name));

        return ($slug === '' ? 'export' : $slug).'.'.$extension;
    }
}
