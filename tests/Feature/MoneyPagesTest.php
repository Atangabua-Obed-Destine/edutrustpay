<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Finding;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Models\ReportLine;
use App\Models\Role;
use App\Models\User;
use App\Services\ConsolidationService;
use App\Services\FindingEngine;
use App\Support\BodyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The pages that add the schools' money up: every school counts once, a school
 * that sent nothing is left out and said to be, and a page, its print and its
 * download say the same.
 */
class MoneyPagesTest extends TestCase
{
    use RefreshDatabase;

    private Body $body;

    protected function setUp(): void
    {
        parent::setUp();
        BodyContext::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->travelTo('2026-12-10 09:00:00');
        $this->body = Body::create(['name' => 'Archdiocese of Bamenda', 'type' => 'archdiocese', 'fiscal_year_start_month' => 9]);
    }

    public function test_two_schools_with_one_name_both_count(): void
    {
        $first = $this->school('St Joseph');
        $second = $this->school('St Joseph');
        $this->report($first, '2026-11', ['70' => '400000.00'], ['60' => '100000.00'], ['collected' => '50000.00', 'expected_fees' => '60000.00', 'capabilities' => ['ledger', 'enrolment']]);
        $this->report($second, '2026-11', ['70' => '411111.00'], ['60' => '11111.00'], ['collected' => '7000.00', 'expected_fees' => '9000.00', 'capabilities' => ['ledger', 'enrolment']]);

        $service = app(ConsolidationService::class);
        $all = Institution::withoutBodyScope()->get();

        $position = $service->position($all, '2026-11');
        $this->assertSame('811111.00', $position['income']->total()->value());
        $this->assertSame('111111.00', $position['expenditure']->total()->value());
        $this->assertSame(2, $position['income']->coveredCount());
        $this->assertSame('811111.00', $service->byOhadaGroup($all, '2026-11', 'income')['70']->total()->value());
        $this->assertSame('57000.00', $service->collections($all, '2026-11')['collected']->total()->value());

        $this->as('bursary_head')->get(route('body.consolidation', ['period' => '2026-11']))
            ->assertOk()
            ->assertSee('Added up from all 2 schools.')
            ->assertSee('811 111');
    }

    public function test_the_cash_question_says_what_the_share_is_of(): void
    {
        $school = $this->school('St Jerome');
        $report = $this->report($school, '2026-11', [], [], ['capabilities' => ['enrolment'], 'enrolment' => 30, 'expected_fees' => '1005000.00', 'collected' => '806200.00', 'collection_rate' => '0.8022', 'cash_share' => '0.9740']);

        app(FindingEngine::class)->evaluateReport($report);

        $finding = Finding::withoutBodyScope()->where('rule', 'cash_share_high')->sole();
        $this->assertSame('97.4% of the fees collected so far came as physical cash', $finding->title);
        $this->assertStringStartsWith('Of the fees St Jerome had collected up to the end of November 2026 whose way of paying is known, 97.4% came as physical cash.', $finding->explanation);
        $this->assertStringNotContainsString('for November', $finding->explanation);
        $this->assertStringNotContainsString("\u{2014}", $finding->explanation);
    }

    public function test_nearly_all_in_cash_is_not_said_to_be_all_and_not_of_all_the_money_received(): void
    {
        $school = $this->school('St Jerome');
        $report = $this->report($school, '2026-11', [], [], ['capabilities' => ['enrolment'], 'enrolment' => 30, 'expected_fees' => '1005000.00', 'collected' => '806200.00', 'collection_rate' => '0.0030', 'cash_share' => '0.9996']);

        app(FindingEngine::class)->evaluateReport($report);

        $gap = Finding::withoutBodyScope()->where('rule', 'collection_gap')->sole();
        $this->assertSame('0.3% of the fees billed so far is paid', $gap->title);
        $this->assertStringContainsString('. 0.3% of that is paid', $gap->explanation);
        $this->assertStringContainsString(' Of what was received in a known way of paying, 99.9% was physical cash.', $gap->explanation);
        $this->assertSame('0.3%', $gap->figureLines()['Paid, of the fees billed']);

        $cash = Finding::withoutBodyScope()->where('rule', 'cash_share_high')->sole();
        $this->assertSame('99.9% of the fees collected so far came as physical cash', $cash->title);
        $this->assertStringContainsString('whose way of paying is known, 99.9% came as physical cash', $cash->explanation);
        $this->assertSame('99.9%', $cash->figureLines()['Taken as physical cash, of the fees whose way of paying is known']);

        $this->as('bursary_head')->get(route('body.institutions.monthly', [$school, '2026-11']))->assertOk()->assertSee('99.9%')->assertSee('0.3%')->assertDontSee('>0%<', false);
    }

