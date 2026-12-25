<?php

namespace Tests\Unit;

use App\Support\Excel\Workbook;
use App\Support\FeePosition;
use EdutrustPay\Contract\Money;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/** 99.6% is not 100%, and 0.3% is not 0%. */
class ShareNumberTest extends TestCase
{
    public function test_a_share_is_never_rounded_up_to_all_or_down_to_nothing(): void
    {
        foreach ([[0, 0], [1, 100], ['1.0000', 100], [0.9964, 99.6], [0.996, 99.6], [0.99996, 99.9], [0.003, 0.3], [0.0001, 0.1], [0.994, 99], [0.426, 43], [1.004, 100.4], [1.0001, 100.1], [1.31, 131], [-0.003, -0.3]] as [$share, $shown]) {
            $this->assertSame($shown, share_number($share), (string) $share);
        }

        $this->assertSame(97.4, share_number('0.9740', 1));
        $this->assertSame(99.9, share_number('0.9996', 1));
        $this->assertSame(99.96, share_number('0.9996', 2));
        $this->assertSame(0.1, share_number('0.0004', 1));
        $this->assertSame(100, share_number('1.0000', 1));
    }

    public function test_the_share_of_the_fees_paid_is_not_all_while_something_is_owed(): void
    {
        $this->assertSame(99.9, FeePosition::share(Money::of('10000000.00'), Money::of('500.00')));
        $this->assertSame(0.4, FeePosition::share(Money::of('10000000.00'), Money::of('9960000.00')));
        $this->assertSame(100, FeePosition::share(Money::of('10000000.00'), Money::zero()));
    }

    public function test_a_workbook_writes_a_share_the_same_way(): void
    {
        $formats = array_map(fn ($share) => Workbook::share($share)['fmt'], [0, 1, 0.43, 0.996, 0.9997, 0.003, 1.004]);

        $this->assertSame(['0%', '0%', '0%', '0.0%', '0.00%', '0.0%', '0.0%'], $formats);
    }

    public function test_a_ring_a_bar_and_a_chart_write_it_the_same_way(): void
    {
        $this->assertStringContainsString('>99.7%<', Blade::render('<x-ring :value="299" :max="300" />'));
        $this->assertStringContainsString('>100%<', Blade::render('<x-ring :value="300" :max="300" />'));
        $this->assertStringContainsString('>0%<', Blade::render('<x-ring :value="0" :max="0" />'));

        $chart = Blade::render('<x-chart type="bar" :categories="$c" :series="$s" unit="%" />', ['c' => ['A', 'B', 'C'], 's' => [['name' => 'Beds used', 'values' => [99.6, 45, 100]]]]);
        $this->assertStringContainsString('A: 99.6%', $chart);
        $this->assertStringContainsString('B: 45%', $chart);
        $this->assertStringContainsString('C: 100%', $chart);

        $line = Blade::render('<x-chart type="line" :categories="$c" :series="$s" unit="%" :decimals="1" />', ['c' => ['A'], 's' => [['name' => 'Rate', 'values' => [50.0]]]]);
        $this->assertStringContainsString('A · 50.0%', $line);
    }
}
