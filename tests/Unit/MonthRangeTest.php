<?php

namespace Tests\Unit;

use App\Support\MonthRange;
use Illuminate\Http\Request;
use Tests\TestCase;

class MonthRangeTest extends TestCase
{
    private function range(array $query, string $default = 'last_12', ?int $yearStart = null): MonthRange
    {
        return MonthRange::fromRequest(Request::create('/x', 'GET', $query), $default, $yearStart);
    }

    public function test_ready_ranges_end_on_the_last_month_that_has_closed(): void
    {
        $this->travelTo('2026-12-05 09:00');

        $this->assertSame(['2026-11', '2026-11'], [$this->range(['range' => 'last_month'])->from, $this->range(['range' => 'last_month'])->to]);
        $this->assertSame(['2026-09', '2026-10', '2026-11'], $this->range(['range' => 'last_3'])->months());
        $this->assertSame('2025-12', $this->range([])->from, 'Twelve months when the address names none.');
        $this->assertSame(['2026-01', '2026-11'], [$this->range(['range' => 'this_year'])->from, $this->range(['range' => 'this_year'])->to]);
        $this->assertSame(['2025-01', '2025-12'], [$this->range(['range' => 'last_year'])->from, $this->range(['range' => 'last_year'])->to]);
        $this->assertSame(['2025-11'], $this->range(['range' => 'same_last_year'])->months());
        $this->assertSame('Last 3 months', $this->range(['range' => 'last_3'])->label());
    }

    public function test_the_financial_year_is_offered_only_when_it_is_not_the_calendar_year(): void
    {
        $this->travelTo('2026-12-05 09:00');

        $this->assertArrayNotHasKey('this_financial', MonthRange::presets(1));
        $this->assertArrayNotHasKey('this_financial', MonthRange::presets(null));

        $presets = MonthRange::presets(9);
        $this->assertSame(['2026-09', '2026-11'], [$presets['this_financial']['from'], $presets['this_financial']['to']]);
        $this->assertSame(['2025-09', '2026-08'], [$presets['last_financial']['from'], $presets['last_financial']['to']]);

        $this->travelTo('2027-02-10 09:00');
        $presets = MonthRange::presets(9);
        $this->assertSame('2026-09', $presets['this_financial']['from'], 'February belongs to the year that opened in September.');
    }

    public function test_months_of_ones_own_are_put_in_order_kept_to_the_past_and_to_three_years(): void
    {
        $this->travelTo('2026-12-05 09:00');

        $range = $this->range(['range' => 'custom', 'from' => '2026-06', 'to' => '2026-03']);
        $this->assertSame(['2026-03', '2026-06', 'custom'], [$range->from, $range->to, $range->key]);
        $this->assertSame('March 2026 – June 2026', $range->label());

        $this->assertSame('2026-12', $this->range(['from' => '2026-10', 'to' => '2027-04'])->to, 'No month that has not come.');
        $this->assertSame(MonthRange::MAX_MONTHS, $this->range(['from' => '2019-01', 'to' => '2026-11'])->count());
        $this->assertSame(['2026-05'], $this->range(['from' => '2026-05'])->months(), 'One end alone is that month.');
        $this->assertSame('last_12', $this->range(['range' => 'nonsense', 'from' => 'June'])->key);
    }

    public function test_an_older_link_naming_a_month_shows_the_twelve_months_to_it(): void
    {
        $range = $this->range(['period' => '2026-03']);

        $this->assertSame(['2025-04', '2026-03'], [$range->from, $range->to]);
        $this->assertSame(['range' => 'custom', 'from' => '2025-04', 'to' => '2026-03'], $range->query());
        $this->assertSame('12 months', $range->length());
    }
}
