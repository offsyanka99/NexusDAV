<?php

namespace App\Services\Portal;

use App\Models\AddressBook;
use App\Models\AddressBookInstance;
use App\Models\User;
use App\Services\Dav\AddressBookBackend;
use App\Services\Dav\CollectionService;
use App\Services\Dav\DavWriteLock;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\NotFound;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Sabre\CardDAV\Plugin as CardDavPlugin;
use Sabre\DAV\PropPatch;

/**
 * The user's own address books in the portal (PR 58): create, edit and
 * delete through CollectionService, the same as the admin panel; and the
 * user's own name and description for an address book shared with them
 * (their instance, as a client's PROPPATCH sets them). Every call looks the
 * address book up again for the signed-in user (Decision 10).
 */
final class PortalAddressBooks
{
    public function __construct(
        private PortalCollections $collections,
        private CollectionService $service,
    ) {}

    /**
     * The address books the user sees: their own first, then by name.
     *
     * @return list<CollectionRef>
     */
    public function all(User $user): array
    {
        $books = $this->collections->addressBooks($user);
        usort($books, static fn (CollectionRef $a, CollectionRef $b): int => [! $a->isOwner(), mb_strtolower($a->name)] <=> [! $b->isOwner(), mb_strtolower($b->name)]);

        return $books;
    }

    /**
     * A new address book; its URI comes from the name (see uri()).
     */
    public function create(User $user, string $name, ?string $description): CollectionRef
    {
        $uri = $this->uri($user, $name);
        $this->call(fn () => $this->service->createAddressBook($user, $uri, $name, $description));

        foreach ($this->collections->addressBooks($user) as $ref) {
            if ($ref->isOwner() && $ref->uri === $uri) {
                return $ref;
            }
        }

        throw new NotFound;
    }

    /**
     * The owner changes the address book itself; a sharee changes only their
     * own name and description for it.
     */
    public function update(User $user, int $addressBookId, string $name, ?string $description): void
    {
        $ref = $this->collections->find($user, CollectionRef::ADDRESS_BOOK, $addressBookId);

        if ($ref->isOwner()) {
            $this->call(fn () => $this->service->updateAddressBook($user, $this->book($ref), $name, $description));

            return;
        }

        $name = trim($name);
        $description = $description !== null && trim($description) !== '' ? trim($description) : null;

        if ($name === '' || mb_strlen($name) > 255) {
            throw new InvalidItem($name === '' ? 'Display name is required.' : 'Display name is too long.');
        }

        $instance = AddressBookInstance::query()->whereKey((int) $ref->instanceId)
            ->where('addressbookid', $ref->id)->where('principaluri', $user->principal_uri)->first() ?? throw new NotFound;

        DB::transaction(function () use ($ref, $instance, $name, $description): void {
            DavWriteLock::lockAddressBook($ref->id);
            $patch = new PropPatch([
                '{DAV:}displayname' => $name,
                '{'.CardDavPlugin::NS_CARDDAV.'}addressbook-description' => $description,
            ]);
            app(AddressBookBackend::class)->updateShare((int) $instance->getKey(), $patch);

            if ($patch->commit() !== true) {
                throw new RuntimeException('The address book could not be saved.');
            }
        });
    }

    public function delete(User $user, int $addressBookId): void
    {
        $ref = $this->owned($user, $addressBookId);
        $this->call(fn () => $this->service->deleteAddressBook($user, $this->book($ref)));
    }

    /**
     * What deleting the address book takes with it, for the confirmation.
     *
     * @return array{contacts: int, sharees: int}
     */
    public function summary(User $user, int $addressBookId): array
    {
        $ref = $this->owned($user, $addressBookId);

        return [
            'contacts' => DB::table('cards')->where('addressbookid', $ref->id)->count(),
            'sharees' => AddressBookInstance::query()->where('addressbookid', $ref->id)->count(),
        ];
    }

    /**
     * An address book URI from the name: lower-case ASCII words joined by
     * dashes (Cyrillic is transliterated), at most 60 characters, else
     * "contacts"; "-2", "-3", ... when the user's address book home already
     * has it.
     */
    public function uri(User $user, string $name): string
    {
        $slug = rtrim(substr(trim(Str::slug(Str::ascii($name)), '-'), 0, 60), '-');
        $base = preg_match(CollectionService::SLUG_PATTERN, $slug) === 1 ? $slug : 'contacts';
        $candidate = $base;

        for ($i = 2; $this->service->addressBookUriTaken($user, $candidate); $i++) {
            $candidate = $base.'-'.$i;
        }

        return $candidate;
    }

    private function owned(User $user, int $addressBookId): CollectionRef
    {
        $ref = $this->collections->find($user, CollectionRef::ADDRESS_BOOK, $addressBookId);

        if (! $ref->isOwner()) {
            throw new NotFound;
        }

        return $ref;
    }

    private function book(CollectionRef $ref): AddressBook
    {
        return AddressBook::query()->find($ref->id) ?? throw new NotFound;
    }

    /**
     * CollectionService's refusals as the portal's InvalidItem.
     */
    private function call(callable $write): void
    {
        try {
            $write();
        } catch (InvalidArgumentException $exception) {
            throw new InvalidItem($exception->getMessage());
        }
    }
}
