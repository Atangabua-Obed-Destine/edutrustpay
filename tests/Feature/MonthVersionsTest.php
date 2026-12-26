<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Models\ReportLine;
use App\Models\Role;
use App\Models\User;
use App\Support\BodyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A month a school sent more than once: an earlier version can be opened, and
 * two versions are set side by side with what changed marked.
 */
class MonthVersionsTest extends TestCase
{
    use RefreshDatabase;

    private Body $body;

    private Institution $school;

    protected function setUp(): void
    {
        parent::setUp();
        BodyContext::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->travelTo('2026-12-10 09:00:00');
        $this->body = Body::create(['name' => 'Archdiocese of Bamenda', 'type' => 'archdiocese']);
        $this->school = Institution::withoutBodyScope()->create(['body_id' => $this->body->id, 'name' => 'St Jerome', 'type' => 'school_secondary', 'system' => 'edutrustshsm']);
    }

    public function test_an_earlier_version_opens_and_says_it_is_not_the_one_in_use(): void
    {
        $this->version(1, ['70' => '400000.00'], ['60' => '100000.00']);
        $this->version(2, ['70' => '450000.00'], ['60' => '100000.00'], current: true);

        $this->as('bursary_head')->get($this->month())->assertOk()
            ->assertSee('450 000')
            ->assertDontSee('not the one in use')
            ->assertSee('What changed');

        $this->get($this->month(['version' => 1]))->assertOk()
            ->assertSee('This is version 1 of November 2026, not the one in use.')
            ->assertSee('was replaced by version 2')
            ->assertSee('400 000')->assertSee('Open the version in use');

        $this->get($this->month(['version' => 9]))->assertNotFound();
    }

    public function test_a_month_links_to_what_changed_only_where_that_page_opens(): void
    {
        foreach (['business' => 'business', 'health' => 'health', 'schools' => 'school_secondary'] as $sector => $type) {
            $this->body = Body::create(['name' => 'Body for '.$sector, 'type' => 'Other', 'sector' => $sector]);
            $this->school = Institution::withoutBodyScope()->create(['body_id' => $this->body->id, 'name' => 'One of '.$sector, 'type' => $type, 'system' => 'posinnova']);
            $this->version(1, ['70' => '400000.00'], ['60' => '100000.00']);
            $this->version(2, ['70' => '450000.00'], ['60' => '100000.00'], current: true);

            foreach ([[], ['version' => 1]] as $query) {
                $html = $this->as('body_admin')->get($this->month($query))->assertOk()->assertSee('was sent 2 times')->getContent();
                preg_match_all('#href="([^"]+/versions[^"]*)"#', $html, $links);

                $this->assertSame($type === 'school_secondary', $links[1] !== [], $type);
                foreach ($links[1] as $link) {
                    $this->get(html_entity_decode($link))->assertOk();
                }
            }
        }
    }

    public function test_two_versions_are_compared_and_what_changed_is_marked_in_words(): void
    {
        $this->version(1, ['70' => '400000.00', '75' => '20000.00'], ['60' => '100000.00'], ['cash_closing' => '900000.00', 'receivables_total' => '50000.00']);
        // Sent again for another reason: the same figures.
        $this->version(2, ['70' => '450000.00'], ['60' => '100000.00', '61' => '7000.00'], ['cash_closing' => '900000.00', 'capabilities' => ['ledger', 'payables'], 'payables_total' => '30000.00']);
        $this->version(3, ['70' => '450000.00'], ['60' => '100000.00', '61' => '7000.00'], ['cash_closing' => '900000.00', 'capabilities' => ['ledger', 'payables'], 'payables_total' => '30000.00'], current: true);

        // Nobody chose: the one in use against the nearest that differs.
        $page = $this->as('bursary_head')->get($this->compare())->assertOk()
            ->assertSee('between version 1 and version 3')
            ->assertSee('Version 3 is the one in use.');

        $page->assertSeeInOrder(['Income</td>', '420 000', '450 000', '+30 000'], false)
            ->assertSeeInOrder(['Spending</td>', '100 000', '107 000', '+7 000'], false)
            ->assertSeeInOrder(['Income less spending', '320 000', '343 000', '+23 000'], false)
            ->assertSeeInOrder(['Cash at month end', '900 000', '900 000', 'same'], false)
            // A class only one version lists had nothing in it in the other.
            ->assertSeeInOrder(['Class 75', '20 000', '0', '-20 000'], false)
            ->assertSeeInOrder(['Owed to the school', '50 000', 'not sent', 'no longer sent'], false)
            ->assertSeeInOrder(['Owed by the school', 'not sent', '30 000', 'sent now'], false);

        // The wrong way round is put right; equal figures are said to be equal.
        $this->get($this->compare(['from' => 3, 'to' => 2]))->assertOk()
            ->assertSee('No figure differs between version 2 and version 3.');
    }

