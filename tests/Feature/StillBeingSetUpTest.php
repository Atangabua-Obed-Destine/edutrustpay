<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Institution;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSchools;
use Tests\TestCase;

/**
 * A school that is not live yet, and has sent nothing, is not one of the "of N
 * schools" any total is measured against: the count of reports and the money
 * beside it say the same number.
 */
class StillBeingSetUpTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    private Body $body;

    private Institution $moving;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startSchoolsConsole();
        $this->body = $this->makeBody('Archdiocese of Bamenda');

        foreach (['St Albert', 'St Bede', 'St Cyril'] as $name) {
            $this->money($this->makeSchool($this->body, $name));
        }
        $this->makeSchool($this->body, 'St Damian');
        $this->moving = $this->makeSchool($this->body, 'St Agatha', ['live_from' => '2030-01-01']);
        $this->as($this->person('Mr Tabi', 'bursary_head', $this->body));
    }

    /** A report with income, spending, cash, fees and what is owed. */
    private function money(Institution $school): void
    {
        $report = $this->sendReport($school, [], ['expected' => '1000.00', 'collected' => '400.00', 'owed' => '600.00']);
        $report->forceFill(['capabilities' => ['fees', 'ledger', 'receivables'], 'surplus_deficit' => '10.00', 'cash_closing' => '50.00', 'receivables_total' => '600.00'])->saveQuietly();
        $report->lines()->create(['section' => 'income', 'ohada_group' => '71', 'amount' => '100.00']);
        $report->lines()->create(['section' => 'expenditure', 'ohada_group' => '66', 'amount' => '90.00']);
    }

    public function test_the_reports_and_the_money_are_measured_against_the_same_number(): void
    {
        $page = $this->get(route('body.dashboard'))->assertOk();
        $tiles = collect($page->viewData('overview')->tiles);

        $this->assertSame('3 of 4', $tiles[0]->value);
        $this->assertStringContainsString('3 of 4 schools sent their report for November 2026. Still missing: St Damian. 1 is still being set up.', $tiles[0]->hint);
        $this->assertSame(['From 3 of 4 schools only.'], $tiles->pluck('caveat')->filter()->unique()->values()->all());
        $page->assertSee('for 3 of 4 schools')->assertDontSee('of 5 schools')->assertSee('still being set up');
    }

    public function test_all_schools_together_names_it_apart_from_those_missing(): void
    {
        $page = $this->get(route('body.consolidation'))->assertOk()
            ->assertSee('Added up from 3 of 4 schools: 1 sent no report. 1 is still being set up.')
            ->assertSeeInOrder(['No report', '(1):', 'St Damian', 'Still being set up', '(1):', 'St Agatha'])
            ->assertSee('Total for 3 of 4 schools')
            ->assertDontSee('3 of 5 schools');
        $this->assertSame(['no report' => ['St Damian'], 'still being set up' => ['St Agatha']], $page->viewData('leftOut'));

        $this->get(route('body.consolidation', ['from' => '2026-09', 'period' => '2026-11']))->assertOk()
            ->assertSee('3 of 4 schools')->assertDontSee('3 of 5 schools');
    }

    public function test_what_is_owed_and_the_budgets_too(): void
    {
        $this->get(route('body.owed'))->assertOk()
            ->assertSee('from 3 of 4')
            ->assertSee('1 of 4 schools sent none of these figures for November 2026. 1 is still being set up.')
            ->assertDontSee('of 5 ')->assertDontSee('from 3 of 5');

        $this->get(route('body.budgets.compare'))->assertOk()
            ->assertSee('No budget sheet for November 2026 from 4 of 4 schools.')->assertSee('1 is still being set up.');
    }

    public function test_once_it_sends_figures_it_counts_like_the_others(): void
    {
        $this->money($this->moving);

        $this->get(route('body.consolidation'))->assertOk()
            ->assertSee('Added up from 4 of 5 schools: 1 sent no report.')->assertDontSee('still being set up');
        $this->get(route('body.owed'))->assertOk()->assertSee('from 4 of 5');
    }
}