    public function test_open_questions_that_give_a_share_are_told_again_and_answered_ones_are_not(): void
    {
        $school = $this->school('St Jerome');
        // No earlier month is on file: the rise it tells stays the one it was asked for.
        $report = $this->report($school, '2026-11', [], [], ['capabilities' => ['enrolment', 'journal'], 'enrolment' => 30, 'expected_fees' => '1005000.00', 'collected' => '806200.00', 'collection_rate' => '0.5000', 'cash_share' => '0.9964']);
        $old = ['collection_gap' => ['50% of the fees billed so far is paid', '... 100% of it was taken as physical cash. ...', ['collection_rate' => '0.5000', 'cash_share' => '0.9964', 'collected' => '806200.00']],
            'cash_share_high' => ['100% of the fees collected so far came as physical cash', '... 100% came as physical cash, up 15 points on earlier months ...', ['cash_share' => '0.9964', 'rise_from_earlier' => 0.15, 'threshold' => 0.8]]];
        $questions = [];
        foreach ($old as $rule => [$title, $explanation, $figures]) {
            $questions[$rule] = Finding::withoutBodyScope()->create(['body_id' => $school->body_id, 'institution_id' => $school->id, 'period' => '2026-11', 'period_report_id' => $report->id, 'rule' => $rule, 'severity' => 'medium',
                'title' => $title, 'explanation' => $explanation, 'figures' => $figures, 'status' => 'open', 'first_detected_at' => now()->subDays(9), 'last_seen_at' => now()->subDays(9), 'asked_who' => 'The bursar', 'asked_at' => now()->subDay(), 'reply_by' => now()->addWeek(), 'awaiting_reply' => true]);
        }
        $other = $this->report($this->school('St Answered'), '2026-11', [], [], ['capabilities' => ['enrolment'], 'collected' => '1000.00', 'cash_share' => '0.9964']);
        $answered = Finding::withoutBodyScope()->create(['body_id' => $school->body_id, 'institution_id' => $other->institution_id, 'period' => '2026-11', 'period_report_id' => $other->id, 'rule' => 'cash_share_high', 'severity' => 'medium',
            'title' => $old['cash_share_high'][0], 'explanation' => $old['cash_share_high'][1], 'figures' => ['cash_share' => '0.9964'], 'status' => 'explained', 'resolution_note' => 'No bank near.', 'first_detected_at' => now(), 'last_seen_at' => now()]);
        // Asked for a share the month no longer has: what it was asked for is not known any more.
        $unlike = Finding::withoutBodyScope()->create(['body_id' => $school->body_id, 'institution_id' => $other->institution_id, 'period' => '2026-10', 'period_report_id' => $other->id, 'rule' => 'cash_share_high', 'severity' => 'medium',
            'title' => $old['cash_share_high'][0], 'explanation' => 'as it was', 'figures' => ['cash_share' => '0.9100'], 'status' => 'open', 'first_detected_at' => now(), 'last_seen_at' => now()]);

        (require database_path('migrations/2026_12_25_000070_ask_once_about_totals_carried_through_closed_months.php'))->up();

        $gap = $questions['collection_gap']->fresh();
        $this->assertStringContainsString('Of what was received in a known way of paying, 99.6% was physical cash.', $gap->explanation);
        $cash = $questions['cash_share_high']->fresh();
        $this->assertSame('99.6% of the fees collected so far came as physical cash', $cash->title);
        $this->assertStringContainsString('99.6% came as physical cash, up 15 points on earlier months.', $cash->explanation);
        $this->assertSame(0.15, $cash->figures['rise_from_earlier']);
        foreach ([$gap, $cash] as $question) {
            $this->assertTrue($question->awaiting_reply);
            $this->assertSame('The bursar', $question->asked_who);
            $this->assertSame(1, (int) $question->occurrences);
            $this->assertSame(now()->subDays(9)->toDateString(), $question->last_seen_at->toDateString());
        }
        $this->assertSame($old['cash_share_high'][0], $answered->fresh()->title);
        $this->assertSame('explained', $answered->fresh()->status);
        $this->assertSame('as it was', $unlike->fresh()->explanation);
        $this->assertSame(4, Finding::withoutBodyScope()->count());
    }

