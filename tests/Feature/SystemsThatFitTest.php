<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Support\PageHelp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSchools;
use Tests\TestCase;

/**
 * A health service was offered the accounting systems of schools when it added
 * a hospital, and its help on roles and people spoke of fees and of a Deputy
 * Education Secretary.
 */
class SystemsThatFitTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startSchoolsConsole();
    }

    /** @return array<string, string> what the list of accounting systems offers on this page, by its value */
    private function offered(string $url): array
    {
        $html = $this->get($url)->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<select name="system".*?</select>~s', $html, $list));
        preg_match_all('~<option value="([^"]*)"\s*(selected)?[^>]*>(.*?)</option>~s', $list[0], $m, PREG_SET_ORDER);

        return array_combine(array_column($m, 1), array_map(fn ($o) => trim(html_entity_decode($o[3])).($o[2] ? ' (chosen)' : ''), $m));
    }

    public function test_a_body_is_offered_the_systems_that_fit_what_it_manages(): void
    {
        $new = route('body.manage.institutions.create');
        $admin = fn (string $sector) => $this->person('Admin '.$sector, 'body_admin', $this->makeBody('Body of '.$sector, null, ['sector' => $sector]));

        $this->as($admin('health'));
        $this->assertSame(['posinnova' => 'posinnova — hospitals, pharmacies, shops'], $this->offered($new));
        $this->as($admin('business'));
        $this->assertSame(['posinnova' => 'posinnova — shops'], $this->offered($new));
        // A diocese may have a bookshop beside its schools.
        $this->as($admin('schools'));
        $this->assertSame(['edutrustshsm' => 'edutrustshsm — nursery to high school (chosen)', 'paxhitestbed' => 'paxhitestbed — higher education', 'posinnova' => 'posinnova — shops'], $this->offered($new));
        $this->as($admin('both'));
        $all = ['edutrustshsm' => 'edutrustshsm — nursery to high school (chosen)', 'paxhitestbed' => 'paxhitestbed — higher education', 'posinnova' => 'posinnova — hospitals, pharmacies, shops'];
        $this->assertSame($all, $this->offered($new));

        // The operator enrols for every body.
        $operator = \App\Models\User::create(['name' => 'Operator', 'email' => 'operator@example.test', 'password' => 'password', 'role' => 'super_admin', 'body_id' => null]);
        $this->as($operator);
        $this->assertSame($all, $this->offered(route('admin.institutions.create')));
    }

    /** One already saved stays, and saving the page without touching it keeps it. */
    public function test_a_system_already_saved_can_still_be_chosen_when_editing(): void
    {
        $health = $this->makeBody('Health service', null, ['sector' => 'health']);
        $hospital = $this->makeSchool($health, 'St Blaise', ['type' => 'health', 'system' => 'edutrustshsm']);
        $other = $this->makeSchool($health, 'St Luke', ['type' => 'health', 'system' => 'posinnova']);
        $this->as($this->person('Admin', 'body_admin', $health));

        $this->assertSame(['posinnova' => 'posinnova — hospitals, pharmacies, shops', 'edutrustshsm' => 'edutrustshsm (chosen)'], $this->offered(route('body.manage.institutions.edit', $hospital)));
        $this->assertSame(['posinnova' => 'posinnova — hospitals, pharmacies, shops (chosen)'], $this->offered(route('body.manage.institutions.edit', $other)));
    }

    public function test_the_help_of_a_health_service_speaks_of_no_fees(): void
    {
        $health = $this->makeBody('Health service', null, ['sector' => 'health']);
        $this->as($this->person('Admin', 'body_admin', $health));

        foreach (array_keys(PageHelp::all()) as $key) {
            [$route, $sector] = array_pad(explode('|', $key, 2), 2, null);
            if (in_array($sector, ['schools', 'business'], true) || str_starts_with($route, 'admin.')) {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression('/\b(schools?|fees?|education|pupils?)\b/i', json_encode(PageHelp::for($route, 'health'), JSON_UNESCAPED_UNICODE), $route);
        }

        $seeTheMoney = PageHelp::for('body.manage.roles.create', 'health')['words']['See the money'];
        $this->assertSame('The permission that shows cash, ledgers, budgets and insurers. People without it see the rest of each page.', $seeTheMoney);
        // The others read what they read before.
        $this->assertStringContainsString('cash, ledgers, fees, budgets and insurers', PageHelp::for('body.manage.roles.create', 'schools')['words']['See the money']);
    }
}
