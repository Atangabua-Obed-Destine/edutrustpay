<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyInstitutionSignature as Sig;
use App\Models\Body;
use App\Models\Institution;
use App\Models\InstitutionCredential;
use App\Models\Role;
use App\Models\User;
use App\Support\BodyContext;
use App\Support\BodyHost;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Signer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The owner's console (a business body, contract 1.11): what two branches
 * send shows side by side, with the advice and what to look into, and no
 * page speaks of schools, pupils, fees or health.
 */
class BusinessConsoleTest extends TestCase
{
    use RefreshDatabase;

    private Body $owner;

    private User $boss;

    /** @var array<string, array{shop: Institution, key: string, secret: string}> */
    private array $shops = [];

    protected function setUp(): void
    {
        parent::setUp();
        BodyContext::flush();
        BodyHost::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->owner = Body::create(['name' => 'Maison Bois Royal (demo)', 'type' => 'Business', 'sector' => 'business', 'country' => 'Cameroon', 'currency' => 'XAF', 'fiscal_year_start_month' => 1]);
        foreach (['douala' => 'Maison Bois Royal Douala (demo)', 'yaounde' => 'Maison Bois Royal Yaoundé (demo)'] as $k => $name) {
            $shop = Institution::withoutBodyScope()->create(['body_id' => $this->owner->id, 'name' => $name, 'type' => 'business', 'system' => 'posinnova']);
            $issued = InstitutionCredential::issue($shop, 'Test');
            $this->shops[$k] = ['shop' => $shop, 'key' => $issued['credential']->key_id, 'secret' => $issued['secret']];
        }

        User::create(['name' => 'Operator', 'email' => 'operator@example.test', 'password' => 'password', 'role' => 'super_admin', 'body_id' => null]);
        $this->boss = User::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'password', 'role' => 'body_admin', 'body_id' => $this->owner->id]);
        $this->boss->roles()->sync([Role::where('name', 'body_admin')->value('id')]);
    }

    private function send(string $who, string $path, array $doc): void
    {
        $s = $this->shops[$who];
        $json = Canonical::encode($doc);
        $ts = now()->toIso8601String();
        $this->call('POST', '/api/v1/'.$path, [], [], [], [
            'HTTP_'.str_replace('-', '_', strtoupper(Sig::KEY_HEADER)) => $s['key'],
            'HTTP_'.str_replace('-', '_', strtoupper(Sig::TIMESTAMP_HEADER)) => $ts,
            'HTTP_'.str_replace('-', '_', strtoupper(Sig::SIGNATURE_HEADER)) => Signer::signRaw($json, $ts, $s['secret']),
            'CONTENT_TYPE' => 'application/json',
        ], $json)->assertSuccessful();
    }

    private function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(base_path('packages/reporting-contract/fixtures/shops/'.$name.'.json')), true);
    }

    private function fill(): void
    {
        $today = now('Africa/Douala')->startOfDay();
        foreach (['douala' => 1.0, 'yaounde' => 0.4] as $who => $factor) {
            $doc = $this->fixture('trade');
            $doc['institution_ref'] = $this->shops[$who]['shop']->uuid;
            $doc['generated_at'] = now()->utc()->format('Y-m-d\TH:i:s\Z');
            $doc['now']['as_of'] = $doc['generated_at'];
            $template = $doc['days'][0];
            $doc['days'] = [];
            for ($i = 30; $i >= 0; $i--) {
                $day = $template;
                $day['date'] = $today->copy()->subDays($i)->toDateString();
                $day['ended'] = $i > 0;
                $amount = round(1640000 * $factor * ($i === 3 ? 0.3 : 1), 2);
                $day['sales']['amount'] = number_format($amount, 2, '.', '');
                $day['sales']['cost'] = number_format($amount * 0.6, 2, '.', '');
                $day['checks']['big_discounts'] = ['count' => 0, 'amount' => '0.00'];
                if ($who === 'yaounde' && $i === 2) {
                    $day['checks']['till_short'] = ['count' => 1, 'amount' => '15000.00'];
                }
                $doc['days'][] = $day;
            }
            $this->send($who, 'trade', $doc);

            $stock = $this->fixture('stock');
            $stock['institution_ref'] = $this->shops[$who]['shop']->uuid;
            if ($who === 'yaounde') {
                // Yaoundé sells the sofa and has none; Douala holds four it does not sell.
                $stock['items'][0] = ['qty' => '0', 'sold_30' => '5', 'sold_90' => '9', 'price' => '360000.00'] + $stock['items'][0];
            }
            $this->send($who, 'stock', $stock);
        }

        $move = $this->fixture('move-ask');
        $move['institution_ref'] = $this->shops['yaounde']['shop']->uuid;
        $move['from_ref'] = $this->shops['douala']['shop']->uuid;
        $move['to_ref'] = $this->shops['yaounde']['shop']->uuid;
        $move['id'] = (string) \Illuminate\Support\Str::uuid();
        $this->send('yaounde', 'moves', $move);
    }

    public function test_the_owner_sees_his_branches_side_by_side_with_advice(): void
    {
        $this->fill();

        $home = $this->actingAs($this->boss)->get('/body')->assertOk();
        $home->assertSee('Today, branch by branch')->assertSee('Douala')->assertSee('Yaoundé')
            ->assertSee('Sales today')->assertSee('Cash in the tills')->assertSee('820 000')
            ->assertSee('Till short')->assertSee('Goods between branches');

        // The console's own advice: the sofas Douala does not sell, to Yaoundé that does.
        $this->get(route('body.business.stock'))->assertOk()
            // Yaoundé already asked Douala for 2: those count as coming, and as promised by Douala.
            ->assertSee('Move 2 3-seater sofa, beige fabric from Douala to Yaoundé', false)
            ->assertSee('After that move, order 1 more 3-seater sofa, beige fabric for Yaoundé', false)
            ->assertDontSee('no branch can spare any')
            ->assertSee('is not sold at the same price');

        $this->get(route('body.business.sales', ['days' => 30]))->assertOk()
            ->assertSee('Sales day by day, branch by branch')->assertSee('Paul N.')->assertSee('data-etp-present', false);
        $this->get(route('body.business.sales', ['days' => 365]))->assertOk()->assertSee('Sales week by week');

        $this->get(route('body.business.moves'))->assertOk()->assertSee('Yaoundé asked for them')->assertSee('A customer is waiting for two');
        $this->get(route('body.business.checks'))->assertOk()->assertSee('Till short')->assertSee('Sales well below the usual');
    }

    public function test_no_owner_page_speaks_of_schools_or_health(): void
    {
        $this->fill();
        $this->actingAs($this->boss);

        foreach (['/body', route('body.business.sales'), route('body.business.stock'), route('body.business.moves'), route('body.business.checks')] as $url) {
            $html = strtolower(strip_tags($this->get($url)->assertOk()->getContent()));
            foreach (['school', 'pupil', 'student', 'tuition', 'health facilit', 'hospital', 'patient'] as $word) {
                $this->assertStringNotContainsString($word, $html, "$url says \"$word\"");
            }
        }

        // The menu offers the branches' pages, not the school or health ones.
        $this->get('/body')->assertSee('Stock across the branches')->assertDontSee('Compliance')->assertDontSee('Statistics');
    }

    public function test_the_shops_pages_are_not_offered_to_another_kind_of_body(): void
    {
        $diocese = Body::create(['name' => 'Archdiocese', 'type' => 'archdiocese', 'sector' => 'schools']);
        $sec = User::create(['name' => 'Secretary', 'email' => 'sec@example.test', 'password' => 'password', 'role' => 'body_admin', 'body_id' => $diocese->id]);
        $sec->roles()->sync([Role::where('name', 'body_admin')->value('id')]);

        $this->actingAs($sec)->get(route('body.business.stock'))->assertNotFound();
    }

    public function test_the_assistant_is_briefed_on_the_branches_not_on_schools(): void
    {
        $this->fill();
        $this->actingAs($this->boss->fresh());
        BodyContext::flush();
        \Illuminate\Support\Facades\Cache::flush();

        $brief = app(\App\Support\Ai\BodyAssistant::class)->brief($this->boss);

        $this->assertStringContainsString('shops', $brief['body']['kind']);
        $this->assertSame(['Douala', 'Yaoundé'], $brief['body']['branches']);
        $this->assertCount(2, $brief['today_by_branch']);
        $this->assertSame('Paul N.', $brief['last_30_days_sellers'][0]['seller']);
        $this->assertNotEmpty($brief['stock_advice']);
        $this->assertNotEmpty($brief['to_look_into']);
        $this->assertArrayNotHasKey('institutions', $brief);
    }

    public function test_the_owner_may_stop_the_branches_seeing_each_others_stock(): void
    {
        $this->actingAs($this->boss)->post(route('body.business.share-stock'), ['share' => 0])->assertRedirect();
        $this->assertFalse($this->owner->fresh()->share_stock);
    }
}