    public function test_the_cash_questions_already_on_file_are_put_right_and_can_be_put_back(): void
    {
        $school = $this->school('St Jerome');
        $old = 'St Jerome collected 97% of its fees for November 2026 as physical cash, up 20 points on earlier months. This is not evidence that anything is wrong.';
        $finding = Finding::withoutBodyScope()->create([
            'body_id' => $school->body_id, 'institution_id' => $school->id, 'period' => '2026-11', 'rule' => 'cash_share_high', 'severity' => 'medium',
            'title' => '97% of collections are physical cash', 'explanation' => $old, 'figures' => [], 'status' => 'open', 'first_detected_at' => now(), 'last_seen_at' => now(),
        ]);
        $migration = require database_path('migrations/2026_12_25_000040_say_what_the_cash_share_covers.php');

        $migration->up();
        $this->assertSame('97% of the fees collected so far came as physical cash', $finding->fresh()->title);
        $this->assertSame('Of all the fees St Jerome had collected up to the end of November 2026, 97% came as physical cash, up 20 points on earlier months. This is not evidence that anything is wrong.', $finding->fresh()->explanation);

        $migration->down();
        $this->assertSame($old, $finding->fresh()->explanation);
        $this->assertSame('97% of collections are physical cash', $finding->fresh()->title);
    }

    // ------------------------------------------- the year up to a month

    public function test_the_year_so_far_adds_up_the_months_sent_and_names_the_missing_ones(): void
    {
        $full = $this->school('St Full');
        $gappy = $this->school('St Gap');
        $quiet = $this->school('St Quiet');
        foreach (['2026-09' => '100000.00', '2026-10' => '200000.00', '2026-11' => '300000.00'] as $month => $amount) {
            $this->report($full, $month, ['70' => $amount], ['60' => '50000.00'], ['cash_closing' => $amount]);
        }
        $this->report($gappy, '2026-09', ['70' => '10000.00'], ['60' => '4000.00'], ['cash_closing' => '6000.00']);
        // October came without income and spending: it is not a month of the year here either.
        $this->report($gappy, '2026-10', [], [], ['capabilities' => ['enrolment']]);
        // Before the year: never in it.
        $this->report($full, '2026-08', ['70' => '9999999.00'], []);

        $position = app(ConsolidationService::class)->statement(Institution::withoutBodyScope()->orderBy('name')->get(), ['2026-09', '2026-10', '2026-11']);
        $this->assertSame('610000.00', $position['income']->total()->value());
        $this->assertSame('154000.00', $position['expenditure']->total()->value());
        $this->assertSame('456000.00', $position['surplus']->total()->value());
        $this->assertSame('300000.00', $position['cash_closing']->total()->value(), 'Cash is the last month alone, never a sum.');
        $this->assertSame('610000.00', $position['groups']['income']['70']->total()->value());
        $this->assertSame(['St Quiet'], collect($position['income']->missing())->pluck('name')->all());

        $url = route('body.consolidation', ['period' => '2026-11', 'from' => '2026-09']);
        $this->as('bursary_head')->get($url)->assertOk()
            ->assertSee('September 2026 – November 2026')
            ->assertSee('610 000')
            ->assertSee('One school in the totals did not send every month.')
            ->assertSeeInOrder(['St Gap:', 'October 2026, November 2026'], false)
            ->assertSeeInOrder(['St Gap', '1 of 3'], false)
            ->assertSee('Cash at the end of November 2026');

        // The body's year is offered; a start that is not in the year before is not taken.
        $this->get(route('body.consolidation', ['period' => '2026-11']))->assertSee('the year of 3 schools and of Archdiocese of Bamenda')->assertDontSee('610 000');
        $this->get(route('body.consolidation', ['period' => '2026-11', 'from' => '2020-01']))->assertOk()->assertDontSee('did not send every month');
    }

