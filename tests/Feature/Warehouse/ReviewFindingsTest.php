<?php

namespace Tests\Feature\Warehouse;

use App\Models\BranchMove;
use App\Models\ProductMatch;
use App\Models\Purchase;
use App\Services\Warehouse\Names;
use App\Services\Warehouse\Num;
use Brick\Math\BigDecimal;
use EdutrustPay\Contract\Shop;
use Illuminate\Support\Str;

/** What an independent reading of the warehouse found, each kept from coming back. */
class ReviewFindingsTest extends WarehouseCase
{
    private function send(\App\Models\Institution $to, $product, int $n, bool $new = false): BranchMove
    {
        return $this->here()->dispatch->send($this->warehouse, $to, null, [['product' => $product, 'qty' => BigDecimal::of($n)] + ($new ? ['as_new' => true] : [])], null, (string) Str::uuid());
    }

    public function test_a_line_corrected_twice_is_worth_what_it_cost(): void
    {
        foreach ([['20', '15', '3000.00'], ['6', '1', '200.00']] as $n => [$to, $held, $worth]) {
            $p = $this->product('P'.$n);
            $this->match($p, $this->douala, 'D'.$n);
            $this->buy($p, 10, 100);
            $this->send($this->douala, $p, 5);
            $line = Purchase::query()->latest('id')->first()->lines()->first();
            $h = $this->here()->purchasing;
            $h->correct($line, (string) Str::uuid(), Num::qty($to), Num::money('100'), null);
            $away = $h->correct($line->fresh(), (string) Str::uuid(), Num::qty($to), Num::money('200'), null);
            $this->assertHeld($held, $worth, $p);
            // Five left at 100 and had cost 200.
            $this->assertSame('-500.00', (string) $away);
        }
    }

    public function test_a_delivery_that_comes_back_after_a_correction_brings_its_part(): void
    {
        $p = $this->product('P');
        $this->match($p, $this->douala, 'D');
        $this->buy($p, 10, 100);
        $move = $this->send($this->douala, $p, 5);
        $line = Purchase::query()->sole()->lines()->first();
        $h = $this->here();
        $h->purchasing->correct($line, (string) Str::uuid(), Num::qty('20'), Num::money('100'), null);
        $h->dispatch->takeBack($move, null);
        $h->purchasing->correct($line->fresh(), (string) Str::uuid(), Num::qty('20'), Num::money('200'), null);
        $this->assertHeld('20', '4000.00', $p);
    }

    public function test_two_products_never_travel_to_one_branch_under_one_code(): void
    {
        $this->stockOf($this->douala, ['0040' => ['name' => 'Something else']], ['taken' => []]);
        $sofa = $this->product('0040', 'Sofa');
        $lamp = $this->product('0040-2', 'Lampe');
        $this->buy($sofa, 9, 100);
        $this->buy($lamp, 9, 100);
        $code = fn (BranchMove $m) => $m->linesFor('to')[0]['sku'];
        $first = $code($this->send($this->douala, $sofa, 1, true));
        $second = $code($this->send($this->douala, $lamp, 1, true));
        $this->assertNotSame(strtolower($first), strtolower($second));
        // The same product again keeps the code it was given.
        $this->assertSame($first, $code($this->send($this->douala, $sofa, 1, true)));
        $this->assertSame($second, $code($this->send($this->douala, $lamp, 1, true)));
    }

    public function test_an_order_answered_by_a_branch_still_says_what_must_be_matched(): void
    {
        $chair = $this->product('0040', 'Chair');
        $this->match($chair, $this->douala, '0040', 'Chair');
        $this->stockOf($this->douala, ['0040' => ['name' => 'Chair', 'qty' => '9']], ['taken' => []]);
        $this->stockOf($this->yaounde, ['0040' => ['name' => 'Door mat of rubber']], ['taken' => []]);
        $this->as($this->boss);
        $id = (string) Str::uuid();
        $this->post(route('body.business.order.store'), ['id' => $id, 'from' => $this->douala->uuid, 'to' => $this->yaounde->uuid, 'lines' => [['sku' => '0040', 'qty' => '3']]])->assertSessionHasNoErrors();
        $asked = $this->moveOf($id)->linesFor('to')[0];
        $this->assertTrue($asked['to_match']);
        $sent = $this->stepOf($this->douala, ['id' => $id, 'kind' => 'ask', 'state' => 'sent', 'from_ref' => $this->douala->uuid, 'to_ref' => $this->yaounde->uuid, 'lines' => [['sku' => '0040', 'name' => 'Chair', 'qty' => '3', 'cost' => '100.00']]]);
        $this->assertContains($sent->status(), [200, 202], (string) $sent->getContent());
        $line = $this->moveOf($id)->linesFor('to')[0];
        $this->assertSame([$asked['sku'], true], [$line['sku'], $line['to_match'] ?? false]);
    }

