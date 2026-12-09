<?php

namespace App\Http\Controllers\Portal;

use App\Services\Portal\ContactFields;
use App\Services\Portal\ContactReader;
use App\Services\Portal\PortalLog;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * One contact as a .vcf file, the card as stored, for the signed-in user.
 * The address book is looked up again. Another user's contact answers 404.
 */
final class ContactCardController
{
    use FindsContact;

    public function __invoke(Request $request, ContactReader $contacts): Response
    {
        [$user, $item] = $this->contact($request, $contacts);

        $name = trim(ContactFields::read($item->card())['display']);
        PortalLog::info('Portal contact exported', ['username' => $user->username]);

        return response($item->data, 200, [
            'Content-Type' => 'text/vcard; charset=utf-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, self::filename($name, $item->uri), self::fallback($name)),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private static function filename(string $name, string $uri): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', ' ', $name));

        if ($name === '') {
            $name = pathinfo($uri, PATHINFO_FILENAME);
        }

        $name = mb_substr($name, 0, 100);

        return ($name === '' ? 'contact' : $name).'.vcf';
    }

    private static function fallback(string $name): string
    {
        $slug = Str::slug(Str::ascii($name));

        return ($slug === '' ? 'contact' : $slug).'.vcf';
    }
}