    public function test_each_left_out_school_is_named_once_and_folded_away(): void
    {
        $this->report($this->school('St Sent'), '2026-11', ['70' => '100000.00'], []);
        $this->school('St Never')->forceFill(['created_at' => now()->subDays(200)])->save();
        $this->report($this->school('St Other'), '2026-11', [], [], ['capabilities' => ['enrolment']]);

        $html = $this->as('bursary_head')->get(route('body.consolidation', ['period' => '2026-11']))->assertOk()
            ->assertSee('Added up from 1 of 3 schools: 1 does not send this, 1 sent no report.')
            ->assertSee('No report (1):')->assertSee('St Never (has never sent anything)')
            ->assertDontSee('Gone quiet')
            ->getContent();

        // Once in the list by reason, once in its own row of the table.
        $this->assertSame(2, substr_count(strip_tags($this->main($html)), 'St Never'));
    }

    /** Thirty rows of "no report" hid the two schools whose figures were there. */
    public function test_many_schools_with_no_figures_are_counted_under_the_table_and_not_listed(): void
    {
        $this->report($this->school('St Sent'), '2026-11', ['70' => '100000.00'], []);
        foreach (range(1, 6) as $n) {
            $this->school('St Silent '.$n);
        }

        $html = $this->as('bursary_head')->get(route('body.consolidation', ['period' => '2026-11']))->assertOk()
            ->assertSee('Not listed here, because they sent no income or spending: 6 of 7 schools.')
            ->getContent();
        $text = strip_tags($this->main($html));
        $this->assertSame(1, substr_count($text, 'St Silent 3'), 'Named once, with the coverage.');
        $this->assertStringContainsString('St Sent', $text);

        $sheet = $this->workbook($this->get(route('body.consolidation.xlsx', ['period' => '2026-11']))->assertOk()->streamedContent());
        $this->assertStringContainsString('St Silent 3', json_encode($sheet), 'The workbook keeps a row for each.');
    }

    public function test_the_pdf_puts_the_names_at_the_end_and_says_what_it_covers(): void
    {
        $deanery = Body::create(['name' => 'Njinikom Deanery', 'type' => 'deanery', 'parent_body_id' => $this->body->id, 'fiscal_year_start_month' => 9]);
        $this->report($this->school('St Here', $deanery), '2026-10', ['70' => '100000.00'], []);
        $this->school('St Missing', $deanery)->forceFill(['created_at' => now()->subDays(200)])->save();
        $this->school('St Elsewhere');
        $this->as('bursary_head');

        $html = null;
        \Illuminate\Support\Facades\View::composer('body.consolidation-pdf', function ($view) use (&$html) {
            $html = $view;
        });
        $this->get(route('body.consolidation.export', ['period' => '2026-11', 'from' => '2026-09', 'part' => $deanery->id]))->assertOk();
        $text = view('body.consolidation-pdf', $html->getData())->render();

        $this->assertStringContainsString('Only Njinikom Deanery', $text);
        $this->assertStringContainsString('September 2026 – November 2026', $text);
        $this->assertStringNotContainsString('St Elsewhere', $text);
        $this->assertGreaterThan(strpos($text, '100 000'), strpos($text, 'St Missing (has never sent anything)'), 'The names come after the figures.');
        $this->assertStringContainsString('September 2026, November 2026', $text);
        $this->assertStringNotContainsString("\u{2014}", $text);

        // Every total says what it covers, cash too; nobody sent, nothing "recorded".
        $this->assertMatchesRegularExpression('~Cash at the end of November 2026</td>\s*<td class="num">no figures yet</td>\s*<td class="num">0 / 2</td>~', $text);
        $this->get(route('body.consolidation.export', ['period' => '2026-08', 'part' => $deanery->id]))->assertOk();
        $empty = view('body.consolidation-pdf', $html->getData())->render();
        $this->assertStringContainsString('No school sent figures for this month.', $empty);
        $this->assertStringNotContainsString('None recorded by', $empty);
    }

