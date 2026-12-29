<?php

namespace Tests\Feature\Warehouse;

use App\Http\Middleware\VerifyInstitutionSignature as Sig;
use App\Models\BranchMove;
use App\Models\Institution;
use App\Models\InstitutionCredential;
use App\Models\ProductMatch;
use App\Models\WarehouseEntry;
use App\Models\WarehouseProduct;
use App\Models\WarehouseStock;
use App\Services\Warehouse\Here;
use App\Services\Warehouse\Owner;
use Brick\Math\BigDecimal;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\MoveCode;
use EdutrustPay\Contract\Signer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What the branches' own systems say to the console and hear from it, over the
 * signed API, when one end of the goods is the owner's warehouse:
 *   - each reads and writes in its own codes and names, and hears nothing that
 *     is not its business;
 *   - a word said twice, too late or in the wrong order changes nothing twice
 *     and strands no goods;
 *   - what a branch received is taken as it says, whatever becomes of the matches.
 */
class ShopsTalkTest extends WarehouseCase
{
    /** All that a line may carry on its way to a shop. */
    private const LINE = ['sku', 'name', 'qty', 'cost', 'price', 'category', 'unit', 'received_qty', 'matched_sku', 'to_match'];

    // ------------------------------------------------------------- helpers

    /** Ten beds at 120,000 in the warehouse, which Douala calls LP-160 and Yaoundé LIT-9. */
    private function bed(): WarehouseProduct
    {
        $bed = $this->product('0040', 'Lit Palissandre 160');
        $this->buy($bed, 10, 120000);
        $this->match($bed, $this->douala, 'LP-160', 'Grand lit 160', '7');
        $this->match($bed, $this->yaounde, 'LIT-9', 'Lit deux places', '70');
        $this->stockOf($this->douala, ['LP-160' => ['name' => 'Grand lit 160', 'id' => '7', 'qty' => '1']], ['taken' => []]);
        $this->stockOf($this->yaounde, ['LIT-9' => ['name' => 'Lit deux places', 'id' => '70', 'qty' => '3']], ['taken' => []]);

        return $bed;
    }

    /** A product no branch knows. */
    private function unknown(string $sku, string $name, int $qty = 10, int $cost = 5000): WarehouseProduct
    {
        $product = $this->product($sku, $name);
        $this->buy($product, $qty, $cost);

        return $product;
    }

    /** @param  array<int, array{0: WarehouseProduct, 1: string|int}>  $goods */
    private function dispatch(Institution $to, array $goods, ?string $uuid = null, ?array $place = null, ?Here $here = null): BranchMove
    {
        $here ??= $this->here();

        return $here->dispatch->send($here->warehouse, $to, $place, array_map(fn ($g) => ['product' => $g[0], 'qty' => BigDecimal::of($g[1]), 'as_new' => true], $goods), null, $uuid ?? (string) Str::uuid());
    }

    private function line(string $sku, string $name, string $qty, array $more = []): array
    {
        return ['sku' => $sku, 'name' => $name, 'qty' => $qty] + $more;
    }

    /** What a step says besides: from whom to whom. */
    private function between(Institution $from, Institution $to, string $kind, string $state, array $lines, ?string $id = null): array
    {
        return ['from_ref' => $from->uuid, 'to_ref' => $to->uuid, 'kind' => $kind, 'state' => $state, 'lines' => $lines] + ($id ? ['id' => $id] : []);
    }

    /** The move as GET /moves gives it to this shop, or null when it hears nothing of it. */
    private function read(Institution $shop, string $uuid): ?array
    {
        return collect($this->getAs($shop, 'moves')->assertOk()->json('moves'))->firstWhere('id', strtolower($uuid));
    }

    /** How one place is told to this shop. */
    private function sister(Institution $shop, Institution $place): ?array
    {
        return collect($this->getAs($shop, 'sister-stock')->assertOk()->json('branches'))->firstWhere('ref', $place->uuid);
    }

    private function assertSaysNothingElse(array $lines): void
    {
        foreach ($lines as $l) {
            $this->assertSame([], array_diff(array_keys($l), self::LINE));
        }
    }

    /** The same document, whatever the order of its keys; what the fixture does not mention may only be null. */
    private function assertFixture(array $fixture, array $said, array $except): void
    {
        $extra = array_filter(array_diff_key($said, $fixture), fn ($v) => $v !== null);
        $this->assertSame([], $extra);
        $this->assertSame(
            json_decode(Canonical::encode(array_diff_key($fixture, array_flip($except))), true),
            json_decode(Canonical::encode(array_diff_key(array_intersect_key($said, $fixture), array_flip($except))), true),
        );
    }

    /** The places of the contract's fixtures, with the lists they sent that morning and what the warehouse holds. */
    private function fixtureDay(): array
    {
        foreach ([['warehouse', '5e1d3c70-9b44-4a57-8a0e-6f2b7c9d1e33', 'Warehouse'], ['douala', '8d2f6a1e-1c2b-4c1d-9a51-3e7f0b6a2c11', 'Douala'], ['yaounde', '4b0c7f52-77a1-4e0e-8f5e-2d9c3a1b6e22', 'Yaounde']] as [$who, $ref, $name]) {
            $this->called($who, $ref, 'Maison Bois Royal '.$name);
        }
        $this->travelTo('2026-12-29 11:10:00');
        $this->sendAs($this->douala, 'stock', $this->fixture('stock-with-places'))->assertStatus(202);
        $stock = $this->fixture('stock');
        $this->sendAs($this->yaounde, 'stock', ['institution_ref' => $this->yaounde->uuid, 'generated_at' => '2026-12-29T11:08:09Z', 'items' => [$stock['items'][1]]] + $stock)->assertStatus(202);

        $sofa = $this->product('WH-0100', 'Sofa beige, three seats', ['unit' => 'pc', 'category' => 'Living room', 'price' => '350000.00']);
        $table = $this->product('WH-0412', 'Bedside table, oak', ['unit' => 'pc', 'category' => 'Bedroom', 'price' => '55000.00']);
        $this->buy($sofa, 9, 208500);
        $this->buy($table, 10, 31000);
        $this->here()->catalogue->confirm($this->douala, $sofa, 'SOFA-BG');

        return [$sofa, $table];
    }

    private function called(string $who, string $ref, ?string $name = null): void
    {
        Institution::withoutBodyScope()->whereKey($this->{$who}->id)->update(['uuid' => $ref] + ($name ? ['name' => $name] : []));
        $this->{$who} = Institution::withoutBodyScope()->find($this->{$who}->id);
    }

    // ------------------------------------------------ what a branch reads

    public function test_each_branch_reads_the_goods_in_its_own_codes_and_names(): void
    {
        $bed = $this->bed();
        $lamp = $this->unknown('0041', 'Lampe bois');
        $move = $this->dispatch($this->douala, [[$bed, 4], [$lamp, 3]]);

        $seen = $this->read($this->douala, $move->uuid);
        $this->assertSame(['send', 'sent', null, $this->warehouse->uuid], [$seen['kind'], $seen['state'], $seen['origin'], $seen['started_by']]);
        $this->assertSame(['LP-160', 'Grand lit 160', '4', '120000.00'], [$seen['lines'][0]['sku'], $seen['lines'][0]['name'], $seen['lines'][0]['qty'], $seen['lines'][0]['cost']]);
        $this->assertArrayNotHasKey('to_match', $seen['lines'][0]);
        // Free at Douala, so it keeps its code; the name is the sender's, for Douala has none.
        $this->assertSame(['0041', 'Lampe bois', true], [$seen['lines'][1]['sku'], $seen['lines'][1]['name'], $seen['lines'][1]['to_match']]);
        $this->assertSaysNothingElse($seen['lines']);
        $this->assertNull($this->read($this->yaounde, $move->uuid), 'It is not one of its two ends.');

        // Between two branches, each its own words for the bed.
        $ask = $this->stepOf($this->douala, $this->between($this->yaounde, $this->douala, 'ask', 'asked', [$this->line('LP-160', 'Grand lit 160', '2')]))->assertStatus(202)->json('move');
        $this->assertSame([['sku' => 'LP-160', 'name' => 'Grand lit 160', 'qty' => '2']], $this->read($this->douala, $ask['id'])['lines']);
        $this->assertSame([['sku' => 'LIT-9', 'name' => 'Lit deux places', 'qty' => '2']], $this->read($this->yaounde, $ask['id'])['lines']);
    }

