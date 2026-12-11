<?php

namespace App\Services\Portal\Index;

use App\Models\ItemIndex;
use App\Services\Portal\TaskFields;
use DateTimeImmutable;
use Sabre\VObject\Component;
use Sabre\VObject\Parameter;
use Sabre\VObject\Property;

/**
 * Tasks: title, due (all_day and floating describe it), completed, status,
 * parent UID (RELATED-TO with RELTYPE=PARENT, the default), sort, recurring.
 */
final class TaskIndexer implements KindIndexer
{
    public function kind(): string
    {
        return ItemIndex::TASK;
    }

    public function fields(Component $component, bool $recurring): array
    {
        $due = IndexValues::moment(IndexValues::first($component, 'DUE'));

        return [
            'title' => IndexValues::text(IndexValues::first($component, 'SUMMARY')),
            'due_at' => IndexValues::format($due['at']),
            'all_day' => $due['all_day'],
            'floating' => $due['floating'],
            'completed_at' => IndexValues::format(IndexValues::moment(IndexValues::first($component, 'COMPLETED'))['at']),
            'status' => IndexValues::upper(IndexValues::first($component, 'STATUS')),
            'percent_complete' => $this->percent($component),
            'parent_uid' => $this->parent($component),
            ...$this->sort($component),
            'recurring' => $recurring,
            'search_text' => IndexValues::search([
                IndexValues::string($component, 'SUMMARY'),
                IndexValues::string($component, 'LOCATION'),
                IndexValues::string($component, 'DESCRIPTION'),
                ...IndexValues::values($component, ['CATEGORIES']),
            ]),
        ];
    }

    /**
     * PERCENT-COMPLETE as a whole number 0 to 100; null when absent or not a
     * number.
     */
    private function percent(Component $component): ?int
    {
        $value = trim(IndexValues::string($component, 'PERCENT-COMPLETE'));

        return preg_match('/^\d{1,3}$/', $value) === 1 && (int) $value <= 100 ? (int) $value : null;
    }

    private function parent(Component $component): ?string
    {
        foreach ($component->select('RELATED-TO') as $related) {
            if (! $related instanceof Property) {
                continue;
            }

            $parameter = $related->offsetGet('RELTYPE');
            $type = $parameter instanceof Parameter ? strtoupper((string) $parameter->getValue()) : 'PARENT';

            if ($type === 'PARENT') {
                return IndexValues::text($related, 200);
            }
        }

        return null;
    }

    /**
     * sort_order is the property when it is usable. sort_key is that, else
     * CREATED in seconds since 2001-01-01 00:00 UTC (Apple's epoch), else
     * null. A value that is not a whole number leaves sort_order null and
     * does not change the stored property.
     *
     * @return array{sort_order: ?int, sort_key: ?int}
     */
    private function sort(Component $component): array
    {
        $order = TaskFields::sortOrder($component);

        if ($order !== null) {
            return ['sort_order' => $order, 'sort_key' => $order];
        }

        $created = IndexValues::moment(IndexValues::first($component, 'CREATED'))['at'];

        if (! $created instanceof DateTimeImmutable) {
            return ['sort_order' => null, 'sort_key' => null];
        }

        $epoch = new DateTimeImmutable('2001-01-01 00:00:00 UTC');

        return ['sort_order' => null, 'sort_key' => $created->getTimestamp() - $epoch->getTimestamp()];
    }
}
