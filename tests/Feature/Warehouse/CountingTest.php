<?php

namespace Tests\Feature\Warehouse;

use App\Models\AuditLog;
use App\Models\User;
use App\Models\WarehouseCount;
use App\Models\WarehouseCountLine;
use App\Models\WarehouseEntry;
use App\Models\WarehouseProduct;
use App\Services\Warehouse\Ledger;
use App\Services\Warehouse\Num;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Counting the warehouse, and writing off what is lost (design, section 7).
 * What came of a count is read from the books, never from the count alone.
 */
class CountingTest extends WarehouseCase
{
    private User $paul;

    private User $marie;

    protected function setUp(): void
    {
        parent::setUp();
        $this->paul = $this->person('Paul', 'storekeeper');
        $this->marie = $this->person('Marie', 'storekeeper');
        $this->as($this->paul);
    }

    /** Goods the books hold and know no cost of: no form lets them in, so they are written straight into the ledger. */
    private function unpriced(WarehouseProduct $product, int $qty): void
    {
        Ledger::prepare($this->warehouse->id, [$product->id]);
        Ledger::write($this->row($product), WarehouseEntry::RETURNED, BigDecimal::of($qty), BigDecimal::zero(), 'test:'.$product->id);
    }

    private function start(): WarehouseCount
    {
        return $this->here()->counting->start($this->warehouse);
    }

    /** Somebody types what they found; null empties the box. */
    private function says(User $who, WarehouseCount $count, WarehouseProduct $product, ?string $qty): ?WarehouseCountLine
    {
        return $this->as($who)->here()->counting->say($count, $product, $qty === null ? null : BigDecimal::of($qty));
    }

    /** What closing would do with one product. */
    private function would(WarehouseCount $count, WarehouseProduct $product): array
    {
        return $this->here()->counting->result($count)[$product->id];
    }

    private function close(WarehouseCount $count, array $costs = []): array
    {
        return $this->here()->counting->close($count, array_map(fn (string $c) => BigDecimal::of($c), $costs))->result;
    }

    /** Goods leave for Douala, whose code for the product is the warehouse's own. */
    private function send(WarehouseProduct $product, string $qty): \App\Models\BranchMove
    {
        if (! $product->matches()->exists()) {
            $this->match($product, $this->douala, $product->sku);
        }

        return $this->here()->dispatch->send($this->warehouse, $this->douala, null, [['product' => $product, 'qty' => BigDecimal::of($qty)]], null, (string) Str::uuid());
    }

    private function lose(array $lines, ?string $uuid = null, ?string $note = null): void
    {
        $this->here()->counting->lose($this->warehouse, $uuid ?? (string) Str::uuid(), array_map(fn (array $l) => ['product' => $l[0], 'qty' => BigDecimal::of($l[1]), 'reason' => $l[2] ?? 'broken'], $lines), $note);
    }

    /** @return array<string, list<string>> why it was refused, by field */
    private function refused(\Closure $do): array
    {
        try {
            $do();
        } catch (ValidationException $e) {
            return $e->errors();
        }
        $this->fail('It was not refused.');
    }

    // ------------------------------------------------------- one count

    public function test_one_count_is_open_at_a_time_and_whoever_comes_later_joins_it(): void
    {
        $first = $this->here()->counting->start($this->warehouse, 'End of the year');
        $this->as($this->marie);
        $this->assertTrue($first->is($this->here()->counting->start($this->warehouse, 'Mine')));
        $this->assertSame([1, 'End of the year', 'Paul'], [WarehouseCount::count(), $first->fresh()->note, $first->fresh()->opened_by_name]);

        // Another warehouse of his has a count of its own.
        $other = $this->warehouseOf($this->owner, 'Maison Bois Royal Bafoussam Depot (demo)');
        $there = $this->here($other)->counting->start($other);
        $this->assertFalse($first->is($there));

        // Once closed, the next one is a new one.
        $this->close($first);
        $this->assertFalse($first->is($next = $this->start()));
        $this->assertTrue($next->isOpen() && $there->fresh()->isOpen());
    }

