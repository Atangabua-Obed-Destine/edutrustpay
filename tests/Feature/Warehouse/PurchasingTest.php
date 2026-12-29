<?php

namespace Tests\Feature\Warehouse;

use App\Models\Purchase;
use App\Models\PurchaseLine;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\WarehouseProduct;
use App\Services\Warehouse\Num;
use App\Services\Warehouse\Purchasing;
use Brick\Math\BigDecimal;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** What a warehouse buys, owes and pays, and a purchase typed wrong put right (design, section 5). */
class PurchasingTest extends WarehouseCase
{
    private WarehouseProduct $bed;

    private WarehouseProduct $lamp;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->as($this->boss);
        $this->bed = $this->product('0040', 'Bed');
        $this->lamp = $this->product('0060', 'Lamp');
        $this->supplier = $this->p()->supplier('Scierie du Mfoundi', '699 00 00 00');
    }

    private function p(): Purchasing
    {
        return $this->here()->purchasing;
    }

    private function bought(array $lines, string $paid = '0', ?string $due = null, ?string $uuid = null, bool $nobody = false): Purchase
    {
        return $this->p()->buy($this->warehouse, ['uuid' => $uuid ?? (string) Str::uuid(), 'supplier' => $nobody ? null : $this->supplier, 'bought_on' => local_today()->toDateString(), 'due_on' => $due],
            array_map(fn ($l) => ['product' => $l[0], 'qty' => BigDecimal::of($l[1]), 'cost' => BigDecimal::of($l[2])], $lines), ['amount' => BigDecimal::of($paid), 'method' => 'cash', 'paid_by' => 'Paul']);
    }

    private function correct(Purchase $p, string $qty, string $cost, int $line = 0): string
    {
        return (string) $this->p()->correct($p->lines()->get()[$line], (string) Str::uuid(), BigDecimal::of($qty), BigDecimal::of($cost), 'typed wrong');
    }

    private function pay(array $parts, ?string $uuid = null): string
    {
        $this->p()->pay($this->supplier, collect([$this->warehouse]), $uuid ??= (string) Str::uuid(), array_map(fn ($a) => BigDecimal::of($a), $parts), local_today()->toDateString(), 'cash', null);

        return $uuid;
    }

    private function send(WarehouseProduct $product, string $qty)
    {
        return $this->here()->dispatch->send($this->warehouse, $this->douala, null, [['product' => $product, 'qty' => BigDecimal::of($qty), 'as_new' => true]], null, (string) Str::uuid());
    }

    private function refused(string $says, \Closure $do): void
    {
        try {
            $do();
        } catch (ValidationException $e) {
            $this->assertStringContainsString($says, self::plain(implode(' ', Arr::flatten($e->errors()))));

            return;
        }
        $this->fail('It was not refused: '.$says);
    }

    public function test_goods_come_in_at_what_they_cost_and_the_rest_is_owed(): void
    {
        $uuid = (string) Str::uuid();
        $p = $this->bought([[$this->bed, '10', '100'], [$this->lamp, '2.5', '333.33']], '500', null, $uuid);
        $this->assertHeld('10', '1000.00', $this->bed);
        $this->assertHeld('2.5', '833.33', $this->lamp);
        $this->assertSame(['1833.33', '500.00', '1333.33', 'part'], [$p->total, $p->paid, $p->owed(), $p->status()]);
        $this->assertTrue(SupplierPayment::sole()->with_purchase);

        // Sent twice: one purchase.
        $this->assertTrue($p->is($this->bought([[$this->bed, '10', '100']], '0', null, strtoupper($uuid))));
        $this->assertHeld('10', '1000.00', $this->bed);

        // Bought again dearer: the average.
        $this->bought([[$this->bed, '10', '150']]);
        $this->assertHeld('20', '2500.00', $this->bed);
    }

    public function test_a_purchase_from_nobody_is_paid_in_full_and_none_is_paid_twice_over(): void
    {
        $this->refused('Say who the supplier is', fn () => $this->bought([[$this->bed, '1', '100']], '99', nobody: true));
        $this->refused('More was paid', fn () => $this->bought([[$this->bed, '1', '100']], '101'));
        $this->refused('write how many, and what one cost', fn () => $this->bought([[$this->bed, '1', '0']]));
        $this->refused('Add at least one product', fn () => $this->bought([]));
        $this->assertSame(0, Purchase::count());
        $this->assertSame('paid', $this->bought([[$this->bed, '1', '100']], '100', nobody: true)->status());
    }

    public function test_a_supplier_is_one_however_the_name_is_typed(): void
    {
        $this->assertTrue($this->supplier->is($this->p()->supplier('  SCIERIE du  Mfoundi ')));
        $this->assertSame(1, Supplier::count());
        $this->refused('Write the name', fn () => $this->p()->supplier('  '));
    }

    public function test_the_first_stock_is_entered_once_for_each_product_and_owed_to_nobody(): void
    {
        $line = fn ($p, $q, $c) => ['product' => $p, 'qty' => BigDecimal::of($q), 'cost' => BigDecimal::of($c)];
        $r = $this->p()->open($this->warehouse, (string) Str::uuid(), [$line($this->bed, 4, 100)]);
        $this->assertSame(['paid', []], [$r['purchase']->status(), $r['had']]);
        $r = $this->p()->open($this->warehouse, (string) Str::uuid(), [$line($this->bed, 9, 1), $line($this->lamp, 3, 20)]);
        $this->assertSame(['Bed'], $r['had']);
        $this->assertHeld('4', '400.00', $this->bed);
        $this->assertHeld('3', '60.00', $this->lamp);
        $this->refused('Count them instead', fn () => $this->p()->open($this->warehouse, (string) Str::uuid(), [$line($this->bed, 9, 1)]));
        $this->assertSame(0, $this->here()->purchases()->bought()->count());

        // A wrong figure in it is corrected like a purchase.
        $this->correct($r['purchase'], '5', '30');
        $this->assertHeld('5', '150.00', $this->lamp);
    }

    public function test_one_sum_pays_what_is_due_first_and_never_more_than_is_owed(): void
    {
        $late = $this->bought([[$this->bed, '1', '100']], '0', local_today()->addDays(30)->toDateString());
        $soon = $this->bought([[$this->bed, '1', '200']], '0', local_today()->addDays(3)->toDateString());
        $before = $this->p()->owedFromBefore($this->warehouse, (string) Str::uuid(), $this->supplier, BigDecimal::of('50'), local_today()->subYear()->toDateString(), null, null);
        $this->assertHeld('2', '300.00', $this->bed);

        $parts = Purchasing::split(BigDecimal::of('300'), $this->here()->purchases()->owing()->get());
        $this->assertSame([$before->id => '50.00', $soon->id => '200.00', $late->id => '50.00'], array_map(fn ($a) => (string) $a, $parts));
        $uuid = $this->pay(array_map(fn ($a) => (string) $a, $parts));
        $this->pay(array_map(fn ($a) => (string) $a, $parts), strtoupper($uuid)); // the button pressed twice
        $this->assertSame(['0.00', '0.00', '50.00'], [$before->fresh()->owed(), $soon->fresh()->owed(), $late->fresh()->owed()]);
        $this->refused('Only 50 is still owed', fn () => $this->pay([$late->id => '50.01']));
        $this->refused('Write how much was paid', fn () => $this->pay([$late->id => '0']));

        // Taken back together.
        $this->p()->cancelPayment(collect([$this->warehouse]), $uuid, 'The cheque bounced');
        $this->assertSame(['50.00', '200.00', '100.00'], [$before->fresh()->owed(), $soon->fresh()->owed(), $late->fresh()->owed()]);
        $this->refused('already cancelled', fn () => $this->p()->cancelPayment(collect([$this->warehouse]), $uuid, 'Again'));
    }

    public function test_a_wrong_cost_is_put_right_on_what_is_still_there(): void
    {
        $p = $this->bought([[$this->bed, '10', '100']]);
        $this->send($this->bed, '4');
        // 20 more each on ten: 120 on the six that are here, 80 left with the four.
        $this->assertSame('-80.00', $this->correct($p, '10', '120'));
        $this->assertHeld('6', '720.00', $this->bed);
        $this->assertSame(['1200.00', '1200.00'], [$p->fresh()->total, $p->fresh()->owed()]);
        $this->assertCount(1, $p->lines()->first()->corrections);
    }

    public function test_a_delivery_that_comes_back_brings_its_part_of_a_wrong_cost_again(): void
    {
        $p = $this->bought([[$this->bed, '10', '100']]);
        $move = $this->send($this->bed, '4');
        $this->here()->dispatch->takeBack($move, null);
        $this->assertSame('0.00', $this->correct($p, '10', '120'));
        $this->assertHeld('10', '1200.00', $this->bed);
    }

    public function test_a_wrong_quantity_is_put_right_as_far_as_it_is_held(): void
    {
        $p = $this->bought([[$this->bed, '10', '100']], '600');
        $this->correct($p, '12', '100');
        $this->assertHeld('12', '1200.00', $this->bed);
        $this->send($this->bed, '9');
        $this->refused('Only 3 of them are still in the warehouse', fn () => $this->correct($p, '8', '100'));
        $this->refused('600 was already paid', fn () => $this->correct($p, '5', '100'));
        $this->correct($p, '9', '100');
        $this->assertHeld('0', '0.00', $this->bed);
        $this->assertSame('300.00', $p->fresh()->owed());
    }

    public function test_the_same_correction_twice_is_one(): void
    {
        $p = $this->bought([[$this->bed, '10', '100']]);
        $uuid = (string) Str::uuid();
        foreach ([1, 2] as $_) {
            $this->p()->correct(PurchaseLine::sole(), $uuid, BigDecimal::of('7'), BigDecimal::of('100'), null);
        }
        $this->assertHeld('7', '700.00', $this->bed);
    }

    public function test_a_purchase_is_cancelled_only_when_its_goods_are_there_and_nothing_was_paid_later(): void
    {
        $p = $this->bought([[$this->bed, '10', '100'], [$this->lamp, '1', '50']], '200');
        $move = $this->send($this->bed, '1');
        $this->refused('Some of its goods have left the warehouse (Bed)', fn () => $this->p()->cancel($p, 'wrong'));
        $this->here()->dispatch->takeBack($move, null);
        $uuid = $this->pay([$p->id => '100']);
        $this->refused('It has payments', fn () => $this->p()->cancel($p, 'wrong'));
        $this->p()->cancelPayment(collect([$this->warehouse]), $uuid, 'x');
        $this->p()->cancel($p, 'Never delivered');
        $this->assertHeld('0', '0.00', $this->bed);
        $this->assertHeld('0', '0.00', $this->lamp);
        $this->assertSame(['cancelled', '0.00', 0], [$p->fresh()->status(), $p->fresh()->owed(), SupplierPayment::query()->standing()->count()]);
        $this->refused('already cancelled', fn () => $this->p()->cancel($p, 'again'));
        $this->refused('was cancelled', fn () => $this->correct($p, '1', '1'));
    }

    public function test_numbers_are_read_as_people_type_them(): void
    {
        foreach (['2,5' => '2.5', '1 200' => '1200', "1\u{00A0}200,50" => '1200.5', '12.000' => '12'] as $typed => $is) {
            $this->assertSame($is, Num::q(Num::typed((string) $typed, 3)));
        }
        foreach (['', '-1', '1e3', 'abc', '1.2345', '=1+1', '9999999999'] as $typed) {
            $this->assertNull(Num::typed($typed, 3), $typed);
        }
        $this->assertNull(Num::qty('0'));
    }
}