    public function test_the_consolidated_page_filters_and_downloads_the_same_for_excel(): void
    {
        $deanery = Body::create(['name' => 'Njinikom Deanery', 'type' => 'deanery', 'parent_body_id' => $this->body->id, 'fiscal_year_start_month' => 9]);
        $this->report($this->school('St Here', $deanery), '2026-11', ['70' => '222000.00'], ['60' => '22000.00'], ['cash_closing' => '5000.00']);
        $this->report($this->school('St Elsewhere'), '2026-11', ['70' => '111000.00'], []);
        $only = ['period' => '2026-11', 'part' => $deanery->id];

        $this->as('bursary_head')->get(route('body.consolidation', $only))->assertOk()
            ->assertSee('Only Njinikom Deanery')->assertSee('222 000')->assertDontSee('111 000')
            ->assertSee(e(route('body.consolidation.xlsx', $only)), false);

        $book = $this->workbook($this->get(route('body.consolidation.xlsx', $only))->assertOk()->streamedContent());
        $this->assertWorkbookRow($book['About this file'], ['Only', 'Njinikom Deanery']);
        $this->assertWorkbookRow($book['By account class'], ['Class 70', 222000, 1]);
        $this->assertWorkbookRow($book['By school'], ['St Here', 222000, 22000, 200000, 5000, 1]);
        $this->assertStringNotContainsString('St Elsewhere', json_encode($book));
        $this->assertSame(1, \App\Models\AuditLog::where('action', 'consolidation.exported')->count());
    }

    /** "Total 811 111" of a workbook is quoted without the page: each total says how many schools are in it. */
    public function test_the_consolidated_workbook_says_what_each_total_covers(): void
    {
        $this->report($this->school('St Cash'), '2026-11', ['70' => '222000.00'], ['60' => '22000.00'], ['cash_closing' => '5000.00']);
        $this->report($this->school('St No Cash'), '2026-11', ['70' => '1000.00'], []);
        $this->school('St Quiet');

        $this->as('bursary_head');
        foreach ([[], ['from' => '2026-10']] as $months) {
            $rows = $this->workbook($this->get(route('body.consolidation.xlsx', ['period' => '2026-11'] + $months))->assertOk()->streamedContent())['By school'];
            $this->assertWorkbookRow($rows, ['Total', 223000, 22000, 201000, 5000]);
            $this->assertWorkbookRow($rows, ['How many it covers', '2 of 3', '2 of 3', '2 of 3', '1 of 3']);
        }
    }

    public function test_budgets_compared_filters_and_downloads(): void
    {
        $this->school('St Elsewhere');
        $primary = $this->school('St Small', null, 'school_primary');

        $page = $this->as('bursary_head')->get(route('body.budgets.compare', ['period' => '2026-11', 'kind' => 'school_primary']))->assertOk()
            ->assertSee('from 1 of 1 schools');
        $this->assertStringNotContainsString('St Elsewhere', $this->main($page->getContent()));
        $book = $this->workbook($this->get(route('body.budgets.compare.xlsx', ['period' => '2026-11', 'kind' => 'school_primary']))->assertOk()->streamedContent());
        $this->assertWorkbookRow($book['Budgets'], [$primary->name, 'no budget sheet for this month']);
        $this->assertStringNotContainsString('St Elsewhere', json_encode($book));
    }

