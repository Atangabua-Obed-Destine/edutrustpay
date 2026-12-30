<?php

namespace Tests\Feature\Warehouse;

use App\Models\AuditLog;
use App\Models\BranchMove;
use App\Services\ActivityService;
use App\Services\BusinessService;
use App\Support\Ai\BodyAssistant;
use App\Support\BodyContext;
use App\Support\PageHelp;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * The warehouse on the owner's own pages: his orders, his stock, the advice,
 * the help, the assistant, the record of what people did and the bubble.
 */
class OwnersPagesTest extends WarehouseCase
{
    private \App\Models\WarehouseProduct $sofa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sofa = $this->product('SOFA', 'Canapé Bamiléké');
        $this->as($this->boss);
        $this->buy($this->sofa, 10, 1000);
    }

    private function lists(string $douala = '1', string $sold = '6', string $yaounde = '0'): void
    {
        $this->stockOf($this->douala, ['D-1' => ['name' => 'Canapé Bamiléké', 'id' => '1', 'qty' => $douala, 'cost' => '1000.00', 'sold_30' => $sold]], ['taken' => []]);
        $this->stockOf($this->yaounde, ['Y-1' => ['name' => 'Canapé Bamiléké', 'id' => '1', 'qty' => $yaounde, 'cost' => '1000.00', 'sold_30' => '0']], ['taken' => []]);
        if (! $this->here()->owner->matches()->exists()) {
            $this->match($this->sofa, $this->douala, 'D-1', null, '1');
            $this->match($this->sofa, $this->yaounde, 'Y-1', null, '1');
        }
    }

    private function trade(\App\Models\Institution $shop, float $amount): void
    {
        $doc = $this->fixture('trade');
        $doc['institution_ref'] = $shop->uuid;
        $doc['generated_at'] = $doc['now']['as_of'] = self::stamp();
        $pattern = $doc['days'][0];
        $doc['days'] = [];
        for ($i = 30; $i >= 0; $i--) {
            $day = $pattern;
            $day['date'] = now('Africa/Douala')->subDays($i)->toDateString();
            $day['ended'] = $i > 0;
            $day['sales'] = array_replace($day['sales'], ['count' => 3, 'amount' => number_format($amount, 2, '.', ''), 'cost' => number_format($amount * 0.6, 2, '.', '')]);
            $day['checks'] = array_map(fn () => ['count' => 0, 'amount' => '0.00'], $day['checks']);
            $doc['days'][] = $day;
        }
        $this->sendAs($shop, 'trade', $doc)->assertStatus(202);
    }

    /** @param  array<string, string>  $lines  code => how many, as typed */
    private function order(array $lines, array $change = []): TestResponse
    {
        return $this->post(route('body.business.order.store'), array_replace([
            'id' => (string) Str::uuid(), 'from' => $this->warehouse->uuid, 'to' => $this->douala->uuid, 'note' => '',
            'lines' => array_map(fn ($sku, $qty) => ['sku' => $sku, 'qty' => $qty], array_map('strval', array_keys($lines)), array_values($lines)),
        ], $change));
    }

    private function service(): BusinessService
    {
        return new BusinessService;
    }

    private function onlyMove(): BranchMove
    {
        return BranchMove::withoutGlobalScopes()->sole();
    }

    public function test_an_order_is_checked_against_the_books_of_the_warehouse(): void
    {
        $this->lists();
        foreach ([
            [['SOFA' => '11'], 'has 10 not yet promised, so 11 cannot be sent'], [['SOFA' => '0'], 'write how many, above zero'], [['SOFA' => '-3'], 'write how many, above zero'],
            [['SOFA' => '1e3'], 'write how many, above zero'], [['CHAIR' => '1'], 'CHAIR is not in the stock list'],
        ] as [$lines, $says]) {
            $this->order($lines)->assertSessionHasErrors('lines');
            $this->assertStringContainsString($says, implode(' ', session('errors')->get('lines')), json_encode($lines));
        }
        $this->order(['SOFA' => '1'], ['to' => $this->warehouse->uuid])->assertSessionHasErrors('to');
        $this->assertSame(0, BranchMove::withoutGlobalScopes()->count());

        $id = (string) Str::uuid();
        $this->order(['SOFA' => '4', 'sofa' => '3'], ['id' => $id])->assertSessionHasNoErrors();
        $this->order(['SOFA' => '7'], ['id' => strtoupper($id)])->assertSessionHas('success', 'This order was already given.');
        $this->assertSame(1, AuditLog::where('action', 'goods.ordered')->count());
        // Seven are promised: three are free.
        $this->order(['SOFA' => '4'], ['to' => $this->yaounde->uuid])->assertSessionHasErrors('lines');

        $this->assertStringContainsString('ordered here by Owner', $this->text(route('body.business.moves')));
        $this->get(route('body.business.moves'))->assertSee($this->url('moves.show', move: $id), false);
        $this->here()->dispatch->answer($this->onlyMove(), [['qty' => BigDecimal::of(5)]], null, null);
        $this->assertStringContainsString('Canapé Bamiléké: 5 sent of 7 ordered', $this->text(route('body.business.moves')));
        $this->post(route('body.business.order.withdraw', $id))->assertSessionHas('error');
        $this->assertHeld('5', '5000.00', $this->sofa);
    }

    public function test_an_order_withdrawn_cannot_be_answered_and_one_refused_is_to_look_into(): void
    {
        $this->lists();
        $this->order(['SOFA' => '2']);
        $move = $this->onlyMove();
        $this->post(route('body.business.order.withdraw', $move->uuid))->assertSessionHas('success');
        $this->post($this->url('moves.answer', move: $move->uuid), ['lines' => json_encode([['line' => '0', 'qty' => '2']]), 'count' => 1])->assertSessionHasErrors('move');
        $this->assertHeld('10', '10000.00', $this->sofa);

        $this->order(['SOFA' => '1'], ['id' => $no = (string) Str::uuid()]);
        $this->here()->dispatch->refuse($this->moveOf($no), 'Damaged by water');
        $this->order(['SOFA' => '1']);
        $this->travel(3)->days();
        $checks = collect($this->service()->checks());
        $this->assertStringContainsString('“Damaged by water”', $checks->firstWhere('what', 'Your order refused')['detail']);
        $this->assertNotNull($checks->firstWhere('what', 'Your order unanswered'));
    }

    public function test_the_right_to_order_is_asked_on_every_page_and_step(): void
    {
        $this->lists();
        $this->as($this->personWith('Accountant', ['institution.view', 'finance.view']));
        foreach (['/body', route('body.business.stock'), route('body.business.moves')] as $url) {
            $this->get($url)->assertOk()->assertDontSee(route('body.business.order'), false);
        }
        $this->get(route('body.business.order'))->assertForbidden();
        $this->order(['SOFA' => '1'])->assertForbidden();

        $this->as($this->personWith('Stock manager', ['institution.view', 'goods.order']))->order(['SOFA' => '1'])->assertSessionHasNoErrors();

        $this->as($this->person('Branch head', 'body_admin', $this->douala));
        $this->get(route('body.business.order'))->assertForbidden();
        $this->post(route('body.business.order.withdraw', $this->onlyMove()->uuid))->assertForbidden();
        $this->get(route('body.warehouse.index'))->assertDontSee('Canapé');

        $other = $this->body('Another shop');
        $this->branch('Buea', $other);
        $this->branch('Limbe', $other);
        $this->as($this->person('Stranger', 'body_admin', null, $other));
        $this->post(route('body.business.order.withdraw', $this->onlyMove()->uuid))->assertNotFound();
        $this->order(['SOFA' => '1'])->assertSessionHasErrors('from');
        $this->as($this->person('Secretary', 'body_admin', null, $this->body('Diocese', 'schools')));
        $this->get(route('body.business.order'))->assertNotFound();
        $this->get(route('body.warehouse.index'))->assertNotFound();
        $this->get(route('body.manage.roles.create'))->assertOk()->assertDontSee('Order goods to be sent')->assertDontSee('warehouse.');
        $this->assertSame('asked', $this->onlyMove()->state);
    }

    public function test_the_warehouse_is_in_the_stock_and_in_no_comparison_of_sales(): void
    {
        $this->trade($this->douala, 1000000);
        $this->trade($this->yaounde, 400000);
        $this->lists(yaounde: '9');
        $svc = $this->service();
        $this->assertSame(['Douala', 'Yaoundé'], $svc->shops()->map(fn ($s) => $svc->shortName($s))->all());
        $this->assertCount(2, $svc->today());
        $this->assertCount(2, $svc->sales(30)['byShop']);
        $first = collect($svc->stock()['advice'])->firstWhere('kind', 'move');
        $this->assertStringContainsString('from Warehouse to Douala', $first['text']);

        $home = $this->text('/body');
        $this->assertStringContainsString('2 branches · 1 warehouse', $home);
        $this->assertStringContainsString('kept in this console', $home);
        // 10 + 1 + 9, at 1 000.
        $this->assertStringContainsString('All your stock, at cost '.self::amount(20000), $home);
        $this->assertStringNotContainsString('Never heard from', $this->text(route('body.business.checks')));
        $sales = preg_replace('~<nav.*?</nav>|<aside.*?</aside>~s', '', $this->get(route('body.business.sales'))->assertOk()->getContent());
        $this->assertStringNotContainsString('Royal Warehouse', $sales);
        $this->assertStringNotContainsString('Royal Warehouse', $this->text(route('body.capabilities')));
        $list = $this->get(route('body.institutions.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString(route('body.institutions.show', $this->warehouse), $list);
    }

    public function test_a_load_on_the_road_is_counted_once_and_shown_where_it_is(): void
    {
        $this->lists();
        $total = function () {
            $s = $this->service()->stock(true);

            return array_sum($s['value']) + $s['road']['value'];
        };
        $this->assertSame(11000.0, $total());
        $this->travel(1)->minutes();
        $this->order(['SOFA' => '5']);
        $this->assertSame(11000.0, $total());
        // What is on its way is not advised a second time.
        $this->assertNull(collect($this->service()->stock()['advice'])->firstWhere('kind', 'move'));

        $this->travel(1)->minutes();
        $this->here()->dispatch->answer($this->onlyMove(), [['qty' => BigDecimal::of(5)]], null, null);
        $this->assertSame(11000.0, $total());
        $this->assertSame(['value' => 5000.0, 'unknown' => 0, 'moves' => 1, 'gone' => 0.0], $this->service()->stock()['road']);

        $this->travel(1)->minutes();
        $this->receiveAt($this->douala, $this->onlyMove(), [4])->assertOk();
        $this->assertSame(10000.0, $total());
        $this->travel(1)->minutes();
        $this->lists(douala: '5');
        $this->assertSame(10000.0, $total());

        $svc = $this->service();
        $card = $svc->warehouseCards($svc->stock(true), true)[0];
        $this->assertSame([5000.0, 0, 0, 1, ['1 × Canapé Bamiléké'], 1000.0], [$card['value'], $card['to_answer'], $card['road'], $card['lost'], $card['lost_goods'], $card['lost_value']]);

        // It came back with the van: nothing is missing any more.
        $this->here()->dispatch->cameBack($this->onlyMove(), [0 => BigDecimal::one()], (string) Str::uuid());
        $this->assertSame(11000.0, $total());
        $svc = $this->service();
        $this->assertSame(0, $svc->warehouseCards($svc->stock(true), true)[0]['lost']);
    }

    public function test_no_amount_for_who_may_not_see_the_money(): void
    {
        $lamp = $this->product('LAMP', 'Lampe');
        $this->buy($lamp, 10, 123000);
        $this->trade($this->douala, 777000);
        $this->lists();
        $this->here()->dispatch->send($this->warehouse, $this->douala, null, [['product' => $lamp, 'qty' => BigDecimal::of(5), 'as_new' => true]], null, (string) Str::uuid());
        $this->as($this->personWith('Stock manager', ['institution.view', 'goods.order']));
        foreach (['/body', route('body.business.stock'), route('body.business.moves'), route('body.business.checks'), route('body.business.order'), route('body.guide')] as $url) {
            $text = $this->text($url);
            foreach (['123 000', '615 000', '777 000', 'at cost', 'FCFA'] as $money) {
                $this->assertStringNotContainsString($money, $text, $url);
            }
            $this->assertStringNotContainsString('123000', $this->get($url)->getContent(), $url);
        }
    }

    public function test_the_storekeeper_reads_nothing_of_the_branches_sales(): void
    {
        $this->trade($this->douala, 777000);
        $this->lists();
        $keeper = $this->storekeeper();
        $this->as($keeper);
        $this->assertStringNotContainsString('777', (string) $this->get('/body')->getContent());
        foreach ([route('body.business.sales'), route('body.business.stock'), route('body.business.moves'), route('body.business.checks')] as $url) {
            $this->get($url)->assertForbidden();
        }
        $guide = $this->text(route('body.guide'));
        $this->assertStringContainsString('What waits in the warehouse?', $guide);
        $this->assertStringNotContainsString('Has every branch been heard from?', $guide);

        $brief = json_encode($data = $this->brief($keeper), JSON_UNESCAPED_UNICODE);
        $this->assertSame('Warehouse', $data['your_warehouse'][0]['warehouse']);
        $this->assertStringContainsString('Canapé Bamiléké: 10', $brief);
        foreach (['777', 'sales_today', 'today_by_branch', 'profit_today', 'last_30_days'] as $not) {
            $this->assertStringNotContainsString($not, $brief);
        }
        // Without the right to the costs, not those either.
        $clerk = $this->personWith('Clerk', ['warehouse.view', 'warehouse.send']);
        $this->as($clerk);
        $this->assertArrayNotHasKey('stock_at_cost', $this->brief($clerk)['your_warehouse'][0]);
    }

    private function brief(\App\Models\User $user): array
    {
        return (new \ReflectionMethod(BodyAssistant::class, 'businessBrief'))->invoke(app(BodyAssistant::class), $user, $this->owner);
    }

    public function test_the_assistant_tells_the_owner_of_his_warehouse(): void
    {
        $this->trade($this->douala, 1000000);
        $this->lists();
        $this->order(['SOFA' => '1']);
        $brief = $this->brief($this->boss);
        $this->assertSame(['Warehouse'], $brief['body']['warehouses']);
        $this->assertSame(['Warehouse', 1], [$brief['warehouses_now'][0]['warehouse'], $brief['warehouses_now'][0]['requests_and_orders_to_answer']]);
        $this->assertSame(['to Douala: 1 x Canapé Bamiléké'], $brief['your_warehouse'][0]['asked_of_it_and_not_answered']);
        $this->assertCount(2, $brief['today_by_branch']);
        $this->assertArrayHasKey('to_look_into', $brief);
    }

    public function test_every_page_of_the_warehouse_has_its_help(): void
    {
        $this->assertSame([], collect(Route::getRoutes()->getRoutesByName())
            ->filter(fn ($r, $name) => str_starts_with($name, 'body.warehouse.') && in_array('GET', $r->methods(), true) && ! str_contains($r->uri(), '.xlsx') && ! in_array($name, ['body.warehouse.index', 'body.warehouse.products.nearest'], true))
            ->keys()->reject(fn ($name) => PageHelp::for(str_replace(['products.create', 'products.edit'], 'products', $name), 'business') !== null)->values()->all());
        config(['platform.page_help' => true]);
        $costs = 'Stock held is worth what the goods cost on average';
        $this->assertStringContainsString($costs, json_encode(PageHelp::for('body.warehouse.home', 'business')));
        $this->as($this->personWith('Clerk', ['warehouse.view']));
        $this->assertStringNotContainsString($costs, json_encode(PageHelp::for('body.warehouse.home', 'business')));
    }

    public function test_an_owner_without_a_warehouse_reads_of_it_only_that_he_can_add_one(): void
    {
        $other = $this->body('Another shop');
        $one = $this->branch('Buea', $other);
        $this->branch('Limbe', $other);
        $this->stockOf($one, ['S' => ['qty' => '9']]);
        config(['platform.page_help' => true]);
        $this->as($this->person('Second owner', 'body_admin', null, $other));
        foreach (['/body', route('body.business.sales'), route('body.business.stock'), route('body.business.moves'), route('body.business.checks'), route('body.guide'), route('body.business.order')] as $url) {
            $this->assertStringNotContainsStringIgnoringCase('warehouse', preg_replace('~(Warehouse\s+)*Add a warehouse|Warehouse(?=\s+Manage)~', '', $this->text($url)), $url);
        }
        $this->get(route('body.warehouse.index'))->assertRedirect(route('body.warehouse.create'));
        $id = (string) Str::uuid();
        $this->post(route('body.warehouse.store'), ['id' => $id, 'name' => 'Main store', 'city' => 'Buea'])->assertRedirect(route('body.warehouse.home', $id));
        $this->post(route('body.warehouse.store'), ['id' => $id, 'name' => 'Main store', 'city' => 'Buea'])->assertRedirect(route('body.warehouse.home', $id));
        $this->assertStringContainsString('The first days', $this->text(route('body.warehouse.home', $id)));
        BodyContext::flush();
        $this->assertStringContainsString('1 warehouse', $this->text('/body'));
    }

    public function test_the_matching_step_stays_open_until_each_branch_has_something_matched(): void
    {
        $home = route('body.warehouse.home', $this->warehouse);
        $this->assertStringNotContainsString('Still to do', $this->text($home));

        $this->match($this->sofa, $this->douala, 'D-1');
        $this->assertStringContainsString('Still to do: Yaoundé.', $this->text($home));

        $this->match($this->sofa, $this->yaounde, 'Y-1');
        $this->assertStringNotContainsString('Still to do', $this->text($home));
        $this->assertStringContainsString('✓ Say which product of each branch is which', $this->text($home));
    }

    public function test_what_people_did_is_told_in_words(): void
    {
        $this->lists();
        $h = $this->here();
        $h->purchasing->owedFromBefore($this->warehouse, (string) Str::uuid(), $h->purchasing->supplier('Scierie'), BigDecimal::of(700), '2026-11-01', null, null);
        $h->dispatch->takeBack($h->dispatch->send($this->warehouse, $this->douala, null, [['product' => $this->sofa, 'qty' => BigDecimal::of(2)]], null, (string) Str::uuid()), 'No van');
        $h->counting->close(tap($h->counting->start($this->warehouse), fn ($c) => $h->counting->say($c, $this->sofa, BigDecimal::of(9))));
        $text = $this->text(route('body.activity', ['kind' => 'warehouse']));
        foreach (['entered a purchase of 1 product', 'added the supplier Scierie', 'entered what was owed to Scierie from before', 'sent 1 product from Maison Bois Royal Warehouse (demo) to Maison Bois Royal Douala (demo)', 'took back a delivery', 'started counting the warehouse', 'closed a count of the warehouse: 1 product, 1 difference'] as $words) {
            $this->assertStringContainsString($words, $text);
        }

        // Every action the code writes has its sentence.
        $written = [];
        foreach (glob(app_path('Services/Warehouse/*.php')) as $file) {
            preg_match_all("~(?:log\(|\? )'(warehouse\.[a-z_]+)'|: '(warehouse\.[a-z_]+)'~", (string) file_get_contents($file), $m);
            $written = [...$written, ...array_filter([...$m[1], ...$m[2]])];
        }
        $this->assertGreaterThan(18, count(array_unique($written)));
        foreach (array_unique($written) as $action) {
            $this->assertNotNull(\App\Services\Warehouse\Diary::sentence(new AuditLog(['action' => $action, 'new_values' => []])), $action);
        }
    }

    public function test_the_bubble_says_what_waits_in_the_warehouse(): void
    {
        $this->lists();
        $this->order(['SOFA' => '1']);
        $s = $this->here()->purchasing->supplier('Scierie');
        $this->here()->purchasing->owedFromBefore($this->warehouse, (string) Str::uuid(), $s, BigDecimal::of(700), '2026-11-01', '2026-12-01', null);
        $titles = fn ($user) => collect(tap(app(ActivityService::class), fn () => $this->as($user))->for($user)['items'])->pluck('title')->all();
        $this->assertContains('1 request or order to answer', $titles($this->boss));
        $this->assertContains('1 purchase should have been paid by now', $titles($this->boss));
        // The storekeeper does not pay.
        $keeper = $this->storekeeper($this->warehouse);
        $this->assertSame(['1 request or order to answer'], $titles($keeper));
        $this->assertSame([], $titles($this->personWith('Looker', ['warehouse.view'])));
    }
}
