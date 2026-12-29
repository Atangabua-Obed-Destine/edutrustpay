<?php

namespace Tests\Feature\Warehouse;

use App\Models\BranchMove;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WarehouseCount;
use App\Models\WarehouseEntry;
use App\Models\WarehouseProduct;
use Brick\Math\BigDecimal;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Every page of the warehouse, for everybody who may open it, and every form as a browser sends it. */
class PagesTest extends WarehouseCase
{
    private WarehouseProduct $bed;

    private WarehouseProduct $lamp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bed = $this->product('0040', 'Lit Palissandre', ['alert' => '3', 'category' => 'Beds']);
        $this->lamp = $this->product('0041', 'Lampe Wouri');
        $places = ['taken' => [], 'places' => [['id' => '1', 'name' => 'Akwa'], ['id' => '2', 'name' => 'Bonabéri']]];
        $this->stockOf($this->douala, ['LP' => ['name' => 'Lit Palissandre', 'id' => '7', 'qty' => '1'], 'LW' => ['name' => 'Lampe Wouri', 'id' => '8'], 'ZZ' => ['name' => 'Lampe du Wouri', 'id' => '9']], $places);
        $this->as($this->boss);
    }

    /** @param  list<array<string, mixed>>  $lines */
    private static function lines(array $lines): array
    {
        return ['lines' => json_encode($lines), 'count' => count($lines)];
    }

    private function form(string $url, array $data = [], string $method = 'post'): TestResponse
    {
        $r = $this->from($this->url('home'))->{$method}($url, $data)->assertSessionHasNoErrors()->assertRedirect();
        $was = session()->all();
        $this->assertSame(200, $this->get($r->headers->get('Location'))->getStatusCode(), 'After '.$url.' comes a page that does not open: '.$r->headers->get('Location'));
        // The words said after the form are still to be read by the test.
        session()->replace($was);

        return $r;
    }

    private function back(array $lines, string $state = 'sent'): BranchMove
    {
        $id = (string) Str::uuid();
        $this->stepOf($this->douala, ['id' => $id, 'kind' => 'send', 'state' => 'sent', 'from_ref' => $this->douala->uuid, 'to_ref' => $this->warehouse->uuid, 'lines' => $lines])->assertStatus(202);

        return $this->moveOf($id);
    }

    private function ask(array $lines): BranchMove
    {
        $id = (string) Str::uuid();
        $this->stepOf($this->douala, ['id' => $id, 'kind' => 'ask', 'state' => 'asked', 'from_ref' => $this->warehouse->uuid, 'to_ref' => $this->douala->uuid, 'to_place' => null, 'lines' => $lines])->assertStatus(202);

        return $this->moveOf($id);
    }

    /** One of everything: @return list<string> the address of every page */
    private function everything(): array
    {
        $h = $this->here();
        $this->match($this->bed, $this->douala, 'LP', 'Lit Palissandre', '7');
        $s = $h->purchasing->supplier('Scierie du Wouri', '699');
        $h->purchasing->open($this->warehouse, (string) Str::uuid(), [['product' => $this->lamp, 'qty' => BigDecimal::of(5), 'cost' => BigDecimal::of(100)]]);
        $p = $h->purchasing->buy($this->warehouse, ['uuid' => (string) Str::uuid(), 'supplier' => $s, 'bought_on' => '2026-12-20', 'due_on' => '2026-12-24', 'invoice' => 'F-1'], [['product' => $this->bed, 'qty' => BigDecimal::of(10), 'cost' => BigDecimal::of(1000)]], ['amount' => BigDecimal::of(4000), 'method' => 'cash', 'paid_by' => 'Me']);
        $before = $h->purchasing->owedFromBefore($this->warehouse, (string) Str::uuid(), $s, BigDecimal::of(700), '2026-11-01', null, null);
        $send = fn (int $n) => $h->dispatch->send($this->warehouse, $this->douala, ['id' => '2', 'name' => 'Bonabéri'], [['product' => $this->bed, 'qty' => BigDecimal::of($n)]], 'Quick', (string) Str::uuid());
        [$road, $short, $cancelled] = [$send(2), $send(3), $send(1)];
        $this->receiveAt($this->douala, $short, [1])->assertStatus(200);
        $h->dispatch->takeBack($this->moveOf($cancelled->uuid), 'No van');
        $asked = $this->ask([['sku' => 'LP', 'name' => 'Lit', 'qty' => '4'], ['sku' => 'ZZ', 'name' => 'Lampe du Wouri', 'qty' => '1']]);
        $returned = $this->back([['sku' => 'LP', 'name' => 'Lit', 'qty' => '1'], ['sku' => 'LW', 'name' => 'Lampe Wouri', 'qty' => '2']]);
        $h = $this->here();
        $closed = $h->counting->start($this->warehouse, 'Year');
        $h->counting->say($closed, $this->lamp, BigDecimal::of(4));
        $h->counting->close($closed);
        $h->counting->lose($this->warehouse, (string) Str::uuid(), [['product' => $this->lamp, 'qty' => BigDecimal::of(1), 'reason' => 'broken']], 'Fell');
        $open = $h->counting->start($this->warehouse);
        $h->counting->say($open, $this->lamp, BigDecimal::of(9));

        return [
            'home' => $this->url('home'), 'products' => $this->url('products'), 'products.export' => $this->url('products.export'), 'products.show' => $this->url('products.show', product: $this->bed->uuid),
            'products.create' => $this->url('products.create'), 'products.edit' => $this->url('products.edit', product: $this->bed->uuid), 'products.nearest' => $this->url('products.nearest', name: 'lampe'), 'products.import' => $this->url('products.import'),
            'matching' => $this->url('matching'), 'opening' => $this->url('opening'), 'purchases' => $this->url('purchases'), 'purchases.late' => $this->url('purchases', state: 'late', q: 'lit'), 'purchases.export' => $this->url('purchases.export'),
            'purchases.create' => $this->url('purchases.create', supplier: $s->uuid), 'purchases.show' => $this->url('purchases.show', purchase: $p->uuid), 'purchases.before' => $this->url('purchases.show', purchase: $before->uuid),
            'purchases.opening' => $this->url('purchases.show', purchase: Purchase::where('kind', 'opening')->value('uuid')),
            'suppliers' => $this->url('suppliers'), 'suppliers.export' => $this->url('suppliers.export'), 'suppliers.show' => $this->url('suppliers.show', supplier: $s->uuid),
            'moves' => $this->url('moves'), 'moves.short' => $this->url('moves', show: 'short', branch: $this->douala->uuid, q: 'palissandre'), 'moves.export' => $this->url('moves.export'),
            'moves.road' => $this->url('moves.show', move: $road->uuid), 'moves.arrived' => $this->url('moves.show', move: $short->uuid), 'moves.cancelled' => $this->url('moves.show', move: $cancelled->uuid),
            'moves.asked' => $this->url('moves.show', move: $asked->uuid), 'moves.returned' => $this->url('moves.show', move: $returned->uuid), 'moves.note' => $this->url('moves.note', move: $road->uuid),
            'send' => $this->url('send'), 'send.to' => $this->url('send', to: $this->douala->uuid), 'send.other' => $this->url('send', to: $this->yaounde->uuid),
            'counts' => $this->url('counts'), 'counts.closed' => $this->url('counts.show', count: $closed->uuid), 'counts.open' => $this->url('counts.show', count: $open->uuid),
            'losses.create' => $this->url('losses.create'), 'history' => $this->url('history'), 'history.some' => $this->url('history', kind: 'sent', from: '2026-12-01', to: '2026-12-31', q: '0040'), 'history.export' => $this->url('history.export'),
        ];
    }

    private function opens(User $user, array $pages, array $not = []): void
    {
        $this->as($user);
        foreach ($pages as $name => $url) {
            $r = $this->get($url);
            $this->assertSame(in_array($name, $not, true) ? 403 : 200, $r->getStatusCode(), $user->name.' at '.$name.': '.(property_exists($r, 'exception') ? $r->exception?->getMessage() : ''));
        }
    }

    public function test_every_page_opens_for_those_who_may_and_for_nobody_else(): void
    {
        $pages = $this->everything();
        $this->opens($this->boss, $pages);
        $this->opens($this->storekeeper(), $pages);
        $this->opens($this->person('Held', 'storekeeper', $this->warehouse), $pages);

        $settings = ['settings' => $this->url('settings')];
        $this->opens($this->boss, $settings);
        $this->opens(User::where('name', 'Storekeeper')->sole(), $settings, ['settings']);

        // Sends and receives, and knows nothing of what goods cost.
        $clerk = $this->personWith('Clerk', ['warehouse.view', 'warehouse.send', 'warehouse.receive', 'warehouse.count', 'warehouse.purchase']);
        $shut = ['products.create', 'products.edit', 'products.nearest', 'products.import', 'matching', 'opening', 'purchases.export', 'suppliers', 'suppliers.export', 'suppliers.show'];
        $this->opens($clerk, $pages, $shut);
        foreach (['home', 'products', 'products.show', 'purchases', 'purchases.show', 'moves.road', 'moves.returned', 'history', 'counts.closed', 'send.to', 'purchases.create'] as $page) {
            $html = self::plain($this->get($pages[$page])->getContent());
            foreach (['10 000', '6 000', '1 000 FCFA', '"cost"', 'at cost', 'costs '] as $secret) {
                if (in_array($page, ['purchases.create', 'moves.returned'], true) && $secret === '"cost"') {
                    continue; // the box to write it in
                }
                $this->assertFalse(str_contains($html, $secret), $page.' tells '.$secret);
            }
        }

        $looker = $this->personWith('Looker', ['warehouse.view']);
        $this->opens($looker, $pages, [...$shut, 'purchases', 'purchases.late', 'purchases.create', 'purchases.show', 'purchases.before', 'purchases.opening', 'send', 'send.to', 'send.other', 'losses.create']);

        // A person held to a branch, and another owner's people.
        $this->as($this->person('Seller', 'storekeeper', $this->douala));
        $this->assertContains($this->get($pages['home'])->status(), [403, 404]);
        $other = $this->body('Other Shops');
        $this->branch('Other One', $other);
        $this->warehouseOf($other, 'Other Warehouse');
        $this->as($this->person('Stranger', 'body_admin', null, $other));
        foreach ($pages as $name => $url) {
            $this->assertSame(404, $this->get($url)->getStatusCode(), $name);
        }
    }

    public function test_a_product_added_while_receiving_goods_leads_back_to_them(): void
    {
        $move = $this->back([['sku' => 'NEW', 'name' => 'Tabouret', 'qty' => '1']]);
        $page = $this->url('products.create', for: $move->uuid);
        $this->get($this->url('moves.show', move: $move->uuid))->assertOk()->assertSee(e($page), false);
        $this->get($page)->assertOk()->assertSee($move->uuid);
        $this->form($this->url('products.store'), ['name' => 'Tabouret', 'for' => $move->uuid])->assertRedirect($this->url('moves.show', move: $move->uuid));
        $this->get($this->url('products.create', for: (string) Str::uuid()))->assertNotFound();
        $this->get($this->url('products.create').'?for[]=x')->assertNotFound();
    }

    public function test_goods_sent_as_new_are_the_warehouses_own_all_the_same(): void
    {
        $this->buy($this->lamp, 3, 100);
        $move = $this->here()->dispatch->send($this->warehouse, $this->yaounde, null, [['product' => $this->lamp, 'qty' => BigDecimal::of(2), 'as_new' => true]], null, (string) Str::uuid());
        $this->get($this->url('moves.show', move: $move->uuid))->assertOk()->assertSee($this->url('products.show', product: $this->lamp->uuid), false)->assertDontSee('not matched with the list yet')->assertSee('new there');
    }

    public function test_every_link_a_person_is_shown_opens(): void
    {
        $pages = [...array_filter($this->everything(), fn ($k) => ! str_contains($k, 'export') && $k !== 'products.nearest', ARRAY_FILTER_USE_KEY), '/body', route('body.business.moves'), route('body.business.stock'), route('body.guide'), route('body.activity')];
        $people = [$this->boss, $this->storekeeper(), $this->personWith('Clerk', ['warehouse.view', 'warehouse.send']), $this->personWith('Looker', ['warehouse.view'])];
        foreach ($people as $user) {
            $this->as($user);
            $seen = [];
            foreach ($pages as $name => $url) {
                $page = $this->get($url);
                if ($page->getStatusCode() !== 200) {
                    continue;
                }
                preg_match_all('~<a\b[^>]*\shref="([^"#]+)~', $page->getContent(), $m);
                foreach (array_unique($m[1]) as $link) {
                    $link = html_entity_decode($link, ENT_QUOTES);
                    if (isset($seen[$link]) || ! str_starts_with($link, url('/'))) {
                        continue;
                    }
                    $seen[$link] = true;
                    $this->assertContains($this->get($link)->getStatusCode(), [200, 302], $user->name.' at '.$name.' is shown '.$link);
                }
            }
            $this->assertGreaterThan(10, count($seen));
        }
    }

    public function test_the_operator_looks_and_changes_nothing(): void
    {
        $pages = $this->everything();
        $operator = User::create(['name' => 'Op', 'email' => 'op@example.test', 'password' => 'password', 'role' => 'super_admin']);
        $this->as($operator)->post(route('admin.bodies.impersonate', $this->owner));
        \App\Support\BodyContext::flush();
        $before = WarehouseEntry::count();
        foreach (['home', 'products', 'products.show', 'purchases', 'purchases.show', 'suppliers', 'suppliers.show', 'moves', 'moves.asked', 'moves.road', 'moves.returned', 'counts', 'counts.open', 'history'] as $page) {
            $r = $this->get($pages[$page]);
            $this->assertSame(200, $r->status(), $page);
            $this->assertStringNotContainsString('The goods are leaving', $r->getContent());
        }
        $this->post($this->url('counts.store'))->assertStatus(403);
        $this->assertSame($before, WarehouseEntry::count());
    }

    public function test_products_are_added_changed_brought_in_and_matched(): void
    {
        $this->form($this->url('products.store'), ['name' => 'Chaise Ebène', 'sku' => '', 'price' => '12 500', 'unit' => 'Pieces']);
        $chair = WarehouseProduct::where('name', 'Chaise Ebène')->sole();
        $this->assertSame('12500.00', $chair->price);
        $this->form($this->url('products.update', product: $chair->uuid), ['name' => 'Chaise Ébène', 'sku' => $chair->sku, 'price' => '13000'], 'put');
        $this->assertFalse($chair->fresh()->is_active);
        $this->postJson($this->url('products.store'), ['name' => 'Table basse'])->assertCreated()->assertJsonPath('product.name', 'Table basse');
        $this->getJson($this->url('products.nearest', name: 'Lampe Wouri'))->assertOk()->assertJsonPath('products.0.sku', '0041');

        $this->form($this->url('matching.confirm'), ['branch' => $this->douala->uuid] + self::lines([['sku' => 'LP', 'as' => $this->bed->uuid], ['sku' => 'LW', 'as' => '0041'], ['sku' => 'ZZ', 'as' => 'new']]));
        $this->assertStringContainsString('Lampe du Wouri', $this->text($this->url('matching', branch: $this->douala->uuid)));
        $this->assertSame(3, $this->here()->owner->matches($this->douala)->count());
        $this->form($this->url('matching.undo'), ['match' => $this->here()->owner->matches($this->douala)->first()->id]);
        $this->assertSame(2, $this->here()->owner->matches($this->douala)->count());
        $this->stockOf($this->yaounde, ['Q1' => ['name' => 'Miroir']], ['taken' => []]);
        $this->form($this->url('products.import.store'), ['branch' => $this->yaounde->uuid] + self::lines([['sku' => 'Q1', 'as' => 'new']]));
        $this->assertTrue(WarehouseProduct::where('name', 'Miroir')->exists());
    }

    public function test_goods_are_bought_corrected_paid_and_cancelled(): void
    {
        $id = (string) Str::uuid();
        $data = ['id' => $id, 'supplier' => 'Scierie', 'bought_on' => '2026-12-28', 'due_on' => '2027-01-10', 'paying' => 'part', 'paid' => '2 000', 'method' => 'cash'] + self::lines([['product' => $this->bed->uuid, 'qty' => '10', 'cost' => '1 000']]);
        $this->form($this->url('purchases.store'), $data)->assertSessionHas('saved_form', $id);
        $this->form($this->url('purchases.store'), $data);
        $p = Purchase::sole();
        $this->assertSame(['10000.00', '2000.00'], [$p->total, $p->paid]);
        $this->assertHeld('10', '10000.00', $this->bed);
        $s = Supplier::sole();

        // Nothing owed to nobody; and what was typed comes back.
        $this->from($this->url('purchases.create'))->post($this->url('purchases.store'), ['id' => (string) Str::uuid(), 'supplier' => '', 'paying' => 'nothing'] + $data)->assertSessionHasErrors('supplier');
        $this->assertStringContainsString($this->bed->uuid, $this->get($this->url('purchases.create'))->getContent());

        $this->form($this->url('purchases.correct', purchase: $p->uuid, line: $p->lines()->sole()->id), ['id' => (string) Str::uuid(), 'qty' => '9', 'unit_cost' => '1100', 'why' => 'Typed wrong']);
        $this->assertHeld('9', '9900.00', $this->bed);
        $this->assertStringContainsString('Typed wrong', $this->text($this->url('purchases.show', purchase: $p->uuid)));

        $this->form($this->url('suppliers.owed', supplier: $s->uuid), ['id' => (string) Str::uuid(), 'owed_amount' => '500', 'since' => '2026-10-01']);
        $pay = ['id' => $payment = (string) Str::uuid(), 'amount' => '1000', 'paid_on' => '2026-12-29', 'method' => 'bank'];
        $this->form($this->url('suppliers.pay', supplier: $s->uuid), $pay);
        $this->form($this->url('suppliers.pay', supplier: $s->uuid), $pay);
        $owed = fn () => Purchase::query()->get()->sum(fn ($x) => (float) $x->owed());
        $this->assertSame(7400.0, $owed());
        $this->post($this->url('suppliers.pay', supplier: $s->uuid), ['id' => (string) Str::uuid(), 'amount' => '99999'] + $pay)->assertSessionHasErrors('amount');
        $this->assertStringContainsString('1 000', $this->text($this->url('suppliers.show', supplier: $s->uuid)));
        $this->form($this->url('suppliers.payments.cancel', supplier: $s->uuid, payment: $payment), ['why' => 'Wrong supplier']);
        $this->assertSame(8400.0, $owed());
        $this->form($this->url('suppliers.pay', supplier: $s->uuid), ['id' => (string) Str::uuid(), 'amount' => '', 'part' => [$p->uuid => '100']] + $pay);
        $this->assertSame('2100.00', $p->fresh()->paid);

        $this->form($this->url('suppliers.update', supplier: $s->uuid), ['name' => 'Scierie du Wouri', 'is_active' => '1'], 'put');
        $this->assertSame(['Scierie du Wouri', Supplier::key('Scierie du Wouri')], [$s->fresh()->name, $s->fresh()->name_key]);
        $this->form($this->url('suppliers.store'), ['name' => 'Autre']);
        $this->put($this->url('suppliers.update', supplier: $s->uuid), ['name' => 'autre'])->assertSessionHasErrors('name');

        $this->post($this->url('purchases.cancel', purchase: $p->uuid), ['why' => 'No'])->assertSessionHasErrors();
    }

    public function test_the_first_stock_a_loss_and_a_count(): void
    {
        $this->form($this->url('opening.store'), ['id' => (string) Str::uuid()] + self::lines([['product' => $this->bed->uuid, 'qty' => '10', 'cost' => '1000'], ['product' => $this->lamp->uuid, 'qty' => '2,5', 'cost' => '100']]));
        $this->assertHeld('10', '10000.00', $this->bed);
        $this->form($this->url('losses.store'), ['id' => (string) Str::uuid(), 'note' => 'Rain'] + self::lines([['product' => $this->bed->uuid, 'qty' => '1', 'reason' => 'broken']]));
        $this->assertHeld('9', '9000.00', $this->bed);
        $this->post($this->url('losses.store'), ['id' => (string) Str::uuid()] + self::lines([['product' => $this->bed->uuid, 'qty' => '1', 'reason' => 'lost_on_road']]))->assertSessionHasErrors('lines');

        $this->form($this->url('counts.store'));
        $count = WarehouseCount::sole();
        $say = fn (string $qty, WarehouseProduct $p) => $this->putJson($this->url('counts.say', count: $count->uuid), ['product' => $p->uuid, 'qty' => $qty]);
        $say('8', $this->bed)->assertOk()->assertJson(['saved' => '8']);
        $say('abc', $this->bed)->assertStatus(422);
        $say('3', $this->lamp)->assertOk();
        $say('', $this->lamp)->assertOk()->assertJson(['saved' => null]);
        $this->assertStringContainsString('8 counted, 9 in the books', $this->text($this->url('counts.show', count: $count->uuid)));
        $this->form($this->url('counts.again', count: $count->uuid), ['product' => $this->bed->uuid]);
        $this->post($this->url('counts.close', count: $count->uuid))->assertSessionHasErrors('count');
        $say('8', $this->bed)->assertOk();
        $this->form($this->url('counts.close', count: $count->uuid));
        $this->assertHeld('8', '8000.00', $this->bed);
        $this->form($this->url('counts.store'));
        $this->form($this->url('counts.drop', count: WarehouseCount::whereNull('closed_at')->sole()->uuid));
        $this->assertSame(1, WarehouseCount::count());
    }

    public function test_goods_are_sent_answered_refused_taken_back_and_received(): void
    {
        $this->buy($this->bed, 10, 1000);
        $id = (string) Str::uuid();
        $send = fn (array $line, array $more = []) => $more + ['id' => $id, 'to' => $this->douala->uuid, 'place' => '2', 'note' => 'Hello'] + self::lines([['product' => $this->bed->uuid] + $line]);
        $this->post($this->url('send.store'), $send(['qty' => '3']))->assertSessionHasErrors('lines');
        $this->post($this->url('send.store'), $send(['qty' => '3', 'pick' => 'LP'], ['place' => '77']))->assertSessionHasErrors('place');
        $this->form($this->url('send.store'), $send(['qty' => '3', 'pick' => 'LP']))->assertSessionHas('saved_form', $id);
        $this->form($this->url('send.store'), $send(['qty' => '3', 'pick' => 'LP']));
        $move = $this->moveOf($id);
        $this->assertSame('Bonabéri', $move->to_place['name']);
        $this->assertHeld('7', '7000.00', $this->bed);

        $note = $this->text($this->url('moves.note', move: $id));
        $code = \EdutrustPay\Contract\MoveCode::of($id, $this->warehouse->uuid, $this->douala->uuid);
        foreach ([$code, 'LP', 'Bonabéri', 'Hello'] as $there) {
            $this->assertStringContainsString($there, $note);
        }
        $this->assertStringNotContainsString('1 000', $note);
        $this->assertStringContainsString($code, $this->text($this->url('moves', q: strtolower(str_replace('-', '', $code)))));

        $this->post($this->url('moves.take-back', move: $id))->assertSessionHasErrors('where');
        $this->post($this->url('moves.take-back', move: $id), ['where' => 'lost'])->assertSessionHasErrors();
        $this->form($this->url('moves.take-back', move: $id), ['where' => 'here', 'why' => 'Van broke']);
        $this->assertHeld('10', '10000.00', $this->bed);
        $this->assertStringContainsString('Taken back', $this->text($this->url('moves.note', move: $id)));

        // Asked for: one matched, one nobody knows yet, one left out.
        $asked = $this->ask([['sku' => 'LP', 'name' => 'Lit', 'qty' => '4'], ['sku' => 'LW', 'name' => 'Lampe Wouri', 'qty' => '2'], ['sku' => 'ZZ', 'name' => 'Lampe du Wouri', 'qty' => '1']]);
        $this->buy($this->lamp, 5, 100);
        $this->get($this->url('moves.show', move: $asked->uuid))->assertOk()->assertSee('The goods are leaving');
        $answer = [['line' => '0', 'qty' => '3'], ['line' => '1', 'qty' => '2', 'pick' => $this->lamp->uuid], ['line' => '2', 'qty' => '0']];
        $this->form($this->url('moves.answer', move: $asked->uuid), ['place' => '1'] + self::lines($answer));
        $asked = $this->moveOf($asked->uuid);
        $this->assertSame(['sent', 'Akwa', 2], [$asked->state, $asked->to_place['name'], count($asked->lines)]);
        $this->assertHeld('7', '7000.00', $this->bed);
        $this->assertHeld('3', '300.00', $this->lamp);

        // One bed is missing, and comes back with the van.
        $this->receiveAt($this->douala, $asked, [2])->assertStatus(200);
        $this->assertStringContainsString('1 missing', $this->text($this->url('moves.show', move: $asked->uuid)));
        $van = ['id' => (string) Str::uuid()] + self::lines([['line' => '0', 'qty' => '1']]);
        $this->form($this->url('moves.came-back', move: $asked->uuid), $van);
        $this->form($this->url('moves.came-back', move: $asked->uuid), $van);
        $this->assertHeld('8', '8000.00', $this->bed);

        $no = $this->ask([['sku' => 'LP', 'name' => 'Lit', 'qty' => '4']]);
        $this->post($this->url('moves.refuse', move: $no->uuid), ['why' => ''])->assertSessionHasErrors('why');
        $this->form($this->url('moves.refuse', move: $no->uuid), ['why' => 'Kept for Yaoundé']);
        $this->assertStringContainsString('Kept for Yaoundé', $this->text($this->url('moves.show', move: $no->uuid)));

        $back = $this->back([['sku' => 'LP', 'name' => 'Lit', 'qty' => '2']]);
        $this->form($this->url('moves.receive', move: $back->uuid), self::lines([['line' => '0', 'arrived' => '2', 'broken' => '1', 'cost' => '']]));
        $this->assertHeld('9', '9000.00', $this->bed);
        // A step of the other direction is not found.
        $this->post($this->url('moves.refuse', move: $back->uuid), ['why' => 'x'])->assertNotFound();
        $this->post($this->url('moves.receive', move: $asked->uuid), self::lines([['line' => '0', 'arrived' => '1']]))->assertNotFound();
    }

    public function test_an_order_of_the_owner_for_goods_the_branch_does_not_know(): void
    {
        $this->buy($this->bed, 10, 1000);
        $this->stockOf($this->yaounde, ['B7' => ['name' => 'Lit Palissandre', 'id' => '1']], ['taken' => []]);
        $id = (string) Str::uuid();
        $this->form(route('body.business.order.store'), ['id' => $id, 'from' => $this->warehouse->uuid, 'to' => $this->yaounde->uuid, 'lines' => [['sku' => '0040', 'qty' => '2']]]);
        $page = $this->get($this->url('moves.show', move: $id))->assertOk()->getContent();
        preg_match('~data-goods-config>(.*?)</script>~s', $page, $m);
        $cfg = json_decode($m[1], true);
        $this->assertSame(['B7'], $cfg['match']['near']['0']);
        $this->assertNull($cfg['goods'][0]['known']);
        $this->form($this->url('moves.answer', move: $id), self::lines([['line' => '0', 'qty' => '2', 'pick' => 'B7']]));
        $this->assertSame('B7', $this->moveOf($id)->lines[0]['to_sku']);
    }

    public function test_the_numbers_of_another_owner_are_not_found(): void
    {
        $other = $this->body('Other Shops');
        $this->branch('Other One', $other);
        $theirs = $this->warehouseOf($other, 'Other Warehouse');
        $p = WarehouseProduct::create(['body_id' => $other->id, 'sku' => 'X', 'name' => 'X']);
        $s = Supplier::create(['body_id' => $other->id, 'name' => 'S']);
        $c = WarehouseCount::create(['institution_id' => $theirs->id, 'open_at' => $theirs->id]);
        $this->get(route('body.warehouse.home', $theirs))->assertNotFound();
        $this->get($this->url('products.show', product: $p->uuid))->assertNotFound();
        $this->get($this->url('suppliers.show', supplier: $s->uuid))->assertNotFound();
        $this->get($this->url('counts.show', count: $c->uuid))->assertNotFound();
        $this->post($this->url('losses.store'), ['id' => (string) Str::uuid()] + self::lines([['product' => $p->uuid, 'qty' => '1', 'reason' => 'broken']]))->assertSessionHasErrors('lines');
        $this->post($this->url('send.store'), ['id' => (string) Str::uuid(), 'to' => $theirs->uuid] + self::lines([['product' => $this->bed->uuid, 'qty' => '1']]))->assertSessionHasErrors('to');
    }
}
