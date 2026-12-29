<?php

namespace Tests\Feature\Warehouse;

use App\Models\BranchMove;
use App\Models\ProductMatch;
use App\Models\WarehouseProduct;
use App\Services\Warehouse\Dispatch;
use Brick\Math\BigDecimal;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Goods that do not go one way: taken back, received all the same, brought back by the van, sent back by a branch (design, section 6). */
class ReturnsTest extends WarehouseCase
{
    private WarehouseProduct $bed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bed = $this->product('0040', 'Bed');
        $this->stockOf($this->douala, ['LP' => ['name' => 'Bed', 'id' => '7'], 'LAMP' => ['name' => 'Lampe', 'id' => '8']], ['taken' => []]);
        $this->match($this->bed, $this->douala, 'LP', 'Bed', '7');
        $this->as($this->boss);
        $this->buy($this->bed, 10, 100);
    }

    private function d(): Dispatch
    {
        return $this->here()->dispatch;
    }

    private function send(string $qty): BranchMove
    {
        return $this->d()->send($this->warehouse, $this->douala, null, [['product' => $this->bed, 'qty' => BigDecimal::of($qty)]], null, (string) Str::uuid());
    }

    private function back(array $lines): BranchMove
    {
        $id = (string) Str::uuid();
        $this->stepOf($this->douala, ['id' => $id, 'kind' => 'send', 'state' => 'sent', 'from_ref' => $this->douala->uuid, 'to_ref' => $this->warehouse->uuid,
            'lines' => array_map(fn ($l) => array_filter(['sku' => $l[0], 'name' => $l[1], 'qty' => $l[2], 'cost' => $l[3] ?? null]), $lines)])->assertStatus(202);

        return $this->moveOf($id);
    }

    private function refused(string $says, \Closure $do): void
    {
        try {
            $do();
        } catch (ValidationException $e) {
            $this->assertStringContainsString($says, implode(' ', Arr::flatten($e->errors())));

            return;
        }
        $this->fail('It was not refused: '.$says);
    }

    public function test_taken_back_goods_come_in_at_what_they_left_with(): void
    {
        $move = $this->send('4');
        $this->buy($this->bed, 6, 200);
        $this->assertHeld('12', '1800.00', $this->bed);
        $this->d()->takeBack($move, 'The van never left');
        $this->assertHeld('16', '2200.00', $this->bed);
        $this->refused('cancelled meanwhile', fn () => $this->d()->takeBack($move, null));
        $this->refused('can still say what it received', fn () => $this->d()->takeBack($this->send('1'), null, true));
    }

    public function test_received_after_it_was_taken_back_counts_and_leaves_the_stock_again(): void
    {
        $move = $this->send('4');
        $this->d()->takeBack($move, null);
        $this->receiveAt($this->douala, $move)->assertStatus(200)->assertJsonPath('move.state', 'received');
        $this->assertHeld('6', '600.00', $this->bed);
        $this->assertNull($this->moveOf($move->uuid)->look_into);
        // Said twice, taken once.
        $this->receiveAt($this->douala, $move)->assertStatus(200)->assertJsonPath('status', 'repeat');
        $this->assertHeld('6', '600.00', $this->bed);
    }

    public function test_what_a_count_wrote_off_since_is_not_taken_twice(): void
    {
        $move = $this->send('4');
        $this->d()->takeBack($move, null);
        $count = $this->here()->counting->start($this->warehouse);
        $this->here()->counting->say($count, $this->bed, BigDecimal::of('6'));
        $this->here()->counting->close($count);
        $this->receiveAt($this->douala, $move)->assertStatus(200);
        $this->assertHeld('6', '600.00', $this->bed);
    }

    public function test_taken_back_sent_elsewhere_and_received_all_the_same_is_something_to_look_into(): void
    {
        $move = $this->send('8');
        $this->d()->takeBack($move, null);
        $this->send('7');
        $this->receiveAt($this->douala, $move)->assertStatus(200);
        $this->assertHeld('0', '0.00', $this->bed);
        $this->assertSame(BranchMove::LATE_SHORT, $this->moveOf($move->uuid)->look_into);
    }

    public function test_what_was_missing_can_come_back_with_the_van(): void
    {
        $move = $this->send('4');
        $this->receiveAt($this->douala, $move, [0 => '1'])->assertStatus(200);
        $this->refused('only 3 are missing', fn () => $this->d()->cameBack($move, [0 => BigDecimal::of('3.5')], (string) Str::uuid()));
        $uuid = (string) Str::uuid();
        $this->d()->cameBack($move, [0 => BigDecimal::of('2')], $uuid);
        $this->d()->cameBack($move, [0 => BigDecimal::of('2')], $uuid);
        $this->assertHeld('8', '800.00', $this->bed);
        $this->assertSame(1.0, \App\Services\Warehouse\Lines::missing($this->moveOf($move->uuid)->lines[0]));
        $this->refused('only 1 are missing', fn () => $this->d()->cameBack($move, [0 => BigDecimal::of('2')], (string) Str::uuid()));
    }

    public function test_a_return_comes_in_at_its_cost_and_the_broken_ones_go_out_again(): void
    {
        $move = $this->back([['LP', 'Bed', '5', '80.00']]);
        $n = fn (string $v) => BigDecimal::of($v);
        $this->refused('no more than that can have arrived', fn () => $this->d()->receive($move, [['arrived' => $n('6')]], null));
        $this->refused('more are broken than arrived', fn () => $this->d()->receive($move, [['arrived' => $n('1'), 'broken' => $n('2')]], null));
        $this->refused('count it, or write 0', fn () => $this->d()->receive($move, [], null));
        $this->d()->receive($move, [['arrived' => $n('4'), 'broken' => $n('1')]], 'One leg gone');
        $this->assertHeld('13', '1240.00', $this->bed);
        $this->assertSame(['purchase', 'returned', 'loss'], $this->kinds($this->bed));
        $this->assertSame(['received', '4'], [$this->moveOf($move->uuid)->state, $this->moveOf($move->uuid)->lines[0]['received_qty']]);
        $this->refused('received meanwhile', fn () => $this->d()->receive($move, [['arrived' => $n('4')]], null));
    }

    public function test_a_return_of_something_nobody_matched_is_said_first_and_its_cost_asked(): void
    {
        $lamp = $this->product('0060', 'Lamp');
        $move = $this->back([['LAMP', 'Lampe', '2']]);
        $n = BigDecimal::of('2');
        $this->refused('say which product of the warehouse', fn () => $this->d()->receive($move, [['arrived' => $n]], null));
        $this->refused('nobody has said what one cost', fn () => $this->d()->receive($move, [['arrived' => $n, 'product' => $lamp]], null));
        $this->d()->receive($move, [['arrived' => $n, 'product' => $lamp, 'cost' => BigDecimal::of('30')]], null);
        $this->assertHeld('2', '60.00', $lamp);
        $this->assertSame('LAMP', ProductMatch::query()->where('warehouse_product_id', $lamp->id)->sole()->sku);
    }

    public function test_none_of_a_return_arrived(): void
    {
        $move = $this->back([['LP', 'Bed', '5', '80.00']]);
        $this->d()->receive($move, [['arrived' => BigDecimal::zero()]], null);
        $this->assertHeld('10', '1000.00', $this->bed);
        $this->assertCount(1, $this->moveOf($move->uuid)->shortLines());
    }

    // ------------------------------------------------------- the matching

    public function test_suggestions_are_confirmed_by_a_person_and_can_be_undone(): void
    {
        $lamp = $this->product('LAMP', 'Lampe');
        $c = $this->here()->catalogue;
        $s = $c->suggestions($this->douala);
        $this->assertSame([['LAMP', $lamp->id]], array_map(fn ($x) => [$x['item']->sku, $x['product']->id], $s['sure']));
        $this->assertSame(1, ProductMatch::count());
        $m = $c->confirm($this->douala, $lamp, 'lamp');
        $this->refused('Undo that match first', fn () => $c->confirm($this->douala, $lamp, 'LP'));
        $c->undo($m);
        $this->assertCount(1, $this->here()->catalogue->suggestions($this->douala)['sure']);
    }

    public function test_a_match_follows_a_new_code_or_name_and_waits_when_it_may_be_another_product(): void
    {
        $m = ProductMatch::sole();
        $list = function (array $items) use ($m) {
            $this->travel(1)->minutes();
            $this->stockOf($this->douala, $items, ['taken' => []]);

            return [$m->fresh()->sku, $m->fresh()->doubt];
        };
        $this->assertSame(['LP-2', null], $list(['LP-2' => ['name' => 'Bed', 'id' => '7']]));
        $this->assertSame(['LP-2', null], $list(['LP-2' => ['name' => 'Big bed', 'id' => '7']]));
        $this->assertSame(['LP-2', 'renamed'], $list(['X' => ['name' => 'Ladder', 'id' => '7']]));
        $this->assertSame(['LP-2', 'other'], $list(['LP-2' => ['name' => 'Ladder', 'id' => '9']]));
        $this->assertSame(['LP-2', 'gone'], $list(['Z' => ['name' => 'Ladder', 'id' => '9']]));
        $this->assertSame(['LP-2', null], $list(['LP-2' => ['name' => 'Big bed', 'id' => '7']]));
    }

    public function test_a_branchs_products_come_into_the_list_with_their_match(): void
    {
        $r = $this->here()->catalogue->import($this->douala, ['LAMP' => null]);
        $this->assertSame(['added' => 1, 'matched' => 0], $r);
        $lamp = WarehouseProduct::query()->where('sku', 'LAMP')->sole();
        $this->assertSame(['Lampe', $lamp->id], [$lamp->name, ProductMatch::query()->where('sku', 'LAMP')->sole()->warehouse_product_id]);
    }
}