    public function test_what_is_owed_is_said_to_be_of_the_day_of_the_report_for_some_systems_only(): void
    {
        $this->version(1, ['70' => '400000.00'], [], ['receivables_total' => '50000.00']);
        $this->version(2, ['70' => '400000.00'], [], ['receivables_total' => '45000.00'], current: true);
        $words = 'Some systems count what is owed on the day the report is made; there it can change though nothing in the month did.';

        // Under the table, and in the help of the page.
        $this->as('bursary_head')->get($this->compare())->assertOk()->assertSee($words)->assertDontSee('What is owed is counted on the day');
        $this->assertContains($words, \App\Support\PageHelp::for('body.institutions.versions', 'schools')['read']);
    }

    public function test_the_shares_of_two_versions_do_not_read_the_same_when_they_differ(): void
    {
        $this->version(1, ['70' => '400000.00'], [], ['capabilities' => ['ledger', 'enrolment'], 'cash_share' => '0.9996']);
        $this->version(2, ['70' => '400000.00'], [], ['capabilities' => ['ledger', 'enrolment'], 'cash_share' => '0.9992'], current: true);

        $this->as('bursary_head')->get($this->compare())->assertOk()
            ->assertSeeInOrder(['Taken as physical cash', '99.96%', '99.92%', '-0.04 points']);
    }

    public function test_the_question_about_a_changed_month_leads_to_what_changed(): void
    {
        $this->version(1, ['70' => '400000.00'], []);
        $report = $this->version(2, ['70' => '450000.00'], [], current: true);
        $finding = \App\Models\Finding::withoutBodyScope()->create([
            'body_id' => $this->body->id, 'institution_id' => $this->school->id, 'period_report_id' => $report->id, 'period' => '2026-11', 'rule' => 'final_restated', 'severity' => 'critical',
            'title' => 'A closed month was refiled', 'explanation' => 'x', 'figures' => ['previous_sequence' => 1, 'new_sequence' => 2], 'status' => 'open', 'first_detected_at' => now(), 'last_seen_at' => now(),
        ]);

        $this->as('bursary_head')->get(route('body.findings.show', $finding))->assertOk()
            ->assertSee(e($this->compare(['from' => 1, 'to' => 2])), false);
    }

    public function test_a_month_sent_once_has_nothing_to_compare(): void
    {
        $this->version(1, ['70' => '400000.00'], [], current: true);

        $this->as('bursary_head')->get($this->compare())->assertOk()->assertSee('has sent November 2026 once');
        $this->get($this->month())->assertDontSee('See what changed');
    }

    public function test_it_is_money_and_stays_inside_the_body(): void
    {
        $this->version(1, ['70' => '400000.00'], []);
        $this->version(2, ['70' => '450000.00'], [], current: true);

        $role = Role::create(['name' => 'no_money', 'display_name' => 'No money', 'body_id' => $this->body->id]);
        $role->permissions()->sync(\App\Models\Permission::whereIn('name', ['body.view', 'institution.view'])->pluck('id'));
        $this->as('no_money')->get($this->compare())->assertForbidden();
        $this->get($this->month(['version' => 1]))->assertOk()->assertDontSee('400 000')->assertDontSee('See what changed');

        $other = Body::create(['name' => 'Diocese of Buea', 'type' => 'diocese']);
        $this->as('bursary_head', $other)->get($this->compare())->assertNotFound();
    }

    // ---------------------------------------------------------------- helpers

    private function month(array $query = []): string
    {
        return route('body.institutions.monthly', ['institution' => $this->school, 'period' => '2026-11'] + $query);
    }

    private function compare(array $query = []): string
    {
        return route('body.institutions.versions', ['institution' => $this->school, 'period' => '2026-11'] + $query);
    }

    private function version(int $sequence, array $income, array $spending, array $with = [], bool $current = false): PeriodReport
    {
        $report = PeriodReport::withoutBodyScope()->create($with + [
            'institution_id' => $this->school->id, 'body_id' => $this->body->id, 'period' => '2026-11', 'sequence' => $sequence,
            'status' => 'provisional', 'is_current' => $current, 'contract_version' => '1.4', 'currency' => 'XAF',
            'capabilities' => ['ledger', 'receivables'], 'payload' => '{}', 'payload_hash' => hash('sha256', '{}'),
            'signature' => str_repeat('a', 64), 'key_id' => 'etp_test', 'generated_at' => now()->addMinutes($sequence), 'received_at' => now()->addMinutes($sequence),
            'surplus_deficit' => number_format(array_sum($income) - array_sum($spending), 2, '.', ''),
        ]);
        foreach (['income' => $income, 'expenditure' => $spending] as $section => $groups) {
            foreach ($groups as $group => $amount) {
                ReportLine::create(['period_report_id' => $report->id, 'section' => $section, 'ohada_group' => (string) $group, 'amount' => $amount]);
            }
        }

        return $report;
    }

    private function as(string $role, ?Body $body = null): self
    {
        $user = User::create(['name' => ucfirst($role), 'email' => $role.uniqid().'@example.test', 'password' => 'password', 'role' => 'body_user', 'body_id' => ($body ?? $this->body)->id]);
        $user->roles()->attach(Role::where('name', $role)->firstOrFail()->id);
        $this->actingAs($user);
        BodyContext::flush();

        return $this;
    }
}
