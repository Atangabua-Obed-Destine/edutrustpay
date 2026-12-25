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
        $this->assertSame('97% of the fees collected so far came as physical cash', $finding->title);
        $this->assertStringStartsWith('Of all the fees St Jerome had collected up to the end of November 2026, 97% came as physical cash.', $finding->explanation);
        $this->assertStringNotContainsString('for November', $finding->explanation);
        $this->assertStringNotContainsString("\u{2014}", $finding->explanation);
    }

    public function test_the_cash_questions_already_on_file_are_put_right_and_can_be_put_back(): void
    {
        $school = $this->school('St Jerome');
        $old = 'St Jerome collected 97% of its fees for November 2026 as physical cash, up 20 points on earlier months. This is not evidence that anything is wrong.';
        $finding = Finding::withoutBodyScope()->create([
            'body_id' => $school->body_id, 'institution_id' => $school->id, 'period' => '2026-11', 'rule' => 'cash_share_high', 'severity' => 'medium',
            'title' => '97% of collections are physical cash', 'explanation' => $old, 'figures' => [], 'status' => 'open', 'first_detected_at' => now(), 'last_detected_at' => now(),
        ]);
        $migration = require database_path('migrations/2026_12_25_000040_say_what_the_cash_share_covers.php');

        $migration->up();
        $this->assertSame('97% of the fees collected so far came as physical cash', $finding->fresh()->title);
        $this->assertSame('Of all the fees St Jerome had collected up to the end of November 2026, 97% came as physical cash, up 20 points on earlier months. This is not evidence that anything is wrong.', $finding->fresh()->explanation);

        $migration->down();
        $this->assertSame($old, $finding->fresh()->explanation);
        $this->assertSame('97% of collections are physical cash', $finding->fresh()->title);
    }

    // -------------------------------------------------------------- helpers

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
