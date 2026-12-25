<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\BudgetSheet;
use App\Models\DaybookFiling;
use App\Models\DaybookLine;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Models\ReportLine;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSchools;
use Tests\TestCase;

/**
 * A month sent on the 12th with nothing heard since is twelve days of a month.
 * Wherever a month's money is added up or listed, one sentence says so, the
 * same everywhere, and the amounts stay as they came.
 */
class PartMonthsTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    private const SAY = '1 school sent November 2026 only in part: St Martin, on 12 November. What was sent is counted, and the rest of the month is missing.';

    private Body $body;

    private User $bursar;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startSchoolsConsole();
        $this->body = $this->makeBody('Archdiocese of Bamenda', null, ['fiscal_year_start_month' => 10]);
        $this->bursar = $this->person('General Bursar', 'bursary_head', $this->body);
    }

    /**
     * A school that sent October and November with their money, daybook and budget sheet.
     */
    private function school(string $name, string $novemberCame, string $status = 'provisional'): Institution
    {
        $school = $this->makeSchool($this->body, $name);

        foreach (['2026-10' => '2026-11-01 03:00:00', '2026-11' => $novemberCame] as $period => $at) {
            $report = $this->sendReport($school, [], ['expected' => '900000.00', 'collected' => '300000.00', 'owed' => '600000.00'], $period);
            $report->forceFill([
                'capabilities' => ['ledger', 'fees', 'receivables'], 'status' => $period === '2026-11' ? $status : 'final', 'received_at' => $at, 'generated_at' => $at,
                'surplus_deficit' => '60000.00', 'cash_closing' => '60000.00', 'receivables_total' => '600000.00',
            ])->saveQuietly();
            ReportLine::create(['period_report_id' => $report->id, 'section' => 'income', 'ohada_group' => '70', 'amount' => '100000.00']);
            ReportLine::create(['period_report_id' => $report->id, 'section' => 'expenditure', 'ohada_group' => '60', 'amount' => '40000.00']);

            $filing = DaybookFiling::withoutBodyScope()->create([
                'body_id' => $school->body_id, 'institution_id' => $school->id, 'period' => $period, 'sequence' => 1, 'is_current' => true, 'currency' => 'XAF',
                'money_in' => 0, 'money_out' => 0, 'line_count' => 1, 'payload_hash' => hash('sha256', $name.$period), 'generated_at' => $at, 'received_at' => $at,
            ]);
            DaybookLine::withoutBodyScope()->create([
                'daybook_filing_id' => $filing->id, 'body_id' => $school->body_id, 'institution_id' => $school->id, 'line_date' => $period.'-05', 'ref' => 'R1',
                'description' => 'A line', 'heading' => 'Tuition', 'kind' => 'fee', 'direction' => 'in', 'amount' => 100000, 'method' => 'cash', 'source_id' => 'fee:1',
            ]);
        }

        $total = fn (string $budget, string $soFar) => ['budget' => $budget, 'month' => '0.00', 'to_date' => $soFar];
        BudgetSheet::withoutBodyScope()->create([
            'body_id' => $school->body_id, 'institution_id' => $school->id, 'period' => '2026-11', 'sequence' => 1, 'is_current' => true, 'currency' => 'XAF',
            'budget_title' => '2026/2027', 'budget_starts' => '2026-10-01', 'budget_ends' => '2027-09-30', 'income_budget' => '900000.00', 'income_to_date' => '200000.00',
            'expenditure_budget' => '500000.00', 'expenditure_to_date' => '80000.00', 'payload_hash' => hash('sha256', $name), 'generated_at' => $novemberCame, 'received_at' => $novemberCame,
            'payload' => json_encode(['lines' => [], 'totals' => ['income' => $total('900000.00', '200000.00'), 'expenditure' => $total('500000.00', '80000.00')]]),
        ]);

        $school->forceFill(['created_at' => '2025-12-01 08:00:00', 'last_report_at' => $novemberCame, 'last_period_received' => '2026-11'])->saveQuietly();

        return $school->refresh();
    }

    /** @return array<string, array{0: string, 1: array<string, string>, 2: ?string}> page, what it asks for, and its workbook */
    public static function pages(): array
    {
        return [
            'the Overview' => ['body.dashboard', ['period' => '2026-11'], null],
            'All schools together' => ['body.consolidation', ['period' => '2026-11'], 'body.consolidation.xlsx'],
            'All schools together, over two months' => ['body.consolidation', ['period' => '2026-11', 'from' => '2026-10'], 'body.consolidation.xlsx'],
            'What is owed' => ['body.owed', ['period' => '2026-11'], 'body.owed.xlsx'],
            'Compare schools' => ['body.daybook.compare', ['from' => '2026-10', 'to' => '2026-11'], 'body.daybook.compare.xlsx'],
            'Budgets compared' => ['body.budgets.compare', ['period' => '2026-11'], 'body.budgets.compare.xlsx'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pages')]
    public function test_every_page_that_adds_up_money_names_a_month_sent_only_in_part_once(string $page, array $query, ?string $workbook): void
    {
        $this->school('St Paul', '2026-12-01 03:00:00');
        $this->school('St Benedict', '2026-11-28 15:00:00', 'final'); // closed early in its own system
        $half = $this->school('St Martin', '2026-11-12 03:00:00');

        $html = $this->as($this->bursar)->get(route($page, $query))->assertOk()->assertSee(self::SAY)->getContent();
        $this->assertSame(1, substr_count(html_entity_decode($html, ENT_QUOTES), self::SAY), 'Once.');

        if ($workbook) {
            $sheets = $this->workbook($this->get(route($workbook, $query))->assertOk()->streamedContent());
            $this->assertWorkbookRow(reset($sheets), ['Only in part', self::SAY]);
        }

        // Heard from since the month ended, and it sent no change: the month is whole.
        $half->forceFill(['last_heartbeat_at' => now()])->saveQuietly();
        $this->get(route($page, $query))->assertOk()->assertDontSee('What was sent is counted');
        if ($workbook) {
            $sheets = $this->workbook($this->get(route($workbook, $query))->assertOk()->streamedContent());
            $this->assertStringNotContainsString('Only in part', json_encode(reset($sheets)));
        }
    }

    public function test_the_statement_names_it_among_those_in_the_totals_and_in_the_pdf(): void
    {
        $this->school('St Paul', '2026-12-01 03:00:00');
        $this->school('St Martin', '2026-11-12 03:00:00');
        $this->as($this->bursar);

        $sheets = $this->workbook($this->get(route('body.consolidation.xlsx', ['period' => '2026-11']))->streamedContent());
        $this->assertWorkbookRow($sheets['Not in the totals'], ['St Martin', 'In the totals, with November 2026 only in part, sent on 12 November']);

        $seen = null;
        view()->composer('body.consolidation-pdf', function ($view) use (&$seen) {
            $seen = $view->getData();
        });
        $this->get(route('body.consolidation.export', ['period' => '2026-11']))->assertOk();
        $this->assertStringContainsString(self::SAY, html_entity_decode(view('body.consolidation-pdf', $seen)->render(), ENT_QUOTES));
    }

    public function test_the_amounts_stay_as_they_came_and_a_running_month_is_not_called_in_part(): void
    {
        $this->school('St Paul', '2026-12-01 03:00:00');
        $school = $this->school('St Martin', '2026-11-12 03:00:00');
        $this->as($this->bursar)->get(route('body.consolidation', ['period' => '2026-11']))->assertOk()->assertSee('200 000')->assertSee('Added up from all 2 schools.');

        $this->travelTo('2026-11-20 09:00:00');
        PeriodReport::withoutBodyScope()->where('period', '2026-11')->where('institution_id', '!=', $school->id)->delete();
        $this->get(route('body.consolidation', ['period' => '2026-11']))->assertOk()->assertDontSee('only in part');
    }

    public function test_several_are_named_in_one_sentence_and_one_school_alone_is_not_counted(): void
    {
        $this->school('St Paul', '2026-12-01 03:00:00');
        $this->school('St Martin', '2026-11-12 03:00:00');
        $this->school('St Clare', '2026-11-20 03:00:00');
        $this->as($this->bursar)->get(route('body.owed', ['period' => '2026-11']))->assertOk()
            ->assertSee('2 schools sent November 2026 only in part: St Clare, on 20 November; St Martin, on 12 November. What was sent is counted, and the rest of the month is missing.');

        // Another month at another school: each says which.
        $old = $this->school('St Leo', '2026-11-20 03:00:00');
        foreach ([PeriodReport::class, DaybookFiling::class] as $model) {
            $model::withoutBodyScope()->where('institution_id', $old->id)->where('period', '2026-11')->delete();
            $model::withoutBodyScope()->where('institution_id', $old->id)->update(['received_at' => '2026-10-09 03:00:00', ...($model === PeriodReport::class ? ['status' => 'provisional'] : [])]);
        }
        $old->forceFill(['last_report_at' => '2026-10-09 03:00:00'])->saveQuietly();
        $this->get(route('body.daybook.compare', ['from' => '2026-10', 'to' => '2026-11']))->assertOk()
            ->assertSee('3 schools sent a month only in part: St Clare, November 2026 on 20 November; St Leo, October 2026 on 9 October; St Martin, November 2026 on 12 November.');
    }

    public function test_the_year_so_far_is_not_green_when_a_month_came_only_in_part(): void
    {
        $school = $this->school('St Martin', '2026-11-12 03:00:00');
        $url = route('body.institutions.annual', ['institution' => $school, 'period' => '2026-11']);

        $this->as($this->bursar)->get($url)->assertOk()
            ->assertSee('1 of the 2 months of the year so far has arrived whole.')
            ->assertSee('November 2026 was sent only in part, on 12 November. What was sent is counted, and the rest of the month is missing.')
            ->assertDontSee('months of the year so far have arrived')
            ->assertDontSee('The totals below leave those months out')
            ->assertSee('Nov 2026 ½')
            ->assertSee('200 000');

        // October missing too: both are said.
        PeriodReport::withoutBodyScope()->where('period', '2026-10')->delete();
        $this->get($url)->assertOk()->assertSee('1 of the 2 months of the year so far has arrived. Missing: October 2026.')
            ->assertSee('November 2026 was sent only in part, on 12 November.')->assertSee('The totals below leave those months out');

        // A month that is still running is not all of it either.
        $running = $this->school('St Paul', '2026-11-12 03:00:00');
        $this->travelTo('2026-11-13 09:00:00');
        $this->get(route('body.institutions.annual', ['institution' => $running, 'period' => '2026-11']))->assertOk()
            ->assertSee('1 of the 2 months of the year so far has arrived whole.')
            ->assertSee('November 2026 is still running, so its amounts are not final.')
            ->assertDontSee('only in part');

        $this->travelTo('2026-12-15 10:00:00');
        $running->forceFill(['last_heartbeat_at' => now()])->saveQuietly();
        $this->get(route('body.institutions.annual', ['institution' => $running, 'period' => '2026-11']))->assertOk()->assertSee('All 2 months of the year so far have arrived.')->assertDontSee('½');
    }
}