    public function test_two_people_who_press_start_at_the_same_moment_are_in_one_count(): void
    {
        // Whoever comes second finds the place taken by the key of the table, and joins the first.
        $first = $this->start();
        $this->assertThrows(fn () => WarehouseCount::create(['institution_id' => $this->warehouse->id, 'open_at' => $this->warehouse->id]), \Illuminate\Database\UniqueConstraintViolationException::class);
        $this->assertTrue($first->is($this->as($this->marie)->start()));
        $this->assertSame(1, WarehouseCount::count());
    }

    public function test_a_count_is_read_only_by_its_own_warehouse(): void
    {
        $count = $this->start();
        $other = $this->warehouseOf($this->owner, 'Maison Bois Royal Bafoussam Depot (demo)');

        $this->assertTrue($count->is($this->here()->count($count->uuid)));
        // The address of its page is the one its page is found by.
        $this->assertStringEndsWith('/counts/'.$count->uuid, $this->here()->url('counts.show', $count));

        $this->expectException(ModelNotFoundException::class);
        $this->here($other)->count($count->uuid);
    }

    // ---------------------------------------------------- the numbers

    public function test_a_number_typed_again_replaces_the_persons_own(): void
    {
        $this->buy($bed = $this->product('0040', 'Bed'), 10, 1000);
        $count = $this->start();
        $this->says($this->paul, $count, $bed, '100');
        $line = $this->says($this->paul, $count, $bed, '9');

        $this->assertSame([1, 'Paul', '9.000', '10.000'], [$count->lines()->count(), $line->user_name, $line->qty, $line->balance]);
        $this->assertSame(['differs', '-1'], [$this->would($count, $bed)['state'], (string) $this->would($count, $bed)['difference']->toScale(0)]);
        // Nothing is in the books until it is closed.
        $this->assertHeld('10', '10000.00', $bed);

        $this->close($count);
        $this->assertHeld('9', '9000.00', $bed);
    }

    public function test_what_two_people_found_in_two_rooms_is_added(): void
    {
        $this->buy($bed = $this->product('0040', 'Bed'), 10, 1000);
        $count = $this->start();
        $this->says($this->paul, $count, $bed, '6');
        $this->says($this->marie, $count, $bed, '2');
        // Marie looks again and finds one more: hers is replaced, Paul's stays.
        $this->says($this->marie, $count, $bed, '3');

        $would = $this->would($count, $bed);
        $this->assertSame([['name' => 'Paul', 'qty' => '6'], ['name' => 'Marie', 'qty' => '3']], $would['people']);
        $this->assertSame(['9', '10', '-1', 'differs'], [Num::q($would['counted']), Num::q($would['books']), Num::q($would['difference']), $would['state']]);

        $this->travel(30)->minutes();
        $result = $this->close($count);
        $this->assertSame([1, 0, 1, 0, []], [$result['counted'], $result['same'], $result['less'], $result['more'], $result['again']]);
        $this->assertHeld('9', '9000.00', $bed);

        $entry = WarehouseEntry::query()->where('kind', 'count')->sole();
        $this->assertSame(['-1.000', '-1000.00', $count->id, 'count:'.$count->id.':'.$bed->id, 'Marie', '2026-12-29'],
            [$entry->qty, $entry->value, $entry->warehouse_count_id, $entry->once, $entry->user_name, $entry->happened_on->toDateString()]);
    }

