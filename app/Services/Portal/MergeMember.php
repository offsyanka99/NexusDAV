<?php

namespace App\Services\Portal;

use Sabre\VObject\Component\VCard;

/**
 * One contact of a duplicate group as the merge reads it (PR 91): its key in
 * the group's form (m0, m1, ...), the stored card, the form fields and when
 * it was last changed.
 */
final class MergeMember
{
    /**
     * @param  array<string, mixed>  $fields  ContactFields::read()
     */
    public function __construct(
        public readonly string $key,
        public readonly StoredItem $item,
        public readonly array $fields,
        public readonly int $modified,
    ) {}

    public function writable(): bool
    {
        return $this->item->collection->isWritable();
    }

    public function card(): VCard
    {
        return $this->item->card();
    }

    public function name(): string
    {
        $name = trim((string) $this->fields['display']);

        if ($name === '') {
            $name = trim($this->fields['given'].' '.$this->fields['family']);
        }

        return $name !== '' ? $name : __('(No name)');
    }

    /**
     * The name with the address book, for a choice in the merge form.
     */
    public function label(): string
    {
        $book = $this->item->collection;

        return $book->ownerName !== null
            ? __(':name in :book (from :owner)', ['name' => $this->name(), 'book' => $book->name, 'owner' => $book->ownerName])
            : __(':name in :book', ['name' => $this->name(), 'book' => $book->name]);
    }
}