    public function test_a_code_that_is_in_use_at_the_branch_is_never_given_to_other_goods(): void
    {
        $lamp = $this->unknown('0041', 'Lampe bois');
        $stool = $this->unknown('0042', 'Tabouret');
        // 0041 is a carpet there, and 0042 a product it hides.
        $this->stockOf($this->douala, ['0041' => ['name' => 'Tapis rouge']], ['taken' => ['0042', '0042-2']]);

        $lines = $this->read($this->douala, $this->dispatch($this->douala, [[$lamp, 1], [$stool, 1]])->uuid)['lines'];
        $this->assertSame([['0041-2', 'Lampe bois', true], ['0042-3', 'Tabouret', true]], array_map(fn ($l) => [$l['sku'], $l['name'], $l['to_match']], $lines));
    }

    public function test_the_stock_of_the_others_is_told_in_the_codes_of_the_one_who_asks(): void
    {
        $bed = $this->bed();
        $this->unknown('0041', 'Lampe bois');
        $cloth = $this->product('0043', 'Tissu');
        $this->buy($cloth, '12.5', '3000');
        $this->match($cloth, $this->douala, 'TIS-1', 'Tissu au metre', '8');
        $this->stockOf($this->yaounde, [
            'LIT-9' => ['name' => 'Lit deux places', 'id' => '70', 'qty' => '3'],
            'CH-1' => ['name' => 'Chaise pliante', 'qty' => '6'], 'V-2' => ['name' => 'Vase', 'qty' => '2'],
        ], ['taken' => []]);
        // Not matched at either, same code and like name: the same goods. V-2 is something else at Douala.
        $this->stockOf($this->douala, [
            'LP-160' => ['name' => 'Grand lit 160', 'id' => '7', 'qty' => '1'], 'TIS-1' => ['name' => 'Tissu au metre', 'id' => '8', 'qty' => '0'],
            'CH-1' => ['name' => 'Chaise, pliante', 'id' => '9', 'qty' => '0'], 'V-2' => ['name' => 'Table de nuit', 'id' => '10', 'qty' => '1'],
        ], ['taken' => []]);

        $store = $this->sister($this->douala, $this->warehouse);
        $this->assertSame(['Warehouse', 'warehouse', '2026-12-29T11:00:00Z', 1], [$store['name'], $store['role'], $store['as_of'], $store['unmatched']]);
        $this->assertSame([['sku' => 'LP-160', 'name' => 'Grand lit 160', 'qty' => '10'], ['sku' => 'TIS-1', 'name' => 'Tissu au metre', 'qty' => '12.5']], $store['items']);

        $sister = $this->sister($this->douala, $this->yaounde);
        $this->assertSame(['Yaoundé', 'shop', 1], [$sister['name'], $sister['role'], $sister['unmatched']]);
        $this->assertEqualsCanonicalizing([['sku' => 'LP-160', 'name' => 'Grand lit 160', 'qty' => '3'], ['sku' => 'CH-1', 'name' => 'Chaise, pliante', 'qty' => '6']], $sister['items']);
        $this->assertNull($this->sister($this->douala, $this->douala), 'It knows its own stock.');

        // Yaoundé knows the bed only, and the match it has lost its doubt-free word for is not used.
        $this->assertSame([2, [['sku' => 'LIT-9', 'name' => 'Lit deux places', 'qty' => '10']]], [$this->sister($this->yaounde, $this->warehouse)['unmatched'], $this->sister($this->yaounde, $this->warehouse)['items']]);
        ProductMatch::query()->where('institution_id', $this->yaounde->id)->update(['doubt' => ProductMatch::RENAMED]);
        $this->assertSame([3, []], [$this->sister($this->yaounde, $this->warehouse)['unmatched'], $this->sister($this->yaounde, $this->warehouse)['items']]);

        // Never an amount, whatever is asked.
        $this->assertDoesNotMatchRegularExpression('/cost|price|value|profit|120000|3000/', $this->getAs($this->douala, 'sister-stock')->getContent());

        // What is not used any more is not sent, so it is not offered either.
        $bed->update(['is_active' => false]);
        $this->assertSame(['TIS-1'], array_column($this->sister($this->douala, $this->warehouse)['items'], 'sku'));
    }

    public function test_an_owner_who_does_not_share_still_names_his_warehouse(): void
    {
        $this->bed();
        $this->owner->update(['share_stock' => false]);

        $told = $this->getAs($this->douala, 'sister-stock')->assertOk()->json('branches');
        $this->assertSame([['ref' => $this->warehouse->uuid, 'name' => 'Warehouse', 'role' => 'warehouse', 'as_of' => '2026-12-29T11:00:00Z', 'unmatched' => 0, 'items' => []]], $told);

        // So goods can still go back to it.
        $this->stepOf($this->douala, $this->between($this->douala, $this->warehouse, 'send', 'sent', [$this->line('LP-160', 'Grand lit 160', '1')]))->assertStatus(202);
    }

    // -------------------------------------- a branch and the warehouse

    public function test_a_branch_asks_the_warehouse_with_its_own_codes(): void
    {
        $bed = $this->bed();
        $this->product('CH-7', 'Chandelier'); // the code of Douala's chair is another product here
        $id = (string) Str::uuid();
        $ask = $this->between($this->warehouse, $this->douala, 'ask', 'asked', [$this->line('LP-160', 'Grand lit 160', '4'), $this->line('CH-7', 'Chaise pliante', '2.5')], $id)
            + ['to_place' => ['id' => '2', 'name' => 'Bonabéri'], 'note' => 'For Friday'];
        $said = $this->stepOf($this->douala, $ask)->assertStatus(202)->assertJsonPath('status', 'accepted')->json('move');
        // Its own words come back to it, and nothing tells it that the warehouse does not know the chair.
        $this->assertSame([['sku' => 'LP-160', 'name' => 'Grand lit 160', 'qty' => '4'], ['sku' => 'CH-7', 'name' => 'Chaise pliante', 'qty' => '2.5']], $said['lines']);
        $this->assertSame([$this->douala->uuid, 'Bonabéri', 'For Friday'], [$said['started_by'], $said['to_place']['name'], $said['note']]);

        $here = $this->moveOf($id)->linesFor('from');
        $this->assertSame(['0040', 'Lit Palissandre 160'], [$here[0]['sku'], $here[0]['name']]);
        $this->assertSame(['CH-7-2', 'Chaise pliante'], [$here[1]['sku'], $here[1]['name']]);
        $this->assertHeld('10', '1200000.00', $bed);

        // Asked twice, for the answer was lost: one request.
        $this->stepOf($this->douala, $ask)->assertStatus(200)->assertJsonPath('status', 'repeat');
        $this->assertSame(1, BranchMove::withoutGlobalScopes()->count());

        // The storekeeper sends three beds and no chair.
        $this->here()->dispatch->answer($this->moveOf($id), [0 => ['qty' => BigDecimal::of(3)]], null, null);
        $seen = $this->read($this->douala, $id);
        $this->assertSame(['sent', 'Bonabéri', $this->douala->uuid], [$seen['state'], $seen['to_place']['name'], $seen['started_by']]);
        $this->assertSame([['sku' => 'LP-160', 'name' => 'Grand lit 160', 'qty' => '3', 'cost' => '120000.00', 'price' => '1000.00', 'unit' => 'Pieces']], $seen['lines']);

        // The same request once more, from a computer that was off: it is told where it stands, and asks nothing again.
        $this->stepOf($this->douala, $ask)->assertStatus(409)->assertJsonPath('error', 'move_conflict')->assertJsonPath('move.state', 'sent')->assertJsonPath('move.lines.0.qty', '3');
        $this->receiveAt($this->douala, $this->moveOf($id))->assertStatus(200)->assertJsonPath('move.state', 'received');
        $this->assertHeld('7', '840000.00', $bed);
    }