    public function test_a_number_taken_away_leaves_the_product_not_counted(): void
    {
        $this->buy($bed = $this->product('0040', 'Bed'), 10, 1000);
        $count = $this->start();
        $this->says($this->marie, $count, $bed, '10');
        $this->says($this->paul, $count, $bed, '1');
        $this->assertNull($this->says($this->paul, $count, $bed, null));
        // Paul's is gone, Marie's is not his to take away.
        $this->assertSame([['name' => 'Marie', 'qty' => '10']], $this->would($count, $bed)['people']);

        $this->says($this->marie, $count, $bed, null);
        $this->assertCount(0, $this->here()->counting->result($count));
        $this->assertSame([$bed->id], $this->here()->counting->notCounted($count)->pluck('warehouse_product_id')->all());

        // Emptying an empty box is no mistake.
        $this->assertNull($this->says($this->marie, $count, $bed, null));
        $this->close($count);
        $this->assertHeld('10', '10000.00', $bed);
        $this->assertSame(['purchase'], $this->kinds($bed));
    }

    public function test_none_found_is_a_number_and_not_counted_is_not(): void
    {
        $this->buy($bed = $this->product('0040', 'Bed'), 10, 1000);
        $this->buy($lamp = $this->product('0041', 'Lamp'), 3, 500);
        $this->buy($chair = $this->product('0042', 'armchair'), 2, 700);
        $this->buy($gone = $this->product('0043', 'Table'), 1, 900);
        $this->lose([[$gone, '1']]);
        $this->product('0044', 'Never held');

        $count = $this->start();
        $this->says($this->paul, $count, $bed, '0');
        // Listed before closing, by name; what is not held need not be counted.
        $this->assertSame(['armchair', 'Lamp'], $this->here()->counting->notCounted($count)->map(fn ($s) => $s->product->name)->all());

        $this->assertSame([1, 1], [($r = $this->close($count))['counted'], $r['less']]);
        $this->assertHeld('0', '0.00', $bed, 'Counted: there is none.');
        $this->assertHeld('3', '1500.00', $lamp, 'Not counted: nobody said there is none.');
        $this->assertHeld('2', '1400.00', $chair);
    }

    public function test_metres_and_the_last_cent(): void
    {
        $this->buy($cloth = $this->product('CLOTH', 'Cloth', ['unit' => 'Metres']), '12.5', 400);
        // 1 at 100.00 and 2 at 100.01 are worth 300.02: 100.01 each on average.
        $this->buy($tape = $this->product('TAPE', 'Tape'), 1, 100);
        $this->buy($tape, 2, '100.01');
        $this->assertHeld('3', '300.02', $tape);

        $count = $this->start();
        $this->says($this->paul, $count, $cloth, '10.25');
        $this->says($this->paul, $count, $tape, '2');
        $this->close($count);
        // 2.25 × 400 = 900 less.
        $this->assertHeld('10.25', '4100.00', $cloth);
        $this->assertHeld('2', '200.01', $tape);

        $this->says($this->paul, $count = $this->start(), $tape, '0');
        $this->close($count);
        $this->assertHeld('0', '0.00', $tape, 'Nothing is left of the value when nothing is held.');
    }

    public function test_a_product_no_longer_used_is_still_counted(): void
    {
        $this->buy($bed = $this->product('0040', 'Bed'), 10, 1000);
        $bed->update(['is_active' => false]);
        $count = $this->start();
        $this->assertCount(1, $this->here()->counting->notCounted($count));
        $this->says($this->paul, $count, $bed, '4');
        $this->close($count);
        $this->assertHeld('4', '4000.00', $bed);
    }

    // ------------------------------------- goods that move meanwhile

    public function test_goods_sent_after_a_right_number_are_not_a_difference(): void
    {
        $this->buy($bed = $this->product('0040', 'Bed'), 10, 1000);
        $count = $this->start();
        $this->says($this->paul, $count, $bed, '10');
        $this->send($bed, '4');

        $this->assertSame('same', $this->would($count, $bed)['state']);
        $result = $this->close($count);
        $this->assertSame([1, 0, []], [$result['same'], $result['less'], $result['again']]);
        $this->assertHeld('6', '6000.00', $bed);
        $this->assertSame(['purchase', 'sent'], $this->kinds($bed));
    }

