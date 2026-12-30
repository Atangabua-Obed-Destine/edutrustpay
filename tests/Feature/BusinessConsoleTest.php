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

    /** @param  array<string, float>  $branches  who sends, and how much beside the other */
    private function fill(array $branches = ['douala' => 1.0, 'yaounde' => 0.4]): void
    {
        $today = now('Africa/Douala')->startOfDay();
        foreach ($branches as $who => $factor) {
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

        if (! isset($branches['yaounde'])) {
            return;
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

        // With the help each page carries, which speaks to an owner too.
        config(['platform.page_help' => true]);
        $shop = $this->shops['douala']['shop'];

        foreach (['/body', route('body.business.sales'), route('body.business.stock'), route('body.business.moves'), route('body.business.checks'),
            route('body.guide'), route('body.institutions.index'), route('body.institutions.show', $shop), route('body.manage.users.index'), route('body.activity'),
            route('body.manage.users.create'), route('body.manage.roles.index'), route('body.manage.roles.create'),
            route('body.manage.institutions.create'), route('body.manage.institutions.edit', $shop), route('body.manage.institutions.show', $shop)] as $url) {
            $this->assertSame([], $this->wordsOfOthers($this->get($url)->assertOk()->getContent()), $url);
        }

        // The menu offers the branches' pages, not the school or health ones.
        $this->get('/body')->assertSee('Stock across the branches')->assertDontSee('Compliance')->assertDontSee('Statistics');
    }

    /** The text of a page as it is read, or of the part of it that begins and ends with these. */
    private function readable(string $url, ?string $from = null, ?string $to = null): string
    {
        $text = html_entity_decode(trim(preg_replace('~\s+~u', ' ', strip_tags(preg_replace('~<(script|style|title)\b.*?</\1>|<!--.*?-->~s', '', str_replace('<', ' <', $this->get($url)->assertOk()->getContent()))))), ENT_QUOTES);
        if ($from !== null) {
            $this->assertStringContainsString($from, $text, $url);
            $text = $from.\Illuminate\Support\Str::after($text, $from);
        }

        return $to === null ? $text : \Illuminate\Support\Str::before($text, $to);
    }

    public function test_a_branch_that_never_sent_anything_reads_so_and_never_as_zero(): void
    {
        $this->fill(['douala' => 1.0]);
        $this->actingAs($this->boss);

        // The Overview: its card, and the line that adds the branches up.
        $card = $this->readable('/body', 'Yaoundé', 'All branches');
        $this->assertStringContainsString('Sales today nothing sent yet Profit today nothing sent yet', $card);
        $this->assertStringContainsString('Received today — Sold on credit today — Cash in the tills —', $card);
        $this->assertStringContainsString('This month so far · nothing sent yet', $card);
        $this->assertStringNotContainsString('no sale yet', $card);
        $this->assertDoesNotMatchRegularExpression('~(?<![\d ])0(?![\d])~', $card);
        $this->assertStringContainsString('All branches from 1 of 2 branches Sales today 1 640 000', $this->readable('/body', 'All branches', 'Month so far'));

        // Sales: its row, the totals, and what customers paid.
        $sales = $this->readable(route('body.business.sales', ['days' => 30]));
        $this->assertStringContainsString('Yaoundé nothing sent yet — — — — — — —', $sales);
        $this->assertStringContainsString('sold on credit · from 1 of 2 branches', $sales);
        $this->assertStringContainsString('Douala Yaoundé nothing sent yet Cash', $sales);
        foreach ([30, 365] as $days) {
            $this->get(route('body.business.sales', ['days' => $days]))->assertOk()->assertSee('Yaoundé: not reported');
        }

        // Stock: no list, no column of dashes that looks like nothing held.
        $stock = $this->readable(route('body.business.stock'));
        $this->assertStringContainsString('Yaoundé — nothing sent yet', $stock);
        $this->assertStringContainsString('Yaoundé nothing sent yet All from 1 of 2 branches', $stock);
        $this->assertStringContainsString('Not counted here, because no stock list has come from it yet: Yaoundé.', $stock);

        // Goods: the counts say whom they come from.
        $goods = $this->readable(route('body.business.moves'));
        $this->assertStringContainsString('Open 0 asked for, or on the way · from 1 of 2 branches', $goods);

        // The assistant is not told that it sold nothing.
        BodyContext::flush();
        \Illuminate\Support\Facades\Cache::flush();
        $brief = app(\App\Support\Ai\BodyAssistant::class)->brief($this->boss);
        $this->assertArrayNotHasKey('sales_today', $brief['today_by_branch'][1]);
        $this->assertStringContainsString('not known', $brief['today_by_branch'][1]['note']);
        $this->assertNull($brief['last_30_days_by_branch'][1]['sales']);
        $this->assertNotContains('0', $brief['six_months_sales_by_branch'][$this->shops['yaounde']['shop']->id]);

        // Somebody without the money reads it too.
        $manager = User::create(['name' => 'Manager', 'email' => 'manager@example.test', 'password' => 'password', 'role' => 'institution_liaison', 'body_id' => $this->owner->id, 'institution_id' => $this->shops['yaounde']['shop']->id]);
        $manager->roles()->sync([Role::where('name', 'institution_liaison')->value('id')]);
        $this->actingAs($manager->fresh());
        BodyContext::flush();
        $this->get('/body')->assertOk()->assertSee('Nothing sent yet.')->assertDontSee('No sale yet today.');
    }

    public function test_when_no_branch_ever_sent_there_is_no_zero_on_any_of_his_pages(): void
    {
        $this->actingAs($this->boss);

        $this->assertStringContainsString('All branches from 0 of 2 branches Sales today — Profit today — Cash in the tills — Customers owe — Month so far —', $this->readable('/body', 'All branches', 'To look into, this week'));
        $sales = $this->readable(route('body.business.sales'), 'At a glance', 'Branch Sales');
        $this->assertStringContainsString('Sales — nothing sent yet Profit — nothing sent yet Money received — nothing sent yet', $sales);
        $this->assertStringContainsString('Open — nothing sent yet Waiting too long — nothing sent yet Arrived short — nothing sent yet Nothing sent yet.', $this->readable(route('body.business.moves')));
        $this->get(route('body.business.stock'))->assertOk()->assertSee('No stock list has come in yet.')->assertDontSee('every branch holds what it sells');
    }

    public function test_a_day_on_which_a_branch_sold_nothing_is_a_true_zero_and_all_sent_reads_as_before(): void
    {
        $this->fill(['douala' => 1.0, 'yaounde' => 0.0]);
        \App\Models\TradeDay::withoutGlobalScopes()->where('institution_id', $this->shops['yaounde']['shop']->id)->update(['sales_count' => 0]);
        $this->actingAs($this->boss);

        $card = $this->readable('/body', 'Yaoundé', 'All branches');
        $this->assertStringContainsString('Sales today 0 no sale yet', $card);
        $this->assertStringContainsString('All branches Sales today 1 640 000', $this->readable('/body'));

        foreach (['/body', route('body.business.sales'), route('body.business.stock'), route('body.business.moves')] as $page) {
            $this->get($page)->assertOk()->assertDontSee('nothing sent yet')->assertDontSee('of 2 branches');
        }
    }

    /** @return list<string>  what a page says that only a school, a church or a hospital would */
    private function wordsOfOthers(string $html): array
    {
        $text = strtolower(strip_tags(preg_replace('~<(script|style)\b.*?</\1>~s', '', $html)));

        return array_values(array_filter(
            ['school', 'pupil', 'student', 'tuition', 'health facilit', 'hospital', 'patient', 'facility', 'facilities', 'deanery', 'dioces', 'bursar', 'principal', 'dhis2'],
            fn (string $word) => str_contains($text, $word)
        ));
    }

    public function test_the_owners_guide_is_about_his_own_pages_and_every_link_on_it_opens(): void
    {
        $this->fill();
        $this->actingAs($this->boss);

        $guide = $this->get(route('body.guide'))->assertOk()
            ->assertSee('Each of your 2 branches keeps its sales, its stock and its accounts in its own system.')
            ->assertSee('Has every branch been heard from?')->assertSee('What should be moved or ordered?')
            ->assertSee(route('body.business.sales'))->assertSee(route('body.business.stock'))->assertSee(route('body.business.moves'))->assertSee(route('body.business.checks'))
            ->assertSee(route('body.manage.users.index'))->assertSee(route('body.activity'))
            ->assertDontSee(route('body.compliance.index'))->assertDontSee(route('body.owed'))->assertDontSee(route('body.consolidation'))->assertDontSee('Students per class');

        preg_match('~<main\b.*?</main>~s', $guide->getContent(), $main);
        preg_match_all('~<a [^>]*href="([^"#]+)~', $main[0] ?? '', $links);
        $this->assertGreaterThan(6, count($links[1]));
        foreach (array_unique($links[1]) as $link) {
            $this->assertSame(200, $this->get(html_entity_decode($link))->getStatusCode(), $link);
        }

        // It is in his menu, and a person without the money is not told about it.
        $this->get('/body')->assertSee(route('body.guide'));
        $manager = User::create(['name' => 'Manager', 'email' => 'manager@example.test', 'password' => 'password', 'role' => 'institution_liaison', 'body_id' => $this->owner->id, 'institution_id' => $this->shops['douala']['shop']->id]);
        $manager->roles()->sync([Role::where('name', 'institution_liaison')->value('id')]);
        $this->actingAs($manager->fresh());
        BodyContext::flush();
        $this->get(route('body.guide'))->assertOk()->assertSee('Your branch keeps its sales')
            ->assertDontSee(route('body.business.sales'))->assertDontSee('How is the day going?')->assertDontSee(route('body.manage.users.index'));
    }

    public function test_an_address_that_does_not_open_speaks_to_an_owner_of_branches(): void
    {
        $missing = $this->actingAs($this->boss)->get(route('body.owed'))->assertNotFound()
            ->assertSee('One console for the owner of several branches');
        $this->assertSame([], $this->wordsOfOthers($missing->getContent()));
    }

    public function test_the_sheet_with_a_shops_key_uses_the_names_its_own_system_shows(): void
    {
        $shop = $this->shops['douala']['shop'];
        $sheet = $this->actingAs($this->boss)->followingRedirects()->post(route('body.manage.credentials.store', $shop))->assertOk()
            ->assertSee('Shop reference')->assertSee('open “Owner&#039;s console” and enter the four values', false)
            ->assertSee('Tick “Send this shop&#039;s figures” and save', false)
            ->assertDontSee('Diocesan console')->assertDontSee('Send monthly reports');
        preg_match('~<div id="etp-handover".*?What to do, in this order.*?</ol>~s', $sheet->getContent(), $printed);
        $this->assertSame([], $this->wordsOfOthers($printed[0]));

        $this->get(route('body.institutions.index'))->assertOk()->assertSee('Sending')->assertDontSee('Its monthly reports');
        config(['platform.page_help' => true]);
        $this->get(route('body.manage.institutions.edit', $shop))->assertOk()->assertDontSee('deanery');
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

    /** A person of the owner's console without "See the money": held to one branch, or seeing them all. */
    private function withoutTheMoney(?string $branch = null): User
    {
        $person = User::create(['name' => 'Manager', 'email' => ($branch ?? 'every').'.manager@example.test', 'password' => 'password', 'role' => 'institution_liaison', 'body_id' => $this->owner->id, 'institution_id' => $branch ? $this->shops[$branch]['shop']->id : null]);
        $person->roles()->sync([Role::where('name', 'institution_liaison')->value('id')]);
        BodyContext::flush();
        \Illuminate\Support\Facades\Cache::flush();
        // Each visit makes its own; within one test the pages would keep the branches the owner saw.
        foreach (app('router')->getRoutes() as $route) {
            str_starts_with((string) $route->getName(), 'body.business.') && $route->flushController();
        }

        return $person->fresh();
    }

    /** Amounts of the shops were read by people who may not see the money: in the lists, the bubble and the assistant. */
    public function test_nobody_without_the_money_reads_an_amount_of_the_shops_anywhere(): void
    {
        $this->fill();
        // A day with something of every kind, and a sofa nobody buys.
        $yaounde = $this->shops['yaounde']['shop']->id;
        $day = \App\Models\TradeDay::withoutGlobalScopes()->where('institution_id', $yaounde)->where('date', '<', now()->subDays(4)->toDateString())->orderByDesc('date')->first();
        $day->update(['checks' => ['voided' => ['count' => 4, 'amount' => '33000.00'], 'below_cost' => ['count' => 2, 'amount' => '21000.00'], 'big_discounts' => ['count' => 1, 'amount' => '55000.00'],
            'till_short' => ['count' => 2, 'amount' => '17000.00'], 'stock_losses' => ['count' => 1, 'amount' => '44000.00']]]);
        \App\Models\ShopStockItem::withoutGlobalScopes()->where('institution_id', $yaounde)->where('qty', '>', 0)->update(['sold_30' => 0, 'sold_90' => 0]);
        \App\Models\ShopStockItem::withoutGlobalScopes()->where('institution_id', '!=', $yaounde)->where('qty', '>', 0)->where('sold_90', '>', 0)->update(['qty' => 900]);

        $pages = ['/body', route('body.business.stock'), route('body.business.moves'), route('body.business.checks'), route('body.live')];
        $amount = '~(?<![\d ])\d{1,3}(?: \d{3})+(?!\d)~u';
        $read = fn (string $url) => $url === route('body.live') ? implode(' ', array_map(fn ($i) => $i['title'].' '.$i['text'], $this->getJson($url)->assertOk()->json('items'))) : $this->readable($url);
        $brief = function (User $user) {
            \Illuminate\Support\Facades\Cache::flush();

            return app(\App\Support\Ai\BodyAssistant::class)->brief($user);
        };

        // The owner reads them, to the letter as before.
        $this->actingAs($this->boss);
        $this->assertStringContainsString('Amounts in FCFA · Page updated at', $this->readable('/body'));
        $this->assertStringContainsString('and what to do · Amounts in FCFA', $this->readable(route('body.business.stock')));
        $checks = $this->readable(route('body.business.checks'));
        foreach (['2 tills closed short, 17 000 in all.', '2 sales below what the goods cost (21 000).', '4 sales cancelled, 33 000.', '1 big discount, 55 000.', '1 loss written off, 44 000.',
            '1 530 000 owed for more than 60 days, of 2 950 000 customers owe.', '492 000 against a usual 1 640 000 for that weekday (70% less).'] as $line) {
            $this->assertStringContainsString($line, $checks);
        }
        $this->assertMatchesRegularExpression('~asleep at Yaoundé: nothing sold in 90 days \(\d[\d ]* tied up\)~', $this->readable(route('body.business.stock')));
        $this->assertStringContainsString('Douala 350 000, Yaoundé 360 000', $this->readable(route('body.business.stock')));
        $this->assertStringContainsString('17 000', $read(route('body.live')));
        $owners = $brief($this->boss->fresh());
        $this->assertEquals(['count' => 2, 'amount' => '894000.00'], $owners['today_by_branch'][0]['orders_open']);
        $lines = fn (string $html) => substr_count($html, 'ring-1');
        $count = [$lines($this->get(route('body.business.checks'))->getContent()), substr_count($this->get(route('body.business.stock'))->getContent(), 'min-w-0 text-sm text-ink')];

        // Somebody who sees every branch, and not the money: the same lines, without one amount.
        $all = $this->withoutTheMoney();
        $this->actingAs($all);
        foreach ($pages as $page) {
            $this->assertDoesNotMatchRegularExpression($amount, $read($page), $page);
        }
        // Nor what the amounts are in, where there is none.
        foreach (['/body', route('body.business.stock'), route('body.business.moves'), route('body.business.checks')] as $page) {
            $this->assertStringNotContainsString('FCFA', $this->readable($page), $page);
        }
        $this->assertStringContainsString('Page updated at', $this->readable('/body'));
        $this->assertSame($count, [$lines($this->get(route('body.business.checks'))->getContent()), substr_count($this->get(route('body.business.stock'))->getContent(), 'min-w-0 text-sm text-ink')]);
        $checks = $this->readable(route('body.business.checks'));
        foreach (['Till short', '2 tills closed short.', '2 sales below what the goods cost.', '4 sales cancelled.', '1 big discount.', '1 loss written off.', 'Some customers have owed for more than 60 days.', 'A quarter or more below the usual for that weekday.'] as $line) {
            $this->assertStringContainsString($line, $checks);
        }
        $stock = $this->readable(route('body.business.stock'));
        $this->assertStringContainsString('asleep at Yaoundé: nothing sold in 90 days. A lower price, or another branch?', $stock);
        $this->assertStringContainsString('is not sold at the same price in every branch.', $stock);

        $theirs = $brief($all);
        $this->assertDoesNotMatchRegularExpression($amount, json_encode($theirs, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('894000', json_encode($theirs));
        $this->assertStringNotContainsString('_pct"', json_encode($theirs));
        $this->assertSame(['count' => 2], $theirs['today_by_branch'][0]['orders_open']);
        $this->assertNotEmpty($theirs['to_look_into']);

        // Held to one branch: the same.
        $this->actingAs($this->withoutTheMoney('yaounde'));
        foreach ($pages as $page) {
            $this->assertDoesNotMatchRegularExpression($amount, $read($page), $page);
        }
        $this->assertStringContainsString('2 tills closed short.', $read(route('body.live')));
    }

    /** An empty list is good news only of the branches whose days came in. */
    public function test_a_branch_that_sent_nothing_is_not_said_to_be_fine(): void
    {
        $this->at('2026-12-22 20:00');
        $this->actingAs($this->boss);
        $read = fn (string $url) => preg_replace('/\s+/', ' ', strip_tags((string) preg_replace('~^.*?<main|</main>.*$~s', '', $this->get($url)->assertOk()->getContent())));
        // The day of the fixture has a late delivery and old debts.
        $calm = fn () => \App\Models\ShopPosition::withoutGlobalScopes()->update(['figures' => json_encode(['as_of' => now()->toIso8601String()])]);
        $pages = [route('body.dashboard') => 'this week', route('body.business.checks') => 'over the last 30 days'];

        foreach ($pages as $page => $when) {
            $text = $read($page);
            $this->assertStringNotContainsString('Nothing to look into '.$when, $text);
            $this->assertStringContainsString('No branch has sent a day '.$when.', so there is nothing to look at.', $text);
        }

        $this->traded('douala', '2026-10-20');
        $calm();
        BodyContext::flush();
        foreach ($pages as $page => $when) {
            $text = $read($page);
            $this->assertStringContainsString('Nothing to look into '.$when, $text);
            $this->assertStringContainsString('No day came in from Yaoundé, so nothing is known of it.', $text);
        }
        $this->assertStringContainsString('has sent no day over the last 30 days, so there is nothing to look at.', $read(route('body.business.checks', ['branch' => $this->shops['yaounde']['shop']->uuid])));

        $this->traded('yaounde', '2026-10-20');
        $calm();
        BodyContext::flush();
        foreach ($pages as $page => $when) {
            $text = $read($page);
            $this->assertStringContainsString('Nothing to look into '.$when, $text);
            $this->assertStringNotContainsString('No day came in', $text);
        }
    }

    private function at(string $when): void
    {
        $this->travelTo(\Carbon\Carbon::parse($when, 'Africa/Douala'));
        BodyContext::flush();
        \Illuminate\Support\Facades\Cache::flush();
    }

    /** What a branch has sent by now, as the trade address keeps it: every day from $first to today, 6 sales a day. (The address itself goes by the real clock.) */
    private function traded(string $who, string $first, float $amount = 1640000, int $count = 6): void
    {
        $shop = $this->shops[$who]['shop'];
        $today = now('Africa/Douala')->toDateString();
        for ($d = \Carbon\Carbon::parse($first); $d->toDateString() <= $today; $d->addDay()) {
            \App\Models\TradeDay::withoutGlobalScopes()->updateOrCreate(['institution_id' => $shop->id, 'date' => $d->toDateString()], [
                'body_id' => $shop->body_id, 'ended' => $d->toDateString() < $today, 'currency' => 'XAF', 'sales_count' => $count, 'sales_amount' => $amount, 'cost' => $amount * 0.6,
                'discounts' => 0, 'returns' => 0, 'profit' => $amount * 0.4, 'units' => 9, 'received_cash' => $amount, 'received_total' => $amount, 'categories' => [], 'sellers' => [],
                'checks' => $this->fixture('trade')['days'][1]['checks'], 'generated_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'), 'received_at' => now(),
            ]);
        }
        \App\Models\ShopPosition::withoutGlobalScopes()->updateOrCreate(['institution_id' => $shop->id], ['body_id' => $shop->body_id, 'timezone' => 'Africa/Douala', 'currency' => 'XAF',
            'generated_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'), 'received_at' => now(), 'as_of' => now(), 'figures' => $this->fixture('trade')['now']]);
        $this->inTouch($who);
    }

    private function inTouch(string $who): void
    {
        InstitutionCredential::withoutGlobalScopes()->where('institution_id', $this->shops[$who]['shop']->id)->update(['last_used_at' => now()]);
    }

    /** A branch whose Internet was down read "Sales today 0, no sale yet" and 100% less than last week. */
    public function test_a_branch_not_heard_from_today_is_not_known_and_never_zero(): void
    {
        $this->at('2026-12-22 20:00');
        $this->traded('douala', '2026-10-20');
        $this->traded('yaounde', '2026-10-20', 656000);
        $this->at('2026-12-23 12:00');
        $this->traded('douala', '2026-12-23');
        $this->actingAs($this->boss);

        $card = $this->readable('/body', 'Yaoundé', 'All branches');
        $this->assertStringContainsString('Yaoundé Wednesday 23 December as of 20:00 · 22 Dec', $card);
        $this->assertStringContainsString('Sales today — not heard from today Profit today — not heard from today Against — same day last week — the usual Wednesday Received today — Sold on credit today — Cash in the tills 820 000', $card);
        foreach (['no sale yet', '▼ 100%', 'The day is not over yet'] as $never) {
            $this->assertStringNotContainsString($never, $card);
        }
        // The other branch reads as before, and the total says whose it is.
        $this->assertStringContainsString('Sales today 1 640 000 6 sales', $this->readable('/body', 'Douala Wednesday', 'Yaoundé Wednesday'));
        $this->assertStringContainsString('All branches Sales today 1 640 000 from 1 of 2 branches Profit today 656 000 from 1 of 2 branches Cash in the tills 1 640 000 Customers owe 5 900 000', $this->readable('/body', 'All branches', 'Month so far'));

        // The charts stop at the last day sent; the days before keep their figures.
        foreach ([7, 30] as $days) {
            $this->get(route('body.business.sales', ['days' => $days]))->assertOk()
                ->assertSee('Wed 23&#10;Douala: 1 640 000&#10;Yaoundé: not reported', false)->assertSee('Tue 22&#10;Douala: 1 640 000&#10;Yaoundé: 656 000', false)
                ->assertSee('A day a branch did not send is left empty.');
        }

        // The assistant hears the same.
        $brief = app(\App\Support\Ai\BodyAssistant::class)->brief($this->boss->fresh());
        $this->assertArrayNotHasKey('sales_today', $brief['today_by_branch'][1]);
        $this->assertArrayNotHasKey('number_of_sales_today', $brief['today_by_branch'][1]);
        $this->assertArrayNotHasKey('change_vs_same_day_last_week_pct', $brief['today_by_branch'][1]);
        $this->assertStringContainsString('not known', $brief['today_by_branch'][1]['note']);
        $this->assertArrayNotHasKey('note', $brief['today_by_branch'][0]);

        // Somebody without the money reads it too.
        $this->actingAs($this->withoutTheMoney('yaounde'));
        $this->get('/body')->assertOk()->assertSee('Not heard from today.')->assertDontSee('No sale yet today.')->assertDontSee('0 sales today');
        $this->actingAs($this->boss);
        BodyContext::flush();

        // Ten days later there is nothing of the last seven days to add up, and that is no zero either.
        $this->at('2027-01-02 12:00');
        $this->traded('douala', '2026-12-24');
        $sales = $this->readable(route('body.business.sales', ['days' => 7]));
        $this->assertStringContainsString('Yaoundé nothing sent in these days — — — — — — —', $sales);
        $this->assertStringContainsString('· from 1 of 2 branches', $sales);
    }

    /** Just added, nobody has connected it yet: silent only from the next day on. */
    public function test_a_branch_added_today_is_not_called_silent(): void
    {
        $this->at('2026-12-22 11:00');
        $this->traded('douala', '2026-12-20');
        Institution::withoutBodyScope()->whereKey($this->shops['yaounde']['shop']->id)->update(['created_at' => now()->subMinutes(5)]);
        $this->actingAs($this->boss);
        $this->get('/body')->assertOk()->assertDontSee('Silent in opening hours');

        $this->at('2026-12-23 12:00');
        $this->traded('douala', '2026-12-21');
        $this->get('/body')->assertSee('Silent in opening hours')->assertSee('Never heard from.');
    }

    /** A shop is closed at night and may be on a Sunday: said plainly, in grey, and no alarm. */
    public function test_a_branch_that_may_not_be_open_yet_is_not_called_silent(): void
    {
        $this->at('2026-12-22 20:00');
        $this->traded('douala', '2026-10-20');
        $this->traded('yaounde', '2026-10-20', 656000);
        $this->actingAs($this->boss);

        foreach (['2026-12-23 00:30', '2026-12-23 06:00', '2026-12-23 09:30'] as $early) {
            $this->at($early);
            $card = $this->readable('/body', 'Yaoundé', 'All branches');
            $this->assertStringContainsString('Sales today — not heard from yet today', $card, $early);
            $this->assertStringContainsString('All branches Sales today — from 0 of 2 branches', $this->readable('/body', 'All branches', 'Month so far'), $early);
            $this->get('/body')->assertSee('rounded-full bg-slate-400', false)->assertDontSee('rounded-full bg-amber-500', false)->assertDontSee('Silent in opening hours');
        }
        $this->at('2026-12-23 10:30');
        $this->assertStringContainsString('Sales today — not heard from today', $this->readable('/body', 'Yaoundé', 'All branches'));
        $this->get('/body')->assertSee('rounded-full bg-amber-500', false)->assertSee('Silent in opening hours');

        // Its first word of the day, with nothing sold yet, is a true 0.
        $this->at('2026-12-23 08:05');
        $this->traded('douala', '2026-12-23');
        $this->traded('yaounde', '2026-12-23', 0, 0);
        $this->assertStringContainsString('Sales today 0 no sale yet Profit today 0', $this->readable('/body', 'Yaoundé', 'All branches'));
        $this->get('/body')->assertDontSee('not heard from')->assertDontSee('of 2 branches');

        // Sunday 27 December, nothing since Saturday evening.
        $this->at('2026-12-26 19:00');
        $this->traded('douala', '2026-12-24');
        $this->traded('yaounde', '2026-12-24', 656000);
        $this->at('2026-12-27 15:00');
        $this->assertStringContainsString('Sales today — not heard from yet today', $this->readable('/body', 'Yaoundé', 'All branches'));
    }

    /** Before 10:00 and all Sunday, a branch silent for a week read like one that closed last night. */
    public function test_a_branch_silent_since_before_the_evening_is_not_said_to_be_closed(): void
    {
        $this->actingAs($this->boss);
        $yet = 'Sales today — not heard from yet today';
        $not = 'Sales today — not heard from today';
        // When it was last heard, when the page is read, and what its card then says. 22 December 2026 is a Tuesday.
        foreach ([
            ['2026-12-15 19:00', '2026-12-23 06:30', $not],
            ['2026-12-22 12:00', '2026-12-23 06:30', $not],
            ['2026-12-22 18:30', '2026-12-23 06:30', $yet],
            ['2026-12-19 19:00', '2026-12-27 15:00', $not],
            ['2026-12-25 19:00', '2026-12-27 15:00', $not],
            ['2026-12-26 18:30', '2026-12-27 15:00', $yet],
            ['2026-12-25 19:00', '2026-12-28 08:00', $not],
            ['2026-12-26 13:00', '2026-12-28 08:00', $yet],
            ['2026-12-27 11:00', '2026-12-28 08:00', $yet],
            ['2026-12-26 19:00', '2026-12-28 10:30', $not],
        ] as [$heard, $read, $says]) {
            $this->at('2026-12-14 09:00');
            \App\Models\TradeDay::withoutGlobalScopes()->delete();
            $this->at($heard);
            $this->traded('yaounde', '2026-12-10');
            $this->at($read);
            $this->traded('douala', '2026-12-10');
            $this->assertStringContainsString($says, $this->readable('/body', 'Yaoundé', 'All branches'), "heard $heard, read $read");
            $this->get('/body')->{$says === $not ? 'assertSee' : 'assertDontSee'}('rounded-full bg-amber-500', false);
        }
    }

    /** Heard from today by a check-in only: the sales of today are still not known. */
    public function test_a_check_in_is_not_a_day_without_a_sale(): void
    {
        $this->at('2026-12-22 20:00');
        $this->traded('douala', '2026-10-20');
        $this->traded('yaounde', '2026-10-20', 656000);
        $this->at('2026-12-23 12:00');
        $this->inTouch('yaounde');

        $this->actingAs($this->boss);
        $this->assertStringContainsString("Sales today — today's sales not sent yet", $this->readable('/body', 'Yaoundé', 'All branches'));
    }

    /** An owner who had just joined read "949% against the same days last month" and months of zero sales. */
    public function test_the_days_before_a_branch_first_sent_are_not_known_and_nothing_is_compared_with_them(): void
    {
        // The key's sheet says to send the last 31 days, and no more.
        $this->at('2026-12-23 12:00');
        $this->traded('douala', '2026-11-23');
        $this->traded('yaounde', '2026-11-23', 656000);
        $this->actingAs($this->boss);

        $page = $this->readable('/body', 'Today, branch by branch', 'To look into, this week');
        $this->assertStringContainsString('This month so far 37 720 000 · profit 15 088 000 · not compared with last month: some days were not sent', $page);
        $this->assertStringContainsString('Month so far 52 808 000 not compared with last month: some days were not sent', $page);
        $this->assertDoesNotMatchRegularExpression('~[▲▼] \d{3,}%~u', $page);
        $this->assertStringNotContainsString('against the same days last month', $page);

        $months = $this->get(route('body.business.sales', ['days' => 90]))->assertOk()
            ->assertSee('Oct 26&#10;Douala: not reported&#10;Yaoundé: not reported', false)->assertSee('Nov 26&#10;Douala: 13 120 000&#10;Yaoundé: 5 248 000', false)
            ->assertSee('22 Nov&#10;Douala: not reported&#10;Yaoundé: not reported', false)->assertSee('23 Nov&#10;Douala: 1 640 000', false);
        $this->assertStringNotContainsString('Oct 26&#10;Douala: 0', $months->getContent());
        $this->assertStringContainsString('Douala first day sent: 23 November', $this->readable(route('body.business.sales', ['days' => 90])));
        $this->assertStringContainsString('This month runs to today. Douala, first day sent: 23 November. Yaoundé, first day sent: 23 November.', $this->readable(route('body.business.sales', ['days' => 90])));
        // Week by week: the weeks before are empty, the first one holds what was sent of it.
        $this->get(route('body.business.sales', ['days' => 365]))->assertOk()->assertSee('16 Nov&#10;Douala: not reported', false)->assertSee('23 Nov&#10;Douala: 11 480 000', false);

        $brief = app(\App\Support\Ai\BodyAssistant::class)->brief($this->boss->fresh());
        $this->assertArrayNotHasKey('change_vs_same_days_last_month_pct', $brief['today_by_branch'][0]);
        $this->assertNull($brief['six_months_sales_by_branch'][$this->shops['douala']['shop']->id]['2026-10']);
    }

    /** Two branches, one of which began in the middle of this month: the total is not compared, the other branch is. */
    public function test_a_branch_that_began_later_does_not_read_as_growth_of_the_whole(): void
    {
        $this->at('2026-12-23 12:00');
        $this->traded('douala', '2026-10-20');
        $this->traded('yaounde', '2026-12-10', 656000);
        $this->actingAs($this->boss);

        $page = $this->readable('/body', 'Douala Wednesday', 'To look into, this week');
        $this->assertStringContainsString('This month so far 37 720 000 · profit 15 088 000 · ▲ 0% against the same days last month', $page);
        $this->assertStringContainsString('This month so far 9 184 000 · profit 3 673 600 · first day sent: 10 December · not compared with last month', $page);
        $this->assertStringContainsString('Month so far 46 904 000 not compared with last month', $page);
        $this->get(route('body.business.sales', ['days' => 30]))->assertOk()
            ->assertSee('Wed 9&#10;Douala: 1 640 000&#10;Yaoundé: not reported', false)->assertSee('Thu 10&#10;Douala: 1 640 000&#10;Yaoundé: 656 000', false);
    }

    /** The month is compared up to the last day sent: a branch silent since then is not down for it. */
    public function test_the_month_is_compared_up_to_the_last_day_sent(): void
    {
        $this->at('2026-12-20 19:00');
        $this->traded('douala', '2026-10-20');
        $this->traded('yaounde', '2026-10-20', 656000);
        $this->at('2026-12-23 12:00');
        $this->traded('douala', '2026-12-21');
        $this->actingAs($this->boss);

        $this->assertStringContainsString('This month so far 13 120 000 · profit 5 248 000 · last day sent: 20 December · ▲ 0% against the same days last month', $this->readable('/body', 'Yaoundé Wednesday', 'All branches'));
        $this->assertStringContainsString('Yaoundé last day sent: 20 December', $this->readable(route('body.business.sales')));

        // Three days its system never sent, though it sent before and after them.
        \App\Models\TradeDay::withoutGlobalScopes()->where('institution_id', $this->shops['douala']['shop']->id)->whereIn('date', ['2026-12-05', '2026-12-06', '2026-12-07'])->delete();
        BodyContext::flush();
        $this->assertStringContainsString('3 days in between not sent: ask the branch to click “Send now” in its own system · not compared with last month', $this->readable('/body', 'Douala Wednesday', 'Yaoundé Wednesday'));
        $this->get(route('body.business.sales'))->assertSee('Sun 6&#10;Douala: not reported', false)->assertSee('3 days in between not sent: ask the branch to click “Send now” in its own system');
        \App\Models\TradeDay::withoutGlobalScopes()->where('institution_id', $this->shops['yaounde']['shop']->id)->where('date', '2026-12-08')->delete();
        BodyContext::flush();
        $this->assertStringContainsString('1 day in between not sent: ask the branch to click “Send now” in its own system', $this->readable('/body', 'Yaoundé Wednesday', 'All branches'));
        $help = \App\Support\PageHelp::for('body.dashboard', 'business');
        $this->assertStringContainsString('opens “Owner\'s console” in the branch\'s own system and clicks “Send now”', implode(' ', $help['read']));

        // The next month begins, and nothing of it has come from anybody yet.
        $this->at('2027-01-01 07:00');
        $this->assertStringContainsString('This month so far · nothing sent this month', $this->readable('/body', 'Yaoundé Friday', 'All branches'));
        $this->assertStringContainsString('Month so far — from 0 of 2 branches', $this->readable('/body', 'All branches', 'To look into, this week'));
    }

    /** With every day sent nothing of this shows, whatever the day of the month, and a morning before opening is no gap. */
    public function test_an_owner_whose_branches_sent_every_day_reads_no_word_about_missing_days(): void
    {
        $this->actingAs($this->boss);
        foreach (['2026-12-01 18:00', '2026-12-05 18:00', '2026-12-06 18:00', '2026-12-31 18:00', '2027-01-01 18:00', '2027-01-31 18:00', '2027-02-01 07:00', '2027-02-28 18:00', '2027-03-31 18:00'] as $n => $when) {
            $this->at($when);
            if (! str_ends_with($when, '07:00')) {
                $this->traded('douala', $n === 0 ? '2026-06-20' : now()->subDays(40)->toDateString());
                $this->traded('yaounde', $n === 0 ? '2026-06-20' : now()->subDays(40)->toDateString(), 656000);
            }
            foreach (['/body', route('body.business.sales', ['days' => 30]), route('body.business.sales', ['days' => 90])] as $page) {
                $text = $this->readable($page);
                foreach (['day sent', 'not sent', 'did not send', 'not compared', 'of 2 branches', 'not heard from today'] as $words) {
                    if (str_ends_with($when, '07:00') && $words === 'of 2 branches') {
                        continue;
                    }
                    $this->assertStringNotContainsString($words, $text, $when.' '.$page);
                }
            }
        }
        // 31 March beside the 28 days of February.
        $this->assertStringContainsString('This month so far 50 840 000 · profit 20 336 000 · ▲ 11% against the same days last month', $this->readable('/body'));
    }

    /** The page of a branch said nothing could be looked into, while To look into listed points about it. */
    public function test_a_branchs_own_page_says_what_there_is_to_look_into_about_it(): void
    {
        $this->fill();
        $this->actingAs($this->boss);
        $page = fn (string $who) => route('body.institutions.show', $this->shops[$who]['shop']);
        $list = fn (string $who) => route('body.business.checks', ['branch' => $this->shops[$who]['shop']->uuid]);

        $this->travelTo(now('Africa/Douala')->setTime(20, 0));
        BodyContext::flush();
        $this->get($page('yaounde'))->assertOk()->assertDontSee('Nothing can be looked into')->assertDontSee('needs looking into')
            ->assertSee('4 things to look into over the last 30 days, 1 needing action. See the list.')->assertSee('href="'.$list('yaounde').'"', false);

        // The list it opens holds those and no other, and leads back to all.
        $checks = $this->readable($list('yaounde'), 'Only what concerns Yaoundé.', 'A branch counts as silent');
        $this->assertStringContainsString('Till short Yaoundé', $checks);
        $this->assertStringNotContainsString('Douala', $checks);
        $this->assertSame(4, substr_count($checks, 'Yaoundé') - 1);
        $this->get($list('yaounde'))->assertSee('Show all branches');
        $this->get(route('body.business.checks'))->assertDontSee('Only what concerns')->assertDontSee('Show all branches');

        // A branch with nothing to ask about, one that never sent, and one that has stopped.
        \App\Models\TradeDay::withoutGlobalScopes()->update(['sales_amount' => 500000, 'checks' => json_encode($this->fixture('trade')['days'][1]['checks'])]);
        \App\Models\ShopPosition::withoutGlobalScopes()->update(['figures' => json_encode(['customers_owe' => '0.00'])]);
        BodyContext::flush();
        $this->get($page('douala'))->assertSee('Nothing about it needs looking into over the last 30 days.');
        $oldest = \App\Models\TradeDay::withoutGlobalScopes()->where('institution_id', $this->shops['douala']['shop']->id)->orderBy('date')->value('id');
        \App\Models\TradeDay::withoutGlobalScopes()->where('id', '!=', $oldest)->delete();
        \App\Models\TradeDay::withoutGlobalScopes()->where('id', $oldest)->update(['date' => now()->subDays(40)->toDateString()]);
        BodyContext::flush();
        $this->get($page('douala'))->assertSee('It has sent no sales over the last 30 days, so there is nothing to look at.')->assertDontSee('needs looking into');
        \App\Models\TradeDay::withoutGlobalScopes()->delete();
        BodyContext::flush();
        $this->get($page('douala'))->assertSee('It has sent no sales yet, so there is nothing to look at.')->assertDontSee('Nothing can be looked into');

        // Somebody without the money opens the same list, without an amount.
        $this->actingAs($this->withoutTheMoney('yaounde'));
        $this->get($page('yaounde'))->assertOk()->assertDontSee('Nothing can be looked into');
        // Another branch's address says nothing to him: he reads his own.
        $this->assertStringNotContainsString('Douala', $this->readable($list('douala')));
    }

    /** The rules are written for schools and hospitals: the page of a branch led its owner to them. */
    public function test_a_branchs_page_does_not_lead_its_owner_to_rules_about_schools(): void
    {
        $this->fill();
        $this->actingAs($this->boss);
        BodyContext::flush();
        $this->get(route('body.institutions.show', $this->shops['douala']['shop']))->assertOk()->assertSee('over the last 30 days')
            ->assertDontSee('your rules')->assertDontSee('Your rule')->assertDontSee(route('body.compliance.index'), false);
    }

    public function test_the_owner_may_stop_the_branches_seeing_each_others_stock(): void
    {
        $this->actingAs($this->boss)->post(route('body.business.share-stock'), ['share' => 0])->assertRedirect();
        $this->assertFalse($this->owner->fresh()->share_stock);
    }

    /** A branch whose sales came all day read "Last check-in: never", and its first figures never ticked. */
    public function test_a_branch_whose_sales_arrive_is_in_touch(): void
    {
        $shop = $this->shops['douala']['shop'];
        $step = fn () => collect(app(\App\Services\OnboardingChecklistService::class)->for($shop->fresh())['steps'])->firstWhere('key', 'first_push');
        $this->assertFalse($step()->done);
        $this->assertSame('First figures received', $step()->label);

        // A test of the connection is a check-in, and no figure yet.
        $this->send('douala', 'heartbeat', ['note' => 'Connection test']);
        $this->assertFalse($step()->done);
        $shop->fresh()->forceFill(['last_heartbeat_at' => null])->saveQuietly();

        $this->fill();

        $this->assertNotNull($shop->fresh()->last_heartbeat_at);
        $this->assertTrue($step()->done);
        $this->assertSame('up to date', \App\Support\ReportingState::of($shop->fresh())->text);
    }
}