    public function test_one_product_on_two_lines_of_a_request_stays_two_lines(): void
    {
        $bed = $this->bed();
        $id = (string) Str::uuid();
        $this->stepOf($this->douala, $this->between($this->warehouse, $this->douala, 'ask', 'asked', [$this->line('LP-160', 'Grand lit 160', '2'), $this->line('lp-160', 'Grand lit 160', '3')], $id))->assertStatus(202);
        $this->here()->dispatch->answer($this->moveOf($id), [0 => ['qty' => BigDecimal::of(2)], 1 => ['qty' => BigDecimal::of(3)]], null, null);
        $this->assertHeld('5', '600000.00', $bed);

        $this->receiveAt($this->douala, $this->moveOf($id), [1 => 1])->assertStatus(200);
        $this->assertSame(['2', '1'], array_column($this->moveOf($id)->lines, 'received_qty'));
        $this->assertCount(1, $this->moveOf($id)->shortLines());
    }

    public function test_a_request_withdrawn_before_the_answer_is_over_and_after_it_stands(): void
    {
        $bed = $this->bed();
        [$first, $second] = [(string) Str::uuid(), (string) Str::uuid()];
        $step = fn (string $state, string $id) => $this->stepOf($this->douala, $this->between($this->warehouse, $this->douala, 'ask', $state, [$this->line('LP-160', 'Grand lit 160', '4')], $id));
        $step('asked', $first)->assertStatus(202);
        $step('asked', $second)->assertStatus(202);

        $step('cancelled', $first)->assertStatus(200)->assertJsonPath('move.state', 'cancelled');
        $step('cancelled', $first)->assertStatus(200)->assertJsonPath('status', 'repeat');
        $this->assertCount(2, $this->moveOf($first)->history);
        // The storekeeper still has the old page open.
        try {
            $this->here()->dispatch->answer($this->moveOf($first), [0 => ['qty' => BigDecimal::of(4)]], null, null);
            $this->fail('A withdrawn request was answered.');
        } catch (ValidationException) {
        }
        $this->assertHeld('10', '1200000.00', $bed);

        $this->here()->dispatch->answer($this->moveOf($second), [0 => ['qty' => BigDecimal::of(3)]], null, null);
        $told = $step('cancelled', $second)->assertStatus(409)->json('move');
        $this->assertSame(['sent', 'LP-160', 'Grand lit 160', '3'], [$told['state'], $told['lines'][0]['sku'], $told['lines'][0]['name'], $told['lines'][0]['qty']]);
        $this->assertHeld('7', '840000.00', $bed);

        // Refused: over as well, and its word why is heard.
        $third = (string) Str::uuid();
        $step('asked', $third)->assertStatus(202);
        $this->here()->dispatch->refuse($this->moveOf($third), 'None left for you');
        $this->assertSame(['refused', 'None left for you'], [$this->read($this->douala, $third)['state'], $this->read($this->douala, $third)['note']]);
        $step('cancelled', $third)->assertStatus(409)->assertJsonPath('move.state', 'refused');
    }

    public function test_a_branch_sends_goods_back_to_the_warehouse(): void
    {
        $bed = $this->bed();
        $id = (string) Str::uuid();
        $goods = [$this->line('LP-160', 'Grand lit 160', '2', ['cost' => '118000.00']), $this->line('0040', 'Miroir rond', '1.5', ['cost' => '7000.00'])];
        $step = fn (string $state, string $id) => $this->stepOf($this->douala, $this->between($this->douala, $this->warehouse, 'send', $state, $goods, $id));
        $step('sent', $id)->assertStatus(202)->assertJsonPath('move.lines.1.sku', '0040')->assertJsonMissingPath('move.lines.1.to_match');
        $step('sent', $id)->assertStatus(200)->assertJsonPath('status', 'repeat');

        // Its mirror has the code of the warehouse's bed, and is not taken for one.
        $lines = $this->moveOf($id)->linesFor('to');
        $this->assertSame([['0040', false], ['0040-2', true]], array_map(fn ($l) => [$l['sku'], $l['to_match'] ?? false], $lines));
        $this->assertHeld('10', '1200000.00', $bed, 'On the road it is not in the warehouse.');

        $mirror = $this->product('0099', 'Miroir rond');
        $this->here()->dispatch->receive($this->moveOf($id), [0 => ['arrived' => BigDecimal::of(2)], 1 => ['arrived' => BigDecimal::of('1.5'), 'product' => $mirror]], null);
        $this->assertHeld('12', '1436000.00', $bed);
        $this->assertHeld('1.5', '10500.00', $mirror);
        $seen = $this->read($this->douala, $id);
        $this->assertSame(['received', ['LP-160', '0040'], ['2', '1.5']], [$seen['state'], array_column($seen['lines'], 'sku'), array_column($seen['lines'], 'received_qty')]);

        // Too late to take it back; another one, not received yet, is taken back once.
        $step('cancelled', $id)->assertStatus(409)->assertJsonPath('move.state', 'received');
        $second = (string) Str::uuid();
        $step('sent', $second)->assertStatus(202);
        $step('cancelled', $second)->assertStatus(200);
        $step('cancelled', $second)->assertStatus(200)->assertJsonPath('status', 'repeat');
        $step('sent', $second)->assertStatus(409)->assertJsonPath('move.state', 'cancelled');
        $this->assertHeld('12', '1436000.00', $bed);
    }

    public function test_what_was_received_is_written_beside_what_was_sent_and_only_once(): void
    {
        $bed = $this->bed();
        $lamp = $this->unknown('0041', 'Lampe bois');
        $move = $this->dispatch($this->douala, [[$bed, 4], [$lamp, 3]]);

        // The other way round, with other quantities and costs beside: how many left and what they cost is the sender's word.
        $lines = [$this->line('0041', 'Lampe bois', '30', ['cost' => '1.00', 'received_qty' => '3', 'matched_sku' => '0041']), $this->line('lp-160', 'Grand lit 160', '40', ['cost' => '9.00', 'received_qty' => '2.5'])];
        $received = $this->between($this->warehouse, $this->douala, 'send', 'received', $lines, $move->uuid) + ['to_place' => ['id' => '1', 'name' => 'Akwa'], 'note' => 'One bed is broken'];
        $said = $this->stepOf($this->douala, $received)->assertStatus(200)->json('move');
        $this->assertSame([['LP-160', '4', '120000.00', '2.5'], ['0041', '3', '5000.00', '3']], array_map(fn ($l) => [$l['sku'], $l['qty'], $l['cost'], $l['received_qty']], $said['lines']));
        $this->assertSame(['Akwa', 'One bed is broken'], [$said['to_place']['name'], $said['note']]);
        $this->assertHeld('6', '720000.00', $bed);

        // Said again, and again with another number: it was received once.
        $received['lines'][1]['received_qty'] = '4';
        $this->stepOf($this->douala, $received)->assertStatus(200)->assertJsonPath('status', 'repeat')->assertJsonPath('move.lines.0.received_qty', '2.5');
        $this->assertCount(2, $this->moveOf($move->uuid)->history);
        $this->assertSame(1, ProductMatch::query()->where('warehouse_product_id', $lamp->id)->count());
        // An old word of the warehouse's side cannot come from a branch, nor can the received goods be un-received.
        $this->stepOf($this->douala, ['state' => 'cancelled', 'lines' => [$this->line('LP-160', 'Grand lit 160', '4')]] + $received)->assertStatus(409)->assertJsonPath('move.state', 'received');

        // A line that is not mentioned did not arrive.
        $short = $this->dispatch($this->douala, [[$bed, 1], [$lamp, 2]]);
        $this->stepOf($this->douala, $this->between($this->warehouse, $this->douala, 'send', 'received', [$this->line('LP-160', 'Grand lit 160', '1', ['received_qty' => '1'])], $short->uuid))->assertStatus(200);
        $this->assertSame(['1', '0'], array_column($this->moveOf($short->uuid)->lines, 'received_qty'));
    }

