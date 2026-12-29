<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyInstitutionSignature as Sig;
use App\Models\AuditLog;
use App\Models\Body;
use App\Models\BranchMove;
use App\Models\Institution;
use App\Models\InstitutionCredential;
use App\Models\Role;
use App\Models\User;
use App\Services\BusinessService;
use App\Support\Ai\BodyAssistant;
use App\Support\BodyContext;
use App\Support\BodyHost;
use App\Support\PageHelp;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Indicators;
use EdutrustPay\Contract\Signer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A warehouse beside an owner's shops (contract 1.12):
 *   - what a place is, is decided here and never by its own system;
 *   - only a warehouse reads what the shops sell, and never an amount;
 *   - it is in the stock, the moves and what to look into, and in no
 *     comparison of sales;
 *   - the owner orders goods from the console, the sender answers, and only
 *     the owner may withdraw;
 *   - an owner without a warehouse reads nothing of all this.
 */
class WarehouseTest extends TestCase
{
    use RefreshDatabase;

    private Body $owner;

    private User $boss;

    /** @var array<string, array{shop: Institution, key: string, secret: string}> */
    private array $places = [];

    protected function setUp(): void
    {
        parent::setUp();
        // A Tuesday at noon: every place open, and nothing depends on the hour the tests run.
        $this->travelTo('2026-12-29 11:00:00');
        BodyContext::flush();
        BodyHost::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->owner = $this->body('Maison Bois Royal (demo)');
        foreach (['douala' => 'Douala', 'yaounde' => 'Yaoundé'] as $k => $town) {
            $this->places[$k] = $this->place('Maison Bois Royal '.$town.' (demo)');
        }
        $this->boss = $this->person('Owner', 'body_admin');
    }

    // ------------------------------------------------------------- helpers

    private function body(string $name, string $sector = 'business', ?Body $in = null): Body
    {
        return Body::create(['name' => $name, 'type' => 'Group', 'sector' => $sector, 'parent_body_id' => $in?->id, 'country' => 'Cameroon', 'currency' => 'XAF', 'fiscal_year_start_month' => 1]);
    }

    private function place(string $name, bool $warehouse = false, ?Body $body = null): array
    {
        $shop = Institution::withoutBodyScope()->create(['body_id' => ($body ?? $this->owner)->id, 'name' => $name, 'type' => 'business', 'system' => 'posinnova',
            'warehouse_since' => $warehouse ? now()->subDays(60) : null]);
        $issued = InstitutionCredential::issue($shop, 'Test');

        return ['shop' => $shop, 'key' => $issued['credential']->key_id, 'secret' => $issued['secret']];
    }

    private function warehouse(string $key = 'warehouse', string $name = 'Maison Bois Royal Warehouse (demo)'): Institution
    {
        return ($this->places[$key] = $this->place($name, true))['shop'];
    }

    private function person(string $name, string $role, ?Institution $only = null, ?Body $body = null): User
    {
        $user = User::create(['name' => $name, 'email' => Str::slug($name).'@example.test', 'password' => 'password', 'role' => $role, 'body_id' => ($body ?? $this->owner)->id, 'institution_id' => $only?->id]);
        $user->roles()->sync([Role::where('name', $role)->value('id')]);

        return $user;
    }

    /** A person with these permissions and no others. */
    private function personWith(string $name, array $permissions): User
    {
        $role = Role::create(['name' => Str::slug($name), 'display_name' => $name, 'body_id' => $this->owner->id]);
        $role->permissions()->sync(\App\Models\Permission::whereIn('name', $permissions)->pluck('id'));
        $user = User::create(['name' => $name, 'email' => Str::slug($name).'@example.test', 'password' => 'password', 'role' => 'viewer', 'body_id' => $this->owner->id]);
        $user->roles()->sync([$role->id]);

        return $user;
    }

    private function ref(string $who): string
    {
        return $this->places[$who]['shop']->uuid;
    }

    private function headers(array $s, string $ts, string $sig): array
    {
        return [
            'HTTP_'.str_replace('-', '_', strtoupper(Sig::KEY_HEADER)) => $s['key'],
            'HTTP_'.str_replace('-', '_', strtoupper(Sig::TIMESTAMP_HEADER)) => $ts,
            'HTTP_'.str_replace('-', '_', strtoupper(Sig::SIGNATURE_HEADER)) => $sig,
            'CONTENT_TYPE' => 'application/json',
        ];
    }

    /** A place's system has no session: whoever is signed in here is not the one who calls. */
    private function asSystem(\Closure $call): TestResponse
    {
        $was = auth()->user();
        auth()->logout();
        BodyContext::flush();
        $answer = $call();
        if ($was) {
            $this->actingAs($was);
        }
        BodyContext::flush();

        return $answer;
    }

    private function send(string $who, string $path, array $doc): TestResponse
    {
        $s = $this->places[$who];
        $json = Canonical::encode($doc);
        $ts = now()->toIso8601String();

        return $this->asSystem(fn () => $this->call('POST', '/api/v1/'.$path, [], [], [], $this->headers($s, $ts, Signer::signRaw($json, $ts, $s['secret'])), $json));
    }

    private function getSigned(string $who, string $path): TestResponse
    {
        $s = $this->places[$who];
        $ts = now()->toIso8601String();

        return $this->asSystem(fn () => $this->call('GET', '/api/v1/'.$path, [], [], [], $this->headers($s, $ts, Signer::signRaw(Indicators::signedTarget('GET', '/api/v1/'.$path), $ts, $s['secret']))));
    }

