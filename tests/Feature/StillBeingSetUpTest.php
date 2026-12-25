<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Headcount;
use App\Models\IndicatorDataset;
use App\Models\IndicatorDatasetAssignment;
use App\Models\Institution;
use App\Models\InstitutionNote;
use App\Models\PeriodReport;
use App\Models\StaffMember;
use App\Services\IndicatorService;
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

    // ── The pages about people, rules, visits and forms ─────────────────

    /** Pupils and a staff list for November, beside the report the school sent. */
    private function people(Institution $school): void
    {
        $from = ['body_id' => $school->body_id, 'institution_id' => $school->id, 'period_report_id' => PeriodReport::withoutBodyScope()->where('institution_id', $school->id)->value('id'), 'period' => '2026-11'];
        Headcount::create($from + ['pupils' => 100, 'session' => '2026/2027', 'staff' => 1]);
        StaffMember::create($from + ['number' => 'N'.$school->id, 'name' => 'Person of '.$school->name, 'name_key' => 'person '.$school->id, 'number_key' => 'n'.$school->id]);
    }

    private function form(): IndicatorDataset
    {
        $form = IndicatorDataset::withoutGlobalScopes()->create(['body_id' => $this->body->id, 'code' => 'PUPILS', 'name_en' => 'Pupils', 'name_fr' => 'Élèves', 'period_type' => 'monthly', 'sector' => 'schools', 'is_active' => true]);
        $form->indicators()->create(['code' => 'ROLL', 'name_en' => 'Pupils on roll', 'name_fr' => 'Élèves', 'value_type' => 'integer', 'disaggregation' => 'none', 'over_months' => 'last', 'is_active' => true]);
        IndicatorDatasetAssignment::create(['indicator_dataset_id' => $form->id, 'body_id' => $this->body->id]);

        return $form;
    }

    private function fill(IndicatorDataset $form, string ...$schools): void
    {
        foreach ($schools as $name) {
            app(IndicatorService::class)->record(Institution::withoutBodyScope()->where('name', $name)->sole(), $form->fresh(), '2026-11', ['ROLL' => ['value' => 70, 'by' => null, 'reason' => null, 'source' => 'manual']], 'console');
        }
    }

    public function test_pupils_and_staff_are_measured_against_the_same_number(): void
    {
        foreach (Institution::withoutBodyScope()->whereIn('name', ['St Albert', 'St Bede', 'St Cyril'])->get() as $school) {
            $this->people($school);
        }
        $this->as($this->person('Sister Ruth', 'education_secretary', $this->body));

        $page = $this->get(route('body.people.index'))->assertOk()
            ->assertSee('From 3 of 4 schools.')->assertDontSee('of 5')
            ->assertSee('1 school sent no pupil numbers for November 2026')
            ->assertSee('1 is still being set up.')->assertSee('Not counted above: St Agatha.');
        $this->assertSame(['St Damian'], $page->viewData('overview')->no_pupils->map(fn ($row) => $row->institution->name)->all());
        $about = json_encode($this->workbook($this->get(route('body.people.export'))->assertOk()->streamedContent()));
        $this->assertStringContainsString('from 3 of 4 schools', $about);
        $this->assertStringNotContainsString('of 5 schools', $about);

        $this->get(route('body.people.staff'))->assertOk()
            ->assertSee('on the lists of 3 of 4 schools.')->assertSee('1 is still being set up.')->assertSee('Not counted here: St Agatha.')
            ->assertSee('1 school sent no staff list for November 2026')->assertDontSee('of 5 schools');
        $lists = $this->workbook($this->get(route('body.people.staff.export'))->assertOk()->streamedContent());
        $this->assertStringContainsString('3 of 4 schools sent a list', json_encode($lists));
        $this->assertWorkbookRow($lists['Lists'], ['St Agatha', 'still being set up']);

        // Once it sends, it counts like the others.
        $this->money($this->moving);
        $this->people($this->moving);
        $this->get(route('body.people.index'))->assertOk()->assertSee('From 4 of 5 schools.')->assertDontSee('being set up');
        $this->get(route('body.people.staff'))->assertOk()->assertSee('on the lists of 4 of 5 schools.')->assertDontSee('being set up');
    }

    public function test_the_rules_too(): void
    {
        $this->schedule($this->body);
        $this->as($this->person('Sister Ruth', 'education_secretary', $this->body));

        $this->get(route('body.compliance.index'))->assertOk()
            ->assertSee('at 4 of 4 schools')->assertDontSee('of 5 schools')->assertSee('1 is still being set up. Nothing is checked there yet.')
            ->assertSee('not live yet');

        $this->sendReport($this->moving);
        $this->get(route('body.compliance.index'))->assertOk()->assertSee('at 4 of 5 schools')->assertDontSee('being set up');
    }

    public function test_the_visits_too(): void
    {
        $this->as($this->person('Sister Ruth', 'education_secretary', $this->body));
        $visit = fn (string $name) => InstitutionNote::create(['body_id' => $this->body->id, 'institution_id' => Institution::withoutBodyScope()->where('name', $name)->value('id'), 'user_id' => auth()->id(), 'kind' => 'visit', 'noted_on' => '2026-12-01', 'body' => 'Went there.']);
        $visit('St Albert');

        $this->get(route('body.visits.index'))->assertOk()->assertSee('3 of 4 schools have no visit')->assertSee('1 is still being set up.')->assertDontSee('of 5 schools');
        $this->get(route('body.visits.index', ['view' => 'schools']))->assertOk()->assertSeeInOrder(['St Agatha', 'still being set up', 'St Bede'])->assertSee('none this term');

        // Its own visit is shown, and does not stand in for one of the others.
        $visit('St Agatha');
        $this->get(route('body.visits.index', ['view' => 'schools']))->assertOk()->assertSee('3 of 4 schools have no visit')->assertSeeInOrder(['St Albert', 'once', 'once']);

        $this->sendReport($this->moving);
        $this->get(route('body.visits.index'))->assertOk()->assertSee('3 of 5 schools have no visit')->assertDontSee('being set up');
    }

    public function test_the_statistics_too(): void
    {
        $form = $this->form();
        $this->fill($form, 'St Albert', 'St Bede', 'St Cyril');
        $this->as($this->person('Sister Ruth', 'education_secretary', $this->body));
        $year = ['dataset' => $form, 'range' => 'custom', 'from' => '2026-10', 'to' => '2026-11'];

        $this->get(route('body.indicators.index'))->assertOk()->assertSee('3 complete, 0 with gaps, 1 not yet. 1 is still being set up.')->assertSee('of 4')->assertDontSee('of 5');
        $this->get(route('body.indicators.show', $form))->assertOk()->assertSee('3 of 4 have reported')->assertSee('Reporting rate 75%')
            ->assertSee('1 is still being set up.')->assertSeeInOrder(['St Agatha', 'still being set up', 'St Damian', 'not yet']);
        $this->get(route('body.indicators.results', $form))->assertOk()->assertSee('added up from 3 of 4')
            ->assertSee('because they have not reported November 2026: St Damian.')->assertSee('Not counted here: St Agatha.');
        $this->get(route('body.indicators.report', $form))->assertOk()->assertSee('Reporting rate 3 of 4 (75%).')->assertSee('1 is still being set up.');
        $this->get(route('body.indicators.report', $year))->assertOk()->assertSee('3 of the 8 monthly reports expected (38%).')->assertSee('They come from 3 of 4 schools.');
        $this->get(route('body.indicators.analyse', $year))->assertOk()->assertSee('from 3 of 4 schools.')->assertSee('1 is still being set up.')->assertDontSee('of 5 schools');
        $this->get(route('body.indicators.analyse', $year + ['view' => 'reporting']))->assertOk()->assertSee('% of 4 schools')->assertSee('3/4')->assertDontSee('3/5');

        $book = $this->workbook($this->get(route('body.indicators.export', $form))->assertOk()->streamedContent());
        $this->assertStringContainsString('3 of 4 schools (75%)', json_encode($book));
        $this->assertWorkbookRow($book['Who reported'], ['St Agatha', $this->body->name, 'still being set up']);
        $book = json_encode($this->workbook($this->get(route('body.indicators.analyse.xlsx', $year))->assertOk()->streamedContent()));
        $this->assertStringContainsString('4 schools. 1 is still being set up.', $book);

        // Figures typed in for it: it counts.
        $this->fill($form, 'St Agatha');
        $this->get(route('body.indicators.index'))->assertOk()->assertSee('4 complete, 0 with gaps, 1 not yet')->assertDontSee('being set up');
        $this->get(route('body.indicators.report', $form))->assertOk()->assertSee('Reporting rate 4 of 5 (80%).')->assertDontSee('being set up');
        $this->get(route('body.indicators.analyse', $year))->assertOk()->assertSee('from 4 of 5 schools.');
    }

    public function test_compare_schools_too_on_the_page_and_in_the_workbook(): void
    {
        foreach (['St Albert', 'St Bede', 'St Cyril', 'St Damian'] as $name) {
            foreach (['2026-10', '2026-11'] as $period) {
                $this->daybook(Institution::withoutBodyScope()->where('name', $name)->sole(), $period);
            }
        }
        $both = ['from' => '2026-10', 'to' => '2026-11'];
        $url = route('body.daybook.compare', $both);

        $html = $this->get($url)->assertOk()
            ->assertSeeInOrder(['St Agatha', 'still being set up', 'Total for 4 of 4 schools'])
            ->assertDontSee('no daybook sent for these months')
            ->assertDontSee('0 of 2')
            // Everyone who is expected to sent every month: nothing is missing.
            ->assertDontSee('A month that did not arrive is not in it')
            ->assertDontSee('sent every month')->getContent();
        $this->assertStringNotContainsString('text-amber-700">–', $html);

        $book = $this->workbook($this->get(route('body.daybook.compare.xlsx', $both))->assertOk()->streamedContent());
        $this->assertWorkbookRow($book['Side by side'], ['St Agatha', 'still being set up']);
        $this->assertWorkbookRow($book['Side by side'], ['Total for 4 of 4 schools']);
        $this->assertWorkbookRow($book['Month by month'], ['St Agatha', 'Money in', 'still being set up', 'still being set up']);
        $this->assertStringNotContainsString('Sent every month', json_encode($book));
        $this->assertStringNotContainsString('St Agatha","Money in","not sent', json_encode($book));

        // Live and silent, it is one that did not send, as before.
        $this->moving->forceFill(['live_from' => null])->saveQuietly();
        $this->get($url)->assertOk()->assertSee('no daybook sent for these months')->assertSee('0 of 2')->assertSee('Total for 4 of 5 schools');
        $this->assertWorkbookRow($this->workbook($this->get(route('body.daybook.compare.xlsx', $both))->streamedContent())['Month by month'], ['St Agatha', 'Money in', 'not sent', 'not sent']);
    }

    private function daybook(Institution $school, string $period): void
    {
        $filing = \App\Models\DaybookFiling::withoutBodyScope()->create([
            'body_id' => $school->body_id, 'institution_id' => $school->id, 'period' => $period, 'sequence' => 1, 'is_current' => true, 'currency' => 'XAF',
            'money_in' => 0, 'money_out' => 0, 'line_count' => 1, 'payload_hash' => hash('sha256', $school->id.$period), 'generated_at' => now(), 'received_at' => now(),
        ]);
        \App\Models\DaybookLine::withoutBodyScope()->create([
            'daybook_filing_id' => $filing->id, 'body_id' => $school->body_id, 'institution_id' => $school->id, 'line_date' => $period.'-05', 'ref' => 'R1',
            'description' => 'A line', 'heading' => 'Tuition', 'kind' => 'fee', 'direction' => 'in', 'amount' => 1000, 'method' => 'cash', 'source_id' => 'fee:1',
        ]);
    }
}