    // ---------------------------------------------------- what is owed

    public function test_what_is_owed_has_a_row_for_each_school_and_a_total_that_says_what_it_covers(): void
    {
        $first = $this->school('St First');
        $second = $this->school('St Second');
        $this->school('St Quiet');
        $this->report($first, '2026-11', [], [], ['capabilities' => ['receivables', 'payables', 'payroll'], 'receivables_total' => '900000.00', 'receivables_0_30' => '100000.00', 'receivables_31_60' => '0.00', 'receivables_61_90' => '0.00', 'receivables_90_plus' => '800000.00', 'payables_total' => '70000.00', 'payables_90_plus' => '0.00', 'staff_cost' => '450000.00', 'statutory_liabilities' => '61000.00']);
        $this->report($second, '2026-11', [], [], ['capabilities' => ['receivables'], 'receivables_total' => '11000.00', 'receivables_0_30' => '11000.00', 'receivables_31_60' => '0.00', 'receivables_61_90' => '0.00', 'receivables_90_plus' => '0.00']);

        $this->as('bursary_head')->get(route('body.owed', ['period' => '2026-11']))->assertOk()
            ->assertSeeInOrder(['St First', '900 000', '100 000', '800 000', '70 000', '450 000', '61 000'], false)
            ->assertSeeInOrder(['St Second', '11 000', "doesn't send this"])
            ->assertSeeInOrder(['Total', '911 000', 'from 2 of 3', '450 000', 'from 1 of 3'], false)
            ->assertSee('1 of 3 schools sent none of these figures for November 2026.')
            ->assertSeeInOrder(['No report (1):', 'St Quiet'], false);

        $book = $this->workbook($this->get(route('body.owed.xlsx', ['period' => '2026-11']))->assertOk()->streamedContent());
        $this->assertWorkbookRow($book['What is owed'], ['St First', 900000, "doesn't send this", 100000, 0, 0, 800000, 70000]);
        $this->assertWorkbookRow($book['What is owed'], ['St Quiet', 'no report']);
        $this->assertWorkbookRow($book['What is owed'], ['How many it covers', '2 of 3']);
        $this->assertSame(1, \App\Models\AuditLog::where('action', 'owed.exported')->count());

        $this->get(route('body.owed', ['period' => '2026-08']))->assertOk()->assertSee('No school sent any of these figures for August 2026.');
    }

    /** The Overview says 2 271 667 and this page said 6 022 000: both, side by side, and why. */
    public function test_what_is_owed_gives_the_fees_of_the_year_beside_all_that_is_owed(): void
    {
        $ages = fn (string $total) => ['receivables_total' => $total, 'receivables_0_30' => $total, 'receivables_31_60' => '0.00', 'receivables_61_90' => '0.00', 'receivables_90_plus' => '0.00'];
        $fees = fn (string $owed) => ['fee_session' => '2026/2027', 'fees_expected' => '9000000.00', 'fees_collected' => '100000.00', 'fees_owed' => $owed, 'fees_overpaid' => '0.00',
            'payload' => json_encode(['operational' => ['fees' => ['session' => '2026/2027', 'expected' => '9000000.00', 'collected' => '100000.00', 'owed' => $owed, 'overpaid' => '0.00', 'students' => [], 'rows' => []]]])];
        $both = $this->school('St Both');
        $this->report($both, '2026-11', [], [], ['capabilities' => ['receivables', 'fees']] + $ages('6022000.00') + $fees('2271667.00'));
        $this->report($this->school('St Books'), '2026-11', [], [], ['capabilities' => ['receivables']] + $ages('5000.00'));
        $why = 'What is owed in all comes from the books of a school, and can hold fees of earlier years and other debts.';

        $page = $this->as('bursary_head')->get(route('body.owed', ['period' => '2026-11']))->assertOk()
            ->assertSee('Of which fees for this school year')
            ->assertSeeInOrder(['St Books', '5 000', "doesn't send this"])
            ->assertSeeInOrder(['St Both', '6 022 000', '2 271 667'])
            ->assertSeeInOrder(['Total', '6 027 000', 'from 2 of 2', '2 271 667', 'from 1 of 2'])
            ->assertSee($why)->assertDontSee('cannot both be right');
        $this->assertSame(1, substr_count($page->getContent(), $why));

        $sheet = $this->workbook($this->get(route('body.owed.xlsx', ['period' => '2026-11']))->assertOk()->streamedContent());
        $this->assertWorkbookRow($sheet['What is owed'], ['St Both', 6022000, 2271667]);
        $this->assertWorkbookRow($sheet['What is owed'], ['How many it covers', '2 of 2', '1 of 2']);
        $this->assertStringContainsString($why, json_encode($sheet['About this file'], JSON_UNESCAPED_SLASHES));

        // And on the school's own return, which gave both with nothing between them.
        $this->get(route('body.institutions.monthly', [$both, '2026-11']))->assertOk()
            ->assertSeeInOrder(['Owed to the school', '6 022 000', 'Of which fees for this school year:', '2 271 667', $why]);

        // Part of a whole cannot be more than the whole.
        $odd = $this->school('St Odd');
        $this->report($odd, '2026-11', [], [], ['capabilities' => ['receivables', 'fees']] + $ages('1000.00') + $fees('4000.00'));
        $this->get(route('body.owed', ['period' => '2026-11']))->assertSee('At St Odd the fees for this school year are more than all that is owed in the books');
        $this->get(route('body.institutions.monthly', [$odd, '2026-11']))->assertSee('Here the fees for this school year are more than all that is owed in the books');
    }

