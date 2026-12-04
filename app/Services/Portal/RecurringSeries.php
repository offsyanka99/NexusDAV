<?php

namespace App\Services\Portal;

use App\Services\Portal\Exceptions\InvalidItem;
use ArrayIterator;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Parameter;
use Sabre\VObject\Property;
use Sabre\VObject\Property\ICalendar\DateTime as DateTimeProperty;
use Sabre\VObject\Property\ICalendar\Recur;
use Sabre\VObject\Recur\RRuleIterator;
use Throwable;

/**
 * Changes to one occurrence, to an occurrence and the ones after it, or to
 * every occurrence of a recurring event, task or note (PR 78), the way
 * calendar apps write them: one occurrence is an override (RECURRENCE-ID),
 * "this and the following" ends the series with UNTIL and starts a new one
 * with a new UID, "all" changes the series.
 *
 * An occurrence is named by its key, its original start as CalendarReader's
 * RECURRENCE-ID gives it: a UTC time ("Ymd\THis\Z") or a date ("Ymd").
 * Times move on the wall clock of the zone they are written in, so a
 * series keeps its local time across a change to or from summer time.
 */
final class RecurringSeries
{
    public const ONE = 'one';

    public const FOLLOWING = 'following';

    public const ALL = 'all';

    public const SCOPES = [self::ONE, self::FOLLOWING, self::ALL];

    /**
     * The properties that place an occurrence in time.
     */
    private const TIMES = ['DTSTART', 'DTEND', 'DUE'];

    /**
     * Properties an edit never copies from one occurrence to the series.
     */
    private const SERIES_ONLY = ['UID', 'RECURRENCE-ID', 'RRULE', 'RDATE', 'EXDATE', 'EXRULE', 'DTSTAMP', 'LAST-MODIFIED', 'SEQUENCE', 'CREATED'];

    private const ITERATIONS = 100000;

    public function __construct(
        public readonly VCalendar $calendar,
        public readonly string $component,
        private readonly DateTimeZone $zone,
    ) {}

    /**
     * The first property of the name when it is a date or time.
     */
    public static function time(Component $component, string $name): ?DateTimeProperty
    {
        foreach ($component->select($name) as $property) {
            return $property instanceof DateTimeProperty ? $property : null;
        }

        return null;
    }

    public function master(): ?Component
    {
        foreach ($this->items() as $item) {
            if (self::time($item, 'RECURRENCE-ID') === null) {
                return $item;
            }
        }

        return null;
    }

    /**
     * @return list<Component>
     */
    public function overrides(): array
    {
        return array_values(array_filter($this->items(), static fn (Component $item): bool => self::time($item, 'RECURRENCE-ID') !== null));
    }

