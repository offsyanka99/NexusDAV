<?php

namespace App\Services\Birthdays;

/**
 * What a refresh wrote to a birthday calendar, and how many contacts with a
 * birthday were left out because their card has no UID.
 */
final readonly class BirthdayChanges
{
    public function __construct(
        public int $added,
        public int $changed,
        public int $removed,
        public int $skipped = 0,
    ) {}

    public function none(): bool
    {
        return $this->added === 0 && $this->changed === 0 && $this->removed === 0;
    }
}
