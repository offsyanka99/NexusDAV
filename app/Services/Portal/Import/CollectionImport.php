<?php

namespace App\Services\Portal\Import;

use App\Models\User;
use App\Services\Mail\Invitations;
use App\Services\Portal\BatchItem;
use App\Services\Portal\BatchResult;
use App\Services\Portal\CalendarItemStore;
use App\Services\Portal\CollectionRef;
use App\Services\Portal\ContactStore;
use App\Services\Portal\Exceptions\InvalidItem;
use App\Services\Portal\Exceptions\ReadOnlyCollection;
use App\Services\Portal\ItemStore;
use App\Services\Portal\PortalCollections;
use App\Support\PanelErrorTranslator;
use Closure;

/**
 * Imports an .ics file into a calendar or a .vcf file into an address book
 * (PR 63): the user's own collection or a read-write share. The file is read
 * as a stream and written with the stores' batches, BATCH items each, so a
 * large import neither holds the file in memory nor the write lock for
 * long, and push merges each batch into one message. Every item is checked
 * like a client upload; a refused item does not stop the others. An item
 * whose UID is already in the collection is left (Skip) or written over
 * (Replace).
 */
final class CollectionImport
{
    public const BATCH = 100;

    /**
     * The largest file, as a calendar or contact body from a client.
     */
    public const MAX_BYTES = 128 * 1048576;

    public int $batchSize = self::BATCH;

    /**
     * Called after each written batch with the result so far (PR 83).
     */
    public ?Closure $afterBatch = null;

    public function __construct(private PortalCollections $collections) {}

    /**
     * @param  resource  $stream
     */
    public function calendar(User $user, int $calendarId, $stream, bool $replace): ImportResult
    {
        $ref = $this->writable($user, CollectionRef::CALENDAR, $calendarId);
        $result = new ImportResult;
        $splitter = new ICalendarSplitter($stream);

        try {
            $splitter->read();

            if (! $splitter->calendar) {
                throw new InvalidItem('The file is not an iCalendar file.');
            }

            $items = (function () use ($splitter, $ref, $result) {
                foreach ($splitter->objects() as $object) {
                    $kind = count($object['kinds']) === 1 ? $object['kinds'][0] : null;

                    if ($kind !== null && ! $ref->takes($kind)) {
                        $result->notHeld++;

                        continue;
                    }

                    yield $object;
                }
            })();

            // An imported file holds events that were sent before: no
            // invitations (PR 98).
            app(Invitations::class)->withoutMail(fn () => $this->write($user, app(CalendarItemStore::class), $ref, $items, $replace, $result));

            foreach ($splitter->refused as $refused) {
                $result->refuse($refused['position'], $refused['label'], PanelErrorTranslator::translate($refused['reason']));
            }
        } finally {
            $splitter->cleanUp();
        }

        return $result;
    }

    /**
     * @param  resource  $stream
     */
    public function addressBook(User $user, int $addressBookId, $stream, bool $replace): ImportResult
    {
        $ref = $this->writable($user, CollectionRef::ADDRESS_BOOK, $addressBookId);
        $result = new ImportResult;
        $counter = new VCardSplitter;

        $this->write($user, app(ContactStore::class), $ref, VCardSplitter::cards($stream, $counter), $replace, $result);

        if ($counter->cards === 0) {
            throw new InvalidItem('The file holds no contacts.');
        }

        return $result;
    }

    /**
     * @param  iterable<int, array{data: string, position: int, label: ?string}>  $items
     */
    private function write(User $user, ItemStore $store, CollectionRef $ref, iterable $items, bool $replace, ImportResult $result): void
    {
        $batch = [];

        foreach ($items as $item) {
            $batch[] = $item;

            if (count($batch) >= max(1, $this->batchSize)) {
                $this->flush($user, $store, $ref, $batch, $replace, $result);
                $batch = [];
            }
        }

        if ($batch !== []) {
            $this->flush($user, $store, $ref, $batch, $replace, $result);
        }
    }

    /**
     * @param  list<array{data: string, position: int, label: ?string}>  $batch
     */
    private function flush(User $user, ItemStore $store, CollectionRef $ref, array $batch, bool $replace, ImportResult $result): void
    {
        $written = $store->batch($user, $ref->id, array_map(static fn (array $item): BatchItem => new BatchItem($item['data']), $batch), $replace ? ItemStore::REPLACE : ItemStore::SKIP);

        // sabre's parsed objects hold reference cycles; collected per batch,
        // they never pile up between PHP's own collector runs.
        gc_collect_cycles();

        foreach ($written->items() as $item) {
            match ($item['status']) {
                BatchResult::CREATED => $result->added++,
                BatchResult::UPDATED => $result->replaced++,
                BatchResult::SKIPPED => $result->skipped++,
                default => $result->refuse(
                    $batch[$item['index']]['position'],
                    $batch[$item['index']]['label'],
                    $item['error'] === null ? '' : ($item['error']->body() ?? $item['error']->title()),
                ),
            };
        }

        if ($this->afterBatch !== null) {
            ($this->afterBatch)($result);
        }
    }

    private function writable(User $user, string $type, int $id): CollectionRef
    {
        $ref = $this->collections->find($user, $type, $id);

        if (! $ref->isWritable()) {
            throw ReadOnlyCollection::for($ref);
        }

        return $ref;
    }
}
