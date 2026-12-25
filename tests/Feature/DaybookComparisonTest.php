<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Body;
use App\Models\DaybookFiling;
use App\Models\DaybookLine;
use App\Models\Institution;
use App\Models\Role;
use App\Models\User;
use App\Services\DaybookAnalysisService;
use App\Support\BodyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Compare schools: what a line does to money in and money out, one heading
 * across schools and months, one deanery at a time, and the Excel download.
 */
class DaybookComparisonTest extends TestCase
{
    use RefreshDatabase;

    private Body $body;

    private Institution $school;

    protected function setUp(): void
    {
        parent::setUp();
        BodyContext::flush();
        $this->travelTo('2026-12-10 08:00:00');
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->body = Body::create(['name' => 'Archdiocese of Bamenda', 'country' => 'Cameroon', 'currency' => 'XAF', 'fiscal_year_start_month' => 9, 'sector' => 'schools'])->fresh();
        $this->school = $this->school('St Mary');
    }

    // ------------------------------------------------- reversals and "other"

    public function test_a_reversal_is_taken_off_what_it_reverses(): void
    {
        $this->daybook($this->school, '2026-11', [
            ['fee', 'in', 300000, 'Tuition', 'payment:1'],
            // A receipt of a closed month cancelled: the school files it as a negative one.
            ['fee', 'in', -100000, 'Tuition', 'payment:1:reversal'],
            ['payroll', 'out', 700000, 'Salaries', 'payroll:1'],
            // A salary payment reversed comes back as money in.
            ['payroll', 'in', 200000, 'Salaries', 'payroll:2'],
        ]);

        $row = $this->row($this->school, '2026-11');

        $this->assertSame('200000.00', $row->money_in->value());
        $this->assertSame('500000.00', $row->money_out->value());
        $this->assertSame('500000.00', $row->payroll->value());
        $this->assertSame(100, $row->fee_share, 'The reversed salary is not income.');
        $this->assertSame(100, $row->staff_share);

        $this->page(['from' => '2026-11', 'to' => '2026-11'])
            ->assertSee('is taken off what it corrected')
            ->assertDontSee('900 000');
    }

    public function test_loans_and_transfers_are_shown_apart_and_in_no_percentage(): void
    {
        $this->daybook($this->school, '2026-11', [
            ['fee', 'in', 400000, 'Tuition', 'payment:1'],
            ['income', 'in', 100000, 'Hall hire', 'income:1'],
            ['expense', 'out', 250000, 'Food', 'expense:1'],
            ['other', 'in', 5000000, 'Loan from the bank', 'loan:4'],
            ['other', 'out', 300000, 'Loan from the bank', 'loan:5'],
            ['other', 'in', 700000, 'Between accounts', 'account:9'],
        ]);

        $row = $this->row($this->school, '2026-11');
        $this->assertSame('500000.00', $row->money_in->value());
        $this->assertSame('250000.00', $row->money_out->value());
        $this->assertSame(80, $row->fee_share);

        $this->page(['from' => '2026-11', 'to' => '2026-11'])
            ->assertSee('Money that is neither income nor spending')
            ->assertSee('left out of money in, money out and every percentage')
            ->assertSee('Loan from the bank')->assertSee('5 000 000')
            ->assertSee('Between accounts')->assertSee('700 000');
    }

    public function test_a_suppliers_bill_and_a_bank_charge_are_spending_though_sent_as_other(): void
    {
        $this->daybook($this->school, '2026-11', [
            ['fee', 'in', 400000, 'Tuition', 'fee:1'],
            ['other', 'out', 90000, 'Didactic material', 'supplier_bill:3'],
            ['other', 'in', 20000, 'Didactic material', 'supplier_bill:4'],
            ['other', 'out', 5000, 'Bank charges', 'bank_reconciliation:1'],
            ['other', 'in', 1000, 'Bank interest', 'bank_reconciliation:2'],
        ]);

        $row = $this->row($this->school, '2026-11');
        $this->assertSame('401000.00', $row->money_in->value());
        $this->assertSame('75000.00', $row->money_out->value(), 'The voided bill is taken off.');
        $this->assertSame([], $row->apart);

        $this->page(['from' => '2026-11', 'to' => '2026-11'])->assertDontSee('Money that is neither income nor spending');
    }