    public function test_a_difference_in_goods_that_moved_since_is_counted_again_and_not_written(): void
    {
        $this->buy($bed = $this->product('0040', 'Bed'), 10, 1000);
        $this->buy($lamp = $this->product('0041', 'Lamp'), 5, 500);
        $count = $this->start();
        // Was one missing, or was it on the van already? Nobody can tell from here.
        $this->says($this->paul, $count, $bed, '9');
        $this->says($this->paul, $count, $lamp, '4');
        $this->send($bed, '4');

        $result = $this->close($count);
        $this->assertSame([['product' => $bed->uuid, 'name' => 'Bed']], $result['again']);
        $this->assertSame([2, 0, 1], [$result['counted'], $result['same'], $result['less']]);
        $this->assertHeld('6', '6000.00', $bed);
        $this->assertHeld('4', '2000.00', $lamp, 'The other product is not held up by it.');
    }

    public function test_goods_that_come_in_or_are_lost_while_it_is_counted(): void
    {
        $this->buy($bed = $this->product('0040', 'Bed'), 10, 1000);
        $this->buy($lamp = $this->product('0041', 'Lamp'), 10, 100);
        $count = $this->start();
        // Both numbers are of before; two broken lamps are written off after the count found them missing.
        $this->says($this->paul, $count, $bed, '12');
        $this->says($this->paul, $count, $lamp, '8');
        $this->buy($bed, 5, 1000);
        $this->lose([[$lamp, '2']]);

        $this->assertCount(2, $this->close($count)['again']);
        $this->assertHeld('15', '15000.00', $bed);
        $this->assertHeld('8', '800.00', $lamp, 'The two broken ones are not taken out twice.');
    }

    public function test_numbers_that_saw_different_balances_are_counted_again(): void
    {
        $this->buy($bed = $this->product('0040', 'Bed'), 10, 1000);
        $count = $this->start();
        $this->says($this->paul, $count, $bed, '6');
        $this->send($bed, '3');
        // Together 7, as the books say now; but the three may have left Paul's room after he counted it.
        $this->says($this->marie, $count, $bed, '1');

        $this->assertSame('again', $this->would($count, $bed)['state']);
        $this->assertCount(1, $this->close($count)['again']);
        $this->assertHeld('7', '7000.00', $bed);
        $this->assertSame(['purchase', 'sent'], $this->kinds($bed));
    }

    public function test_a_delivery_taken_back_between_two_right_numbers_asks_for_nothing(): void
    {
        $this->buy($bed = $this->product('0040', 'Bed'), 10, 1000);
        $count = $this->start();
        $this->says($this->paul, $count, $bed, '6');
        $move = $this->send($bed, '3');
        $this->here()->dispatch->takeBack($move, 'The van did not leave');
        $this->says($this->marie, $count, $bed, '4');

        // Both numbers saw 10, and 10 were found.
        $this->assertSame('same', $this->would($count, $bed)['state']);
        $result = $this->close($count);
        $this->assertSame([1, []], [$result['same'], $result['again']]);
        $this->assertHeld('10', '10000.00', $bed);
    }

    public function test_it_is_the_first_number_that_the_goods_may_not_have_moved_since(): void
    {
        $this->buy($bed = $this->product('0040', 'Bed'), 10, 1000);
        $count = $this->start();
        $this->says($this->paul, $count, $bed, '6');
        $this->says($this->marie, $count, $bed, '4');
        $this->here()->dispatch->takeBack($this->send($bed, '3'), null);
        // Paul's is of now, Marie's of before the goods went out and came back in.
        $this->says($this->paul, $count, $bed, '5');

        $this->assertSame('again', $this->would($count, $bed)['state']);
        $this->assertCount(1, $this->close($count)['again']);
        $this->assertHeld('10', '10000.00', $bed);
    }

