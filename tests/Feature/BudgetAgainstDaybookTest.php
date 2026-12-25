<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\BudgetSheet as Sheet;
use App\Models\DaybookFiling;
use App\Models\DaybookLine;
use App\Models\Institution;
use App\Models\Role;
use App\Models\User;
use App\Support\BodyContext;
use EdutrustPay\Contract\BudgetSheet;
use EdutrustPay\Contract\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A budget sheet adds up its lines, so money booked to none of them is not in
 * it. The daybook of the same months has it, and the budget pages say so.
 */
class BudgetAgainstDaybookTest extends TestCase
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

    public function test_the_budget_sheet_says_what_the_daybook_shows_beyond_its_lines(): void
    {
        $school = $this->school('St Jerome');
        $this->sheet($school, income: '420000.00', spending: '100000.00', capital: '50000.00');
        $this->daybook($school, '2026-08', [['fee', 'in', 9999999]]); // the year before: in nothing
        $this->daybook($school, '2026-09', []);
        $this->daybook($school, '2026-10', [['fee', 'in', 200000], ['expense', 'out', 150000], ['other', 'in', 5000000]]); // a loan is no income
        $this->daybook($school, '2026-11', [['fee', 'in', 305200]]);
        $say = 'Its daybook for the same months shows 505 200 received, 85 200 more than the lines of this budget add up to. Most often this is money received that was booked to no line of the budget. Ask St Jerome which receipts these are.';

        $this->as('bursary_head')->get(route('body.institutions.budget', [$school, 'period' => '2026-11']))->assertOk()
            ->assertSee($say)->assertDontSee('spent, ');
        $rows = $this->workbook($this->get(route('body.institutions.budget.xlsx', [$school, 'period' => '2026-11']))->assertOk()->streamedContent())['Budget'];
        $this->assertWorkbookRow($rows, [$say]);
        $at = fn (string $text) => array_key_first(array_filter($rows, fn ($row) => in_array($text, $row, true)));
        $this->assertSame($at('Total · Income') + 1, $at($say), 'Right under the total it is about.');

        $this->get(route('body.budgets.compare', ['period' => '2026-11']))->assertOk()
            ->assertSee('Its daybook for the same months shows 85 200 more received than its budget lines.')
            ->assertSee('At 1 of 1 schools the daybook of the same months shows other amounts than the lines of the budget add up to.')
            ->assertSee('In all: 85 200 more received.')
            ->assertSeeInOrder(['St Jerome', '420 000', '505 200', '85 200 more', '150 000', '150 000']);
        $book = $this->workbook($this->get(route('body.budgets.compare.xlsx', ['period' => '2026-11']))->assertOk()->streamedContent());
        $this->assertWorkbookRow($book['Against the daybook'], ['St Jerome', 420000, 505200, 85200, 150000, 150000, 0]);
    }

    public function test_less_in_the_daybook_and_more_spent_are_said_too(): void
    {
        $school = $this->school('St Jerome');
        $this->sheet($school, income: '420000.00', spending: '100000.00');
        foreach (['2026-09', '2026-10'] as $month) {
            $this->daybook($school, $month, []);
        }
        $this->daybook($school, '2026-11', [['fee', 'in', 400000], ['expense', 'out', 130000]]);

        $this->as('bursary_head')->get(route('body.institutions.budget', [$school, 'period' => '2026-11']))->assertOk()
            ->assertSee('Its daybook for the same months shows 400 000 received, 20 000 less than the lines of this budget add up to. Ask St Jerome why.')
            ->assertSee('Its daybook for the same months shows 130 000 spent, 30 000 more than the spending and capital lines of this budget add up to.');
        $this->get(route('body.budgets.compare', ['period' => '2026-11']))->assertOk()
            ->assertSee('Its daybook for the same months shows 20 000 less received and 30 000 more spent than its budget lines.');
    }

    /** The school's own row for that money makes the two agree, and then nothing is said. */
    public function test_a_row_for_money_on_no_line_settles_it(): void
    {
        $school = $this->school('St Jerome');
        $this->sheet($school, income: '420000.00', spending: '0.00', onNoLine: '85200.00');
        foreach (['2026-09', '2026-10'] as $month) {
            $this->daybook($school, $month, []);
        }
        $this->daybook($school, '2026-11', [['fee', 'in', 505200]]);
        $url = route('body.institutions.budget', [$school, 'period' => '2026-11']);

        $this->as('bursary_head')->get($url)->assertOk()->assertSee('Not on a budget line')->assertSee('505 200')->assertDontSee('Its daybook for the same months');
        $this->get(route('body.budgets.compare', ['period' => '2026-11']))->assertOk()->assertDontSee('Do the budget sheets agree');

        // With that row there, what is still different is something else.
        DaybookLine::withoutBodyScope()->update(['amount' => 600000]);
        $this->get($url)->assertOk()->assertSee('94 800 more than the lines of this budget add up to. Ask St Jerome why.')->assertDontSee('booked to no line');
    }

    public function test_a_daybook_that_is_not_complete_is_no_check(): void
    {
        $school = $this->school('St Jerome');
        $this->sheet($school, income: '420000.00', spending: '0.00');
        $this->daybook($school, '2026-11', [['fee', 'in', 305200]]);

        $this->as('bursary_head')->get(route('body.institutions.budget', [$school, 'period' => '2026-11']))->assertOk()
            ->assertSee('This sheet cannot be checked against the daybook: the daybook arrived for 1 of the 3 months since the budget year began.')
            ->assertDontSee('Its daybook for the same months');
        $this->get(route('body.budgets.compare', ['period' => '2026-11']))->assertOk()
            ->assertSee('For 1 of 1 schools it cannot be told, because the daybook did not arrive for every month since the budget year began.')
            ->assertDontSee('other amounts than');
        $book = $this->workbook($this->get(route('body.budgets.compare.xlsx', ['period' => '2026-11']))->assertOk()->streamedContent());
        $this->assertWorkbookRow($book['Against the daybook'], ['St Jerome', 'the daybook of these months is not complete']);
    }

    /**
     * A sheet that also says what is neither income nor spending explains itself:
     * income less expenditure, less capital, less those rows is the daybook's
     * money in less money out, the loan and the bank deposit counted with it.
     */
    public function test_a_sheet_that_explains_the_difference_itself_leaves_nothing_to_say(): void
    {
        $school = $this->school('St Jerome');
        // 200 000 of salaries due and not paid yet, a loan of 1 000 000 received and 60 000 of it lent on.
        $this->sheet($school, income: '505200.00', spending: '350000.00', capital: '50000.00', other: ['Loans, capital, transfers and refunds (money in has a minus)' => '-940000.00', 'Salaries, taxes and supplier bills: paid in cash, less the cost counted above' => '-200000.40']);
        $this->daybook($school, '2026-09', [['other', 'in', 1000000]]);
        $this->daybook($school, '2026-10', [['fee', 'in', 305200], ['expense', 'out', 150000], ['other', 'out', 60000]]);
        $this->daybook($school, '2026-11', [['fee', 'in', 215200], ['fee', 'out', 15200], ['expense', 'out', 70000], ['payroll', 'in', 20000]]);

        $this->as('bursary_head')->get(route('body.institutions.budget', [$school, 'period' => '2026-11']))->assertOk()
            ->assertDontSee('Its daybook for the same months')->assertDontSee('Ask St Jerome');
        $rows = $this->workbook($this->get(route('body.institutions.budget.xlsx', [$school, 'period' => '2026-11']))->assertOk()->streamedContent())['Budget'];
        $this->assertStringNotContainsString('Ask St Jerome', json_encode($rows));

        $this->get(route('body.budgets.compare', ['period' => '2026-11']))->assertOk()
            ->assertDontSee('Its daybook for the same months')->assertDontSee('Do the budget sheets agree with the daybooks?');
        $book = $this->workbook($this->get(route('body.budgets.compare.xlsx', ['period' => '2026-11']))->assertOk()->streamedContent());
        $this->assertWorkbookRow($book['Against the daybook'], ['St Jerome', 1245200.4, 1245200, 0], 'Checked as a whole: no difference beside two amounts that are not the same thing.');
    }

    public function test_what_such_a_sheet_does_not_explain_is_said_once(): void
    {
        $school = $this->school('St Jerome');
        $plain = $this->school('St Bede');
        $this->sheet($school, income: '505200.00', spending: '100000.00', other: ['Loans, capital, transfers and refunds (money in has a minus)' => '-1000000.00']);
        $this->sheet($plain, income: '420000.00', spending: '0.00');
        foreach (['2026-09', '2026-10'] as $month) {
            $this->daybook($school, $month, []);
            $this->daybook($plain, $month, []);
        }
        $this->daybook($school, '2026-11', [['fee', 'in', 505200], ['other', 'in', 1000000], ['expense', 'out', 130000]]);
        $this->daybook($plain, '2026-11', [['fee', 'in', 505200]]);
        $say = 'Income less everything else on this sheet comes to 1 405 200. In its daybook for the same months, money in less money out comes to 1 375 200, which is 30 000 less. Ask St Jerome why.';

        $page = $this->as('bursary_head')->get(route('body.institutions.budget', [$school, 'period' => '2026-11']))->assertOk()->assertSee($say)->assertDontSee('than the');
        $this->assertSame(1, substr_count($page->getContent(), 'Ask St Jerome'), 'Once, not for each side.');
        $rows = $this->workbook($this->get(route('body.institutions.budget.xlsx', [$school, 'period' => '2026-11']))->assertOk()->streamedContent())['Budget'];
        $this->assertWorkbookRow($rows, [$say]);
        $this->assertSame(1, substr_count(json_encode($rows), 'Ask St Jerome'));

        $this->get(route('body.budgets.compare', ['period' => '2026-11']))->assertOk()
            ->assertSee('With everything on its budget sheet counted, its daybook for the same months still differs by 30 000.')
            ->assertSee('At 2 of 2 schools')
            // The other school's difference alone: the two kinds are not added up.
            ->assertSee('In all: 85 200 more received.')
            ->assertSee('At 1 of them the sheet also gives what is neither income nor spending, and a difference is still left.')
            ->assertSeeInOrder(['Show each of them', 'St Bede', '505 200', '85 200 more', 'St Jerome', '1 405 200', '1 375 200', '30 000 less']);
        $book = $this->workbook($this->get(route('body.budgets.compare.xlsx', ['period' => '2026-11']))->assertOk()->streamedContent());
        $this->assertWorkbookRow($book['Against the daybook'], ['St Jerome', 1405200, 1375200, -30000]);
        $this->assertWorkbookRow($book['Against the daybook'], ['St Bede', 420000, 505200, 85200, 0, 0, 0]);
    }

    /** The rows that explain it: under a heading of their own that says what they are for, with no budget and nothing overspent. */
    public function test_the_rows_that_explain_it_say_what_they_are_for(): void
    {
        $loan = 'Loans, capital, transfers and refunds (money in has a minus)';
        $later = 'Salaries, taxes and supplier bills: paid in cash, less the cost counted above';
        $school = $this->school('St Jerome');
        $this->sheet($school, income: '505200.00', spending: '100000.00', other: [$loan => '-1000000.00', $later => '20000.00']);

        $page = $this->as('bursary_head')->get(route('body.institutions.budget', [$school, 'period' => '2026-11']))->assertOk()
            ->assertSeeInOrder(['Capital', 'Benches', 'Why the daybook shows other amounts', 'These rows are not part of the budget.', $loan, '-1 000 000', $later, '20 000', 'Total', '-980 000'])
            ->assertDontSee('spent with no budget');
        $part = substr($page->getContent(), strpos($page->getContent(), 'Why the daybook shows other amounts'));
        foreach (['Left', 'Used', '>Budget<'] as $column) {
            $this->assertStringNotContainsString($column, substr($part, 0, strpos($part, '</table>')), 'These rows have no budget to measure against.');
        }

        $book = $this->workbook($this->get(route('body.institutions.budget.xlsx', [$school, 'period' => '2026-11']))->assertOk()->streamedContent());
        foreach ([['Why the daybook shows other amounts'], ['These rows are not part of the budget. They say why the money that moved is not the income and spending above:'], [$loan, 0, -1000000], [$later, 0, 20000], ['Total · Why the daybook shows other amounts', 0, -980000]] as $row) {
            $this->assertWorkbookRow($book['Budget'], $row);
        }
        $this->assertStringNotContainsString('spent with no budget', json_encode($book['Budget']));

        // A facility that sends such rows reads no word of schools.
        $this->body->update(['sector' => 'health']);
        $clinic = $this->school('St Blaise', 'health');
        $this->sheet($clinic, income: '505200.00', spending: '100000.00', other: [$loan => '-1000000.00']);
        BodyContext::flush();
        $page = $this->get(route('body.institutions.budget', [$clinic, 'period' => '2026-11']))->assertOk()->assertSee('Why the daybook shows other amounts');
        $this->assertDoesNotMatchRegularExpression('/\b(schools?|fees?|pupils?)\b/i', strip_tags(substr($page->getContent(), strpos($page->getContent(), 'Why the daybook shows other amounts'), 4000)));
    }

    /** Within a franc is rounding. A franc and a half is not. */
    public function test_a_franc_is_rounding_and_more_is_not(): void
    {
        $school = $this->school('St Jerome');
        $this->sheet($school, income: '500000.00', spending: '0.00', other: ['The accounts hold it in another month, or for another amount' => '-1.00']);
        $this->daybook($school, '2026-09', []);
        $this->daybook($school, '2026-10', []);
        $this->daybook($school, '2026-11', [['fee', 'in', 500000]]);
        $url = route('body.institutions.budget', [$school, 'period' => '2026-11']);

        $this->as('bursary_head')->get($url)->assertOk()->assertDontSee('Ask St Jerome');
        DaybookLine::withoutBodyScope()->update(['amount' => 499999.5]);
        $this->get($url)->assertOk()->assertSee('Ask St Jerome why.');
    }

    /** The rest of the year is not there to compare with: as it was before. */
    public function test_a_sheet_with_such_rows_is_not_checked_against_part_of_the_daybook(): void
    {
        $school = $this->school('St Jerome');
        $this->sheet($school, income: '505200.00', spending: '0.00', other: ['Loans, capital, transfers and refunds (money in has a minus)' => '-1000000.00']);
        $this->daybook($school, '2026-11', [['fee', 'in', 305200]]);

        $this->as('bursary_head')->get(route('body.institutions.budget', [$school, 'period' => '2026-11']))->assertOk()
            ->assertSee('This sheet cannot be checked against the daybook: the daybook arrived for 1 of the 3 months since the budget year began.')->assertDontSee('Ask St Jerome');
    }

    /** A health facility's daybook is read another way: its budget pages stay as they are. */
    public function test_a_health_facilitys_budget_page_is_left_as_it_is(): void
    {
        $this->body->update(['sector' => 'health']);
        $clinic = $this->school('St Blaise', 'health');
        $this->sheet($clinic, income: '420000.00', spending: '0.00');

        $this->as('bursary_head')->get(route('body.institutions.budget', [$clinic, 'period' => '2026-11']))->assertOk()->assertDontSee('daybook of the same months')->assertDontSee('cannot be checked');
        $this->get(route('body.budgets.compare', ['period' => '2026-11']))->assertOk()->assertDontSee('Do the budget sheets agree');
    }

    // -------------------------------------------------------------- helpers

    private function school(string $name, string $type = 'school_secondary'): Institution
    {
        return Institution::withoutBodyScope()->create(['body_id' => $this->body->id, 'name' => $name, 'type' => $type, 'system' => 'edutrustshsm', 'status' => 'active']);
    }

    private function sheet(Institution $school, string $income, string $spending, string $capital = '0.00', ?string $onNoLine = null, array $other = []): void
    {
        $line = fn (string $name, string $section, string $budget, string $soFar) => ['code' => null, 'name' => $name, 'section' => $section, 'heading' => false, 'budget' => Money::of($budget), 'month' => Money::of('0.00'), 'to_date' => Money::of($soFar)];
        $document = BudgetSheet::build($school->uuid, '2026-11', 1, '2026-12-02T08:00:00Z', 'XAF', ['title' => '2026/2027', 'starts' => '2026-09-01', 'ends' => '2027-08-31'], array_values(array_filter([
            $line('Tuition', 'income', '26700000.00', $income),
            $onNoLine ? $line('Not on a budget line', 'income', '0.00', $onNoLine) : null,
            $line('Food', 'expenditure', '9000000.00', $spending),
            $line('Benches', 'capital', '1000000.00', $capital),
            ...array_map(fn (string $name) => $line($name, 'other', '0.00', $other[$name]), array_keys($other)),
        ])));
        $this->assertSame([], BudgetSheet::errors($document), 'The contract as it is takes the extra row.');

        Sheet::withoutBodyScope()->create([
            'body_id' => $school->body_id, 'institution_id' => $school->id, 'period' => '2026-11', 'sequence' => 1, 'is_current' => true, 'currency' => 'XAF',
            'budget_title' => '2026/2027', 'budget_starts' => '2026-09-01', 'budget_ends' => '2027-08-31',
            'income_budget' => $document['totals']['income']['budget'], 'income_to_date' => $document['totals']['income']['to_date'],
            'expenditure_budget' => $document['totals']['expenditure']['budget'], 'expenditure_to_date' => $document['totals']['expenditure']['to_date'],
            'payload' => json_encode($document), 'payload_hash' => hash('sha256', $school->name), 'generated_at' => now(), 'received_at' => now(),
        ]);
    }

    /** @param list<array{0: string, 1: string, 2: int}> $lines kind, direction, amount */
    private function daybook(Institution $school, string $period, array $lines): void
    {
        $filing = DaybookFiling::withoutBodyScope()->create([
            'body_id' => $school->body_id, 'institution_id' => $school->id, 'period' => $period, 'sequence' => 1, 'is_current' => true, 'currency' => 'XAF',
            'money_in' => 0, 'money_out' => 0, 'line_count' => count($lines), 'payload_hash' => hash('sha256', $school->id.$period), 'generated_at' => now(), 'received_at' => now(),
        ]);
        foreach ($lines as $n => [$kind, $direction, $amount]) {
            DaybookLine::withoutBodyScope()->create([
                'daybook_filing_id' => $filing->id, 'body_id' => $school->body_id, 'institution_id' => $school->id, 'line_date' => $period.'-05', 'ref' => 'R'.$n,
                'description' => 'A line', 'heading' => 'Tuition', 'kind' => $kind, 'direction' => $direction, 'amount' => $amount, 'method' => 'cash', 'source_id' => $kind.':'.$n,
            ]);
        }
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
