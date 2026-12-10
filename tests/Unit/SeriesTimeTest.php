<?php

namespace Tests\Unit;

use App\Services\Portal\SeriesTime;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Property\ICalendar\DateTime as DateTimeProperty;

/**
 * PR 148: the occurrence keys and wall-clock times of a recurring series.
 */
class SeriesTimeTest extends TestCase
{
    public function test_the_key_of_each_kind_of_start(): void
    {
        $time = new SeriesTime(new DateTimeZone('America/New_York'));

        $this->assertSame('20260310T090000Z', $time->keyOf($this->start('20260310T090000Z')));
        $this->assertSame('20260310T080000Z', $time->keyOf($this->start('20260310T090000', ['TZID' => 'Europe/Berlin'])));
        $this->assertSame('20260310T130000Z', $time->keyOf($this->start('20260310T090000')));
        $this->assertSame('20260310', $time->keyOf($this->start('20260310', ['VALUE' => 'DATE'])));
    }

    public function test_a_value_round_trips_through_its_wall_clock_time(): void
    {
        $time = new SeriesTime(new DateTimeZone('Europe/Berlin'));

        foreach ([
            ['20260310T090000Z', [], ['date' => false, 'tzid' => null, 'utc' => true]],
            ['20260710T090000', ['TZID' => 'America/New_York'], ['date' => false, 'tzid' => 'America/New_York', 'utc' => false]],
            ['20260310T090000', [], ['date' => false, 'tzid' => null, 'utc' => false]],
            ['20260310', ['VALUE' => 'DATE'], ['date' => true, 'tzid' => null, 'utc' => false]],
        ] as [$value, $parameters, $style]) {
            $start = $this->start($value, $parameters);

            $this->assertSame($style, $time->style($start), $value);
            $this->assertSame([$value, $parameters], $time->valueFor($time->naive($start), $time->style($start)), $value);
        }
    }

    public function test_a_time_in_a_summer_time_gap_keeps_one_key(): void
    {
        foreach ([
            ['Europe/Berlin', '20260329T023000', '20260329T013000Z'],
            ['America/New_York', '20260308T023000', '20260308T073000Z'],
        ] as [$zone, $value, $key]) {
            $time = new SeriesTime(new DateTimeZone($zone));

            foreach ([['TZID' => $zone], []] as $parameters) {
                $start = $this->start($value, $parameters);
                $this->assertSame($key, $time->keyOf($start), $zone);

                $again = $this->start(...$time->valueFor($time->naiveKey($start, $key), $time->style($start)));
                $this->assertSame($key, $time->keyOf($again), $zone);
                $this->assertSame($key, $time->keyFor($time->instantOf($start, $key), false), $zone);
            }
        }
    }

    public function test_a_key_keeps_the_series_wall_clock_across_summer_time(): void
    {
        $time = new SeriesTime(new DateTimeZone('Europe/Berlin'));
        $start = $this->start('20260310T090000', ['TZID' => 'Europe/Berlin']);

        $this->assertSame('2026-04-10 09:00:00', $time->naiveKey($start, '20260410T070000Z')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-04-10 09:00:00', $time->naiveKey($start, '20260410')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-04-10 09:00:00', SeriesTime::shift($time->naive($start), 31 * 86400)->format('Y-m-d H:i:s'));
    }

    /**
     * @param  array<string, string>  $parameters
     */
    private function start(string $value, array $parameters = []): DateTimeProperty
    {
        $property = (new VCalendar)->createProperty('DTSTART', $value, $parameters);
        $this->assertInstanceOf(DateTimeProperty::class, $property);

        return $property;
    }
}