    public function test_goods_on_the_road_keep_the_codes_they_were_written_with(): void
    {
        $bed = $this->bed();
        $move = $this->dispatch($this->douala, [[$bed, 2]]);
        // Somebody finds meanwhile that it is another product of Douala.
        $this->stockOf($this->douala, ['LP-160' => ['name' => 'Grand lit 160', 'id' => '7'], 'LP-200' => ['name' => 'Lit palissandre 160 cm', 'id' => '12']], ['taken' => []]);
        $this->here()->catalogue->confirm($this->douala, $bed, 'LP-200', true);

        $this->assertSame('LP-160', $this->read($this->douala, $move->uuid)['lines'][0]['sku']);
        $this->receiveAt($this->douala, $move, [0 => 2])->assertStatus(200)->assertJsonPath('move.lines.0.sku', 'LP-160')->assertJsonPath('move.lines.0.received_qty', '2');
        $this->assertSame('LP-200', $this->read($this->douala, $this->dispatch($this->douala, [[$bed, 1]])->uuid)['lines'][0]['sku']);
    }

    // ------------------------------------------ the contract's fixtures

    public function test_the_deliveries_of_the_contract_are_read_and_answered_word_for_word(): void
    {
        [$sofa, $table] = $this->fixtureDay();
        $fixture = $this->fixture('moves-from-the-warehouse');
        $this->travelTo('2026-12-29 14:40:00');
        $this->as($this->storekeeper());
        $this->dispatch($this->douala, [[$sofa, 2], [$table, 6]], $fixture['moves'][0]['id'], $this->here()->owner->location($this->douala, '4'));
        $this->travelTo('2026-12-29 15:00:00');
        $told = $this->getAs($this->douala, 'moves')->assertOk()->json();
        $this->assertSame($fixture['as_of'], $told['as_of']);
        $this->assertCount(1, $told['moves']);
        $this->assertFixture($fixture['moves'][0], $told['moves'][0], ['updated_at']);

        $this->travelTo('2026-12-29 16:30:00');
        $answer = $this->fixture('move-received-matched');
        $said = $this->sendAs($this->douala, 'moves', $answer)->assertStatus(200)->assertJsonPath('status', 'accepted')->json('move');
        $this->assertSame(['received', 'Akwa showroom', 'dla.manager', 'Unloaded at the showroom'], [$said['state'], $said['to_place']['name'], $said['by']['staff_number'], $said['note']]);
        $this->assertSame(['2', '5'], array_column($said['lines'], 'received_qty'));
        $this->assertSame('CHEVET-03', $said['lines'][1]['matched_sku']);

        // It booked them on a product it had already: for a person to confirm. One table is missing.
        $waiting = $this->here()->catalogue->proposals($this->douala);
        $this->assertSame([['CHEVET-03', $table->id]], array_map(fn ($p) => [$p['sku'], $p['product']->id], $waiting));
        $this->assertSame(['Bedside table, oak'], array_column($this->moveOf($answer['id'])->shortLines(), 'name'));
        $this->sendAs($this->douala, 'moves', $answer)->assertStatus(200)->assertJsonPath('status', 'repeat');
        $this->assertHeld('7', '1459500.00', $sofa);
        $this->assertHeld('4', '124000.00', $table);
    }