    public function isRecurring(): bool
    {
        foreach ($this->items() as $item) {
            if ($item->select('RRULE') !== [] || $item->select('RDATE') !== [] || $item->select('RECURRENCE-ID') !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the series has a rule this portal can change: a master with a
     * start. An object holding only overrides is changed one at a time.
     */
    public function hasSeries(): bool
    {
        $master = $this->master();

        return $master !== null && self::time($master, 'DTSTART') !== null;
    }

    public function override(string $key): ?Component
    {
        foreach ($this->overrides() as $override) {
            $id = self::time($override, 'RECURRENCE-ID');

            if ($id !== null && $this->keyOf($id) === $key) {
                return $override;
            }
        }

        return null;
    }

    /**
     * Whether the key names an occurrence of the series: its start, a date
     * of its rule or RDATE, or an override; an excluded date is not one.
     */
    public function isOccurrence(string $key): bool
    {
        if ($this->override($key) !== null) {
            return true;
        }

        $master = $this->master();

        if ($master === null || self::time($master, 'DTSTART') === null || in_array($key, $this->dates($master, 'EXDATE'), true)) {
            return false;
        }

        return $this->onRule($master, $key);
    }

    /**
     * The occurrence as it is now: its override, or the series moved to it.
     */
    public function instance(string $key): Component
    {
        return $this->override($key) ?? $this->moved($this->requireMaster(), $key);
    }

    public function isFirst(string $key): bool
    {
        return $this->keyOf($this->start($this->requireMaster())) === $key;
    }

    /**
     * Keys of the occurrences around now, for a page that lists the item
     * once (Tasks, Notes): a few before today and the next ones.
     *
     * @return list<array{key: string, start: DateTimeImmutable, date: bool}>
     */
    public function around(DateTimeInterface $now, int $before = 3, int $after = 12): array
    {
        $master = $this->master();
        $start = $master === null ? null : self::time($master, 'DTSTART');

        if ($master === null || $start === null) {
            return [];
        }

        $excluded = array_fill_keys($this->dates($master, 'EXDATE'), true);
        $date = ! $start->hasTime();
        $past = [];
        $next = [];

        foreach ($this->starts($master) as $moment) {
            $key = $this->keyFor($moment, $date);

            if (isset($excluded[$key])) {
                continue;
            }

            $entry = ['key' => $key, 'start' => DateTimeImmutable::createFromInterface($moment), 'date' => $date];

            if ($moment < $now && ! ($date && $moment->format('Y-m-d') === $now->format('Y-m-d'))) {
                $past = array_slice([...$past, $entry], -$before);

                continue;
            }

            $next[] = $entry;

            if (count($next) >= $after) {
                break;
            }
        }

        return [...$past, ...$next];
    }

    /**
     * The key of the first occurrence from now on, else of the last one.
     */
    public function nextKey(DateTimeInterface $now): ?string
    {
        $around = $this->around($now, 1, 1);
        $chosen = $around[1] ?? $around[0] ?? null;

        return $chosen['key'] ?? null;
    }

    /**
     * Changes one occurrence: its override, made from the series when there
     * is none yet.
     *
     * @param  Closure(ItemEditor): void  $apply
     */
    public function editOne(string $key, Closure $apply): void
    {
        $override = $this->override($key);

        if ($override === null) {
            $override = $this->moved($this->requireMaster(), $key);
            $this->calendar->add($override);
        }

        $editor = ItemEditor::forComponent($this->calendar, $override);
        $apply($editor);
        $editor->touch();
    }

    /**
     * Changes the whole series by what the form changed on the occurrence it
     * showed: each changed field is set on the series, a moved time moves
     * every occurrence by as much. The occurrence's own override takes the
     * form as it is; other overrides move with the series. $rule writes the
     * repeat rule and says whether it changed; overrides that no longer fall
     * on a changed rule are removed. Returns how many were removed.
     *
     * @param  Closure(ItemEditor): void  $apply
     * @param  (Closure(Component, array<string, mixed>): bool)|null  $rule
     */
    public function editAll(?string $key, Closure $apply, ?Closure $rule = null): int
    {
        $master = $this->requireMaster();
        $base = $key === null ? clone $master : clone $this->instance($key);

        return $this->change($base, $key === null ? 0 : $this->offset($master, $key), $key, $apply, $rule, RepeatRule::read($master, $this->zone->getName()));
    }

    /**
     * "This and the following": the series ends before the occurrence, and a
     * new series with a new UID goes on from it, with the overrides, extra
     * dates and excluded dates from that occurrence on, and the change.
     * Returns the new series' object (its UID is set by the store) and how
     * many changed occurrences a new rule removed.
     *
     * @param  Closure(ItemEditor): void  $apply
     * @param  (Closure(Component, array<string, mixed>): bool)|null  $rule
     * @return array{0: VCalendar, 1: int}
     */
    public function split(string $key, Closure $apply, ?Closure $rule = null): array
    {
        $master = $this->requireMaster();
        $shown = RepeatRule::read($master, $this->zone->getName());
        $next = new VCalendar(['PRODID' => '-//NexusDAV//User portal//EN']);

        foreach ($this->calendar->select('VTIMEZONE') as $timezone) {
            $next->add(clone $timezone);
        }

        $nextMaster = $this->moved($master, $key);

        foreach (['RECURRENCE-ID', 'UID', 'CREATED', 'SEQUENCE'] as $name) {
            $nextMaster->remove($name);
        }

        $nextMaster->add('UID', 'pending');
        $rrule = self::rule($master);

        if ($rrule !== null) {
            $parts = $rrule->getParts();

            if (isset($parts['COUNT'])) {
                $parts['COUNT'] = (string) max(1, (int) $parts['COUNT'] - $this->countBefore($master, $key));
            }

            $nextMaster->add('RRULE', $parts);
        }

        foreach (['RDATE', 'EXDATE'] as $name) {
            foreach ($this->takeFrom($master, $name, $key) as $value) {
                $nextMaster->add($name, ...$value);
            }
        }

        $next->add($nextMaster);
        $base = clone $this->instance($key);

        foreach ($this->overrides() as $override) {
            $id = self::time($override, 'RECURRENCE-ID');

            if ($id !== null && $this->keyOf($id) >= $key) {
                $this->calendar->remove($override);
                $override->remove('UID');
                $override->add('UID', 'pending');
                $next->add($override);
            }
        }

        $this->endBefore($master, $key);
        ItemEditor::forComponent($this->calendar, $master)->touch();

        $following = new self($next, $this->component, $this->zone);
        $dropped = $following->change($base, 0, $key, $apply, $rule, $shown);
        $created = $following->master();

        if ($created !== null) {
            $stamp = self::time($created, 'DTSTAMP');
            $created->remove('SEQUENCE');
            $created->add('SEQUENCE', 0);
            $created->add('CREATED', $stamp?->getValue() ?? gmdate('Ymd\THis\Z'));
        }

        return [$next, $dropped];
    }

    /**
     * Removes one occurrence: its override goes and the date is excluded.
     * Returns false when nothing is left of the object.
     */
    public function deleteOne(string $key): bool
    {
        $override = $this->override($key);

        if ($override !== null) {
            $this->calendar->remove($override);
        }

        $master = $this->master();
        $start = $master === null ? null : self::time($master, 'DTSTART');

        if ($master === null || $start === null) {
            return $this->items() !== [];
        }

        $master->add('EXDATE', ...$this->valueFor($this->naiveKey($start, $key), $this->style($start)));
        ItemEditor::forComponent($this->calendar, $master)->touch();

        return true;
    }

    /**
     * Removes an occurrence and the ones after it. Returns false when that
     * is the whole series (the first occurrence): the caller deletes it.
     */
    public function deleteFollowing(string $key): bool
    {
        if ($this->isFirst($key)) {
            return false;
        }

        $master = $this->requireMaster();
        $this->takeFrom($master, 'RDATE', $key);
        $this->takeFrom($master, 'EXDATE', $key);

        foreach ($this->overrides() as $override) {
            $id = self::time($override, 'RECURRENCE-ID');

            if ($id !== null && $this->keyOf($id) >= $key) {
                $this->calendar->remove($override);
            }
        }

        $this->endBefore($master, $key);
        ItemEditor::forComponent($this->calendar, $master)->touch();

        return true;
    }

    /**
     * The key of a start, RECURRENCE-ID or EXDATE value.
     */
    public function keyOf(DateTimeProperty $property): string
    {
        return $this->keyFor($property->getDateTime($this->zone), ! $property->hasTime());
    }

    public function keyFor(DateTimeInterface $moment, bool $date): string
    {
        return $date
            ? $moment->format('Ymd')
            : DateTimeImmutable::createFromInterface($moment)->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
    }

    /**
     * How a time is written: a date, with a TZID, in UTC or floating.
     *
     * @return array{date: bool, tzid: ?string, utc: bool}
     */
    public function style(DateTimeProperty $property): array
    {
        if (! $property->hasTime()) {
            return ['date' => true, 'tzid' => null, 'utc' => false];
        }

        $tzid = $property->offsetGet('TZID');

        if ($tzid instanceof Parameter && is_string($tzid->getValue()) && $tzid->getValue() !== '') {
            try {
                $property->getDateTime();

                return ['date' => false, 'tzid' => $tzid->getValue(), 'utc' => false];
            } catch (Throwable) {
                // An unknown zone is read as UTC by sabre.
            }
        }

        return ['date' => false, 'tzid' => null, 'utc' => ! $property->isFloating()];
    }

    /**
     * The wall-clock time of a value in the zone it is written in, as a
     * UTC time with the same digits; a date is its midnight.
     */
    public function naive(DateTimeProperty $property): DateTimeImmutable
    {
        if (! $property->hasTime()) {
            return self::digits($property->getDateTime($this->zone)->format('Y-m-d 00:00:00'));
        }

        return self::digits($property->getDateTime($property->isFloating() ? $this->zone : null)->format('Y-m-d H:i:s'));
    }

    /**
     * A value for the wall-clock time in the style.
     *
     * @param  array{date: bool, tzid: ?string, utc: bool}  $style
     * @return array{0: string, 1: array<string, string>}
     */
    public function valueFor(DateTimeImmutable $naive, array $style): array
    {
        if ($style['date']) {
            return [$naive->format('Ymd'), ['VALUE' => 'DATE']];
        }

        if ($style['tzid'] !== null) {
            return [$naive->format('Ymd\THis'), ['TZID' => $style['tzid']]];
        }

        return [$naive->format($style['utc'] ? 'Ymd\THis\Z' : 'Ymd\THis'), []];
    }

    /**
     * Every start of the rule (and RDATE), in order, in the zone of the
     * series' start; at most ITERATIONS.
     *
     * @return iterable<DateTimeImmutable>
     */
    public function starts(Component $master): iterable
    {
        $start = self::time($master, 'DTSTART');

        if ($start === null) {
            return;
        }

        $first = DateTimeImmutable::createFromInterface($start->getDateTime($this->zone));
        $extra = [];

        foreach ($master->select('RDATE') as $rdate) {
            if ($rdate instanceof DateTimeProperty) {
                foreach ($rdate->getDateTimes($this->zone) as $moment) {
                    $extra[] = DateTimeImmutable::createFromInterface($moment);
                }
            }
        }

        sort($extra);
        $rrule = self::rule($master);
        $rule = $rrule !== null ? new RRuleIterator($rrule->getParts(), $first) : new ArrayIterator([$first]);
        $steps = 0;
        $last = null;

        while ($steps++ < self::ITERATIONS) {
            $current = $rule->valid() ? $rule->current() : null;
            $fromRule = $current instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($current) : null;
            $fromExtra = $extra[0] ?? null;

            if ($fromExtra !== null && ($fromRule === null || $fromExtra < $fromRule)) {
                $moment = array_shift($extra);
            } elseif ($fromRule !== null) {
                $moment = $fromRule;
                $rule->next();
            } else {
                return;
            }

            if ($moment != $last) {
                $last = $moment;

                yield $moment;
            }
        }
    }

    /**
     * @return list<Component>
     */
    private function items(): array
    {
        return array_values(array_filter($this->calendar->select($this->component), static fn (mixed $item): bool => $item instanceof Component));
    }

    private static function rule(Component $component): ?Recur
    {
        foreach ($component->select('RRULE') as $rule) {
            return $rule instanceof Recur ? $rule : null;
        }

        return null;
    }

    private function start(Component $master): DateTimeProperty
    {
        return self::time($master, 'DTSTART') ?? throw new InvalidItem('This series has no main item. Change it in another app.');
    }

    private function requireMaster(): Component
    {
        $master = $this->master();

        if ($master === null || self::time($master, 'DTSTART') === null) {
            throw new InvalidItem('This series has no main item. Change it in another app.');
        }

        return $master;
    }

    /**
     * Applies the form to a copy of the occurrence it showed ($base), sets
     * what changed on the series, and moves the overrides with it. $shown
     * is the repeat rule the form showed.
     *
     * @param  Closure(ItemEditor): void  $apply
     * @param  (Closure(Component, array<string, mixed>): bool)|null  $rule
     * @param  array<string, mixed>  $shown
     */
    private function change(Component $base, int $offset, ?string $key, Closure $apply, ?Closure $rule, array $shown): int
    {
        $master = $this->requireMaster();
        $oldStart = clone $this->start($master);
        $edited = clone $base;
        $apply(ItemEditor::forComponent($this->calendar, $edited));
        $this->patch($master, $base, $edited, $offset);

        if ($key !== null && ($own = $this->override($key)) !== null) {
            $this->replaceOverride($own, $edited);
        }

        $dropped = 0;
        $newStart = self::time($master, 'DTSTART');

        if ($newStart !== null) {
            if ($oldStart->hasTime() !== $newStart->hasTime()) {
                $dropped += $this->retype($master, $oldStart);
            } else {
                $delta = $this->naive($newStart)->getTimestamp() - $this->naive($oldStart)->getTimestamp();

                if ($delta !== 0) {
                    $this->moveOverrides($master, $oldStart, $delta, $key);
                }
            }
        }

        if ($rule !== null && $rule($master, $shown)) {
            $dropped += $this->dropOffRule($master);
        }

        ItemEditor::forComponent($this->calendar, $master)->touch();

        return $dropped;
    }

    /**
     * Sets on the series what the form changed between the occurrence it
     * showed ($base) and the saved form ($edited). A time that kept its kind
     * (date or time) moves by as much as the form moved it; a new kind, or a
     * time the series did not have, is the form's less the occurrence's
     * distance from the series' start.
     */
    private function patch(Component $master, Component $base, Component $edited, int $offset): void
    {
        $names = [];

        foreach ([...$base->children(), ...$edited->children()] as $child) {
            if ($child instanceof Property) {
                $names[$child->name] = true;
            }
        }

        foreach (array_keys($names) as $name) {
            if (in_array($name, self::SERIES_ONLY, true) || $this->serialized($base, $name) === $this->serialized($edited, $name)) {
                continue;
            }

            if (in_array($name, self::TIMES, true)) {
                $this->patchTime($master, $name, $base, $edited, $offset);

                continue;
            }

            $master->remove($name);

            foreach ($edited->select($name) as $property) {
                if ($property instanceof Property) {
                    $master->add(clone $property);
                }
            }
        }
    }

    private function patchTime(Component $master, string $name, Component $base, Component $edited, int $offset): void
    {
        $was = self::time($base, $name);
        $now = self::time($edited, $name);
        $current = self::time($master, $name);
        $master->remove($name);

        if ($now === null) {
            return;
        }

        if ($was !== null && $current !== null && $was->hasTime() === $now->hasTime() && $current->hasTime() === $now->hasTime()) {
            $moved = $this->naive($now)->getTimestamp() - $this->naive($was)->getTimestamp();
            $master->add($name, ...$this->valueFor(self::shift($this->naive($current), $moved), $this->style($current)));

            return;
        }

        $naive = self::shift($this->naive($now), -$offset);
        $master->add($name, ...$this->valueFor($now->hasTime() ? $naive : $naive->setTime(0, 0), $this->style($now)));
    }

    private function serialized(Component $component, string $name): string
    {
        $text = '';

        foreach ($component->select($name) as $property) {
            $text .= $property instanceof Property ? $property->serialize() : '';
        }

        return $text;
    }

    private function replaceOverride(Component $own, Component $edited): void
    {
        $id = self::time($own, 'RECURRENCE-ID');
        $this->calendar->remove($own);
        $edited->remove('RECURRENCE-ID');

        if ($id !== null) {
            $edited->add(clone $id);
        }

        $this->calendar->add($edited);
        ItemEditor::forComponent($this->calendar, $edited)->touch();
    }

    /**
     * The series moved to the occurrence: no rule, the occurrence's times,
     * and RECURRENCE-ID in the style of the series' start.
     */
    private function moved(Component $master, string $key): Component
    {
        $instance = clone $master;

        foreach (['RRULE', 'RDATE', 'EXDATE', 'EXRULE', 'RECURRENCE-ID'] as $name) {
            $instance->remove($name);
        }

        $offset = $this->offset($master, $key);

        foreach (self::TIMES as $name) {
            $property = self::time($instance, $name);

            if ($property !== null) {
                $instance->remove($name);
                $instance->add($name, ...$this->valueFor(self::shift($this->naive($property), $offset), $this->style($property)));
            }
        }

        $start = $this->start($master);
        $instance->add('RECURRENCE-ID', ...$this->valueFor($this->naiveKey($start, $key), $this->style($start)));

        return $instance;
    }

    /**
     * The occurrence's distance from the series' start, on the wall clock.
     */
    private function offset(Component $master, string $key): int
    {
        $start = $this->start($master);

        return $this->naiveKey($start, $key)->getTimestamp() - $this->naive($start)->getTimestamp();
    }

    /**
     * The key's wall-clock time in the style of the series' start.
     */
    private function naiveKey(DateTimeProperty $start, string $key): DateTimeImmutable
    {
        if (strlen($key) === 8) {
            $day = self::digits(substr($key, 0, 4).'-'.substr($key, 4, 2).'-'.substr($key, 6, 2).' 00:00:00');

            if (! $start->hasTime()) {
                return $day;
            }

            [$hour, $minute, $second] = array_map('intval', explode(':', $this->naive($start)->format('H:i:s')));

            return $day->setTime($hour, $minute, $second);
        }

        $instant = self::instant($key);

        if (! $start->hasTime()) {
            return self::digits($instant->setTimezone($this->zone)->format('Y-m-d 00:00:00'));
        }

        $style = $this->style($start);
        $zone = $style['tzid'] !== null ? $start->getDateTime()->getTimezone() : ($style['utc'] ? new DateTimeZone('UTC') : $this->zone);

        return self::digits($instant->setTimezone($zone)->format('Y-m-d H:i:s'));
    }

    /**
     * Moves the other overrides and the excluded dates with the series: an
     * override that kept its occurrence's time moves with it.
     */
    private function moveOverrides(Component $master, DateTimeProperty $oldStart, int $delta, ?string $edited): void
    {
        $style = $this->style($this->start($master));

        foreach ($this->overrides() as $override) {
            $id = self::time($override, 'RECURRENCE-ID');

            if ($id === null) {
                continue;
            }

            $key = $this->keyOf($id);
            $ownStart = self::time($override, 'DTSTART');
            $kept = $ownStart !== null && $this->keyOf($ownStart) === $key;
            $override->remove('RECURRENCE-ID');
            $override->add('RECURRENCE-ID', ...$this->valueFor(self::shift($this->naiveKey($oldStart, $key), $delta), $style));

            if (! $kept || $key === $edited) {
                continue;
            }

            foreach (self::TIMES as $name) {
                $property = self::time($override, $name);

                if ($property !== null) {
                    $override->remove($name);
                    $override->add($name, ...$this->valueFor(self::shift($this->naive($property), $delta), $this->style($property)));
                }
            }
        }

        $excluded = $this->dates($master, 'EXDATE');
        $master->remove('EXDATE');

        foreach ($excluded as $key) {
            $master->add('EXDATE', ...$this->valueFor(self::shift($this->naiveKey($oldStart, $key), $delta), $style));
        }
    }

    /**
     * An all-day series became timed or the other way: overrides cannot
     * name their occurrence any more and go; excluded days stay excluded.
     */
    private function retype(Component $master, DateTimeProperty $oldStart): int
    {
        $start = $this->start($master);
        $dropped = 0;

        foreach ($this->overrides() as $override) {
            $this->calendar->remove($override);
            $dropped++;
        }

        [$hour, $minute, $second] = array_map('intval', explode(':', $this->naive($start)->format('H:i:s')));
        $excluded = $this->dates($master, 'EXDATE');
        $master->remove('EXDATE');

        foreach ($excluded as $key) {
            $day = $this->naiveKey($oldStart, $key);
            $master->add('EXDATE', ...$this->valueFor($start->hasTime() ? $day->setTime($hour, $minute, $second) : $day->setTime(0, 0), $this->style($start)));
        }

        return $dropped;
    }

    /**
     * Removes overrides and excluded dates that are no longer on the rule.
     */
    private function dropOffRule(Component $master): int
    {
        $dropped = 0;

        foreach ($this->overrides() as $override) {
            $id = self::time($override, 'RECURRENCE-ID');

            if ($id !== null && ! $this->onRule($master, $this->keyOf($id))) {
                $this->calendar->remove($override);
                $dropped++;
            }
        }

        $start = $this->start($master);
        $excluded = $this->dates($master, 'EXDATE');
        $kept = array_values(array_filter($excluded, fn (string $key): bool => $this->onRule($master, $key)));

        if (count($kept) !== count($excluded)) {
            $master->remove('EXDATE');

            foreach ($kept as $key) {
                $master->add('EXDATE', ...$this->valueFor($this->naiveKey($start, $key), $this->style($start)));
            }
        }

        return $dropped;
    }

    private function onRule(Component $master, string $key): bool
    {
        foreach ($this->starts($master) as $moment) {
            $found = $this->keyFor($moment, strlen($key) === 8);

            if ($found === $key) {
                return true;
            }

            if ($found > $key) {
                return false;
            }
        }

        return false;
    }

    private function countBefore(Component $master, string $key): int
    {
        $rrule = self::rule($master);
        $start = $this->start($master);

        if ($rrule === null) {
            return 0;
        }

        $count = 0;

        foreach (new RRuleIterator($rrule->getParts(), DateTimeImmutable::createFromInterface($start->getDateTime($this->zone))) as $moment) {
            if (! $moment instanceof DateTimeInterface || $this->keyFor($moment, ! $start->hasTime()) >= $key || ++$count >= self::ITERATIONS) {
                break;
            }
        }

        return $count;
    }

    /**
     * Ends the rule just before the occurrence: UNTIL instead of COUNT, in
     * UTC for a time with a zone, as RFC 5545 asks.
     */
    private function endBefore(Component $master, string $key): void
    {
        $rrule = self::rule($master);

        if ($rrule === null) {
            return;
        }

        $start = $this->start($master);
        $parts = $rrule->getParts();
        unset($parts['COUNT']);
        $style = $this->style($start);

        if ($style['date']) {
            $parts['UNTIL'] = $this->naiveKey($start, $key)->modify('-1 day')->format('Ymd');
        } elseif ($style['tzid'] !== null || $style['utc']) {
            $parts['UNTIL'] = $this->instantOf($start, $key)->setTimezone(new DateTimeZone('UTC'))->modify('-1 second')->format('Ymd\THis\Z');
        } else {
            $parts['UNTIL'] = $this->naiveKey($start, $key)->modify('-1 second')->format('Ymd\THis');
        }

        $master->remove('RRULE');
        $master->add('RRULE', $parts);
    }

    private function instantOf(DateTimeProperty $start, string $key): DateTimeImmutable
    {
        if (strlen($key) !== 8) {
            return self::instant($key);
        }

        return new DateTimeImmutable($this->naiveKey($start, $key)->format('Y-m-d H:i:s'), $start->getDateTime($this->zone)->getTimezone());
    }

    /**
     * Removes the RDATE or EXDATE values from the occurrence on, and returns
     * them as values to add elsewhere.
     *
     * @return list<array{0: string, 1: array<string, string>}>
     */
    private function takeFrom(Component $master, string $name, string $key): array
    {
        $start = $this->start($master);
        $keep = [];
        $taken = [];

        foreach ($this->dates($master, $name) as $date) {
            $value = $this->valueFor($this->naiveKey($start, $date), $this->style($start));

            if ($date >= $key) {
                $taken[] = $value;
            } else {
                $keep[] = $value;
            }
        }

        if ($taken !== []) {
            $master->remove($name);

            foreach ($keep as $value) {
                $master->add($name, ...$value);
            }
        }

        return $taken;
    }

    /**
     * The keys of every EXDATE or RDATE value.
     *
     * @return list<string>
     */
    private function dates(Component $master, string $name): array
    {
        $keys = [];

        foreach ($master->select($name) as $property) {
            if (! $property instanceof DateTimeProperty) {
                continue;
            }

            foreach ($property->getDateTimes($this->zone) as $moment) {
                $keys[] = $this->keyFor($moment, ! $property->hasTime());
            }
        }

        return array_values(array_unique($keys));
    }

    private static function shift(DateTimeImmutable $naive, int $seconds): DateTimeImmutable
    {
        return $naive->modify(sprintf('%+d seconds', $seconds));
    }

    private static function digits(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    private static function instant(string $key): DateTimeImmutable
    {
        $instant = DateTimeImmutable::createFromFormat('!Ymd\THis\Z', $key, new DateTimeZone('UTC'));

        if ($instant === false) {
            throw new InvalidItem('That occurrence is not part of the series.');
        }

        return $instant;
    }
}
