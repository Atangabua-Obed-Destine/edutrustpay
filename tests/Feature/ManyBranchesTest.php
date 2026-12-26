<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Institution;
use App\Models\InstitutionCredential;
use App\Models\Role;
use App\Models\TradeDay;
use App\Models\User;
use App\Services\BusinessService;
use App\Support\BodyContext;
use App\Support\BodyHost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * An owner with more than four branches. The charts drew the first four and
 * did not say so, so a bar was smaller than its line in the table beside it.
 */
class ManyBranchesTest extends TestCase
{
    use RefreshDatabase;

    private const COLOURS = ['#257de0', '#f47230', '#00b894', '#f2a600', '#ee7fac', '#008a17', '#6a4ce2', '#ec4647'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->travelTo('2026-12-23 11:00');
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    /**
     * An owner whose branches sold these amounts a day, for forty days, all of one category.
     *
     * @param  array<string, int|null>  $sold  by the branch's short name; null for one that never sent
     */
    private function owner(array $sold): User
    {
        BodyContext::flush();
        BodyHost::flush();
        $body = Body::create(['name' => 'Dix Maisons', 'type' => 'Business', 'sector' => 'business', 'country' => 'Cameroon', 'currency' => 'XAF', 'fiscal_year_start_month' => 1]);
        $none = ['count' => 0, 'amount' => '0.00'];
        foreach ($sold as $name => $amount) {
            $shop = Institution::withoutBodyScope()->create(['body_id' => $body->id, 'name' => 'Dix Maisons '.$name, 'type' => 'business', 'system' => 'posinnova']);
            InstitutionCredential::issue($shop, 'Test');
            for ($i = 39; $amount !== null && $i >= 0; $i--) {
                TradeDay::withoutGlobalScopes()->create(['institution_id' => $shop->id, 'body_id' => $body->id, 'date' => now()->subDays($i)->toDateString(), 'ended' => $i > 0, 'currency' => 'XAF',
                    'sales_count' => 2, 'sales_amount' => $amount, 'cost' => $amount / 2, 'discounts' => 0, 'returns' => 0, 'profit' => $amount / 2, 'units' => 2, 'received_cash' => $amount, 'received_total' => $amount,
                    'categories' => [['name' => 'Living room', 'amount' => $amount, 'cost' => $amount / 2, 'units' => 2]], 'sellers' => [],
                    'checks' => ['voided' => $none, 'below_cost' => $none, 'big_discounts' => $none, 'till_short' => $none, 'stock_losses' => $none], 'generated_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'), 'received_at' => now()]);
            }
        }
        $boss = User::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'password', 'role' => 'body_admin', 'body_id' => $body->id]);
        $boss->roles()->sync([Role::where('name', 'body_admin')->value('id')]);

        return $boss;
    }

    /** @return list<array<string, string>> the legend of each chart on the sales page: colour => branch */
    private function legends(string $html): array
    {
        preg_match_all('~<ul class="etp-legend.*?</ul>~s', $html, $lists);

        return array_map(function ($list) {
            preg_match_all('~background: (#[0-9a-f]{6})"></span>([^<]+)</button>~', $list, $m);

            return array_combine($m[1], $m[2]);
        }, $lists[0]);
    }

    public function test_every_one_of_five_branches_is_drawn_and_a_bar_equals_the_table(): void
    {
        $this->actingAs($this->owner(['Akwa' => 100000, 'Bonanjo' => 200000, 'Deido' => 300000, 'Kribi' => 400000, 'Limbe' => 500000]));
        $html = $this->get(route('body.business.sales', ['days' => 30]))->assertOk()->getContent();

        $legends = $this->legends($html);
        $this->assertCount(5, $legends);
        foreach ($legends as $legend) {
            $this->assertSame(array_combine(array_slice(self::COLOURS, 0, 5), ['Akwa', 'Bonanjo', 'Deido', 'Kribi', 'Limbe']), $legend);
        }
        // Thirty days of 1 500 000 in all: the bar, and its line in the table.
        $this->assertStringContainsString('Living room&#10;Akwa: 3 000 000&#10;Bonanjo: 6 000 000&#10;Deido: 9 000 000&#10;Kribi: 12 000 000&#10;Limbe: 15 000 000&#10;Together: 45 000 000', $html);
        $this->assertMatchesRegularExpression('~>Living room</td>\s*<td[^>]*>45 000 000</td>~', $html);
        $this->assertStringNotContainsString('Other branches', $html);

        // Two lines whose colours are close differ by their markers, in the legend too.
        $this->assertStringContainsString('<rect class="etp-dot"', $html);
        $this->assertMatchesRegularExpression('~rounded-full" style="background: #257de0"~', $html);
        $this->assertMatchesRegularExpression('~rounded-\[2px\]" style="background: #f2a600"~', $html);
    }

    public function test_eight_branches_have_a_colour_each(): void
    {
        $names = ['Akwa', 'Bafoussam', 'Bamenda', 'Bonaberi', 'Deido', 'Garoua', 'Limbe', 'Maroua'];
        $this->actingAs($this->owner(array_fill_keys($names, 100000)));

        foreach ($this->legends($this->get(route('body.business.sales'))->assertOk()->assertDontSee('Other branches')->getContent()) as $legend) {
            $this->assertSame(array_combine(self::COLOURS, $names), $legend);
        }
    }

    public function test_with_ten_branches_the_smallest_are_drawn_as_one_and_named(): void
    {
        $this->actingAs($this->owner(['Akwa' => 900000, 'Bafoussam' => 100000, 'Bamenda' => 800000, 'Bonaberi' => 700000, 'Buea' => 600000, 'Deido' => null, 'Garoua' => 500000, 'Kribi' => 400000, 'Limbe' => 200000, 'Maroua' => 300000]));

        // Whatever days are looked at, a branch keeps its colour.
        foreach ([7, 30, 365] as $days) {
            $html = $this->get(route('body.business.sales', ['days' => $days]))->assertOk()->getContent();
            $legends = $this->legends($html);
            $this->assertCount(5, $legends);
            foreach ($legends as $legend) {
                $this->assertSame(array_combine(self::COLOURS, ['Akwa', 'Bamenda', 'Bonaberi', 'Buea', 'Garoua', 'Kribi', 'Maroua', 'Other branches']), $legend, (string) $days);
            }
            // Once under each chart of the branches, the two of the six months sharing one.
            $this->assertSame(4, substr_count($html, '“Other branches” in the chart: Bafoussam, Deido and Limbe together.'));
        }

        $html = $this->get(route('body.business.sales', ['days' => 30]))->getContent();
        $this->assertStringContainsString('Maroua: 9 000 000&#10;Other branches: 9 000 000&#10;Together: 135 000 000', $html);
        $this->assertMatchesRegularExpression('~>Living room</td>\s*<td[^>]*>135 000 000</td>~', $html);
        $this->assertStringNotContainsString('Not drawn', $html);
    }

    /** "How customers paid" has a column for each branch, and pushed the page wider than a phone. */
    public function test_every_table_of_the_owners_pages_scrolls_in_its_own_box(): void
    {
        $this->actingAs($this->owner(['Akwa' => 100000, 'Bonanjo' => 200000, 'Deido' => 300000, 'Kribi' => 400000, 'Limbe' => 500000]));

        foreach (['/body', route('body.business.sales'), route('body.business.stock'), route('body.business.moves'), route('body.business.checks')] as $page) {
            $doc = new \DOMDocument;
            @$doc->loadHTML('<?xml encoding="utf-8">'.$this->get($page)->assertOk()->getContent());
            foreach ((new \DOMXPath($doc))->query('//main//table[not(ancestor::*[contains(@class, "overflow-x-auto")])]') as $table) {
                $this->fail($page.': '.trim($table->textContent));
            }
        }
        $this->get(route('body.business.sales'))->assertSee('How customers paid');
    }

    public function test_up_to_four_branches_are_drawn_as_before(): void
    {
        $this->actingAs($this->owner(['Akwa' => 100000, 'Bonanjo' => 200000, 'Deido' => 300000, 'Kribi' => 400000]));
        $html = $this->get(route('body.business.sales'))->assertOk()->assertDontSee('Other branches')->getContent();

        foreach ($this->legends($html) as $legend) {
            $this->assertSame(array_combine(array_slice(self::COLOURS, 0, 4), ['Akwa', 'Bonanjo', 'Deido', 'Kribi']), $legend);
        }
        $this->assertStringNotContainsString('<rect class="etp-dot"', $html);
        $this->assertStringNotContainsString('rounded-full" style="background', $html);
    }

    public function test_what_none_of_several_branches_sent_is_not_added_up_to_zero(): void
    {
        $this->assertSame([null, 5, 3.5, 0], BusinessService::together([[null, 2, 3.5, 0], [null, 3, null, 0]]));
        $this->assertSame([null, 2], BusinessService::together([[null, 2]]));
    }

    public function test_a_chart_with_more_series_than_colours_names_those_it_leaves_out(): void
    {
        $series = array_map(fn ($n) => ['name' => 'Line '.$n, 'values' => [$n]], range(1, 10));
        $html = Blade::render('<x-chart type="column" :categories="[\'May\']" :series="$series" />', ['series' => $series]);
        $this->assertStringContainsString('This chart has room for 8. Not drawn: Line 9, Line 10.', $html);

        $html = Blade::render('<x-chart type="column" :categories="[\'May\']" :series="$series" />', ['series' => array_slice($series, 0, 8)]);
        $this->assertStringNotContainsString('Not drawn', $html);
    }
}
