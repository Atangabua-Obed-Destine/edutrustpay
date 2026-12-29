<?php

namespace Tests\Feature\Warehouse;

use App\Models\AuditLog;
use App\Models\BranchMove;
use App\Models\ProductMatch;
use App\Models\User;
use App\Models\WarehouseEntry;
use App\Models\WarehouseProduct;
use App\Services\Warehouse\Ledger;
use App\Services\Warehouse\Num;
use Brick\Math\BigDecimal;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What people of the warehouse do with goods between it and the branches: send
 * them, answer what was asked for, take a delivery back, bring in what the van
 * brought back or a branch returned; and a branch that receives what had been
 * taken back.
 *
 * Douala calls the bed LP-160 and the tile CG-30, both matched. Its lamp LB-9
 * is matched to nothing, and the warehouse's own lamp is not known there.
 */
class DispatchTest extends WarehouseCase
{
    private WarehouseProduct $bed;

    private WarehouseProduct $tile;

    private WarehouseProduct $lamp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bed = $this->product('0040', 'Lit Palissandre 160', ['price' => '185.00']);
        $this->tile = $this->product('0050', 'Carrelage grès 30x30', ['unit' => 'm²']);
        $this->lamp = $this->product('0060', 'Lampe baroque', ['price' => '45.00']);
        $this->listOfDouala();
        $this->match($this->bed, $this->douala, 'LP-160', 'Lit Palissandre 160', '7');
        $this->match($this->tile, $this->douala, 'CG-30', 'Carrelage gris', '8');
        $this->as($this->boss);
    }

    // ------------------------------------------------------------- helpers

    /** @param  array<string, array<string, mixed>>  $items */
    private function listOfDouala(array $items = []): void
    {
        $this->stockOf($this->douala, $items + ['LP-160' => ['name' => 'Lit Palissandre 160', 'id' => '7'], 'CG-30' => ['name' => 'Carrelage gris', 'id' => '8'], 'LB-9' => ['name' => 'Lampe baroque', 'id' => '9']],
            ['taken' => ['OLD-1'], 'places' => [['id' => '1', 'name' => 'Akwa'], ['id' => '2', 'name' => 'Bonabéri']]]);
    }

    /** @param  list<array{0: WarehouseProduct, 1: string|int, 2?: array<string, mixed>}>  $lines */
    private function send(array $lines, ?array $place = null, ?string $uuid = null): BranchMove
    {
        return $this->here()->dispatch->send($this->warehouse, $this->douala, $place, self::lines($lines), null, $uuid ?? (string) Str::uuid());
    }

    private static function lines(array $lines): array
    {
        return array_map(fn (array $l) => ['product' => $l[0], 'qty' => BigDecimal::of($l[1])] + ($l[2] ?? []), $lines);
    }

    /** @param  array<int, string|int|array<string, mixed>|null>  $answers  how many of each line, or with more about it */
    private function answer(BranchMove $move, array $answers, ?array $place = null, ?string $note = null): BranchMove
    {
        return $this->here()->dispatch->answer($move, array_map(fn ($a) => ['qty' => is_array($a) ? BigDecimal::of($a['qty']) : ($a === null ? null : BigDecimal::of($a))] + (array) (is_array($a) ? $a : []), $answers), $place, $note);
    }

    /** Douala asks the warehouse, in its own codes. */
    private function asked(array $lines, array $change = []): BranchMove
    {
        $uuid = (string) Str::uuid();
        $this->stepOf($this->douala, $change + ['id' => $uuid, 'kind' => 'ask', 'state' => 'asked', 'from_ref' => $this->warehouse->uuid, 'to_ref' => $this->douala->uuid, 'lines' => self::said($lines)])->assertStatus(202);

        return $this->moveOf($uuid);
    }

    /** Douala sends goods back to the warehouse. */
    private function returned(array $lines): BranchMove
    {
        $uuid = (string) Str::uuid();
        $this->stepOf($this->douala, ['id' => $uuid, 'kind' => 'send', 'state' => 'sent', 'from_ref' => $this->douala->uuid, 'to_ref' => $this->warehouse->uuid, 'lines' => self::said($lines)])->assertStatus(202);

        return $this->moveOf($uuid);
    }

    /** @param  array<int, array{0: string, 1: string|int, 2?: ?string}>  $lines  code, how many, cost */
    private static function said(array $lines): array
    {
        return array_map(fn (array $l) => array_filter(['sku' => $l[0], 'name' => 'As Douala says '.$l[0], 'qty' => (string) $l[1], 'cost' => $l[2] ?? null], fn ($v) => $v !== null), $lines);
    }

    private function branchSays(BranchMove $move, string $state): \Illuminate\Testing\TestResponse
    {
        return $this->stepOf($this->douala, ['id' => $move->uuid, 'kind' => $move->kind, 'state' => $state, 'from_ref' => $move->from->uuid, 'to_ref' => $move->to->uuid, 'lines' => self::said([['LP-160', 1]])]);
    }

    /** The owner orders, on the page he has for it. */
    private function ordered(array $lines): BranchMove
    {
        $uuid = (string) Str::uuid();
        $this->as($this->boss)->post(route('body.business.order.store'), ['id' => $uuid, 'from' => $this->warehouse->uuid, 'to' => $this->douala->uuid, 'note' => '',
            'lines' => array_map(fn (array $l) => ['sku' => $l[0], 'qty' => (string) $l[1]], $lines)])->assertSessionHasNoErrors();

        return $this->moveOf($uuid);
    }

    /** Sends and receives, but may not say which product is which. */
    private function packer(): User
    {
        return $this->personWith('Packer', ['warehouse.view', 'warehouse.send', 'warehouse.receive']);
    }

    /** It is refused with these words, and nothing at all is changed by it. */
    private function refused(string $says, \Closure $do): void
    {
        $now = fn () => [WarehouseEntry::query()->count(), BranchMove::withoutGlobalScopes()->orderBy('id')->get()->toArray(), ProductMatch::query()->orderBy('id')->get()->toArray(), AuditLog::query()->count()];
        $before = $now();
        try {
            $do();
        } catch (ValidationException $e) {
            $this->assertStringContainsString($says, implode(' ', Arr::flatten($e->errors())));
            $this->assertSame($before, $now(), 'Something was changed although it was refused: '.$says);

            return;
        }
        $this->fail('It was not refused: '.$says);
    }

    /** @return list<array{0: string, 1: string, 2: string}> kind, quantity and value of the entries of a move, oldest first */
    private function written(BranchMove $move): array
    {
        return WarehouseEntry::query()->where('branch_move_id', $move->id)->orderBy('id')->get()->map(fn ($e) => [$e->kind, Num::q($e->qty), $e->value])->all();
    }

    // ------------------------------------------------------------- sending

    public function test_goods_leave_at_the_average_for_the_location_that_was_chosen(): void
    {
        $this->buy($this->bed, 10, 100);
        $this->buy($this->bed, 5, 130);
        $this->assertHeld('15', '1650.00', $this->bed); // 110 each

        $here = $this->here();
        $move = $here->dispatch->send($this->warehouse, $this->douala, $here->owner->location($this->douala, '2'), self::lines([[$this->bed, 4]]), 'For the week', (string) Str::uuid());

        $this->assertHeld('11', '1210.00', $this->bed);
        $this->assertSame([['sent', '-4', '-440.00']], $this->written($move));
        $move = $this->moveOf($move->uuid);
        $this->assertSame(['send', 'sent', null, $this->warehouse->id, $this->douala->id, $this->warehouse->id, 'For the week'], [$move->kind, $move->state, $move->origin, $move->from_institution_id, $move->to_institution_id, $move->started_by_institution_id, $move->note]);
        $this->assertEquals([['sku' => '0040', 'name' => 'Lit Palissandre 160', 'qty' => '4', 'cost' => '110.00', 'price' => '185.00', 'unit' => 'Pieces',
            'product_id' => $this->bed->id, 'from_sku' => '0040', 'from_name' => 'Lit Palissandre 160', 'to_sku' => 'LP-160', 'to_name' => 'Lit Palissandre 160']], $move->lines);

        $doc = $this->getAs($this->douala, 'moves')->assertOk()->json('moves.0');
        $this->assertSame([['id' => '2', 'name' => 'Bonabéri'], 'Owner', $this->warehouse->uuid], [$doc['to_place'], $doc['by']['name'], $doc['started_by']]);
        $this->assertSame([['state' => 'sent', 'place' => 'Bonabéri']], array_map(fn ($s) => ['state' => $s['state'], 'place' => $s['to_place']['name']], $doc['history']));

        // The branch decides where they go: nothing is said about it.
        $doc = $this->send([[$this->bed, 1]])->toDocument($this->douala);
        $this->assertNull($doc['to_place']);
        $this->assertArrayNotHasKey('to_place', $doc['history'][0]);
    }

    public function test_fractions_leave_exactly_and_the_last_piece_takes_the_rest_of_the_value(): void
    {
        $this->buy($this->tile, 10, 4000);
        $move = $this->send([[$this->tile, '2.5']]);
        $this->assertHeld('7.5', '30000.00', $this->tile);
        $this->assertSame('2.5', $move->linesFor('to')[0]['qty']);

        // Three for 200: 66.67, 66.67 and 66.66, and nothing is left of it.
        $this->buy($this->bed, 1, 100);
        $this->buy($this->bed, 2, 50);
        $this->send([[$this->bed, 1]]);
        $this->assertHeld('2', '133.33', $this->bed);
        $this->send([[$this->bed, 1]]);
        $this->assertHeld('1', '66.66', $this->bed);
        $this->send([[$this->bed, 1]]);
        $this->assertHeld('0', '0.00', $this->bed);
    }

    public function test_at_most_what_is_held_is_sent_and_two_lines_of_one_product_are_added_up(): void
    {
        $this->buy($this->bed, 10, 100);
        $this->refused('Lit Palissandre 160: the warehouse holds 10, so 11 cannot be sent', fn () => $this->send([[$this->bed, 6], [$this->bed, 5]]));
        $this->refused('the warehouse holds 10, so 10.001 cannot', fn () => $this->send([[$this->bed, '10.001']]));
        $this->refused('Carrelage grès 30x30: the warehouse holds none', fn () => $this->send([[$this->bed, 1], [$this->tile, 1]]));
        // Everything that is wrong is said at once.
        $this->refused('so 12 cannot be sent. Carrelage grès 30x30: the warehouse holds none', fn () => $this->send([[$this->bed, 12], [$this->tile, 1]]));

        $move = $this->send([[$this->bed, 6], [$this->bed, 4]]);
        $this->assertSame(['10'], array_column($move->lines, 'qty'));
        $this->assertHeld('0', '0.00', $this->bed);
        $this->refused('the warehouse holds none', fn () => $this->send([[$this->bed, 1]]));
    }

    public function test_nothing_a_zero_or_a_product_switched_off_is_not_sent(): void
    {
        $this->buy($this->bed, 10, 100);
        $this->buy($this->tile, 10, 100);
        $this->refused('Add at least one product', fn () => $this->send([]));
        $this->refused('Carrelage grès 30x30: write how many, above zero', fn () => $this->send([[$this->bed, 1], [$this->tile, 0]]));

        $this->tile->update(['is_active' => false]);
        $this->refused('Carrelage grès 30x30 is not used any more', fn () => $this->send([[$this->bed, 1], [$this->tile, 1]]));
        // Asked for while it was still in use: the same rule.
        $move = $this->asked([['LP-160', 2], ['CG-30', 2]]);
        $this->refused('is not used any more', fn () => $this->answer($move, [2, 2]));
        $this->answer($move, [2, null]);
        $this->assertHeld('8', '800.00', $this->bed);
        $this->assertHeld('10', '1000.00', $this->tile);
    }

    public function test_a_cost_nobody_knows_is_left_out_and_is_not_zero(): void
    {
        Ledger::prepare($this->warehouse->id, [$this->bed->id]);
        Ledger::write($this->row($this->bed), WarehouseEntry::OPENING, BigDecimal::of(5), BigDecimal::zero(), 'test:1');
        $move = $this->send([[$this->bed, 2]]);
        $this->assertArrayNotHasKey('cost', $move->lines[0]);
        $this->assertArrayNotHasKey('cost', $move->linesFor('to')[0]);
        $this->assertHeld('3', '0.00', $this->bed);
    }

    public function test_a_product_is_matched_on_the_spot_by_who_may_say_so(): void
    {
        $this->buy($this->lamp, 10, 20);
        $this->refused('Lampe baroque: say which product of Douala this is, or that it is new there', fn () => $this->send([[$this->lamp, 1]]));
        // A typing mistake, and a code that is another product of the list.
        $this->refused('Douala has no product with the code LB-8', fn () => $this->send([[$this->lamp, 1, ['sku' => 'LB-8']]]));
        $this->refused('LP-160 of Douala is already matched to Lit Palissandre 160', fn () => $this->send([[$this->lamp, 1, ['sku' => 'LP-160']]]));

        $this->as($this->packer());
        $this->refused('You may not say which product of a branch is which', fn () => $this->send([[$this->lamp, 1, ['sku' => 'LB-9']]]));

        $this->as($this->storekeeper());
        $move = $this->send([[$this->lamp, 1, ['sku' => 'lb-9']]]);
        $match = ProductMatch::query()->where('warehouse_product_id', $this->lamp->id)->sole();
        $this->assertSame(['LB-9', '9', 'Storekeeper', null], [$match->sku, $match->item_id, $match->confirmed_by_name, $match->doubt]);
        $this->assertSame('LB-9', $move->lines[0]['to_sku']);
        $this->assertArrayNotHasKey('open', $move->lines[0]);
        $this->assertArrayNotHasKey('as_new', $move->lines[0]);

        // Known from now on, also for who may not match.
        $this->as(User::where('name', 'Packer')->sole());
        $this->assertSame('LB-9', $this->send([[$this->lamp, 1]])->lines[0]['to_sku']);
    }

    public function test_a_match_goes_with_the_delivery_that_was_refused_and_is_made_with_the_next(): void
    {
        $this->buy($this->lamp, 3, 20);
        $here = $this->here();
        $send = fn (int $qty) => $here->dispatch->send($this->warehouse, $this->douala, null, self::lines([[$this->lamp, $qty, ['sku' => 'LB-9']]]), null, (string) Str::uuid());
        $this->refused('the warehouse holds 3, so 30 cannot be sent', fn () => $send(30));

        // The same services once more, as when two people got in each other's way and the step is tried again.
        $this->assertSame('LB-9', $send(3)->lines[0]['to_sku']);
        $this->assertSame('LB-9', ProductMatch::query()->where('warehouse_product_id', $this->lamp->id)->sole()->sku);
    }

    public function test_a_product_goes_as_new_with_a_price_and_never_when_its_match_is_in_doubt(): void
    {
        $this->buy($this->lamp, 10, 20);
        foreach ([null, '0.00'] as $price) {
            $this->lamp->update(['price' => $price]);
            $this->refused('Lampe baroque is new for Douala, which needs a selling price', fn () => $this->send([[$this->lamp, 1, ['as_new' => true]]]));
        }

        $this->lamp->update(['price' => '45.00']);
        $this->as($this->packer());
        $move = $this->send([[$this->lamp, 2, ['as_new' => true]]]);
        $this->assertSame(['0060', 'to', true], [$move->lines[0]['to_sku'], $move->lines[0]['open'], $move->lines[0]['as_new']]);
        $this->assertEquals([['sku' => '0060', 'name' => 'Lampe baroque', 'qty' => '2', 'cost' => '20.00', 'price' => '45.00', 'unit' => 'Pieces', 'to_match' => true]], $move->linesFor('to'));
        // Not matched by this: the branch makes it, and says so when it received it.
        $this->assertSame(0, ProductMatch::query()->where('warehouse_product_id', $this->lamp->id)->count());

        $this->as($this->boss);
        $this->match($this->lamp, $this->douala, 'LB-9', 'Lampe', '9')->update(['doubt' => ProductMatch::RENAMED]);
        $this->refused('say which product of Douala this is', fn () => $this->send([[$this->lamp, 1]]));
        $this->refused('was matched to LB-9 at Douala, and that is in doubt', fn () => $this->send([[$this->lamp, 1, ['as_new' => true]]]));
        // A person looks, and says that it is the one.
        $this->assertSame('LB-9', $this->send([[$this->lamp, 1, ['sku' => 'LB-9']]])->lines[0]['to_sku']);
        $this->assertNull(ProductMatch::query()->where('warehouse_product_id', $this->lamp->id)->sole()->doubt);
    }

    public function test_what_was_said_of_a_product_on_either_of_its_two_lines_counts(): void
    {
        $this->buy($this->lamp, 10, 20);
        $move = $this->send([[$this->lamp, 1], [$this->lamp, '1.5', ['sku' => 'LB-9']]]);
        $this->assertSame([['LB-9', '2.5']], array_map(fn ($l) => [$l['sku'], $l['qty']], $move->linesFor('to')));
    }

    public function test_the_same_form_sent_twice_is_one_delivery(): void
    {
        $this->buy($this->bed, 10, 100);
        $uuid = (string) Str::uuid();
        $move = $this->send([[$this->bed, 4]], null, $uuid);
        // Once more, and once more with another number in it: what was saved is shown.
        $this->assertSame($move->id, $this->send([[$this->bed, 4]], null, strtoupper($uuid))->id);
        $this->assertSame('4', $this->send([[$this->bed, 5]], null, $uuid)->lines[0]['qty']);
        $this->assertHeld('6', '600.00', $this->bed);
        $this->assertSame(['purchase', 'sent'], $this->kinds($this->bed));

        // Also when it was taken back meanwhile: it does not leave a second time.
        $this->here()->dispatch->takeBack($move, null);
        $this->assertSame('cancelled', $this->send([[$this->bed, 4]], null, $uuid)->state);
        $this->assertHeld('10', '1000.00', $this->bed);
    }

    // ------------------------------------------- what was asked or ordered

    public function test_a_request_is_answered_with_all_fewer_or_without_a_line(): void
    {
        $this->buy($this->bed, 10, 100);
        $this->buy($this->tile, 10, 40);
        $move = $this->answer($this->asked([['lp-160', 3], ['CG-30', '2.5']], ['to_place' => ['id' => '2', 'name' => 'Bonabéri']]), [3, '2.5'], ['id' => '1', 'name' => 'Akwa'], 'Here you are');
        $this->assertSame([['sent', '-3', '-300.00'], ['sent', '-2.5', '-100.00']], $this->written($move));
        $this->assertSame(['ask', 'sent', 'Here you are'], [$move->kind, $move->state, $move->note]);
        // The location the branch asked for stays, whatever was chosen here, and its history says no other.
        $doc = $move->fresh(['from', 'to'])->toDocument($this->douala);
        $this->assertSame('Bonabéri', $doc['to_place']['name']);
        $this->assertSame([['asked', 'Bonabéri'], ['sent', null]], array_map(fn ($s) => [$s['state'], $s['to_place']['name'] ?? null], $doc['history']));
        // In the codes it asked with, as it wrote them, with the warehouse's cost.
        $this->assertSame([['lp-160', '3', '100.00'], ['CG-30', '2.5', '40.00']], array_map(fn ($l) => [$l['sku'], $l['qty'], $l['cost']], $doc['lines']));
        $this->assertSame(['0040', '0050'], array_column($move->linesFor('from'), 'sku'));

        // Fewer of one, and the other left out: its line is gone.
        $move = $this->answer($this->asked([['CG-30', 5], ['LP-160', 5]]), [null, 2], ['id' => '1', 'name' => 'Akwa']);
        $this->assertSame([['LP-160', '2']], array_map(fn ($l) => [$l['sku'], $l['qty']], $move->linesFor('to')));
        $this->assertSame([['sent', '-2', '-200.00']], $this->written($move));
        $this->assertSame('Akwa', $move->to_place['name']);
        $this->assertHeld('5', '500.00', $this->bed);
        $this->assertHeld('7.5', '300.00', $this->tile);
    }

    public function test_a_request_is_not_answered_with_nothing_more_than_asked_or_more_than_held(): void
    {
        $this->buy($this->bed, 10, 100);
        $move = $this->asked([['LP-160', 12], ['CG-30', 1]]);
        $this->refused('Nothing would be sent. Refuse it instead', fn () => $this->answer($move, [null, null]));
        $this->refused('Nothing would be sent', fn () => $this->answer($move, [0, 0]));
        $this->refused('Nothing would be sent', fn () => $this->answer($move, []));
        $this->refused('12 asked for, so at most that many', fn () => $this->answer($move, ['12.5', null]));
        $this->refused('the warehouse holds 10, so 12 cannot be sent', fn () => $this->answer($move, [12, null]));
        $this->refused('Carrelage grès 30x30: the warehouse holds none', fn () => $this->answer($move, [1, 1]));

        // One product on two lines: both together count, and each line keeps its own part of the value.
        $move = $this->asked([['LP-160', 6], ['lp-160', 6]]);
        $this->refused('the warehouse holds 10, so 12 cannot be sent', fn () => $this->answer($move, [6, 6]));
        $move = $this->answer($move, [6, 4]);
        $this->assertSame([['sent', '-6', '-600.00'], ['sent', '-4', '-400.00']], $this->written($move));
        $this->assertSame([0, 1], WarehouseEntry::query()->where('branch_move_id', $move->id)->orderBy('id')->pluck('move_line')->all());
        $this->assertHeld('0', '0.00', $this->bed);
    }

    public function test_a_line_nobody_has_matched_is_asked_about_and_remembered(): void
    {
        $this->buy($this->lamp, 10, 20);
        $move = $this->asked([['LB-9', 2]]);
        $this->assertSame('from', $move->lines[0]['open']);
        $this->refused('say which product of the warehouse this is, or leave it out', fn () => $this->answer($move, [2]));
        $this->as($this->packer());
        $this->refused('You may not say which product of a branch is which', fn () => $this->answer($move, [['qty' => 2, 'product' => $this->lamp]]));

        $this->as($this->storekeeper());
        $move = $this->answer($move, [['qty' => 2, 'product' => $this->lamp]]);
        $this->assertSame([$this->lamp->id, '0060', 'LB-9'], [$move->lines[0]['product_id'], $move->lines[0]['from_sku'], $move->lines[0]['to_sku']]);
        $this->assertArrayNotHasKey('open', $move->lines[0]);
        $this->assertSame('LB-9', ProductMatch::query()->where('warehouse_product_id', $this->lamp->id)->sole()->sku);

        // Matched between the question and the answer: nobody is asked.
        $sofa = $this->product('0070', 'Sofa');
        $this->buy($sofa, 5, 300);
        $move = $this->asked([['OLD-1', 1]]);
        $this->match($sofa, $this->douala, 'OLD-1');
        $this->assertSame($sofa->id, $this->answer($move, [1])->lines[0]['product_id']);
    }

    /** What a shop asks for may be in no list it sent: made since, or hidden from its list. */
    public function test_a_code_that_is_in_no_list_of_the_branch_is_sent_and_not_remembered(): void
    {
        $this->buy($this->lamp, 10, 20);
        $move = $this->answer($this->asked([['OLD-1', 2]]), [['qty' => 2, 'product' => $this->lamp]]);
        $this->assertSame([['OLD-1', '2']], array_map(fn ($l) => [$l['sku'], $l['qty']], $move->linesFor('to')));
        $this->assertHeld('8', '160.00', $this->lamp);
        $this->assertSame(0, ProductMatch::query()->where('warehouse_product_id', $this->lamp->id)->count());
    }

    public function test_the_matches_of_the_day_it_is_sent_count_and_not_those_of_the_day_it_was_asked(): void
    {
        $this->buy($this->bed, 10, 100);
        $this->buy($this->lamp, 10, 20);

        // The branch gave the bed another code since: it reads the new one.
        $move = $this->asked([['LP-160', 1]]);
        $this->travel(1)->hours();
        $this->stockOf($this->douala, ['LP-161' => ['name' => 'Lit Palissandre 160', 'id' => '7'], 'LB-9' => ['name' => 'Lampe baroque', 'id' => '9']], ['taken' => ['CG-30']]);
        $this->assertSame([['LP-161', $this->bed->id]], array_map(fn ($l) => [$l['to_sku'], $l['product_id']], $this->answer($move, [1])->lines));

        // The match fell in doubt since: a person looks, nothing is confirmed by itself.
        $move = $this->asked([['LP-161', 1]]);
        ProductMatch::query()->where('sku', 'LP-161')->update(['doubt' => ProductMatch::RENAMED]);
        $this->refused('say which product of the warehouse this is', fn () => $this->answer($move, [1]));

        // It was wrong and is another product: that one is sent.
        ProductMatch::query()->where('sku', 'LP-161')->delete();
        $this->match($this->lamp, $this->douala, 'LP-161');
        $this->assertSame([['sent', '-1', '-20.00']], $this->written($this->answer($move, [1])));
        $this->assertHeld('9', '900.00', $this->bed);
        $this->assertHeld('9', '180.00', $this->lamp);
    }

    public function test_an_order_of_the_owner_is_answered_like_a_request(): void
    {
        $this->buy($this->bed, 10, 100);
        $this->buy($this->lamp, 10, 20);
        $move = $this->ordered([['0040', 6], ['0060', 4]]);
        $this->assertSame(['ask', 'asked', 'owner'], [$move->kind, $move->state, $move->origin]);

        // The branch does not know the lamp: as when it is sent without an order.
        $this->refused('Lampe baroque: say which product of Douala this is, or that it is new there', fn () => $this->answer($move, [6, 4]));
        $sent = $this->answer($move, [4, ['qty' => 3, 'as_new' => true]], ['id' => '2', 'name' => 'Bonabéri']);
        $this->assertSame([['LP-160', '4', false], ['0060', '3', true]], array_map(fn ($l) => [$l['sku'], $l['qty'], $l['to_match'] ?? false], $sent->linesFor('to')));
        $this->assertTrue($sent->lines[1]['as_new']);
        $this->assertSame('Bonabéri', $sent->to_place['name']);
        $this->assertHeld('6', '600.00', $this->bed);
        $this->assertHeld('7', '140.00', $this->lamp);
        $this->assertSame([[6.0, 4.0], [4.0, 3.0]], array_map(fn ($l) => [$l['ordered'], $l['sent']], array_values($sent->sentLess())));

        // Matched on the spot: it goes under the code it has there, and is still what was ordered.
        $this->lamp->update(['price' => null]);
        $move = $this->ordered([['0060', 2], ['0040', 1]]);
        $this->refused('needs a selling price', fn () => $this->answer($move, [['qty' => 2, 'as_new' => true]]));
        $sent = $this->answer($move, [['qty' => 2, 'sku' => 'LB-9'], 1]);
        $this->assertSame(['LB-9', 'LP-160'], array_column($sent->linesFor('to'), 'sku'));
        $this->assertSame([], $sent->sentLess());
    }

    public function test_what_is_not_sent_is_refused_with_a_word_why(): void
    {
        $this->buy($this->bed, 10, 100);
        $move = $this->asked([['LP-160', 3]]);
        $this->refused('why', fn () => $this->here()->dispatch->refuse($move, '  '));
        $done = $this->here()->dispatch->refuse($move, 'None before Friday');
        $this->assertSame(['refused', 'None before Friday', ['asked', 'refused']], [$done->state, $done->note, array_column($done->history, 'state')]);
        $this->assertNotNull($done->closed_at);
        $this->assertHeld('10', '1000.00', $this->bed);
        $this->refused('It was refused meanwhile', fn () => $this->answer($move, [3]));
        $this->refused('It was refused meanwhile', fn () => $this->here()->dispatch->refuse($move, 'Again'));

        // Sent already: refusing comes too late, and so does a second answer.
        $move = $this->asked([['LP-160', 3]]);
        $this->answer($move, [3]);
        $this->refused('It was sent meanwhile', fn () => $this->here()->dispatch->refuse($move, 'None'));
        $this->refused('It was sent meanwhile', fn () => $this->answer($move, [3]));
    }

    public function test_an_answer_to_what_was_withdrawn_meanwhile_sends_nothing(): void
    {
        $this->buy($this->lamp, 10, 20);
        $move = $this->asked([['LB-9', 2]]); // the page is open here …
        $this->branchSays($move, 'cancelled')->assertOk(); // … and the branch does not want them any more
        $this->refused('It was cancelled meanwhile. Nothing was changed', fn () => $this->answer($move, [['qty' => 2, 'product' => $this->lamp]]));
        $this->refused('It was cancelled meanwhile', fn () => $this->here()->dispatch->refuse($move, 'None left'));
        $this->assertHeld('10', '200.00', $this->lamp);

        $this->buy($this->bed, 10, 100);
        $move = $this->ordered([['0040', 2]]);
        $this->post(route('body.business.order.withdraw', $move))->assertSessionHas('success');
        $this->refused('It was cancelled meanwhile', fn () => $this->answer($move, [2]));
    }
}