    /** "61 to 90 days: -14%" is no share of anything. */
    public function test_a_credit_shows_amounts_by_age_instead_of_a_minus_share(): void
    {
        $school = $this->school('St Credit');
        $ages = ['capabilities' => ['receivables'], 'receivables_total' => '500000.00', 'receivables_0_30' => '600000.00', 'receivables_31_60' => '0.00', 'receivables_90_plus' => '0.00'];
        $this->report($school, '2026-10', [], [], $ages + ['receivables_61_90' => '-100000.00']);
        $this->report($school, '2026-11', [], [], $ages + ['receivables_61_90' => '-0.00']);

        $this->as('bursary_head')->get(route('body.institutions.monthly', [$school, '2026-10']))->assertOk()
            ->assertSee('-100 000')->assertSee('more was paid or credited than was owed')->assertDontSee('-20%');
        $this->get(route('body.institutions.monthly', [$school, '2026-11']))->assertOk()
            ->assertSee('100%')->assertDontSee('more was paid or credited than was owed');
    }

    /** Paper cannot be clicked: the names folded on the screen are printed. */
    public function test_folded_names_are_opened_for_printing(): void
    {
        $this->report($this->school('St Sent'), '2026-11', ['70' => '100000.00'], []);
        $this->school('St Silent');

        $this->as('bursary_head')->get(route('body.consolidation', ['period' => '2026-11']))->assertOk()
            ->assertSee('<details data-print-open', false)->assertSee('beforeprint', false);
    }

    /** Asking for another deanery in the address changes nothing for a deanery's own person. */
    public function test_a_deanerys_bursar_sees_only_its_own_schools_on_every_money_page(): void
    {
        $mine = Body::create(['name' => 'Njinikom Deanery', 'type' => 'deanery', 'parent_body_id' => $this->body->id]);
        $other = Body::create(['name' => 'Kumbo Deanery', 'type' => 'deanery', 'parent_body_id' => $this->body->id]);
        $with = ['capabilities' => ['ledger', 'receivables'], 'receivables_total' => '5000.00', 'receivables_0_30' => '5000.00'];
        $this->report($this->school('St Mine', $mine), '2026-11', ['70' => '100000.00'], [], $with);
        $theirs = $this->school('St Theirs', $other);
        $this->report($theirs, '2026-11', ['70' => '777777.00'], [], $with);

        $this->as('bursary_head');
        auth()->user()->forceFill(['body_id' => $mine->id])->save();
        BodyContext::flush();

        foreach (['body.consolidation', 'body.owed', 'body.budgets.compare', 'body.daybook.compare'] as $page) {
            foreach ([[], ['part' => $other->id]] as $asked) {
                $this->get(route($page, ['period' => '2026-11'] + $asked))->assertOk()->assertDontSee('St Theirs')->assertDontSee('777 777');
            }
        }
        foreach (['body.consolidation.xlsx', 'body.owed.xlsx', 'body.budgets.compare.xlsx', 'body.daybook.compare.xlsx'] as $file) {
            $book = json_encode($this->workbook($this->get(route($file, ['period' => '2026-11', 'part' => $other->id]))->assertOk()->streamedContent()));
            $this->assertStringContainsString('St Mine', $book, $file);
            $this->assertStringNotContainsString('St Theirs', $book, $file);
        }
        $this->get(route('body.institutions.versions', [$theirs, '2026-11']))->assertNotFound();
    }