    public function test_a_match_undone_does_not_come_back_by_itself(): void
    {
        $lamp = $this->product('LAMP', 'Lampe');
        $this->buy($lamp, 9, 100);
        $this->stockOf($this->douala, ['X' => []], ['version' => '1.11']);
        $move = $this->send($this->douala, $lamp, 2, true);
        $code = $move->linesFor('to')[0]['sku'];
        $this->receiveAt($this->douala, $move)->assertOk();
        $this->travel(1)->minutes();
        $this->stockOf($this->douala, ['X' => [], $code => ['name' => 'Lampe']], ['version' => '1.11']);
        $this->here()->catalogue->undo(ProductMatch::withoutGlobalScopes()->sole());
        $this->travel(1)->minutes();
        $this->stockOf($this->douala, ['X' => [], $code => ['name' => 'Lampe']], ['version' => '1.11']);
        $this->assertSame(0, ProductMatch::withoutGlobalScopes()->count());
    }

    public function test_a_shops_impossible_hour_is_refused_and_breaks_no_page(): void
    {
        foreach (['2026-12-29T25:00:00Z', '2026-02-30T10:00:00Z', '2026-12-29T10:61:00Z'] as $at) {
            $this->assertFalse(Shop::isMoment($at), $at);
        }
        $this->assertTrue(Shop::isMoment('2028-02-29T23:59:59.123Z'));
        $p = $this->product('P');
        $this->match($p, $this->douala, 'P');
        $this->buy($p, 9, 100);
        $move = $this->send($this->douala, $p, 2);
        $move->update(['history' => [['at' => '2026-12-29T25:00:00Z'] + $move->history[0]]]);
        $this->as($this->boss);
        $this->get('/body')->assertOk();
        $this->get(route('body.business.stock'))->assertOk();
    }

    public function test_nearly_the_same_name_is_not_the_same_product(): void
    {
        foreach ([['Dining table, 6 places', 'Dining table, 8 places, marble effect'], ['Paracetamol 500mg', 'Paracetamol 1000mg'], ['Foam mattress 90 x 190', 'Foam mattress 160 x 200'], ['3-seater sofa, grey fabric', '3-seater sofa, beige fabric'], ['Floor lamp', 'Table lamp, small']] as [$a, $b]) {
            $this->assertFalse(Names::alike($a, $b) || Names::alike($b, $a), $a.' / '.$b);
        }
        foreach ([['Canapé Bamiléké', 'CANAPE BAMILEKE'], ['Paracetamol 500mg', 'Paracetamol 500 mg'], ['Dining chair', 'Dining chairs, padded'], ['Fauteuil Royal', 'Fauteuil Royale'], ['Lampe', '']] as [$a, $b]) {
            $this->assertTrue(Names::alike($a, $b) && Names::alike($b, $a), $a.' / '.$b);
        }
        // Codes the other way round at the branch: nothing is proposed as sure.
        $this->product('TAB-6', 'Dining table, 6 places');
        $this->product('TAB-8', 'Dining table, 8 places, marble effect');
        $this->stockOf($this->douala, ['TAB-8' => ['name' => 'Dining table, 6 places'], 'TAB-6' => ['name' => 'Dining table, 8 places, marble effect']]);
        $found = $this->here()->catalogue->suggestions($this->douala);
        $this->assertSame([], $found['sure']);
        foreach ($found['maybe'] as $m) {
            $this->assertSame($m['item']->name, $m['near'][0]['product']->name);
        }
    }

    public function test_figures_nobody_means_are_refused_with_words(): void
    {
        $this->as($this->boss);
        $p = $this->product('P');
        $this->post($this->url('purchases.store'), ['id' => (string) Str::uuid(), 'supplier' => 'Scierie', 'bought_on' => '2026-12-29', 'paying' => 'nothing', 'lines' => json_encode([['product' => $p->uuid, 'qty' => '999999999', 'cost' => '999999999']]), 'count' => 1])
            ->assertSessionHasErrors('lines');
        $this->assertStringContainsString('Look at the quantities', session('errors')->first('lines'));
        $this->assertSame(0, Purchase::query()->count());
    }
}
