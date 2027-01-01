<?php

namespace App\Services\Agents;

use App\Models\User;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\Exceptions\ReadOnlyCollection;
use App\Services\Portal\PortalCollections;

/**
 * Where an agent writes a new item: the collection asked for, or else the
 * first one the user can change that takes it, their own first.
 */
final class Targets
{
    public function __construct(private PortalCollections $collections) {}

    /**
     * @param  'VEVENT'|'VTODO'|'VJOURNAL'  $component
     */
    public function calendar(User $user, ?int $id, string $component): CollectionRef
    {
        if ($id !== null) {
            $ref = $this->collections->find($user, CollectionRef::CALENDAR, $id);

            if (! $ref->takes($component)) {
                throw new ToolError(match ($component) {
                    'VEVENT' => 'This calendar does not hold events.',
                    'VTODO' => 'This calendar does not hold tasks.',
                    default => 'This calendar does not hold notes.',
                });
            }

            return $ref->isWritable() ? $ref : throw ReadOnlyCollection::for($ref);
        }

        $refs = array_values(array_filter($this->collections->calendars($user), static fn (CollectionRef $ref): bool => $ref->isWritable() && $ref->takes($component)));

        return $this->first($refs) ?? throw new ToolError('The user has no calendar for this that can be changed.');
    }

    public function addressBook(User $user, ?int $id): CollectionRef
    {
        if ($id !== null) {
            $ref = $this->collections->find($user, CollectionRef::ADDRESS_BOOK, $id);

            return $ref->isWritable() ? $ref : throw ReadOnlyCollection::for($ref);
        }

        $refs = array_values(array_filter($this->collections->addressBooks($user), static fn (CollectionRef $ref): bool => $ref->isWritable()));

        return $this->first($refs) ?? throw new ToolError('The user has no address book that can be changed.');
    }

    /**
     * A calendar the user sees that takes the component, for reading.
     */
    public function readable(User $user, int $id, string $component): CollectionRef
    {
        $ref = $this->collections->find($user, CollectionRef::CALENDAR, $id);

        return $ref->takes($component) ? $ref : throw new NotFound;
    }

    /**
     * @param  list<CollectionRef>  $refs
     */
    private function first(array $refs): ?CollectionRef
    {
        foreach ($refs as $ref) {
            if ($ref->isOwner()) {
                return $ref;
            }
        }

        return $refs[0] ?? null;
    }
}
