<?php

namespace Tests\Feature\Warehouse;

use App\Http\Middleware\VerifyInstitutionSignature as Sig;
use App\Models\Body;
use App\Models\BranchMove;
use App\Models\Institution;
use App\Models\InstitutionCredential;
use App\Models\Permission;
use App\Models\ProductMatch;
use App\Models\Purchase;
use App\Models\Role;
use App\Models\User;
use App\Models\WarehouseEntry;
use App\Models\WarehouseProduct;
use App\Models\WarehouseStock;
use App\Services\Warehouse\Here;
use App\Services\Warehouse\Num;
use App\Services\Warehouse\Owner;
use App\Support\BodyContext;
use App\Support\BodyHost;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\ContractVersion;
use EdutrustPay\Contract\Indicators;
use EdutrustPay\Contract\Signer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * One owner ("Maison Bois Royal") with two branches that sell, Douala and
 * Yaoundé, each with its own system and key, and a warehouse kept in the
 * console. $this->boss has every right; storekeeper() has the platform's role.
 *
 * A Tuesday at noon in Douala, wherever and whenever the tests run.
 */
abstract class WarehouseCase extends TestCase
{
    use RefreshDatabase;

    protected Body $owner;

    protected User $boss;

    protected Institution $warehouse;

    protected Institution $douala;

    protected Institution $yaounde;