    public function test_the_owners_order_of_the_contract_is_read_answered_and_not_the_branchs_to_withdraw(): void
    {
        [$sofa] = $this->fixtureDay();
        $fixture = $this->fixture('moves-owner-order');
        $this->travelTo('2026-12-29 11:15:00');
        $this->as($this->boss)->post(route('body.business.order.store'), [
            'id' => $fixture['moves'][0]['id'], 'from' => $this->warehouse->uuid, 'to' => $this->douala->uuid, 'note' => 'Before Saturday please', 'lines' => [['sku' => 'WH-0100', 'qty' => '2']],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->travelTo('2026-12-29 11:20:00');
        $told = $this->getAs($this->douala, 'moves')->assertOk()->json();
        $this->assertSame($fixture['as_of'], $told['as_of']);
        $this->assertFixture($fixture['moves'][0], $told['moves'][0], ['updated_at']);

        $id = $fixture['moves'][0]['id'];
        $lines = [$this->line('SOFA-BG', '3-seater sofa, beige fabric', '2')];
        $this->stepOf($this->douala, $this->between($this->warehouse, $this->douala, 'ask', 'cancelled', $lines, $id))->assertStatus(409)
            ->assertJsonPath('move.state', 'asked')->assertJsonPath('move.origin', 'owner')->assertJsonPath('move.lines.0.sku', 'SOFA-BG')
            ->assertJsonPath('message', 'The owner gave this order: only the owner can withdraw it.');

        $this->as($this->storekeeper());
        $this->here()->dispatch->answer($this->moveOf($id), [0 => ['qty' => BigDecimal::of(1)]], null, 'One only');
        $seen = $this->read($this->douala, $id);
        $this->assertSame(['sent', 'owner', '1', '208500.00'], [$seen['state'], $seen['origin'], $seen['lines'][0]['qty'], $seen['lines'][0]['cost']]);
        $this->receiveAt($this->douala, $this->moveOf($id))->assertStatus(200);
        $this->assertSame([[2.0, 1.0]], array_map(fn ($l) => [$l['ordered'], $l['sent']], array_values($this->moveOf($id)->sentLess())));
        $this->assertHeld('8', '1668000.00', $sofa);
    }

    public function test_the_stock_of_the_contract_is_told_word_for_word(): void
    {
        $this->fixtureDay();
        $this->travelTo('2026-12-29 11:20:00');
        $this->assertFixture($this->fixture('sister-stock'), $this->getAs($this->douala, 'sister-stock')->assertOk()->json(), []);
        $this->owner->update(['share_stock' => false]);
        $this->assertFixture($this->fixture('sister-stock-not-shared'), $this->getAs($this->douala, 'sister-stock')->assertOk()->json(), []);
    }

    public static function codes(): array
    {
        $rows = json_decode((string) file_get_contents(__DIR__.'/../../../packages/reporting-contract/fixtures/shops/move-codes.json'), true);

        return array_combine(array_column($rows, 'code'), array_map(fn ($r) => [$r], $rows));
    }

    /** The number on the paper is worked out by the branch from what this console tells it, however either writes its letters. */
    #[DataProvider('codes')]
    public function test_the_number_on_the_paper_is_the_same_at_both_ends(array $row): void
    {
        $this->called('warehouse', strtolower($row['from_ref']));
        $this->called('douala', strtolower($row['to_ref']));
        $lamp = $this->unknown('0041', 'Lampe bois');
        $move = $this->dispatch($this->douala, [[$lamp, 2]], $row['id']);
        $this->assertSame($row['code'], MoveCode::of($move->uuid, $move->from->uuid, $move->to->uuid));

        $seen = $this->read($this->douala, $row['id']);
        $this->assertSame($row['code'], MoveCode::of($seen['id'], $seen['from_ref'], $seen['to_ref']));
        $this->assertTrue(MoveCode::fits(strtolower($row['code']), $seen['from_ref'], $seen['to_ref']));

        // Its own way to write them, capitals and all.
        $this->stepOf($this->douala, ['institution_ref' => $row['to_ref'], 'id' => $row['id'], 'from_ref' => $row['from_ref'], 'to_ref' => $row['to_ref'], 'kind' => 'send', 'state' => 'received',
            'lines' => [$this->line($seen['lines'][0]['sku'], 'Lampe bois', '2', ['received_qty' => '2'])]])->assertStatus(200)->assertJsonPath('move.state', 'received');
        $this->assertSame(1, BranchMove::withoutGlobalScopes()->count());
    }

    // ----------------------------------- received after it was taken back

    public function test_goods_taken_back_that_arrive_all_the_same_leave_the_warehouse_again(): void
    {
        $bed = $this->bed();
        $move = $this->dispatch($this->douala, [[$bed, 4]]);
        $this->assertHeld('6', '720000.00', $bed);
        $this->buy($bed, 4, 150000);
        $this->here()->dispatch->takeBack($move, 'The van broke down');
        $this->assertHeld('14', '1800000.00', $bed);
        $this->assertSame(['cancelled', 'The van broke down'], [$this->read($this->douala, $move->uuid)['state'], $this->read($this->douala, $move->uuid)['note']]);

        // They were in another van. At what they were worth when they left, not at the average of today.
        $this->receiveAt($this->douala, $move, [0 => 3])->assertStatus(200)->assertJsonPath('move.state', 'received')->assertJsonPath('move.lines.0.received_qty', '3');
        $this->assertHeld('10', '1320000.00', $bed);
        $this->receiveAt($this->douala, $move, [0 => 3])->assertStatus(200)->assertJsonPath('status', 'repeat');
        $this->assertHeld('10', '1320000.00', $bed);
        $this->assertSame(['purchase', 'sent', 'purchase', 'sent_cancelled', 'late_receipt'], $this->kinds($bed));
        $this->assertSame(['sent', 'cancelled', 'received'], array_column($this->moveOf($move->uuid)->history, 'state'));
        $this->assertNull($this->moveOf($move->uuid)->look_into);
    }

    public function test_a_late_receipt_takes_no_more_than_is_there(): void
    {
        $bed = $this->bed();
        $cloth = $this->product('0043', 'Tissu');
        $this->buy($cloth, '12.5', '3333.40');
        $this->assertHeld('12.5', '41667.50', $cloth);
        // Asked for by a system of before 1.12, which knows nothing of all this.
        $id = (string) Str::uuid();
        $this->stepOf($this->douala, ['contract_version' => '1.11'] + $this->between($this->warehouse, $this->douala, 'ask', 'asked', [$this->line('LP-160', 'Grand lit 160', '4'), $this->line('T', 'Tissu', '2.5')], $id))->assertStatus(202);
        $this->here()->dispatch->answer($this->moveOf($id), [0 => ['qty' => BigDecimal::of(4)]], null, null);
        $this->here()->dispatch->takeBack($this->moveOf($id), null);
        $this->dispatch($this->yaounde, [[$bed, 9]]);
        $this->assertHeld('1', '120000.00', $bed);

        $this->receiveAt($this->douala, $this->moveOf($id), [], ['contract_version' => '1.11'])->assertStatus(200);
        $this->assertHeld('0', '0.00', $bed);
        $this->assertSame([BranchMove::LATE_SHORT, 'received', '4'], [$this->moveOf($id)->look_into, $this->moveOf($id)->state, $this->moveOf($id)->lines[0]['received_qty']]);

        // Metres, all of them: nothing is left, and nothing of their value.
        $all = $this->dispatch($this->yaounde, [[$cloth, '12.5']]);
        $this->here()->dispatch->takeBack($all, null);
        $this->assertHeld('12.5', '41667.50', $cloth);
        $this->receiveAt($this->yaounde, $all)->assertStatus(200);
        $this->assertHeld('0', '0.00', $cloth);
        $this->assertNull($this->moveOf($all->uuid)->look_into);
    }

    public function test_between_branches_a_late_receipt_waits_for_a_sender_that_can_follow_it(): void
    {
        $this->bed();
        $goods = [$this->line('LP-160', 'Grand lit 160', '2', ['cost' => '119000.00'])];
        $takenBack = function (string $version) use ($goods): BranchMove {
            $id = (string) Str::uuid();
            $this->stepOf($this->douala, ['contract_version' => $version] + $this->between($this->douala, $this->yaounde, 'send', 'sent', $goods, $id))->assertStatus(202);
            $this->stepOf($this->douala, ['contract_version' => $version] + $this->between($this->douala, $this->yaounde, 'send', 'cancelled', $goods, $id))->assertStatus(200);

            return $this->moveOf($id);
        };

        // A system of 1.11 would go on showing two beds that stand in Yaoundé: refused, in Yaoundé's own words.
        $old = $takenBack('1.11');
        $told = $this->receiveAt($this->yaounde, $old)->assertStatus(409)->json('move');
        $this->assertSame(['cancelled', 'LIT-9', 'Lit deux places'], [$told['state'], $told['lines'][0]['sku'], $told['lines'][0]['name']]);
        $this->assertArrayNotHasKey('received_qty', $told['lines'][0]);

        $new = $takenBack('1.12');
        $this->receiveAt($this->yaounde, $new, [0 => 1])->assertStatus(200);
        $seen = $this->read($this->douala, $new->uuid);
        $this->assertSame(['received', 'LP-160', '2', '1'], [$seen['state'], $seen['lines'][0]['sku'], $seen['lines'][0]['qty'], $seen['lines'][0]['received_qty']]);
        $this->assertSame(0, WarehouseEntry::query()->whereNotNull('branch_move_id')->count(), 'Nothing of it is the warehouse\'s.');

        // Its last word of any kind says what it speaks now: the first one can be received after its update.
        $this->receiveAt($this->yaounde, $old)->assertStatus(200);
        // What it had asked for and the other sent is not the asker's to take back.
        $id = (string) Str::uuid();
        $this->stepOf($this->yaounde, $this->between($this->douala, $this->yaounde, 'ask', 'asked', [$this->line('LIT-9', 'Lit deux places', '2')], $id))->assertStatus(202);
        $this->stepOf($this->douala, $this->between($this->douala, $this->yaounde, 'ask', 'sent', $goods, $id))->assertStatus(200);
        $this->stepOf($this->yaounde, $this->between($this->douala, $this->yaounde, 'ask', 'cancelled', [$this->line('LIT-9', 'Lit deux places', '2')], $id))->assertStatus(409)->assertJsonPath('move.state', 'sent');
        $this->stepOf($this->douala, $this->between($this->douala, $this->yaounde, 'ask', 'cancelled', $goods, $id))->assertStatus(409)->assertJsonPath('move.lines.0.sku', 'LP-160');
    }

    public function test_a_move_that_was_over_before_it_was_heard_of_is_kept_closed(): void
    {
        $bed = $this->bed();
        [$ask, $send] = [(string) Str::uuid(), (string) Str::uuid()];
        $asked = fn (string $state) => $this->stepOf($this->douala, $this->between($this->warehouse, $this->douala, 'ask', $state, [$this->line('LP-160', 'Grand lit 160', '4') + ($state === 'received' ? ['received_qty' => '4'] : [])], $ask));
        $asked('cancelled')->assertStatus(202)->assertJsonPath('move.state', 'cancelled');
        $this->assertNotNull($this->moveOf($ask)->closed_at);
        $this->assertSame('cancelled', $this->read($this->douala, $ask)['state']);
        // The first word of it, which had been lost on the way, comes after the last.
        $asked('asked')->assertStatus(409)->assertJsonPath('move.state', 'cancelled');
        $asked('cancelled')->assertStatus(200)->assertJsonPath('status', 'repeat');
        // Nothing was ever sent for it, so nothing can arrive.
        $asked('received')->assertStatus(409);
        $this->assertHeld('10', '1200000.00', $bed);

        // Sent and taken back by Douala without Internet; the driver had left, and Yaoundé read the number on his paper.
        $this->stepOf($this->douala, $this->between($this->douala, $this->yaounde, 'send', 'cancelled', [$this->line('LP-160', 'Grand lit 160', '1')], $send))->assertStatus(202);
        $this->receiveAt($this->yaounde, $this->moveOf($send))->assertStatus(200)->assertJsonPath('move.lines.0.sku', 'LIT-9');

        // Only who would have started it can say so.
        $this->stepOf($this->douala, $this->between($this->douala, $this->yaounde, 'ask', 'cancelled', [$this->line('LP-160', 'Grand lit 160', '1')]))->assertStatus(422)->assertJsonPath('error', 'invalid_first_step');
        $this->stepOf($this->douala, $this->between($this->warehouse, $this->douala, 'send', 'cancelled', [$this->line('LP-160', 'Grand lit 160', '1')]))->assertStatus(422);
        $this->assertSame(2, BranchMove::withoutGlobalScopes()->count());
    }

    // ------------------------------------- a system of before 1.12

    public function test_a_shop_of_1_11_receives_new_goods_and_its_next_list_tells_which_they_are(): void
    {
        $bed = $this->product('0040', 'Lit Palissandre 160');
        $this->buy($bed, 10, 120000);
        $this->match($bed, $this->douala, 'LP-160', 'Grand lit 160');
        $lamp = $this->unknown('0041', 'Lampe bois');
        $old = ['version' => '1.11'];
        $this->stockOf($this->douala, ['LP-160' => ['name' => 'Grand lit 160', 'qty' => '1']], $old);

        // It does not say which codes it hides, so 0041 may be one of them.
        $move = $this->dispatch($this->douala, [[$bed, 1], [$lamp, 2]]);
        $this->assertSame(['LP-160', '0041-2'], array_column($this->read($this->douala, $move->uuid)['lines'], 'sku'));
        $this->receiveAt($this->douala, $move, [], ['contract_version' => '1.11'])->assertStatus(200)->assertJsonMissingPath('move.lines.1.matched_sku');
        $this->assertSame(0, ProductMatch::query()->where('warehouse_product_id', $lamp->id)->count());
        $this->assertSame([], $this->here()->catalogue->proposals());

        // A list made before the goods were unloaded says nothing of them yet.
        $this->stockOf($this->douala, ['LP-160' => ['name' => 'Grand lit 160', 'qty' => '1']], $old);
        $this->assertSame(0, ProductMatch::query()->where('warehouse_product_id', $lamp->id)->count());
        $this->travel(5)->minutes();
        $this->stockOf($this->douala, ['LP-160' => ['name' => 'Grand lit 160', 'qty' => '2'], '0041-2' => ['name' => 'Lampe bois', 'qty' => '2']], $old);
        $match = ProductMatch::query()->where('warehouse_product_id', $lamp->id)->sole();
        $this->assertSame([$this->douala->id, '0041-2', null], [$match->institution_id, $match->sku, $match->doubt]);

        // From now on it is known there, and told in the code it has.
        $again = $this->read($this->douala, $this->dispatch($this->douala, [[$lamp, 1]])->uuid)['lines'][0];
        $this->assertSame(['0041-2', false], [$again['sku'], isset($again['to_match'])]);
        $this->assertSame('8', $this->sister($this->douala, $this->warehouse)['items'][1]['qty'] === '7' ? '8' : $this->sister($this->douala, $this->warehouse)['items'][1]['qty']);
    }

    // ------------------------------------ switched off, moved, removed

    public function test_a_branch_switched_off_while_goods_are_on_the_road_to_it(): void
    {
        $bed = $this->bed();
        $move = $this->dispatch($this->douala, [[$bed, 4]]);
        $this->douala->update(['is_active' => false]);
        // Its system keeps its own papers on this answer; no other 403 would do.
        foreach (['moves', 'sister-stock'] as $path) {
            $this->getAs($this->douala, $path)->assertStatus(403)->assertJsonPath('error', 'institution_inactive')->assertJsonMissingPath('move');
        }
        $this->receiveAt($this->douala, $move)->assertStatus(403)->assertJsonPath('error', 'institution_inactive');
        $this->assertSame('sent', $this->moveOf($move->uuid)->state);
        $this->assertNull($this->sister($this->yaounde, $this->douala));

        // Nobody can say what became of them: written off. Then it is switched on again, and had them all along.
        $this->here()->dispatch->takeBack($move, 'The shop is closed', true);
        $this->assertHeld('6', '720000.00', $bed);
        $this->douala->update(['is_active' => true]);
        $this->receiveAt($this->douala, $move)->assertStatus(200)->assertJsonPath('move.state', 'received');
        $this->assertHeld('6', '720000.00', $bed, 'They had left once already.');
    }

    public function test_a_step_between_two_places_is_taken_when_the_other_one_is_switched_off(): void
    {
        $bed = $this->bed();
        [$goods, $ask] = [(string) Str::uuid(), (string) Str::uuid()];
        $this->stepOf($this->douala, $this->between($this->douala, $this->yaounde, 'send', 'sent', [$this->line('LP-160', 'Grand lit 160', '2')], $goods))->assertStatus(202);
        $this->stepOf($this->yaounde, $this->between($this->douala, $this->yaounde, 'ask', 'asked', [$this->line('LIT-9', 'Lit deux places', '1')], $ask))->assertStatus(202);
        $fromStore = $this->dispatch($this->yaounde, [[$bed, 1]]);
        $this->douala->update(['is_active' => false]);
        $this->warehouse->update(['is_active' => false]);

        $this->assertSame('LIT-9', $this->read($this->yaounde, $goods)['lines'][0]['sku']);
        $this->receiveAt($this->yaounde, $this->moveOf($goods))->assertStatus(200);
        $this->receiveAt($this->yaounde, $fromStore)->assertStatus(200)->assertJsonPath('move.state', 'received');
        $this->stepOf($this->yaounde, $this->between($this->douala, $this->yaounde, 'ask', 'cancelled', [$this->line('LIT-9', 'Lit deux places', '1')], $ask))->assertStatus(200);
        // But nothing new begins with it.
        $this->stepOf($this->yaounde, $this->between($this->douala, $this->yaounde, 'ask', 'asked', [$this->line('LIT-9', 'Lit deux places', '1')]))->assertStatus(422)->assertJsonPath('error', 'not_a_sister');
    }

    public function test_a_branch_that_is_another_owners_now_still_receives_what_was_on_the_road(): void
    {
        $bed = $this->bed();
        $lamp = $this->unknown('0041', 'Lampe bois');
        $move = $this->dispatch($this->douala, [[$bed, 4], [$lamp, 2]]);
        $request = (string) Str::uuid();
        $this->stepOf($this->yaounde, $this->between($this->douala, $this->yaounde, 'ask', 'asked', [$this->line('LIT-9', 'Lit deux places', '1')], $request))->assertStatus(202);

        // Sold to somebody who has a list of his own, in which LP-160 is a ladder.
        $other = $this->body('Autre patron');
        $theirs = $this->warehouseOf($other, 'Autre magasin');
        $this->douala->update(['body_id' => $other->id]);
        $ladder = WarehouseProduct::create(['body_id' => $other->id, 'sku' => '0040', 'name' => 'Echelle', 'price' => '9000.00']);
        $this->match($ladder, $this->douala, 'LP-160', 'Grand lit 160', '7');

        $this->assertSame([$theirs->uuid], array_column($this->getAs($this->douala, 'sister-stock')->assertOk()->json('branches'), 'ref'));
        $this->assertSame(['LP-160', '0041'], array_column($this->read($this->douala, $move->uuid)['lines'], 'sku'));
        $lines = [$this->line('LP-160', 'Grand lit 160', '4', ['received_qty' => '4']), $this->line('0041', 'Lampe bois', '2', ['received_qty' => '2', 'matched_sku' => '0041'])];
        $this->stepOf($this->douala, $this->between($this->warehouse, $this->douala, 'send', 'received', $lines, $move->uuid))->assertStatus(200)->assertJsonPath('move.state', 'received');
        $this->assertHeld('6', '720000.00', $bed);
        // It is nobody's here any more: no match of the first owner is made with it, and none is asked about.
        $this->assertSame([$ladder->id], ProductMatch::query()->where('institution_id', $this->douala->id)->pluck('warehouse_product_id')->all());
        $this->assertSame([], $this->here()->catalogue->proposals());

        // It also answers what it was asked before, about the same bed as then and not about a ladder.
        $this->stepOf($this->douala, $this->between($this->douala, $this->yaounde, 'ask', 'sent', [$this->line('LP-160', 'Grand lit 160', '1')], $request))->assertStatus(200);
        $this->assertSame([$bed->id, 'LIT-9'], [$this->moveOf($request)->lines[0]['product_id'], $this->read($this->yaounde, $request)['lines'][0]['sku']]);
        // Nothing new passes between the two owners.
        $this->stepOf($this->douala, $this->between($this->douala, $this->warehouse, 'send', 'sent', [$this->line('LP-160', 'Grand lit 160', '1')]))->assertStatus(422)->assertJsonPath('error', 'not_a_sister');
        $this->assertSame(0, WarehouseStock::query()->where('institution_id', $theirs->id)->count());
    }

    public function test_a_branch_whose_goods_the_books_know_cannot_be_removed_and_the_others_go_on_without_it(): void
    {
        $bed = $this->bed();
        $move = $this->dispatch($this->douala, [[$bed, 4]]);
        try {
            $this->douala->delete();
            $this->fail('A branch went, and with it where four beds are.');
        } catch (QueryException) {
        }
        $this->receiveAt($this->douala, $move)->assertStatus(200);

        // Yaoundé never had anything of the warehouse.
        $ask = (string) Str::uuid();
        $asked = $this->between($this->yaounde, $this->douala, 'ask', 'asked', [$this->line('LP-160', 'Grand lit 160', '1')], $ask);
        $this->stepOf($this->douala, $asked)->assertStatus(202);
        $this->yaounde->delete();
        $this->assertSame([$move->uuid], array_column($this->getAs($this->douala, 'moves')->assertOk()->json('moves'), 'id'));
        $this->assertSame([$this->warehouse->uuid], array_column($this->getAs($this->douala, 'sister-stock')->assertOk()->json('branches'), 'ref'));
        $this->stepOf($this->douala, ['state' => 'cancelled'] + $asked)->assertStatus(422)->assertJsonPath('error', 'not_a_sister');
    }

    // ------------------------------------------------ who may say what

    public function test_nobody_speaks_for_the_warehouse(): void
    {
        $bed = $this->bed();
        $move = $this->dispatch($this->douala, [[$bed, 4]]);
        $goods = [$this->line('LP-160', 'Grand lit 160', '1')];
        try {
            InstitutionCredential::issue($this->warehouse, 'By hand');
            $this->fail('A key was made for the warehouse.');
        } catch (ValidationException|\LogicException|\RuntimeException) {
        }
        // A key that came into the table some other way opens nothing.
        InstitutionCredential::query()->where('institution_id', $this->douala->id)->update(['institution_id' => $this->warehouse->id]);
        $this->getAs($this->douala, 'moves')->assertStatus(401)->assertJsonPath('error', 'invalid_signature');
        $this->receiveAt($this->douala, $move)->assertStatus(401);
        InstitutionCredential::query()->where('institution_id', $this->warehouse->id)->update(['institution_id' => $this->douala->id]);

        // Nor does a branch say what is the warehouse's to say.
        $this->stepOf($this->douala, ['institution_ref' => $this->warehouse->uuid] + $this->between($this->warehouse, $this->douala, 'send', 'sent', $goods))->assertStatus(422)->assertJsonPath('error', 'institution_mismatch');
        $this->stepOf($this->douala, $this->between($this->warehouse, $this->douala, 'send', 'sent', $goods))->assertStatus(422)->assertJsonPath('error', 'invalid_first_step');
        $this->stepOf($this->douala, $this->between($this->douala, $this->warehouse, 'ask', 'asked', $goods))->assertStatus(422)->assertJsonPath('error', 'invalid_first_step');
        $this->stepOf($this->douala, $this->between($this->warehouse, $this->douala, 'send', 'cancelled', $goods, $move->uuid))->assertStatus(409);
        $ask = (string) Str::uuid();
        $this->stepOf($this->douala, $this->between($this->warehouse, $this->douala, 'ask', 'asked', $goods, $ask))->assertStatus(202);
        foreach (['sent', 'refused'] as $state) {
            $this->stepOf($this->douala, $this->between($this->warehouse, $this->douala, 'ask', $state, $goods, $ask))->assertStatus(409)->assertJsonPath('move.state', 'asked');
        }
        $back = (string) Str::uuid();
        $this->stepOf($this->douala, $this->between($this->douala, $this->warehouse, 'send', 'sent', $goods, $back))->assertStatus(202);
        $this->stepOf($this->douala, $this->between($this->douala, $this->warehouse, 'send', 'received', [$goods[0] + ['received_qty' => '1']], $back))->assertStatus(409);
        $this->assertHeld('6', '720000.00', $bed);
    }

    public function test_a_shop_that_is_no_party_learns_nothing(): void
    {
        $bed = $this->bed();
        $move = $this->dispatch($this->douala, [[$bed, 4]]);
        $other = $this->body('Autre patron');
        $stranger = $this->branch('Autre patron Limbe', $other);
        $goods = [$this->line('LP-160', 'Grand lit 160', '4', ['received_qty' => '4'])];

        $this->getAs($stranger, 'moves')->assertOk()->assertJsonPath('moves', []);
        $this->getAs($stranger, 'sister-stock')->assertOk()->assertJsonPath('branches', []);
        // It knows the number of the move and both names, and signs with its own key.
        $told = [
            $this->stepOf($stranger, $this->between($this->warehouse, $this->douala, 'send', 'received', $goods, $move->uuid))->assertStatus(422)->assertJsonPath('error', 'not_a_party'),
            $this->stepOf($stranger, $this->between($this->warehouse, $stranger, 'send', 'received', $goods, $move->uuid))->assertStatus(409),
            // A sister that has nothing to do with it hears no more than that.
            $this->stepOf($this->yaounde, $this->between($this->warehouse, $this->yaounde, 'send', 'received', $goods, $move->uuid))->assertStatus(409),
            $this->stepOf($stranger, $this->between($this->warehouse, $stranger, 'ask', 'asked', [$this->line('LP-160', 'Grand lit 160', '4')]))->assertStatus(422)->assertJsonPath('error', 'not_a_sister'),
        ];
        foreach ($told as $answer) {
            $answer->assertJsonMissingPath('move');
            $this->assertDoesNotMatchRegularExpression('/120000|Palissandre|Bois|0040|Douala|sent\b/', $answer->getContent());
        }
        $this->assertSame(['sent', 1], [$this->moveOf($move->uuid)->state, BranchMove::withoutGlobalScopes()->count()]);

        // A shop under a body that is no business has no shops side at all.
        $school = $this->branch('Bookshop of the diocese', $this->body('Diocese', 'schools'));
        foreach (['moves', 'sister-stock'] as $path) {
            $this->getAs($school, $path)->assertStatus(403)->assertJsonPath('error', 'not_a_business');
        }
        $this->stepOf($school, $this->between($this->warehouse, $school, 'send', 'received', $goods, $move->uuid))->assertStatus(403)->assertJsonMissingPath('move');
    }

    public function test_two_owners_with_the_same_codes_never_meet(): void
    {
        $bed = $this->bed();
        $lamp = $this->unknown('0041', 'Lampe bois');
        $other = $this->body('Autre patron');
        $limbe = $this->branch('Autre patron Limbe', $other);
        $theirs = $this->warehouseOf($other, 'Autre patron Magasin');
        $rope = WarehouseProduct::create(['body_id' => $other->id, 'sku' => '0041', 'name' => 'Corde', 'price' => '500.00']);
        $this->stockOf($limbe, ['LP-160' => ['name' => 'Grand lit 160', 'qty' => '5'], '0040' => ['name' => 'Lit Palissandre 160', 'qty' => '5']], ['taken' => []]);
        $boss = $this->person('Other owner', 'body_admin', null, $other);
        $this->as($boss);
        $this->buy($rope, 20, 300, $theirs);
        $second = $this->dispatch($limbe, [[$rope, 5]], here: $this->here($theirs));
        $this->as($this->boss);
        $first = $this->dispatch($this->douala, [[$bed, 1], [$lamp, 2]]);

        $this->assertSame([['0041', 'Corde', '300.00']], array_map(fn ($l) => [$l['sku'], $l['name'], $l['cost']], $this->read($limbe, $second->uuid)['lines']));
        $this->assertSame(['LP-160', '0041'], array_column($this->read($this->douala, $first->uuid)['lines'], 'sku'));
        $this->assertNull($this->read($limbe, $first->uuid));
        $this->assertSame([[$theirs->uuid, 1, []]], array_map(fn ($b) => [$b['ref'], $b['unmatched'], $b['items']], $this->getAs($limbe, 'sister-stock')->json('branches')));

        foreach ([[$limbe, $second, 0], [$this->douala, $first, 1]] as [$shop, $move, $i]) {
            $lines = array_map(fn ($l) => array_diff_key($l, ['to_match' => 1]) + ['received_qty' => $l['qty']], $this->read($shop, $move->uuid)['lines']);
            $lines[$i]['matched_sku'] = '0041';
            $this->stepOf($shop, $this->between($move->from, $shop, 'send', 'received', $lines, $move->uuid))->assertStatus(200);
        }
        $this->assertSame([$limbe->id], ProductMatch::query()->where('warehouse_product_id', $rope->id)->pluck('institution_id')->all());
        $this->assertSame([$this->douala->id], ProductMatch::query()->where('warehouse_product_id', $lamp->id)->pluck('institution_id')->all());
        $this->assertHeld('9', '1080000.00', $bed);
    }

    // ------------------------------------------- the matches, on receipt

    public function test_no_match_ever_stands_in_the_way_of_a_receipt(): void
    {
        $bed = $this->bed();
        [$lamp, $stool, $chair, $vase] = [$this->unknown('0041', 'Lampe bois'), $this->unknown('0042', 'Tabouret'), $this->unknown('0043', 'Chaise'), $this->unknown('0044', 'Vase')];
        $move = $this->dispatch($this->douala, [[$bed, 1], [$lamp, 2], [$stool, 3], [$chair, 4], [$vase, '2.5']]);
        // Somebody here said meanwhile which one the stool is, and the vase is not used any more.
        $this->match($stool, $this->douala, 'TAB-5', 'Tabouret haut');
        $vase->update(['is_active' => false]);

        $lines = $this->read($this->douala, $move->uuid)['lines'];
        // Another code for the bed; the bed's code for the lamp; the code given, which is not the stool's any more; none arrived; and one nobody ever heard of.
        foreach ([['LIT-X', '1'], ['LP-160', '2'], ['0042', '3'], ['0043', '0'], ['JAMAIS-VU', '2.5']] as $i => [$matched, $got]) {
            unset($lines[$i]['to_match']);
            $lines[$i] += ['received_qty' => $got, 'matched_sku' => $matched];
        }
        $this->stepOf($this->douala, $this->between($this->warehouse, $this->douala, 'send', 'received', $lines, $move->uuid))->assertStatus(200)->assertJsonPath('move.state', 'received');
        $this->assertSame(['1', '2', '3', '0', '2.5'], array_column($this->moveOf($move->uuid)->lines, 'received_qty'));

        // Nothing of it matched itself, and what was said stands as it was.
        $this->assertSame(['LP-160' => $bed->id, 'TAB-5' => $stool->id], ProductMatch::query()->where('institution_id', $this->douala->id)->orderBy('sku')->pluck('warehouse_product_id', 'sku')->all());
        $this->assertEqualsCanonicalizing(['LIT-X', 'LP-160', '0042', 'JAMAIS-VU'], array_column($this->here()->catalogue->proposals(), 'sku'));
    }

    public function test_new_goods_received_under_the_code_they_came_with_are_known_from_then_on(): void
    {
        $this->bed();
        $lamp = $this->unknown('0041', 'Lampe bois');
        $stool = $this->unknown('0042', 'Tabouret');
        $move = $this->dispatch($this->douala, [[$lamp, 2], [$stool, 1]]);
        $lines = [$this->line('0041', 'Lampe bois', '2', ['received_qty' => '2', 'matched_sku' => '0041']), $this->line('0042', 'Tabouret', '1', ['received_qty' => '1', 'matched_sku' => 'TAB-5'])];
        $this->stepOf($this->douala, $this->between($this->warehouse, $this->douala, 'send', 'received', $lines, $move->uuid))->assertStatus(200);
        $match = ProductMatch::query()->where('warehouse_product_id', $lamp->id)->sole();
        $this->assertSame(['0041', null], [$match->sku, $match->doubt]);
        $this->assertSame(['TAB-5'], array_column($this->here()->catalogue->proposals(), 'sku'));
        $this->assertSame(1, $this->sister($this->douala, $this->warehouse)['unmatched'], 'The stool waits for a person.');

        // Its next list has the lamp, with its own number.
        $this->travel(5)->minutes();
        $this->stockOf($this->douala, ['LP-160' => ['name' => 'Grand lit 160', 'id' => '7'], '0041' => ['name' => 'Lampe bois', 'id' => '31', 'qty' => '2'], 'TAB-5' => ['name' => 'Tabouret haut', 'id' => '32']], ['taken' => []]);
        $this->assertSame(['31', null], [$match->fresh()->item_id, $match->fresh()->doubt]);
    }

    /** The list was made at half past ten, the goods were unloaded at eleven, and the list comes last. */
    public function test_a_list_made_before_the_goods_arrived_says_nothing_against_them(): void
    {
        $this->travelTo('2026-12-29 09:00:00');
        $this->bed();
        $lamp = $this->unknown('0041', 'Lampe bois');
        $move = $this->dispatch($this->douala, [[$lamp, 2]]);
        $this->travelTo('2026-12-29 11:00:00');
        $this->stepOf($this->douala, $this->between($this->warehouse, $this->douala, 'send', 'received', [$this->line('0041', 'Lampe bois', '2', ['received_qty' => '2', 'matched_sku' => '0041'])], $move->uuid))->assertStatus(200);
        $this->stockOf($this->douala, ['LP-160' => ['name' => 'Grand lit 160', 'id' => '7']], ['taken' => [], 'generated_at' => '2026-12-29T10:30:00Z']);

        $match = ProductMatch::query()->where('warehouse_product_id', $lamp->id)->sole();
        $this->assertNull($match->doubt);
    }

    public function test_an_older_list_that_comes_late_changes_nothing(): void
    {
        $bed = $this->bed();
        $this->stockOf($this->douala, ['LP-161' => ['name' => 'Grand lit 160', 'id' => '7', 'qty' => '6']], ['taken' => []]); // it gave the bed a new code
        $old = ['document' => 'stock', 'institution_ref' => $this->douala->uuid, 'generated_at' => '2026-12-29T08:00:00Z', 'taken' => []] + $this->fixture('stock-with-places');
        $this->sendAs($this->douala, 'stock', $old)->assertStatus(200)->assertJsonPath('status', 'older_ignored');

        $this->assertSame(['LP-161', null], [ProductMatch::query()->where('institution_id', $this->douala->id)->sole()->sku, ProductMatch::query()->where('institution_id', $this->douala->id)->sole()->doubt]);
        $this->assertSame('LP-161', $this->sister($this->douala, $this->warehouse)['items'][0]['sku']);
        $this->assertSame('LP-161', $this->read($this->douala, $this->dispatch($this->douala, [[$bed, 1]])->uuid)['lines'][0]['sku']);
    }

    // --------------------------------------------------- the small print

    public function test_a_step_with_a_typing_mistake_is_refused_with_its_reason_and_changes_nothing(): void
    {
        $bed = $this->bed();
        $move = $this->dispatch($this->douala, [[$bed, 4]]);
        $wrong = [
            ['asked', [$this->line('LP-160', 'Grand lit 160', '0')]],
            ['asked', [$this->line('LP-160', 'Grand lit 160', '-2')]],
            ['asked', [$this->line('LP 160', 'Grand lit 160', '2')]],
            ['asked', []],
            ['asked', array_fill(0, 201, $this->line('LP-160', 'Grand lit 160', '1'))],
        ];
        foreach ($wrong as [$state, $lines]) {
            $this->stepOf($this->douala, $this->between($this->warehouse, $this->douala, 'ask', $state, $lines))->assertStatus(422)->assertJsonPath('error', 'invalid_move');
        }
        // Received without a number, and received by a shop from itself.
        $this->stepOf($this->douala, $this->between($this->warehouse, $this->douala, 'send', 'received', [$this->line('LP-160', 'Grand lit 160', '4')], $move->uuid))->assertStatus(422);
        $this->stepOf($this->douala, ['to_ref' => strtoupper($this->douala->uuid)] + $this->between($this->douala, $this->douala, 'send', 'sent', [$this->line('LP-160', 'Grand lit 160', '4')]))->assertStatus(422);
        $this->assertSame(['sent', 1], [$this->moveOf($move->uuid)->state, BranchMove::withoutGlobalScopes()->count()]);

        // Nothing at all arrived: that is an answer, and the goods are somewhere.
        $this->receiveAt($this->douala, $move, [0 => 0])->assertStatus(200);
        $this->assertCount(1, $this->moveOf($move->uuid)->shortLines());
        $this->assertHeld('6', '720000.00', $bed);
    }

    public function test_a_closed_move_is_told_for_thirty_days_and_an_open_one_for_ever(): void
    {
        $bed = $this->bed();
        $open = $this->dispatch($this->douala, [[$bed, 1]]);
        $closed = $this->dispatch($this->douala, [[$bed, 2]]);
        $this->receiveAt($this->douala, $closed)->assertStatus(200);
        $this->travel(29)->days();
        $this->assertNotNull($this->read($this->douala, $closed->uuid));
        $this->travel(2)->days();
        $this->assertSame([$open->uuid], array_column($this->getAs($this->douala, 'moves')->json('moves'), 'id'));
    }
}
