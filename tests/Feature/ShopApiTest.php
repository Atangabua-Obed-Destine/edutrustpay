<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyInstitutionSignature as Sig;
use App\Models\Body;
use App\Models\BranchMove;
use App\Models\Institution;
use App\Models\InstitutionCredential;
use App\Models\ShopPosition;
use App\Models\TradeDay;
use App\Support\BodyContext;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Indicators;
use EdutrustPay\Contract\Signer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A business body's shops (contract 1.11), end to end over the signed API:
 *   - a shop's days are kept, a newer copy replaces an older one, never the reverse;
 *   - its stock list replaces the last; its sisters see quantities only, and
 *     nothing when the owner does not share;
 *   - goods between two shops move only as the contract allows;
 *   - a shop under any other body hears 403: no shops side there.
 */
class ShopApiTest extends TestCase
{
    use RefreshDatabase;

    private Body $owner;

    /** @var array<string, array{shop: Institution, key: string, secret: string}> */
    private array $shops = [];

    protected function setUp(): void
    {
        parent::setUp();
        BodyContext::flush();

        $this->owner = Body::create(['name' => 'Maison Bois Royal (demo)', 'type' => 'Business', 'sector' => 'business', 'country' => 'Cameroon', 'currency' => 'XAF', 'fiscal_year_start_month' => 1]);
        foreach (['douala' => 'Maison Bois Royal Douala (demo)', 'yaounde' => 'Maison Bois Royal Yaoundé (demo)'] as $k => $name) {
            $this->shops[$k] = $this->shop($this->owner, $name);
        }
    }

    private function shop(Body $body, string $name, string $type = 'business'): array
    {
        $shop = Institution::withoutBodyScope()->create(['body_id' => $body->id, 'name' => $name, 'type' => $type, 'system' => 'posinnova']);
        $issued = InstitutionCredential::issue($shop, 'Test');

        return ['shop' => $shop, 'key' => $issued['credential']->key_id, 'secret' => $issued['secret']];
    }

    private function send(string $who, string $path, array $doc, ?array $as = null): \Illuminate\Testing\TestResponse
    {
        $s = $as ?? $this->shops[$who];
        $json = Canonical::encode($doc);
        $ts = now()->toIso8601String();

        return $this->call('POST', '/api/v1/'.$path, [], [], [], $this->headers($s, $ts, Signer::signRaw($json, $ts, $s['secret'])), $json);
    }