    private function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(base_path('packages/reporting-contract/fixtures/shops/'.$name.'.json')), true);
    }

    private static function stamp(): string
    {
        return now()->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /** @param  array<string, array<string, mixed>>  $items  code => what differs from the pattern */
    private function stock(string $who, array $items, ?string $role = null): TestResponse
    {
        $doc = $this->fixture('stock');
        $pattern = $doc['items'][0];
        $doc['institution_ref'] = $this->ref($who);
        $doc['generated_at'] = self::stamp();
        $doc['items'] = [];
        foreach ($items as $sku => $change) {
            $doc['items'][] = array_replace($pattern, ['sku' => $sku, 'name' => 'Product '.$sku, 'alert' => null, 'last_sold' => null], $change);
        }
        if ($role) {
            $doc['role'] = $role;
        }

        return $this->send($who, 'stock', $doc)->assertStatus(202);
    }

    /** Thirty days of trade, each with this much sold. */
    private function trade(string $who, float $amount, ?string $role = null): TestResponse
    {
        $doc = $this->fixture('trade');
        $doc['institution_ref'] = $this->ref($who);
        $doc['generated_at'] = self::stamp();
        $doc['now']['as_of'] = $doc['generated_at'];
        $pattern = $doc['days'][0];
        $doc['days'] = [];
        for ($i = 30; $i >= 0; $i--) {
            $day = $pattern;
            $day['date'] = now('Africa/Douala')->subDays($i)->toDateString();
            $day['ended'] = $i > 0;
            $day['sales'] = array_replace($day['sales'], ['count' => $amount > 0 ? 3 : 0, 'amount' => number_format($amount, 2, '.', ''), 'cost' => number_format($amount * 0.6, 2, '.', '')]);
            $day['checks'] = array_map(fn () => ['count' => 0, 'amount' => '0.00'], $day['checks']);
            if ($amount <= 0) {
                $day['categories'] = [];
                $day['sellers'] = [];
            }
            $doc['days'][] = $day;
        }
        if ($role) {
            $doc['role'] = $role;
        }

        return $this->send($who, 'trade', $doc)->assertStatus(202);
    }

    private function moveDoc(BranchMove $move, string $state, string $by, array $change = []): array
    {
        return array_replace($this->fixture('move-ask'), [
            'id' => $move->uuid, 'kind' => $move->kind, 'institution_ref' => $this->ref($by), 'from_ref' => $move->from->uuid, 'to_ref' => $move->to->uuid,
            'state' => $state, 'at' => self::stamp(), 'note' => null, 'lines' => $move->lines,
        ], $change);
    }

    private function service(): BusinessService
    {
        return new BusinessService;
    }

    private function onlyMove(): BranchMove
    {
        return BranchMove::withoutGlobalScopes()->sole();
    }

    /** @param  array<string, string>  $lines  code => how many, as typed */
    private function order(array $lines, string $from = 'warehouse', string $to = 'douala', array $change = []): TestResponse
    {
        return $this->post(route('body.business.order.store'), array_replace([
            'id' => (string) Str::uuid(), 'from' => $this->ref($from), 'to' => $this->ref($to), 'note' => '',
            'lines' => array_map(fn ($sku, $qty) => ['sku' => $sku, 'qty' => $qty], array_map('strval', array_keys($lines)), array_values($lines)),
        ], $change));
    }

    /** The page as it is read, with plain spaces. */
    private function text(string $url): string
    {
        $html = preg_replace('~<(script|style|title)\b.*?</\1>|<!--.*?-->~s', '', $this->get($url)->assertOk()->getContent());

        return self::plain(trim(preg_replace('~\s+~u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES))));
    }

    private static function plain(string $text): string
    {
        return str_replace(["\u{00A0}", "\u{202F}"], ' ', $text);
    }

    private static function amount(float $v): string
    {
        return self::plain(money_text($v));
    }

    // ------------------------------------------------- what a place is

    public function test_the_console_decides_what_a_place_is_and_says_where_its_system_disagrees(): void
    {
        $this->actingAs($this->boss);
        $shop = $this->places['douala']['shop'];
        $form = ['body_id' => $this->owner->id, 'name' => $shop->name, 'type' => 'business', 'system' => 'posinnova', 'connectivity_mode' => 'push', 'contract_version' => '1.12', 'is_active' => 1];

        // Its own system calls itself a warehouse: that alone changes nothing here.
        $this->stock('douala', ['SOFA' => []], 'warehouse');
        $this->assertFalse($shop->fresh()->isWarehouse());
        $this->assertStringContainsString('Its own system says it is a warehouse, but this console has it as a branch that sells.', $this->text(route('body.manage.institutions.show', $shop)));
        $this->assertContains('Warehouse or branch?', array_column($this->service()->checks(), 'what'));

        // Set here.
        $this->get(route('body.manage.institutions.edit', $shop))->assertOk()->assertSee('Branch or warehouse')->assertSee('A warehouse: it sends goods to the branches, and sells nothing');
        $this->put(route('body.manage.institutions.update', $shop), $form + ['place' => 'warehouse'])->assertSessionHasNoErrors();
        $since = $shop->fresh()->warehouse_since;
        $this->assertNotNull($since);
        $this->assertStringNotContainsString('Its own system says', $this->text(route('body.manage.institutions.show', $shop)));
        $this->assertStringContainsString('Warehouse · Maison Bois Royal', $this->text(route('body.institutions.show', $shop)));

        // Another change leaves the moment as it was, with the field sent again or not at all.
        $this->travel(3)->days();
        $this->put(route('body.manage.institutions.update', $shop), ['city' => 'Douala'] + $form + ['place' => 'warehouse'])->assertSessionHasNoErrors();
        $this->put(route('body.manage.institutions.update', $shop), ['city' => 'Bonabéri'] + $form)->assertSessionHasNoErrors();
        $this->assertTrue($since->equalTo($shop->fresh()->warehouse_since));
        $this->assertSame('Bonabéri', $shop->fresh()->city);

        // And a branch again.
        $this->put(route('body.manage.institutions.update', $shop), $form + ['place' => 'shop'])->assertSessionHasNoErrors();
        $this->assertNull($shop->fresh()->warehouse_since);
    }

    public function test_only_a_business_has_a_warehouse(): void
    {
        $schools = $this->body('Diocese', 'schools');
        $operator = User::create(['name' => 'Operator', 'email' => 'operator@example.test', 'password' => 'password', 'role' => 'super_admin', 'body_id' => null]);
        $form = ['body_id' => $schools->id, 'name' => 'St Jerome', 'type' => 'secondary', 'system' => 'edutrustshsm', 'connectivity_mode' => 'push', 'contract_version' => '1.12', 'is_active' => 1];

        $this->actingAs($operator)->post(route('admin.institutions.store'), $form + ['place' => 'warehouse'])->assertSessionHasErrors('place');
        $this->post(route('admin.institutions.store'), $form + ['place' => 'shop'])->assertSessionHasNoErrors();
        $this->assertNull(Institution::withoutBodyScope()->where('name', 'St Jerome')->first()->warehouse_since);

        // A business one: added as a warehouse at once.
        $this->post(route('admin.institutions.store'), ['body_id' => $this->owner->id, 'name' => 'Dépôt', 'type' => 'business', 'system' => 'posinnova', 'place' => 'warehouse'] + $form)->assertSessionHasNoErrors();
        $this->assertTrue(Institution::withoutBodyScope()->where('name', 'Dépôt')->first()->isWarehouse());

        // A school's form does not ask.
        $this->actingAs($this->person('Secretary', 'body_admin', null, $schools))->get(route('body.manage.institutions.create'))->assertOk()->assertDontSee('arehouse');
    }

    // ------------------------------------------------- what the places read

    public function test_only_a_warehouse_reads_what_the_shops_sell_and_never_an_amount(): void
    {
        $this->warehouse();
        $this->stock('douala', ['SOFA' => ['qty' => '4', 'sold_30' => '5', 'sold_90' => '9', 'on_order' => '1', 'alert' => '2'], 'BED' => ['qty' => '1.5']]);
        $this->stock('warehouse', ['SOFA' => ['qty' => '40', 'sold_30' => '0']], 'warehouse');

        $read = $this->getSigned('warehouse', 'sister-stock')->assertOk();
        $douala = collect($read->json('branches'))->firstWhere('ref', $this->ref('douala'));
        $this->assertSame('shop', $douala['role']);
        $this->assertSame(['sku' => 'SOFA', 'name' => 'Product SOFA', 'qty' => '4', 'sold_30' => '5', 'sold_90' => '9', 'on_order' => '1', 'alert' => '2'], collect($douala['items'])->firstWhere('sku', 'SOFA'));
        $this->assertNull(collect($douala['items'])->firstWhere('sku', 'BED')['alert']);
        foreach (['210000', '350000', 'cost', 'price'] as $money) {
            $this->assertStringNotContainsString($money, $read->getContent());
        }

        // A shop reads what it always did, and which of them is the warehouse.
        $read = $this->getSigned('yaounde', 'sister-stock')->assertOk();
        $warehouse = collect($read->json('branches'))->firstWhere('ref', $this->ref('warehouse'));
        $this->assertSame('warehouse', $warehouse['role']);
        $this->assertSame([['sku' => 'SOFA', 'name' => 'Product SOFA', 'qty' => '40']], $warehouse['items']);
        $this->assertStringNotContainsString('sold_', $read->getContent());

        // A shop that calls itself a warehouse reads no more for it.
        $this->stock('yaounde', ['SOFA' => []], 'warehouse');
        $this->assertStringNotContainsString('sold_', $this->getSigned('yaounde', 'sister-stock')->assertOk()->getContent());

        // The owner stops sharing: nobody reads, the warehouse included.
        $this->owner->update(['share_stock' => false]);
        $this->getSigned('warehouse', 'sister-stock')->assertStatus(403);
        $this->getSigned('yaounde', 'sister-stock')->assertStatus(403);
    }

    // ------------------------------------------------- the owner's order

    public function test_the_owner_orders_goods_and_the_warehouse_sends_less(): void
    {
        $this->warehouse();
        $this->stock('warehouse', ['SOFA' => ['qty' => '40'], 'TILE' => ['qty' => '12.5']], 'warehouse');
        $this->stock('douala', ['SOFA' => ['qty' => '1', 'sold_30' => '6']]);

        $this->actingAs($this->boss)->get(route('body.business.order'))->assertOk()->assertSee('Give the order')->assertSee('Product TILE');
        $this->order(['sofa' => '6', 'TILE' => '2,5'], change: ['note' => 'Before Saturday please'])->assertRedirect(route('body.business.moves'))->assertSessionHas('success');

        $move = $this->onlyMove();
        $this->assertSame(['ask', 'asked', 'owner'], [$move->kind, $move->state, $move->origin]);
        $this->assertSame([$this->places['warehouse']['shop']->id, $this->places['douala']['shop']->id, $this->places['douala']['shop']->id], [$move->from_institution_id, $move->to_institution_id, $move->started_by_institution_id]);
        // As the sender writes the code, whatever was typed; no cost, which is not the console's to say.
        $this->assertSame([['sku' => 'SOFA', 'name' => 'Product SOFA', 'qty' => '6'], ['sku' => 'TILE', 'name' => 'Product TILE', 'qty' => '2.5']], $move->lines);
        $this->assertStringContainsString('ordered here by Owner', $this->text(route('body.business.moves')));
        $this->assertStringContainsString('ordered 2 products to be sent from Maison Bois Royal Warehouse (demo) to Maison Bois Royal Douala (demo)', $this->text(route('body.activity', ['kind' => 'changes'])));

        // Both ends read it, in the shape the contract gives.
        foreach (['warehouse', 'douala'] as $who) {
            $doc = $this->getSigned($who, 'moves')->assertOk()->json('moves.0');
            $this->assertSame(array_keys($this->fixture('moves-owner-order')['moves'][0]), array_keys($doc));
            $this->assertSame(['owner', $this->ref('douala'), ['staff_number' => null, 'name' => 'Owner'], 'Before Saturday please'], [$doc['origin'], $doc['started_by'], $doc['by'], $doc['note']]);
        }

        // The shop did not ask for it, so it cannot take it back.
        $answer = $this->send('douala', 'moves', $this->moveDoc($move, 'cancelled', 'douala'))->assertStatus(409);
        $this->assertStringContainsString('only the owner can withdraw it', $answer->json('message'));

        // What really leaves: four, with their cost.
        $this->send('warehouse', 'moves', $this->moveDoc($move, 'sent', 'warehouse', ['lines' => [['sku' => 'SOFA', 'name' => 'Product SOFA', 'qty' => '4', 'cost' => '200000.00']]]))->assertOk();
        $page = $this->text(route('body.business.moves'));
        $this->assertStringContainsString('Product SOFA: 4 sent of 6 ordered', $page);
        $this->assertStringContainsString('Product TILE: none sent of 2.5 ordered', $page);
        $this->assertStringNotContainsString('Withdraw the order', $page);

        // Too late to withdraw it.
        $this->post(route('body.business.order.withdraw', $move))->assertSessionHas('error');
        $this->assertSame('sent', $move->fresh()->state);
    }

    public function test_an_order_is_checked_against_what_the_sender_holds(): void
    {
        $this->warehouse();
        $this->stock('warehouse', ['SOFA' => ['qty' => '10'], 'BED' => ['qty' => '0'], 'LAMP' => ['qty' => '3']], 'warehouse');
        $this->actingAs($this->boss);

        foreach ([
            [['SOFA' => '11'], 'has 10 not yet promised, so 11 cannot be sent'],
            [['SOFA' => '0'], 'write how many, above zero'],
            [['SOFA' => '-3'], 'write how many, above zero'],
            [['SOFA' => '1e3'], 'write how many, above zero'],
            [['SOFA' => ''], 'write how many, above zero'],
            [['SOFA' => '1.2345'], 'write how many, above zero'],
            [['BED' => '1'], 'has none left that is not promised'],
            [['CHAIR' => '1'], 'CHAIR is not in the stock list of Warehouse'],
        ] as [$lines, $says]) {
            $this->order($lines)->assertSessionHasErrors('lines');
            $this->assertStringContainsString($says, implode(' ', session('errors')->get('lines')), json_encode($lines));
        }
        $this->order([])->assertSessionHasErrors('lines');
        $this->order(['SOFA' => '1'], to: 'warehouse')->assertSessionHasErrors('to');
        $this->order(['SOFA' => '1'], change: ['to' => (string) Str::uuid()])->assertSessionHasErrors('to');
        $this->order(['SOFA' => '1'], change: ['from' => $this->ref('yaounde')])->assertSessionHasErrors('from');
        $this->order(['SOFA' => '1'], change: ['id' => 'one'])->assertSessionHasErrors('id');
        $this->order(['SOFA' => '1'], change: ['note' => str_repeat('a', 501)])->assertSessionHasErrors('note');
        $this->order(['SOFA' => '1'], change: ['lines' => 'SOFA'])->assertSessionHasErrors('lines');
        $this->order(['SOFA' => '1'], change: ['lines' => [['sku' => ['SOFA'], 'qty' => ['1']]]])->assertSessionHasErrors();
        $this->assertSame(0, BranchMove::withoutGlobalScopes()->count());

        // What is promised is no longer free, and the same product twice is one line.
        $this->order(['SOFA' => '4', 'sofa' => '3'])->assertSessionHasNoErrors();
        $this->assertSame('7', $this->onlyMove()->lines[0]['qty']);
        $this->order(['SOFA' => '4'], to: 'yaounde')->assertSessionHasErrors('lines');
        $this->order(['SOFA' => '3'], to: 'yaounde')->assertSessionHasNoErrors();

        // The page that comes back keeps what was typed.
        $this->from(route('body.business.order'))->followingRedirects()->order(['LAMP' => '5'], to: 'yaounde')->assertOk()
            ->assertSee('has 3 not yet promised, so 5 cannot be sent')->assertSee('"lines":[{"sku":"LAMP","qty":"5"}]', false);
    }

    public function test_the_same_form_sent_twice_is_one_order(): void
    {
        $this->warehouse();
        $this->stock('warehouse', ['SOFA' => ['qty' => '10']], 'warehouse');
        $this->actingAs($this->boss);
        $id = (string) Str::uuid();

        $this->order(['SOFA' => '2'], change: ['id' => $id])->assertSessionHas('success');
        $this->order(['SOFA' => '2'], change: ['id' => strtoupper($id)])->assertRedirect(route('body.business.moves'))->assertSessionHas('success', 'This order was already given.');
        $this->assertSame(1, BranchMove::withoutGlobalScopes()->count());
        $this->assertSame(1, AuditLog::where('action', 'goods.ordered')->count());
    }

    public function test_withdrawn_when_the_goods_had_already_left_is_told_as_it_was(): void
    {
        $this->warehouse();
        $this->stock('warehouse', ['SOFA' => ['qty' => '10']], 'warehouse');
        $this->actingAs($this->boss);
        $this->order(['SOFA' => '2']);
        $move = $this->onlyMove();

        $this->assertStringContainsString('Withdraw the order', $this->text(route('body.business.moves')));
        $this->post(route('body.business.order.withdraw', $move))->assertSessionHas('success');
        $this->assertSame('cancelled', $move->fresh()->state);
        $this->assertNotNull($move->fresh()->closed_at);
        $this->assertSame(['asked', 'cancelled'], array_column($move->fresh()->history, 'state'));
        $this->assertSame(1, AuditLog::where('action', 'goods.withdrawn')->count());
        // Twice says so, and changes nothing.
        $this->post(route('body.business.order.withdraw', $move))->assertSessionHas('error');

        // The van had left before the warehouse read it.
        $this->travel(5)->minutes();
        $this->send('warehouse', 'moves', $this->moveDoc($move->fresh(), 'sent', 'warehouse'))->assertOk()->assertJsonPath('move.state', 'sent');
        $this->assertNull($move->fresh()->closed_at);
        $this->assertStringContainsString('It was withdrawn, but had already left.', $this->text(route('body.business.moves')));
        $check = collect($this->service()->checks())->firstWhere('what', 'Withdrawn after the goods had left');
        $this->assertStringContainsString('Douala has them to receive, or to send back.', $check['detail']);

        $this->send('douala', 'moves', $this->moveDoc($move->fresh(), 'received', 'douala', ['lines' => [['sku' => 'SOFA', 'name' => 'Product SOFA', 'qty' => '2', 'received_qty' => '2']]]))->assertOk();
        $this->assertStringContainsString('they were received', collect($this->service()->checks())->firstWhere('what', 'Withdrawn after the goods had left')['detail']);
    }

    public function test_a_shops_own_request_is_not_the_owners_to_withdraw(): void
    {
        $this->warehouse();
        $this->stock('warehouse', ['SOFA' => ['qty' => '10']], 'warehouse');
        $id = (string) Str::uuid();
        $doc = array_replace($this->fixture('move-ask'), ['id' => $id, 'institution_ref' => $this->ref('douala'), 'from_ref' => $this->ref('warehouse'), 'to_ref' => $this->ref('douala')]);
        $this->send('douala', 'moves', $doc)->assertStatus(202)->assertJsonPath('move.origin', null);

        $this->actingAs($this->boss)->post(route('body.business.order.withdraw', $id))->assertNotFound();
        $this->assertStringNotContainsString('Withdraw the order', $this->text(route('body.business.moves')));
        $this->send('douala', 'moves', array_replace($doc, ['state' => 'cancelled']))->assertOk();
    }

    public function test_an_order_refused_or_left_unanswered_is_something_to_look_into(): void
    {
        $this->warehouse();
        $this->stock('warehouse', ['SOFA' => ['qty' => '10'], 'BED' => ['qty' => '5']], 'warehouse');
        $this->actingAs($this->boss);
        $this->order(['SOFA' => '2']);
        $this->order(['BED' => '1'], to: 'yaounde');
        $sofa = BranchMove::withoutGlobalScopes()->orderBy('id')->first();

        $this->send('warehouse', 'moves', $this->moveDoc($sofa, 'refused', 'warehouse', ['note' => 'Damaged by water']))->assertOk();
        $this->travel(3)->days();
        $checks = collect($this->service()->checks());
        $this->assertStringContainsString('Warehouse did not send what was ordered here. “Damaged by water”', $checks->firstWhere('what', 'Your order refused')['detail']);
        $this->assertSame('Ordered here 3 days ago, not sent and not refused yet.', $checks->firstWhere('what', 'Your order unanswered')['detail']);
    }

    // ------------------------------------------------- who may order

    public function test_the_right_to_order_is_asked_on_every_page_and_step(): void
    {
        $this->warehouse();
        $this->stock('warehouse', ['SOFA' => ['qty' => '10']], 'warehouse');

        // With the pages and not the right: no button, no page.
        $this->actingAs($this->personWith('Accountant', ['institution.view', 'finance.view']));
        foreach (['/body', route('body.business.stock'), route('body.business.moves')] as $url) {
            $this->get($url)->assertOk()->assertDontSee(route('body.business.order'), false)->assertDontSee('Send goods');
        }
        $this->get(route('body.business.order'))->assertForbidden();
        $this->order(['SOFA' => '1'])->assertForbidden();

        // With the right, and no sight of the money: an order.
        $this->actingAs($this->personWith('Stock manager', ['institution.view', 'goods.order']));
        $this->order(['SOFA' => '1'])->assertSessionHasNoErrors();

        // Held to one place: not even with the right.
        $this->actingAs($this->person('Branch head', 'body_admin', $this->places['douala']['shop']));
        $this->get(route('body.business.order'))->assertForbidden();
        $this->post(route('body.business.order.withdraw', $this->onlyMove()))->assertForbidden();
        $this->assertStringNotContainsString('Withdraw the order', $this->text(route('body.business.moves')));
        $this->assertSame('asked', $this->onlyMove()->state);
    }

    public function test_an_order_is_for_the_whole_business_and_for_its_own_owner(): void
    {
        $this->warehouse();
        $this->stock('warehouse', ['SOFA' => ['qty' => '10']], 'warehouse');
        $this->actingAs($this->boss)->order(['SOFA' => '1'])->assertSessionHasNoErrors();

        // In a part of the business: an order is kept with the whole.
        $part = $this->body('North', 'business', $this->owner);
        $this->places['garoua'] = $this->place('Garoua', false, $part);
        $this->places['maroua'] = $this->place('Maroua', false, $part);
        $this->actingAs($this->person('Regional head', 'body_admin', null, $part));
        BodyContext::flush();
        $this->get(route('body.business.order'))->assertNotFound();
        $this->get(route('body.business.moves'))->assertOk()->assertDontSee('Send goods');

        // Another owner reaches none of it.
        $other = $this->body('Another shop');
        $this->places['x1'] = $this->place('Buea', false, $other);
        $this->places['x2'] = $this->place('Limbe', false, $other);
        $this->stock('x1', ['SOFA' => ['qty' => '10']]);
        $this->actingAs($this->person('Stranger', 'body_admin', null, $other));
        BodyContext::flush();
        $this->post(route('body.business.order.withdraw', $this->onlyMove()))->assertNotFound();
        $this->order(['SOFA' => '1'])->assertSessionHasErrors('from');
        $this->order(['SOFA' => '1'], from: 'x1')->assertSessionHasErrors('to');
        $this->get(route('body.business.order'))->assertOk()->assertDontSee('Douala');

        // A console of schools has no such page.
        $this->actingAs($this->person('Secretary', 'body_admin', null, $this->body('Diocese', 'schools')));
        BodyContext::flush();
        $this->get(route('body.business.order'))->assertNotFound();
        $this->assertSame(1, BranchMove::withoutGlobalScopes()->count());
    }

    public function test_the_right_is_offered_to_owners_only(): void
    {
        $this->actingAs($this->boss)->get(route('body.manage.roles.create'))->assertOk()->assertSee('Order goods to be sent from one place to another');
        $this->actingAs($this->person('Secretary', 'body_admin', null, $this->body('Diocese', 'schools')));
        BodyContext::flush();
        $this->get(route('body.manage.roles.create'))->assertOk()->assertDontSee('Order goods to be sent');
    }

    // ------------------------------------------------- the figures

    public function test_a_warehouse_is_in_the_stock_and_in_no_comparison_of_sales(): void
    {
        $this->warehouse();
        $this->trade('douala', 1000000);
        $this->trade('yaounde', 400000);
        $this->trade('warehouse', 0, 'warehouse');
        $this->stock('douala', ['SOFA' => ['qty' => '1', 'sold_30' => '6'], 'BED' => ['qty' => '20', 'sold_30' => '2']]);
        $this->stock('yaounde', ['SOFA' => ['qty' => '9', 'sold_30' => '0'], 'BED' => ['qty' => '0', 'sold_30' => '3']]);
        $this->stock('warehouse', ['SOFA' => ['qty' => '4', 'sold_30' => '0', 'price' => '999999.00'], 'LAMP' => ['qty' => '100']], 'warehouse');
        $this->actingAs($this->boss);

        $svc = $this->service();
        $this->assertSame(['Douala', 'Yaoundé'], $svc->shops()->map(fn ($s) => $svc->shortName($s))->all());
        $this->assertSame(['Douala', 'Yaoundé', 'Warehouse'], $svc->places()->map(fn ($s) => $svc->shortName($s))->all());
        $this->assertCount(2, $svc->today());
        $this->assertCount(2, $svc->sales(30)['byShop']);
        $this->assertSame([], $svc->sales(30)['former']);

        // The warehouse gives first, all it has; a branch what it can spare; and nothing sleeps in a warehouse.
        $advice = collect($svc->stock()['advice']);
        $this->assertSame([
            'Send 4 Product SOFA from Warehouse to Douala: Warehouse holds 4; Douala sold 6 in 30 days and has 1 left.',
            'Move 1 Product SOFA from Yaoundé to Douala: Yaoundé sold 0 in 90 days and holds 9; Douala sold 6 in 30 days and has 1 left.',
        ], $advice->where('sku', 'SOFA')->where('kind', 'move')->pluck('text')->values()->all());
        $this->assertCount(0, $advice->where('sku', 'LAMP'));
        // Nor has it a price: what it writes there is in no comparison.
        $this->assertCount(0, $advice->where('sku', 'SOFA')->where('kind', 'price'));

        $home = $this->text('/body');
        $this->assertStringContainsString('2 branches · 1 warehouse', $home);
        $this->assertStringContainsString('The warehouse Warehouse last heard', $home);
        // 1 + 20 + 9 + 4 + 100 at 210 000.
        $this->assertStringContainsString('All your stock, at cost '.self::amount(134 * 210000), $home);
        $this->assertStringContainsString('Order it', $home);

        $stock = $this->text(route('body.business.stock'));
        $this->assertStringContainsString('warehouse · held', $stock);
        $this->assertStringContainsString('The warehouse also reads how many of each product every branch sells', $stock);
        $this->assertStringNotContainsString(self::amount(999999), $stock);
        $this->assertStringNotContainsString('Warehouse', $this->text(route('body.business.sales')));

        // The advice opens the order with the line in it.
        $link = route('body.business.order', ['from' => $this->ref('warehouse'), 'to' => $this->ref('douala'), 'sku' => 'SOFA', 'qty' => '4']);
        $this->get(route('body.business.stock'))->assertSee($link);
        $this->get($link)->assertOk()->assertSee('"lines":[{"sku":"SOFA","qty":"4"}]', false)
            ->assertSee('"suggested":{"'.$this->ref('douala').'":[{"sku":"SOFA","qty":"4"}]}', false);
    }

    public function test_a_load_on_the_road_is_counted_once_and_shown_where_it_is(): void
    {
        $this->warehouse();
        $list = fn (string $who, string $qty) => $this->stock($who, ['SOFA' => ['qty' => $qty, 'cost' => '1000.00', 'sold_30' => $who === 'douala' ? '6' : '0']], $who === 'warehouse' ? 'warehouse' : null);
        $total = function () {
            $s = $this->service()->stock(true);

            return array_sum($s['value']) + $s['road']['value'];
        };
        $at = fn (string $who, string $what) => $this->service()->stock()['rows'][0]['at'][$this->places[$who]['shop']->id][$what];
        $list('warehouse', '10');
        $list('douala', '1');
        $this->actingAs($this->boss);
        $this->assertSame(11000.0, $total());

        // Ordered: still in the warehouse, and promised. Nothing more is advised.
        $this->travel(1)->minutes();
        $this->order(['SOFA' => '5']);
        $move = $this->onlyMove();
        $this->assertSame(11000.0, $total());
        $this->assertSame([5.0, 5.0], [$at('warehouse', 'promised'), $at('douala', 'coming')]);
        $this->assertSame([], $this->service()->stock()['advice']);

        // Sent, before the warehouse's next list: the old list still counts them.
        $this->travel(1)->minutes();
        $this->send('warehouse', 'moves', $this->moveDoc($move, 'sent', 'warehouse', ['lines' => [['sku' => 'SOFA', 'name' => 'Product SOFA', 'qty' => '5', 'cost' => '1000.00']]]))->assertOk();
        $this->assertSame(11000.0, $total());
        $this->assertSame(5.0, $at('warehouse', 'promised'));

        // Its next list: they are on the road.
        $this->travel(1)->minutes();
        $list('warehouse', '5');
        $this->assertSame(11000.0, $total());
        $this->assertSame(['value' => 5000.0, 'unknown' => 0, 'moves' => 1], $this->service()->stock()['road']);
        $this->assertSame(0.0, $at('warehouse', 'promised'));

        // One is missing on arrival, and Douala's list is not there yet: four are still on their way into it.
        $this->travel(1)->minutes();
        $this->send('douala', 'moves', $this->moveDoc($move->fresh(), 'received', 'douala', ['lines' => [['sku' => 'SOFA', 'name' => 'Product SOFA', 'qty' => '5', 'cost' => '1000.00', 'received_qty' => '4']]]))->assertOk();
        $this->assertSame(10000.0, $total());
        $this->assertSame(4.0, $at('douala', 'coming'));

        $this->travel(1)->minutes();
        $list('douala', '5');
        $this->assertSame(10000.0, $total());
        $this->assertSame(0, $this->service()->stock()['road']['moves']);

        $svc = $this->service();
        $card = $svc->warehouseCards($svc->stock(true), true)[0];
        $this->assertSame([5000.0, 0, 0, 1, ['1 × Product SOFA'], 1000.0], [$card['value'], $card['to_answer'], $card['road'], $card['lost'], $card['lost_goods'], $card['lost_value']]);
        $this->assertStringContainsString('1 × Product SOFA · '.self::amount(1000), $this->text('/body'));
    }

    public function test_goods_sent_without_their_cost_are_said_to_be_unknown(): void
    {
        $this->warehouse();
        $this->stock('warehouse', ['SOFA' => ['qty' => '10']], 'warehouse');
        $this->actingAs($this->boss);
        $this->travel(1)->minutes();
        $this->order(['SOFA' => '5']);
        $this->travel(1)->minutes();
        $this->send('warehouse', 'moves', $this->moveDoc($this->onlyMove(), 'sent', 'warehouse'))->assertOk();
        $this->travel(1)->minutes();
        $this->stock('warehouse', ['SOFA' => ['qty' => '5']], 'warehouse');

        $home = $this->text('/body');
        $this->assertStringContainsString('1 load value not known', $home);
        $this->assertStringContainsString('and 1 product sent without its cost', $home);
    }

    public function test_a_branch_that_became_a_warehouse_is_left_out_and_said(): void
    {
        $this->trade('douala', 1000000);
        $this->trade('yaounde', 400000);
        $this->places['yaounde']['shop']->update(['warehouse_since' => now()->subDays(4)]);
        $this->actingAs($this->boss);

        $svc = $this->service();
        $this->assertCount(1, $svc->sales(30)['byShop']);
        $this->assertStringContainsString('Yaoundé has been a warehouse since 25 December 2026, and is left out here with what it sold before.', $this->text(route('body.business.sales')));

        // What it sold as a branch is no fault; what it sells as a warehouse is one, on each whole day since.
        $checks = collect($svc->checks(30, true))->where('what', 'A warehouse that sold');
        $this->assertSame(['2026-12-29', '2026-12-28', '2026-12-27', '2026-12-26'], $checks->pluck('date')->values()->all());
        $this->assertStringContainsString('3 sales to customers, '.self::amount(400000), self::plain($checks->first()['detail']));
        $this->assertStringNotContainsString(self::amount(400000), self::plain(collect($this->service()->checks(30))->firstWhere('what', 'A warehouse that sold')['detail']));
        $this->assertCount(0, collect($svc->checks(30))->where('what', 'Sales well below the usual')->where('shop', 'Yaoundé'));
    }

    public function test_two_warehouses_and_four_shops(): void
    {
        $this->warehouse();
        $this->warehouse('depot', 'Maison Bois Royal Bonabéri (demo)');
        foreach (['bafoussam' => 'Bafoussam', 'kribi' => 'Kribi'] as $k => $town) {
            $this->places[$k] = $this->place('Maison Bois Royal '.$town.' (demo)');
        }
        foreach (['douala', 'yaounde', 'bafoussam', 'kribi'] as $i => $who) {
            $this->trade($who, 100000 * ($i + 1));
            $this->stock($who, ['SOFA' => ['qty' => '0', 'sold_30' => (string) ($i + 1)]]);
        }
        $this->stock('warehouse', ['SOFA' => ['qty' => '3']], 'warehouse');
        $this->stock('depot', ['SOFA' => ['qty' => '5']], 'warehouse');
        $this->actingAs($this->boss);

        $home = $this->text('/body');
        $this->assertStringContainsString('4 branches · 2 warehouses', $home);
        $this->assertStringContainsString('The warehouses', $home);
        $this->text(route('body.business.stock'));
        $this->text(route('body.business.sales'));
        $this->text(route('body.guide'));

        // Ten are wanted and eight are there: each is promised once, by the one that has it.
        $moves = collect($this->service()->stock()['advice'])->where('kind', 'move');
        $this->assertSame(8, $moves->sum('qty'));
        $this->assertSame([3, 5], $moves->groupBy('from')->sortKeys()->map->sum('qty')->values()->all());
        $this->assertStringNotContainsString('no branch can spare', collect($this->service()->stock()['advice'])->pluck('text')->implode(' '));
    }

    // ------------------------------------------------- who reads what

    public function test_no_amount_for_who_may_not_see_the_money(): void
    {
        $this->warehouse();
        $this->trade('douala', 1000000);
        $this->trade('warehouse', 777000, 'warehouse');
        $this->stock('warehouse', ['SOFA' => ['qty' => '10', 'cost' => '123000.00']], 'warehouse');
        $this->stock('douala', ['SOFA' => ['qty' => '0', 'sold_30' => '4', 'cost' => '123000.00']]);
        $this->actingAs($this->boss);
        $this->travel(1)->minutes();
        $this->order(['SOFA' => '5']);
        $this->travel(1)->minutes();
        $this->send('warehouse', 'moves', $this->moveDoc($this->onlyMove(), 'sent', 'warehouse', ['lines' => [['sku' => 'SOFA', 'name' => 'Product SOFA', 'qty' => '5', 'cost' => '123000.00']]]))->assertOk();

        $this->actingAs($this->personWith('Stock manager', ['institution.view', 'goods.order']));
        foreach (['/body', route('body.business.stock'), route('body.business.moves'), route('body.business.checks'), route('body.business.order'), route('body.guide')] as $url) {
            $text = $this->text($url);
            foreach (['123 000', '1 230 000', '615 000', '777 000', '350 000', 'at cost', 'FCFA'] as $money) {
                $this->assertStringNotContainsString($money, $text, $url);
            }
            // Nor in what the page's own script reads.
            $this->assertStringNotContainsString('123000', $this->get($url)->getContent(), $url);
        }
        $this->assertStringContainsString('Products held 1', $this->text('/body'));
        $this->assertStringContainsString('A warehouse only sends goods to the branches', $this->text(route('body.business.checks')));
    }

    public function test_an_owner_without_a_warehouse_reads_nothing_of_one(): void
    {
        config(['platform.page_help' => true]);
        $this->trade('douala', 1000000);
        $this->trade('yaounde', 400000);
        $this->stock('douala', ['SOFA' => ['qty' => '9', 'sold_30' => '0']]);
        $this->stock('yaounde', ['SOFA' => ['qty' => '0', 'sold_30' => '4']]);
        $this->actingAs($this->boss);

        foreach (['/body', route('body.business.sales'), route('body.business.stock'), route('body.business.moves'), route('body.business.checks'), route('body.guide'), route('body.business.order'), route('body.institutions.index')] as $url) {
            $this->assertStringNotContainsStringIgnoringCase('warehouse', $this->text($url), $url);
        }
        $this->assertStringContainsString('2 branches', $this->text('/body'));

        // Goods from a branch to a branch can be ordered all the same.
        $this->order(['SOFA' => '4'], from: 'douala', to: 'yaounde')->assertSessionHasNoErrors();
        $this->assertStringContainsString('ordered here by Owner', $this->text(route('body.business.moves')));
    }

    public function test_the_help_and_the_guide_speak_of_the_warehouse_to_who_has_one(): void
    {
        $this->warehouse();
        $this->actingAs($this->boss);
        $help = fn (string $route) => json_encode(PageHelp::for($route, 'business'), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('The warehouse has a card of its own', $help('body.dashboard'));
        $this->assertStringContainsString('Click “Order it” beside an advice', $help('body.business.stock'));
        $this->assertStringNotContainsString('Tell the branch manager to ask for or send', $help('body.business.stock'));
        $this->assertStringContainsString('Your warehouse does the same', $this->text(route('body.guide')));

        $this->actingAs($this->personWith('Accountant', ['institution.view', 'finance.view']));
        BodyContext::flush();
        $this->assertStringContainsString('Tell the branch manager to ask for or send', $help('body.business.stock'));
        $this->assertStringNotContainsString('Order it', $help('body.dashboard'));
        $this->assertStringNotContainsString('Send goods', $this->text(route('body.guide')));
    }

    public function test_the_assistant_is_told_which_place_is_the_warehouse(): void
    {
        $this->warehouse();
        $this->trade('douala', 1000000);
        $this->stock('warehouse', ['SOFA' => ['qty' => '10']], 'warehouse');
        $this->actingAs($this->boss);
        $this->order(['SOFA' => '1']);

        $brief = (new \ReflectionMethod(BodyAssistant::class, 'businessBrief'))->invoke(app(BodyAssistant::class), $this->boss, $this->owner);
        $this->assertSame(['Warehouse'], $brief['body']['warehouses']);
        $this->assertSame('Warehouse', $brief['warehouses_now'][0]['warehouse']);
        $this->assertArrayHasKey('Warehouse', $brief['stock_value_at_cost_by_branch']);
        $this->assertSame('ordered by the owner in this console', $brief['goods_between_branches'][0]['kind']);
        $this->assertCount(2, $brief['today_by_branch']);
        $this->assertArrayHasKey('to_look_into', $brief);
    }

    public function test_stop_sharing_says_what_it_does_to_the_warehouse(): void
    {
        $this->warehouse();
        $this->actingAs($this->boss)->post(route('body.business.share-stock'), ['share' => 0])->assertSessionHas('success', 'The branches no longer see each other\'s stock. The warehouse no longer reads what they hold and sell either.');
        $this->assertStringContainsString('The warehouse does not read what they hold or sell either.', $this->text(route('body.business.stock')));
    }
}