    public function test_a_health_facilitys_daybook_is_read_as_it_stands(): void
    {
        $clinic = Institution::withoutBodyScope()->create(['body_id' => $this->body->id, 'name' => 'St Blaise', 'type' => 'health', 'system' => 'posinnova', 'status' => 'active']);
        $this->daybook($clinic, '2026-11', [['other', 'out', 900000, '661 Salaries', 'other:1'], ['other', 'in', 100000, '4191 Advances', 'advance:1']]);

        $row = $this->row($clinic, '2026-11');
        $this->assertSame('900000.00', $row->money_out->value());
        $this->assertSame('100000.00', $row->money_in->value());
        $this->assertSame([], $row->apart);
    }

    // --------------------------------------------------------------- salaries

    public function test_salaries_partly_outside_payroll_never_read_as_next_to_nothing(): void
    {
        $this->daybook($this->school, '2026-11', [
            ['fee', 'in', 3000000, 'Tuition', 'fee:1'],
            ['payroll', 'out', 50000, 'Salaries', 'payroll:1'],
            ['expense', 'out', 600000, 'Salaries (not yet split)', 'expense:1'],
            ['expense', 'out', 200000, 'CNPS / NSIF', 'expense:2'],
            ['expense', 'out', 150000, 'Fuel', 'expense:3'],
        ]);

        $row = $this->row($this->school, '2026-11');
        $this->assertSame(65, $row->staff_share);

        $this->page(['from' => '2026-11', 'to' => '2026-11'])
            ->assertSee('50 000 through payroll, 600 000 recorded outside it')
            ->assertSee('part of the salaries is recorded outside payroll')
            ->assertSee('65%');
    }

    // ------------------------------------------------- one heading, by school

    public function test_one_heading_is_shown_by_school_and_month_as_the_schools_name_it(): void
    {
        $paul = $this->school('St Paul');
        $jude = $this->school('St Jude');
        $this->daybook($this->school, '2026-10', [['income', 'in', 500000, 'Subvention', 'income:1']]);
        $this->daybook($this->school, '2026-11', [['fee', 'in', 1000, 'Tuition', 'fee:1']]);
        $this->daybook($paul, '2026-11', [['income', 'in', 250000, 'Subvention', 'income:1']]);
        $this->daybook($jude, '2026-11', [['fee', 'in', 1000, 'Tuition', 'fee:1']]);

        $result = app(DaybookAnalysisService::class)->heading(Institution::withoutBodyScope()->orderBy('name')->get(), '2026-10', '2026-11', 'Subvention');
        $rows = $result->rows->keyBy(fn ($r) => $r->institution->name);
        $this->assertSame(['St Mary', 'St Paul'], $rows->keys()->all());
        $this->assertSame('0.00', $rows['St Mary']->cells['2026-11']->in->value(), 'Sent, with nothing under the heading.');
        $this->assertNull($rows['St Paul']->cells['2026-10'], 'Not sent is not a nought.');
        $this->assertSame(1, $result->without);

        $this->page(['from' => '2026-10', 'to' => '2026-11', 'heading' => 'Subvention'])
            ->assertSee('Subvention (2 schools)')
            ->assertSee('750 000')
            ->assertSee('not sent')
            ->assertSee('One other school sent a daybook with nothing under this heading.')
            ->assertSee('another may use a different name for the same thing');
    }

    public function test_a_heading_nobody_uses_is_ignored(): void
    {
        $this->daybook($this->school, '2026-11', [['fee', 'in', 1000, 'Tuition', 'fee:1']]);

        $this->page(['from' => '2026-11', 'to' => '2026-11', 'heading' => 'Made up'])->assertDontSee('Each school names its own headings');
    }

    // ---------------------------------------------------- filter and download