    public function test_counted_again_from_the_start_it_is_put_right(): void
    {
        $this->buy($bed = $this->product('0040', 'Bed'), 10, 1000);
        $this->buy($lamp = $this->product('0041', 'Lamp'), 5, 500);
        $count = $this->start();
        $this->says($this->paul, $count, $bed, '6');
        $this->says($this->paul, $count, $lamp, '5');
        $this->send($bed, '3');
        $this->says($this->marie, $count, $bed, '1');

        $this->here()->counting->again($count, $bed);
        $this->assertSame([$lamp->id], $this->here()->counting->result($count)->keys()->all());
        $this->says($this->paul, $count, $bed, '4');
        $this->says($this->marie, $count, $bed, '2');
        $this->assertSame([1, 1, []], [($r = $this->close($count))['same'], $r['less'], $r['again']]);
        $this->assertHeld('6', '6000.00', $bed);

        // Of a closed count nothing is taken away any more.
        $this->here()->counting->again($count, $bed);
        $this->assertSame(3, $count->lines()->count());
    }

    // --------------------------------- more than the books knew

    public function test_more_than_the_books_knew_comes_in_at_the_average(): void
    {
        $this->buy($bed = $this->product('0040', 'Bed'), 10, 1000);
        $this->buy($bed, 10, 1500);
        $this->buy($lamp = $this->product('0041', 'Lamp'), 2, 500);
        $this->lose([[$lamp, '2']]);
        $count = $this->start();
        $this->says($this->paul, $count, $bed, '22');
        $this->says($this->paul, $count, $lamp, '1.5');
        $this->assertSame([false, false], [$this->would($count, $bed)['needs_cost'], $this->would($count, $lamp)['needs_cost']]);

        // A cost written beside one that is known changes nothing.
        $this->assertSame(2, $this->close($count, [$bed->id => '9.00'])['more']);
        $this->assertHeld('22', '27500.00', $bed);
        // None was held: the last cost known.
        $this->assertHeld('1.5', '750.00', $lamp);
    }

    public function test_found_and_never_bought_its_cost_is_asked(): void
    {
        $this->buy($bed = $this->product('0040', 'Bed'), 10, 1000);
        $rope = $this->product('ROPE', 'Rope', ['unit' => 'Metres']);
        $count = $this->start();
        $this->says($this->paul, $count, $bed, '9');
        $this->says($this->paul, $count, $rope, '2.5');
        $this->assertTrue($this->would($count, $rope)['needs_cost']);
        $this->assertFalse($this->would($count, $bed)['needs_cost']);

        foreach ([[], [$rope->id => '0.00']] as $costs) {
            $why = $this->refused(fn () => $this->close($count, $costs));
            $this->assertSame(['costs.'.$rope->id], array_keys($why));
            $this->assertStringContainsString('Rope', $why['costs.'.$rope->id][0]);
        }
        // All of it or nothing: the count is still open, and the beds are as they were.
        $this->assertTrue($count->fresh()->isOpen());
        $this->assertHeld('10', '10000.00', $bed);

        $result = $this->close($count, [$rope->id => '750.50']);
        $this->assertSame([1, 1], [$result['less'], $result['more']]);
        $this->assertHeld('2.5', '1876.25', $rope);
        $this->assertHeld('9', '9000.00', $bed);
    }

    public function test_no_cost_is_asked_for_what_is_counted_again_anyway(): void
    {
        $rope = $this->product('ROPE', 'Rope');
        $count = $this->start();
        $this->says($this->paul, $count, $rope, '3');
        $this->unpriced($rope, 2);

        $this->assertSame(['again', false], [($w = $this->would($count, $rope))['state'], $w['needs_cost']]);
        $this->assertCount(1, $this->close($count)['again']);
    }

    // ------------------------------------------ closing and dropping

