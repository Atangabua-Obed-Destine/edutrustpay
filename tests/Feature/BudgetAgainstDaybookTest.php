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

    private function sheet(Institution $school, string $income, string $spending, string $capital = '0.00', ?string $onNoLine = null): void
    {
        $line = fn (string $name, string $section, string $budget, string $soFar) => ['code' => null, 'name' => $name, 'section' => $section, 'heading' => false, 'budget' => Money::of($budget), 'month' => Money::of('0.00'), 'to_date' => Money::of($soFar)];
        $document = BudgetSheet::build($school->uuid, '2026-11', 1, '2026-12-02T08:00:00Z', 'XAF', ['title' => '2026/2027', 'starts' => '2026-09-01', 'ends' => '2027-08-31'], array_values(array_filter([
            $line('Tuition', 'income', '26700000.00', $income),
            $onNoLine ? $line('Not on a budget line', 'income', '0.00', $onNoLine) : null,
            $line('Food', 'expenditure', '9000000.00', $spending),
            $line('Benches', 'capital', '1000000.00', $capital),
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
