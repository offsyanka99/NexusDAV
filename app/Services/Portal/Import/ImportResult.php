<?php

namespace App\Services\Portal\Import;

/**
 * What an import did (PR 63): how many items were added, replaced, left as
 * they were (their UID was already in the collection), left out (a kind of
 * item the calendar does not hold) and refused, and the first refused ones
 * with their reason, for the user.
 */
final class ImportResult
{
    /**
     * Refused items listed; the count holds them all.
     */
    public const LISTED = 100;

    public int $added = 0;

    public int $replaced = 0;

    public int $skipped = 0;

    public int $notHeld = 0;

    public int $refusedCount = 0;

    /**
     * @var list<array{position: int, label: ?string, reason: string}>
     */
    public array $refused = [];

    public function refuse(int $position, ?string $label, string $reason): void
    {
        $this->refusedCount++;

        if (count($this->refused) < self::LISTED) {
            $this->refused[] = ['position' => $position, 'label' => $label, 'reason' => $reason];
        }
    }

    public function total(): int
    {
        return $this->added + $this->replaced + $this->skipped + $this->notHeld + $this->refusedCount;
    }

    /**
     * @return array{added: int, replaced: int, skipped: int, notHeld: int, refusedCount: int, refused: list<array{position: int, label: ?string, reason: string}>}
     */
    public function toArray(): array
    {
        usort($this->refused, static fn (array $a, array $b): int => $a['position'] <=> $b['position']);

        return [
            'added' => $this->added,
            'replaced' => $this->replaced,
            'skipped' => $this->skipped,
            'notHeld' => $this->notHeld,
            'refusedCount' => $this->refusedCount,
            'refused' => $this->refused,
        ];
    }
}