    public function test_one_deanery_and_the_download_say_the_same(): void
    {
        $deanery = Body::create(['name' => 'Njinikom Deanery', 'country' => 'Cameroon', 'currency' => 'XAF', 'fiscal_year_start_month' => 9, 'parent_body_id' => $this->body->id, 'sector' => 'schools'])->fresh();
        $far = $this->school('St Jude', $deanery);
        $this->daybook($this->school, '2026-11', [['fee', 'in', 111000, 'Tuition', 'fee:1']]);
        $this->daybook($far, '2026-11', [['fee', 'in', 222000, 'Tuition', 'fee:1'], ['other', 'in', 90000, 'Loan', 'loan:1']]);
        $only = ['from' => '2026-11', 'to' => '2026-11', 'part' => $deanery->id, 'heading' => 'Tuition'];

        $this->page($only)
            ->assertSee('Only Njinikom Deanery')
            ->assertSee('222 000')->assertDontSee('111 000');

        $book = $this->workbook($this->get(route('body.daybook.compare.xlsx', $only))->assertOk()->streamedContent());
        $this->assertWorkbookRow($book['About this file'], ['Only', 'Njinikom Deanery']);
        $this->assertWorkbookRow($book['Side by side'], ['St Jude', 1, 1, 222000]);
        $this->assertWorkbookRow($book['Neither income nor spending'], ['St Jude', 'Loan', 90000]);
        $this->assertWorkbookRow($book['One heading'], ['St Jude', 'Money in', 222000]);
        $this->assertStringNotContainsString('St Mary', json_encode($book));
        $this->assertSame(1, AuditLog::where('action', 'daybook_comparison.exported')->count());
    }

    public function test_the_download_needs_the_same_permissions_as_the_page(): void
    {
        $user = User::create(['name' => 'No money', 'email' => 'x@example.test', 'password' => 'password', 'role' => 'plain', 'body_id' => $this->body->id]);
        $role = Role::create(['name' => 'plain', 'display_name' => 'Plain', 'body_id' => $this->body->id]);
        $role->permissions()->sync(\App\Models\Permission::whereIn('name', ['body.view', 'institution.view', 'daybook.compare'])->pluck('id'));
        $user->roles()->attach($role->id);
        $this->actingAs($user);
        BodyContext::flush();

        $this->get(route('body.daybook.compare.xlsx'))->assertForbidden();
    }

    // ---------------------------------------------------------------- helpers

    private function page(array $query): \Illuminate\Testing\TestResponse
    {
        $user = User::where('email', 's@example.test')->first();
        if (! $user) {
            $user = User::create(['name' => 'Secretary', 'email' => 's@example.test', 'password' => 'password', 'role' => 'education_secretary', 'body_id' => $this->body->id]);
            $user->roles()->attach(Role::where('name', 'education_secretary')->firstOrFail()->id);
        }
        $this->actingAs($user);
        BodyContext::flush();

        return $this->get(route('body.daybook.compare', $query))->assertOk();
    }

    private function row(Institution $institution, string $month): object
    {
        return app(DaybookAnalysisService::class)->compare(collect([$institution]), $month, $month)['rows'][0];
    }

    /** @param list<array{0: string, 1: string, 2: int, 3: string, 4: string}> $lines kind, direction, amount, heading, source */
    private function daybook(Institution $institution, string $period, array $lines): void
    {
        $sum = fn (string $way) => array_sum(array_map(fn ($l) => $l[1] === $way ? $l[2] : 0, $lines));
        $filing = DaybookFiling::withoutBodyScope()->create([
            'body_id' => $institution->body_id, 'institution_id' => $institution->id, 'period' => $period, 'sequence' => 1, 'is_current' => true,
            'currency' => 'XAF', 'money_in' => $sum('in'), 'money_out' => $sum('out'), 'line_count' => count($lines),
            'payload_hash' => hash('sha256', $institution->id.$period), 'generated_at' => now(), 'received_at' => now(),
        ]);
        foreach ($lines as [$kind, $direction, $amount, $heading, $source]) {
            DaybookLine::withoutBodyScope()->create([
                'daybook_filing_id' => $filing->id, 'body_id' => $institution->body_id, 'institution_id' => $institution->id,
                'line_date' => $period.'-05', 'ref' => 'R', 'description' => $heading, 'heading' => $heading, 'kind' => $kind,
                'direction' => $direction, 'amount' => $amount, 'method' => 'cash', 'source_id' => $source,
            ]);
        }
    }

    private function school(string $name, ?Body $body = null): Institution
    {
        return Institution::withoutBodyScope()->create(['body_id' => ($body ?? $this->body)->id, 'name' => $name, 'type' => 'school_secondary', 'system' => 'edutrustshsm', 'status' => 'active']);
    }
}