    public function test_what_is_owed_is_money_and_not_a_health_page(): void
    {
        $role = Role::create(['name' => 'no_money', 'display_name' => 'No money', 'body_id' => $this->body->id]);
        $role->permissions()->sync(\App\Models\Permission::whereIn('name', ['body.view', 'institution.view', 'consolidation.view'])->pluck('id'));
        $this->as('no_money')->get(route('body.owed'))->assertForbidden();
        $this->get(route('body.dashboard'))->assertDontSee(route('body.owed'));

        $this->as('bursary_head')->get(route('body.dashboard'))->assertOk()->assertSee(route('body.owed'))->assertSee('What is owed');

        $this->body->update(['sector' => 'health']);
        $this->as('bursary_head')->get(route('body.owed'))->assertNotFound();
        $this->get(route('body.dashboard'))->assertDontSee(route('body.owed'));
    }

    // -------------------------------------------------------------- helpers

    /** The page itself: the bell in the title bar lists schools too. */
    private function main(string $html): string
    {
        return (string) preg_replace('~^.*?<main|</main>.*$~s', '', $html);
    }

    private function school(string $name, ?Body $body = null, string $type = 'school_secondary'): Institution
    {
        return Institution::withoutBodyScope()->create(['body_id' => ($body ?? $this->body)->id, 'name' => $name, 'type' => $type, 'system' => 'edutrustshsm']);
    }

    /**
     * @param  array<string, string>  $income  account group => amount
     * @param  array<string, string>  $spending
     * @param  array<string, mixed>  $with  columns of the report
     */
    private function report(Institution $school, string $period, array $income = [], array $spending = [], array $with = []): PeriodReport
    {
        $report = PeriodReport::withoutBodyScope()->create($with + [
            'institution_id' => $school->id, 'body_id' => $school->body_id, 'period' => $period, 'sequence' => 1,
            'status' => 'final', 'is_current' => true, 'contract_version' => '1.4', 'currency' => 'XAF',
            'capabilities' => ['ledger'], 'payload' => '{}', 'payload_hash' => hash('sha256', '{}'),
            'signature' => str_repeat('a', 64), 'key_id' => 'etp_test', 'generated_at' => now(), 'received_at' => now(),
            'surplus_deficit' => $income || $spending ? number_format(array_sum($income) - array_sum($spending), 2, '.', '') : null,
        ]);

        foreach (['income' => $income, 'expenditure' => $spending] as $section => $groups) {
            foreach ($groups as $group => $amount) {
                ReportLine::create(['period_report_id' => $report->id, 'section' => $section, 'ohada_group' => (string) $group, 'amount' => $amount]);
            }
        }

        return $report;
    }

    private function as(string $role): self
    {
        $user = User::create(['name' => ucfirst($role), 'email' => $role.uniqid().'@example.test', 'password' => 'password', 'role' => 'body_user', 'body_id' => $this->body->id]);
        $user->roles()->attach(Role::where('name', $role)->firstOrFail()->id);
        $this->actingAs($user);
        BodyContext::flush();

        return $this;
    }
}