    /** @var array<int, array{key: string, secret: string}> the key of each branch's system, by institution id */
    protected array $keys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-29 11:00:00');
        BodyContext::flush();
        BodyHost::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->owner = $this->body('Maison Bois Royal (demo)');
        $this->douala = $this->branch('Maison Bois Royal Douala (demo)');
        $this->yaounde = $this->branch('Maison Bois Royal Yaoundé (demo)');
        $this->warehouse = $this->warehouseOf($this->owner, 'Maison Bois Royal Warehouse (demo)');
        $this->boss = $this->person('Owner', 'body_admin');
    }

    // --------------------------------------------------- places and people

    protected function body(string $name, string $sector = 'business', ?Body $in = null): Body
    {
        return Body::create(['name' => $name, 'type' => 'Group', 'sector' => $sector, 'parent_body_id' => $in?->id, 'country' => 'Cameroon', 'currency' => 'XAF', 'fiscal_year_start_month' => 1]);
    }

    protected function branch(string $name, ?Body $body = null): Institution
    {
        $shop = Institution::withoutBodyScope()->create(['body_id' => ($body ?? $this->owner)->id, 'name' => $name, 'type' => 'business', 'system' => 'posinnova']);
        $issued = InstitutionCredential::issue($shop, 'Test');
        $this->keys[$shop->id] = ['key' => $issued['credential']->key_id, 'secret' => $issued['secret']];

        return $shop;
    }

    protected function warehouseOf(Body $body, string $name): Institution
    {
        return Institution::withoutBodyScope()->create(['body_id' => $body->id, 'name' => $name, 'type' => 'business', 'system' => Institution::CONSOLE, 'warehouse_since' => now()]);
    }

    protected function person(string $name, string $role, ?Institution $only = null, ?Body $body = null): User
    {
        $user = User::create(['name' => $name, 'email' => Str::slug($name).'@example.test', 'password' => 'password', 'role' => $role, 'body_id' => ($body ?? $this->owner)->id, 'institution_id' => $only?->id]);
        $user->roles()->sync([Role::where('name', $role)->value('id')]);

        return $user;
    }

    /**
     * A person with these permissions and no others.
     *
     * @param  list<string>  $permissions
     */
    protected function personWith(string $name, array $permissions, ?Institution $only = null): User
    {
        $role = Role::create(['name' => Str::slug($name), 'display_name' => $name, 'body_id' => $this->owner->id]);
        $role->permissions()->sync(Permission::whereIn('name', $permissions)->pluck('id'));
        $user = User::create(['name' => $name, 'email' => Str::slug($name).'@example.test', 'password' => 'password', 'role' => 'viewer', 'body_id' => $this->owner->id, 'institution_id' => $only?->id]);
        $user->roles()->sync([$role->id]);

        return $user;
    }

    protected function storekeeper(?Institution $only = null): User
    {
        return $this->person('Storekeeper', 'storekeeper', $only);
    }

    /** Somebody signs in; what was remembered of whoever was there before is forgotten. */
    /** A page starts with nothing remembered from the one before, as it does on the server. */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            $route->flushController();
        }

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    protected function as(User $user): static
    {
        $this->actingAs($user);
        BodyContext::flush();

        return $this;
    }

    // ------------------------------------------------------ the warehouse

    /** The services as a page has them, for whoever is signed in (the owner when nobody is). */
    protected function here(?Institution $warehouse = null): Here
    {
        if (! auth()->user()) {
            $this->as($this->boss);
        }

        return new Here(Owner::of($warehouse ?? $this->warehouse), $warehouse ?? $this->warehouse, auth()->user());
    }

    /** @param  array<string, mixed>  $more */
    protected function product(string $sku, ?string $name = null, array $more = []): WarehouseProduct
    {
        return WarehouseProduct::create($more + ['body_id' => $this->owner->id, 'sku' => $sku, 'name' => $name ?? 'Product '.$sku, 'unit' => 'Pieces', 'price' => '1000.00']);
    }

    /** It is this product of that branch: said by a person, without asking whether the branch lists it. */
    protected function match(WarehouseProduct $product, Institution $branch, string $sku, ?string $name = null, ?string $itemId = null): ProductMatch
    {
        return ProductMatch::create(['warehouse_product_id' => $product->id, 'institution_id' => $branch->id, 'sku' => $sku, 'name' => $name ?? $product->name, 'item_id' => $itemId, 'confirmed_at' => now()]);
    }

    /** Bought and paid at once, without a supplier. */
    protected function buy(WarehouseProduct $product, string|int $qty, string|int $cost, ?Institution $warehouse = null): Purchase
    {
        $qty = Num::qty((string) $qty);
        $cost = Num::money((string) $cost);

        return $this->here($warehouse)->purchasing->buy($warehouse ?? $this->warehouse, ['uuid' => (string) Str::uuid(), 'supplier' => null, 'bought_on' => local_today()->toDateString()],
            [['product' => $product, 'qty' => $qty, 'cost' => $cost]], ['amount' => Num::cents($qty->multipliedBy($cost)), 'method' => 'cash', 'by' => null]);
    }

    protected function row(WarehouseProduct $product, ?Institution $warehouse = null): ?WarehouseStock
    {
        return WarehouseStock::query()->where('institution_id', ($warehouse ?? $this->warehouse)->id)->where('warehouse_product_id', $product->id)->first();
    }

    /** What the warehouse holds of it, and what that is worth; and that its books add up to the same. */
    protected function assertHeld(string $qty, string $value, WarehouseProduct $product, string $message = ''): void
    {
        $row = $this->row($product);
        $this->assertSame([$qty, $value], [Num::q($row->qty ?? '0'), Num::m($row->value ?? '0')], $message);
        $this->assertBooksAddUp();
    }

    /** Every balance is the sum of its entries, each entry says what was left, and none is below zero. */
    protected function assertBooksAddUp(): void
    {
        foreach (WarehouseStock::query()->get() as $row) {
            $qty = Num::of('0');
            $value = Num::of('0');
            foreach (WarehouseEntry::query()->where('institution_id', $row->institution_id)->where('warehouse_product_id', $row->warehouse_product_id)->orderBy('id')->get() as $e) {
                $qty = $qty->plus($e->qty);
                $value = $value->plus($e->value);
                $this->assertTrue($qty->isEqualTo($e->qty_after) && $value->isEqualTo($e->value_after), 'After entry '.$e->once.' the books say '.$e->qty_after.' / '.$e->value_after.', the entries '.$qty.' / '.$value);
                $this->assertFalse($qty->isNegative() || $value->isNegative(), 'Below zero after '.$e->once);
            }
            $this->assertTrue($qty->isEqualTo($row->qty) && $value->isEqualTo($row->value), 'Balance '.$row->qty.' / '.$row->value.', entries '.$qty.' / '.$value);
        }
    }

    /** @return list<string> the kinds of the entries of a product, oldest first */
    protected function kinds(WarehouseProduct $product): array
    {
        return WarehouseEntry::query()->where('warehouse_product_id', $product->id)->orderBy('id')->pluck('kind')->all();
    }

    protected function url(string $page, mixed ...$more): string
    {
        return route('body.warehouse.'.$page, ['warehouse' => $this->warehouse->uuid, ...$more]);
    }

    // ---------------------------------------------- the branches' systems

    /** A branch's system has no session: whoever is signed in here is not the one who calls. */
    protected function asSystem(\Closure $call): TestResponse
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

    private function headers(Institution $shop, string $ts, string $signature): array
    {
        return [
            'HTTP_'.str_replace('-', '_', strtoupper(Sig::KEY_HEADER)) => $this->keys[$shop->id]['key'],
            'HTTP_'.str_replace('-', '_', strtoupper(Sig::TIMESTAMP_HEADER)) => $ts,
            'HTTP_'.str_replace('-', '_', strtoupper(Sig::SIGNATURE_HEADER)) => $signature,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ];
    }

    protected function sendAs(Institution $shop, string $path, array $doc): TestResponse
    {
        $json = Canonical::encode($doc);
        // By the real clock: a signature is checked against it, whatever day the test is on.
        $ts = gmdate('c');

        return $this->asSystem(fn () => $this->call('POST', '/api/v1/'.$path, [], [], [], $this->headers($shop, $ts, Signer::signRaw($json, $ts, $this->keys[$shop->id]['secret'])), $json));
    }

    protected function getAs(Institution $shop, string $path): TestResponse
    {
        $ts = gmdate('c');

        return $this->asSystem(fn () => $this->call('GET', '/api/v1/'.$path, [], [], [], $this->headers($shop, $ts, Signer::signRaw(Indicators::signedTarget('GET', '/api/v1/'.$path), $ts, $this->keys[$shop->id]['secret']))));
    }

    protected function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(base_path('packages/reporting-contract/fixtures/shops/'.$name.'.json')), true);
    }

    protected static function stamp(): string
    {
        return now()->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * A branch sends its stock list.
     *
     * @param  array<string|int, array<string, mixed>>  $items  code => what differs from the pattern (name, qty, cost, price, sold_30, id …)
     * @param  array<string, mixed>  $more  places, taken, skipped, version …; version '1.11' for a system not updated yet
     */
    protected function stockOf(Institution $shop, array $items, array $more = []): TestResponse
    {
        $doc = $this->fixture('stock');
        $pattern = ['alert' => null, 'last_sold' => null] + $doc['items'][0];
        $doc['contract_version'] = $more['version'] ?? ContractVersion::CURRENT;
        $doc['institution_ref'] = $shop->uuid;
        $doc['generated_at'] = self::stamp();
        $doc['items'] = [];
        foreach ($items as $sku => $change) {
            $doc['items'][] = array_replace($pattern, ['sku' => (string) $sku, 'name' => 'Product '.$sku], $change);
        }
        unset($more['version']);

        return $this->sendAs($shop, 'stock', array_replace($doc, $more))->assertStatus(202);
    }

    /**
     * A step of a move as a branch's system says it.
     *
     * @param  array<string, mixed>  $change
     */
    protected function stepOf(Institution $shop, array $change): TestResponse
    {
        $doc = array_replace($this->fixture('move-ask'), ['contract_version' => ContractVersion::CURRENT, 'id' => (string) Str::uuid(), 'institution_ref' => $shop->uuid, 'at' => self::stamp(), 'note' => null], $change);

        return $this->sendAs($shop, 'moves', $doc);
    }

    /**
     * A branch says what arrived, in the codes it was given.
     *
     * @param  array<int, string|int>  $arrived  by the position of the line; one that is left out arrived whole
     * @param  array<string, mixed>  $change
     */
    protected function receiveAt(Institution $shop, BranchMove $move, array $arrived = [], array $change = []): TestResponse
    {
        $lines = [];
        foreach ($move->linesFor('to') as $i => $l) {
            unset($l['to_match']);
            $lines[] = ['received_qty' => (string) ($arrived[$i] ?? $l['qty'])] + $l;
        }

        return $this->stepOf($shop, $change + ['id' => $move->uuid, 'kind' => $move->kind, 'from_ref' => $move->from->uuid, 'to_ref' => $move->to->uuid, 'state' => 'received', 'lines' => $lines]);
    }

    protected function moveOf(string $uuid): BranchMove
    {
        return BranchMove::withoutGlobalScopes()->where('uuid', $uuid)->sole();
    }

    // ---------------------------------------------------------- the pages

    /** The page as it is read, with plain spaces. */
    protected function text(string $url): string
    {
        $html = preg_replace('~<(script|style|title)\b.*?</\1>|<!--.*?-->~s', '', $this->get($url)->assertOk()->getContent());

        return self::plain(trim(preg_replace('~\s+~u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES))));
    }

    protected static function plain(string $text): string
    {
        return str_replace(["\u{00A0}", "\u{202F}"], ' ', $text);
    }

    protected static function amount(float $v): string
    {
        return self::plain(money_text($v));
    }
}
