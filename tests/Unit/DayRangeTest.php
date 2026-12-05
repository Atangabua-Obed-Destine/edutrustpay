<?php

namespace Tests\Unit;

use App\Support\DayRange;
use Illuminate\Http\Request;
use Tests\TestCase;

class DayRangeTest extends TestCase
{
    private function range(array $query): DayRange
    {
        return DayRange::fromRequest(Request::create('/x', 'GET', $query));
    }

    public function test_ready_ranges_end_yesterday_because_a_day_is_sent_once_it_has_ended(): void
    {
        $this->travelTo('2026-12-05 09:00'); // a Saturday

        $this->assertSame(['2026-12-04'], $this->range(['range' => 'yesterday'])->days());
        $this->assertSame(['2026-11-28', '2026-12-04'], [$this->range([])->from, $this->range([])->to], 'Seven days when the address names none.');
        $this->assertSame(['2026-11-30', '2026-12-04'], [$this->range(['range' => 'this_week'])->from, $this->range(['range' => 'this_week'])->to]);
        $this->assertSame(['2026-11-23', '2026-11-29'], [$this->range(['range' => 'last_week'])->from, $this->range(['range' => 'last_week'])->to]);
        $this->assertSame(['2026-11-01', '2026-11-30'], [$this->range(['range' => 'last_month'])->from, $this->range(['range' => 'last_month'])->to]);
        $this->assertSame(['2026-11', '2026-12'], $this->range(['range' => 'last_7'])->months());
        $this->assertSame('Last 7 days', $this->range([])->label());
        $this->assertSame('Sat 28 Nov – Fri 4 Dec', DayRange::shortSpanOf('2026-11-28', '2026-12-04'));
    }

    public function test_days_of_ones_own_are_put_in_order_kept_to_the_past_and_to_a_year(): void
    {
        $this->travelTo('2026-12-05 09:00');

        $range = $this->range(['range' => 'custom', 'from' => '2026-12-03', 'to' => '2026-11-30']);
        $this->assertSame(['2026-11-30', '2026-12-03', 'custom'], [$range->from, $range->to, $range->key]);
        $this->assertSame('2026-12-05', $this->range(['from' => '2026-12-01', 'to' => '2027-01-10'])->to, 'No day that has not come.');
        $this->assertSame(DayRange::MAX_DAYS, $this->range(['from' => '2024-01-01', 'to' => '2026-12-04'])->count());
        $this->assertSame('last_7', $this->range(['from' => '2026-02-30'])->key, 'Not a day.');
    }

    public function test_the_same_days_are_shown_by_day_by_week_or_by_month(): void
    {
        $this->travelTo('2026-12-05 09:00');
        $range = $this->range(['range' => 'custom', 'from' => '2026-11-27', 'to' => '2026-12-04']);

        $this->assertCount(8, $range->groups('day'));
        $this->assertSame(['2026-11-23', '2026-11-30'], array_column($range->groups('week'), 'key'), 'Weeks run Monday to Sunday.');
        $this->assertSame(['Week of 23 Nov', 'Week of 30 Nov'], array_column($range->groups('week'), 'label'));
        $this->assertSame(['2026-11-27', '2026-11-28', '2026-11-29'], $range->groups('week')[0]['days'], 'Only the days picked.');
        $this->assertSame(['Nov 2026', 'Dec 2026'], array_column($range->groups('month'), 'label'));

        $this->assertSame('day', $range->defaultGroup());
        $this->assertSame('week', $this->range(['range' => 'last_90'])->defaultGroup());
        $this->assertSame('month', $this->range(['range' => 'last_365'])->defaultGroup());
        $this->assertSame(365, $this->range(['range' => 'last_365'])->count());
    }
}