    private function getSigned(string $who, string $path, ?array $as = null): \Illuminate\Testing\TestResponse
    {
        $s = $as ?? $this->shops[$who];
        $ts = now()->toIso8601String();

        return $this->call('GET', '/api/v1/'.$path, [], [], [], $this->headers($s, $ts, Signer::signRaw(Indicators::signedTarget('GET', '/api/v1/'.$path), $ts, $s['secret'])));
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

    private function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(base_path('packages/reporting-contract/fixtures/shops/'.$name.'.json')), true);
    }

    private function trade(string $who, string $generatedAt, string $amount = '1640000.00'): array
    {
        $doc = $this->fixture('trade');
        $doc['institution_ref'] = $this->shops[$who]['shop']->uuid;
        $doc['generated_at'] = $generatedAt;
        $today = now('Africa/Douala')->toDateString();
        $doc['days'][0]['date'] = now('Africa/Douala')->subDay()->toDateString();
        $doc['days'][1]['date'] = $today;
        $doc['days'][0]['sales']['amount'] = $amount;

        return $doc;
    }

    private function stock(string $who, string $generatedAt = '2026-12-24T13:20:00Z'): array
    {
        $doc = $this->fixture('stock');
        $doc['institution_ref'] = $this->shops[$who]['shop']->uuid;
        $doc['generated_at'] = $generatedAt;

        return $doc;
    }

    private function move(string $state, string $by, array $change = []): array
    {
        $doc = $this->fixture('move-ask');
        $doc['institution_ref'] = $this->shops[$by]['shop']->uuid;
        $doc['from_ref'] = $this->shops['douala']['shop']->uuid;
        $doc['to_ref'] = $this->shops['yaounde']['shop']->uuid;
        $doc['state'] = $state;

        return array_replace($doc, $change);
    }

    public function test_a_shops_days_are_kept_and_only_a_newer_copy_replaces_them(): void
    {
        $this->send('douala', 'trade', $this->trade('douala', '2026-12-24T12:00:00Z'))->assertStatus(202)->assertJson(['days' => 2]);

        $day = TradeDay::withoutGlobalScopes()->where('institution_id', $this->shops['douala']['shop']->id)->orderBy('date')->first();
        $this->assertSame('1640000.00', (string) $day->sales_amount);
        $this->assertSame('660000.00', (string) $day->profit);
        $this->assertSame('1540000.00', (string) $day->received_total);
        $this->assertSame('Paul N.', $day->sellers[0]['name']);
        $this->assertSame($this->owner->id, $day->body_id);

        // A newer copy replaces; an older one is ignored.
        $this->send('douala', 'trade', $this->trade('douala', '2026-12-24T13:00:00Z', '1700000.00'))->assertStatus(202);
        $this->send('douala', 'trade', $this->trade('douala', '2026-12-24T11:00:00Z', '1.00'))->assertStatus(202)->assertJson(['days' => 0, 'older_ignored' => 2]);
        $this->assertSame('1700000.00', (string) $day->fresh()->sales_amount);
        $this->assertSame(2, TradeDay::withoutGlobalScopes()->count());

        $position = ShopPosition::withoutGlobalScopes()->where('institution_id', $this->shops['douala']['shop']->id)->first();
        $this->assertSame('Africa/Douala', $position->timezone);
        $this->assertSame('820000.00', $position->figures['cash_in_tills']);
    }

    public function test_a_bad_trade_document_is_refused_with_its_reasons(): void
    {
        $doc = $this->trade('douala', '2026-12-24T12:00:00Z');
        $doc['days'][0]['sellers'][0]['salary'] = '100000.00';
        $this->send('douala', 'trade', $doc)->assertStatus(422)->assertJson(['error' => 'invalid_trade']);

        // Signed by one shop, addressed to the other.
        $this->send('douala', 'trade', $this->trade('yaounde', '2026-12-24T12:00:00Z'))->assertStatus(422)->assertJson(['error' => 'institution_mismatch']);
        $this->assertSame(0, TradeDay::withoutGlobalScopes()->count());
    }

    public function test_a_shop_under_another_kind_of_body_has_no_shops_side(): void
    {
        $diocese = Body::create(['name' => 'Archdiocese of Bamenda', 'type' => 'archdiocese', 'sector' => 'schools']);
        $school = $this->shop($diocese, 'St Martin', 'school_secondary');

        $this->getSigned('', 'moves', $school)->assertStatus(403)->assertJson(['error' => 'not_a_business']);
        $this->getSigned('', 'sister-stock', $school)->assertStatus(403);
        $doc = $this->fixture('trade');
        $doc['institution_ref'] = $school['shop']->uuid;
        $this->send('', 'trade', $doc, $school)->assertStatus(403);

        // A business body with no moves yet: 200 and an empty list.
        $this->getSigned('douala', 'moves')->assertOk()->assertJson(['moves' => []]);
    }

    public function test_stock_is_replaced_and_the_sisters_see_quantities_only(): void
    {
        $this->send('douala', 'stock', $this->stock('douala'))->assertStatus(202)->assertJson(['items' => 2]);
        $newer = $this->stock('douala', '2026-12-24T14:00:00Z');
        array_pop($newer['items']);
        $this->send('douala', 'stock', $newer)->assertStatus(202)->assertJson(['items' => 1]);
        $this->send('douala', 'stock', $this->stock('douala', '2026-12-24T10:00:00Z'))->assertOk()->assertJson(['status' => 'older_ignored']);

        $res = $this->getSigned('yaounde', 'sister-stock')->assertOk()->json();
        $this->assertCount(1, $res['branches']);
        $this->assertSame('Douala', $res['branches'][0]['name']);
        $this->assertSame([['sku' => 'SOFA-BG', 'name' => '3-seater sofa, beige fabric', 'qty' => '4']], $res['branches'][0]['items']);

        $this->owner->update(['share_stock' => false]);
        $this->getSigned('yaounde', 'sister-stock')->assertStatus(403)->assertJson(['error' => 'stock_not_shared']);
    }

    public function test_goods_between_two_shops_move_only_as_the_contract_allows(): void
    {
        // Yaoundé asks Douala.
        $this->send('yaounde', 'moves', $this->move('asked', 'yaounde'))->assertStatus(202)->assertJsonPath('move.state', 'asked');
        $listed = $this->getSigned('douala', 'moves')->assertOk()->json('moves');
        $this->assertCount(1, $listed);
        $this->assertNotNull($listed[0]['updated_at']);

        // Yaoundé cannot send its own request; Douala sends one, not two.
        $this->send('yaounde', 'moves', $this->move('sent', 'yaounde'))->assertStatus(409)->assertJsonPath('move.state', 'asked');
        $sent = $this->move('sent', 'douala');
        $sent['lines'][0]['qty'] = '1';
        $sent['lines'][0]['cost'] = '210000.00';
        $this->send('douala', 'moves', $sent)->assertOk()->assertJsonPath('move.lines.0.qty', '1');
        $this->send('douala', 'moves', $sent)->assertOk()->assertJson(['status' => 'repeat']);

        // Too late for Douala to cancel; Yaoundé receives it.
        $this->send('douala', 'moves', $this->move('cancelled', 'douala'))->assertStatus(409);
        $got = $this->move('received', 'yaounde');
        $got['lines'][0]['qty'] = '1';
        $got['lines'][0]['received_qty'] = '1';
        $this->send('yaounde', 'moves', $got)->assertOk()->assertJsonPath('move.state', 'received');

        $move = BranchMove::withoutGlobalScopes()->first();
        $this->assertCount(3, $move->history);
        $this->assertNotNull($move->closed_at);
        $this->assertSame($this->owner->id, $move->body_id);
    }

    public function test_a_move_to_a_shop_of_another_owner_is_refused(): void
    {
        $other = Body::create(['name' => 'Another owner', 'type' => 'Business', 'sector' => 'business']);
        $stranger = $this->shop($other, 'Stranger shop');

        $doc = $this->move('asked', 'yaounde', ['from_ref' => $stranger['shop']->uuid]);
        $this->send('yaounde', 'moves', $doc)->assertStatus(422)->assertJson(['error' => 'not_a_sister']);
        $this->assertSame(0, BranchMove::withoutGlobalScopes()->count());
    }
}