    public function test_a_count_closed_twice_is_closed_once(): void
    {
        $this->buy($bed = $this->product('0040', 'Bed'), 10, 1000);
        $count = $this->start();
        $this->says($this->paul, $count, $bed, '8');
        $this->close($count);
        $this->as($this->marie);
        $this->travel(5)->minutes();
        // Her page still has the count as it was when she opened it.
        $second = $this->here()->counting->close($count);

        $this->assertSame(['Paul', '2026-12-29 11:00:00', 1], [$second->closed_by_name, $second->closed_at->toDateTimeString(), $second->result['less']]);
        $this->assertHeld('8', '8000.00', $bed);
        $this->assertSame(['purchase', 'count'], $this->kinds($bed));
        $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('action', 'warehouse.counted')->count());
    }

    public function test_a_number_typed_after_it_was_closed_is_refused_in_words(): void
    {
        $this->buy($bed = $this->product('0040', 'Bed'), 10, 1000);
        $count = $this->start();
        $this->says($this->paul, $count, $bed, '10');
        $this->close($count);

        $why = $this->refused(fn () => $this->says($this->marie, $count, $bed, '2'));
        $this->assertStringContainsString('closed meanwhile', $why['count'][0]);
        $this->assertSame(1, $count->lines()->count());
        $this->refused(fn () => $this->says($this->paul, $count, $bed, null));
        $this->assertSame(1, $count->lines()->count());
    }

    public function test_only_a_count_in_which_nobody_typed_anything_is_dropped(): void
    {
        $this->buy($bed = $this->product('0040', 'Bed'), 10, 1000);
        $count = $this->start();
        $this->says($this->marie, $count, $bed, '3');
        $why = $this->refused(fn () => $this->here()->counting->drop($count));
        $this->assertStringContainsString('Close the count instead', $why['count'][0]);

        $this->says($this->marie, $count, $bed, null);
        $this->here()->counting->drop($count);
        $this->assertSame(0, WarehouseCount::count());
        $this->assertHeld('10', '10000.00', $bed);

        // One that is closed is history, and nobody is told to close it.
        $this->close($next = $this->start());
        $why = $this->refused(fn () => $this->here()->counting->drop($next));
        $this->assertStringNotContainsString('Close the count', $why['count'][0]);
        $this->assertSame(1, WarehouseCount::count());
    }

    public function test_a_count_with_nothing_in_it_changes_nothing(): void
    {
        $this->buy($bed = $this->product('0040', 'Bed'), 10, 1000);
        $this->assertSame(0, $this->close($this->start())['counted']);
        $this->assertHeld('10', '10000.00', $bed);
    }

    public function test_the_numbers_of_somebody_who_left_stay_with_their_name(): void
    {
        $this->buy($bed = $this->product('0040', 'Bed'), 10, 1000);
        $count = $this->start();
        $this->says($this->marie, $count, $bed, '4');
        $this->says($this->paul, $count, $bed, '5');
        $this->marie->delete();

        $this->assertSame(['Marie', 'Paul'], array_column($this->would($count, $bed)['people'], 'name'));
        $this->close($count);
        $this->assertHeld('9', '9000.00', $bed);
    }

    // -------------------------------------------------------- losses

    public function test_what_is_lost_leaves_at_the_average_with_its_reason(): void
    {
        $this->buy($bed = $this->product('0040', 'Bed'), 4, 1000);
        $this->buy($bed, 4, 1501);
        $this->buy($cloth = $this->product('CLOTH', 'Cloth'), '7.5', '333.33');
        // 10 004 for 8 beds is 1 250.50 each; 7.5 m at 333.33 are 2 499.98.
        $this->lose([[$bed, '3', 'broken'], [$cloth, '2.5', 'expired']], null, 'Rain through the roof');

        $this->assertHeld('5', '6252.50', $bed);
        // 2.5 × 333.33 = 833.325.
        $this->assertHeld('5', '1666.65', $cloth);
        $entry = WarehouseEntry::query()->where('kind', 'loss')->where('warehouse_product_id', $bed->id)->sole();
        $this->assertSame(['broken', 'Rain through the roof', 'Paul', '-3.000', '-3751.50'], [$entry->reason, $entry->note, $entry->user_name, $entry->qty, $entry->value]);
        $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('action', 'warehouse.loss')->count());
    }

    public function test_every_reason_the_design_names_can_be_said(): void
    {
        $this->assertEmpty(array_diff(['broken', 'expired', 'stolen', 'other'], array_keys(WarehouseEntry::reasons())));
    }

    public function test_more_than_is_held_is_not_lost_and_nothing_of_the_form_is_written(): void
    {
        $this->buy($bed = $this->product('0040', 'Bed'), 5, 1000);
        $this->buy($lamp = $this->product('0041', 'Lamp'), 2, 500);
        $why = $this->refused(fn () => $this->lose([[$bed, '1'], [$lamp, '2.001']]));

        $this->assertStringContainsString('Lamp: the warehouse holds 2, so 2.001', $why['lines'][0]);
        $this->assertHeld('5', '5000.00', $bed);
        $this->assertHeld('2', '1000.00', $lamp);
        $this->refused(fn () => $this->lose([[$this->product('0042'), '1']]));
        $this->refused(fn () => $this->lose([]));
        $this->assertSame(0, WarehouseEntry::query()->where('kind', 'loss')->count());
    }

    public function test_all_of_it_lost_leaves_no_value_and_the_cost_is_remembered(): void
    {
        $this->buy($tape = $this->product('TAPE', 'Tape'), 1, 100);
        $this->buy($tape, 2, '100.01');
        $this->lose([[$tape, '3', 'stolen']]);

        $this->assertHeld('0', '0.00', $tape);
        $this->assertSame('-300.02', WarehouseEntry::query()->where('kind', 'loss')->value('value'));
        $this->assertSame('100.01', Num::m(Ledger::unitCost($this->row($tape))));
    }

    public function test_one_product_on_two_lines_is_two_losses_and_together_at_most_what_is_held(): void
    {
        $this->buy($bed = $this->product('0040', 'Bed'), 5, 1000);
        // Each line alone could be: together they are 6, and it is the 5 held that is told, not what one line left over.
        $why = $this->refused(fn () => $this->lose([[$bed, '3', 'broken'], [$bed, '3', 'stolen']]));
        $this->assertStringContainsString('Bed: the warehouse holds 5, so 6', $why['lines'][0]);
        $this->assertHeld('5', '5000.00', $bed);

        $this->lose([[$bed, '3', 'broken'], [$bed, '2', 'stolen']]);
        $this->assertHeld('0', '0.00', $bed);
        $this->assertSame(['broken' => '-3.000', 'stolen' => '-2.000'], WarehouseEntry::query()->where('kind', 'loss')->pluck('qty', 'reason')->all());
    }

    public function test_the_same_form_sent_twice_is_one_loss(): void
    {
        $this->buy($bed = $this->product('0040', 'Bed'), 5, 1000);
        $this->lose([[$bed, '4']], $uuid = (string) Str::uuid());
        // All of it once more would be more than is left: it is the same form, not a new loss.
        $this->lose([[$bed, '4']], $uuid);
        $this->as($this->marie)->lose([[$bed, '4']], strtoupper($uuid));

        $this->assertHeld('1', '1000.00', $bed);
        $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('action', 'warehouse.loss')->count());
    }

    public function test_a_form_sent_twice_in_one_moment_is_one_loss_too(): void
    {
        $this->buy($bed = $this->product('0040', 'Bed'), 5, 1000);
        $uuid = (string) Str::uuid();
        // The button pressed twice: the first is written while the second waits for the stock.
        $first = true;
        Event::listen(TransactionBeginning::class, function () use (&$first, $bed, $uuid) {
            if ($first) {
                $first = false;
                $this->lose([[$bed, '4']], $uuid);
            }
        });
        $this->lose([[$bed, '4']], $uuid);

        $this->assertFalse($first);
        $this->assertHeld('1', '1000.00', $bed);
        $this->assertSame(['purchase', 'loss'], $this->kinds($bed));
    }

    public function test_goods_whose_cost_nobody_knows_are_lost_for_nothing(): void
    {
        $this->unpriced($gift = $this->product('GIFT', 'Calendar'), 10);
        $this->lose([[$gift, '4']]);
        $this->assertHeld('6', '0.00', $gift);
    }
}
