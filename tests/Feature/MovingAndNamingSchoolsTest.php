<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Body;
use App\Models\ComplianceCase;
use App\Models\IndicatorDataset;
use App\Models\IndicatorDatasetAssignment;
use App\Models\IndicatorSubmission;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Models\Regulation;
use App\Models\Role;
use App\Models\User;
use App\Services\InstitutionMoveService;
use App\Support\BodyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A school moved to another deanery takes its past with it, and two schools of
 * one body never share a name.
 */
class MovingAndNamingSchoolsTest extends TestCase
{
    use RefreshDatabase;

    private Body $diocese;

    private Body $north;

    private Body $south;

    private Institution $school;

    protected function setUp(): void
    {
        parent::setUp();
        BodyContext::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->diocese = Body::create(['name' => 'Archdiocese of Bamenda', 'type' => 'archdiocese', 'sector' => 'schools']);
        $this->north = Body::create(['name' => 'North Deanery', 'type' => 'Deanery', 'parent_body_id' => $this->diocese->id])->fresh();
        $this->south = Body::create(['name' => 'South Deanery', 'type' => 'Deanery', 'parent_body_id' => $this->diocese->id])->fresh();
        $this->school = Institution::withoutBodyScope()->create(['body_id' => $this->north->id, 'name' => 'St Jerome', 'type' => 'school_secondary', 'system' => 'edutrustshsm']);
    }

    private function person(string $name, Body $body, string $role, ?Institution $only = null): User
    {
        $user = User::create(['body_id' => $body->id, 'institution_id' => $only?->id, 'name' => ucfirst($name), 'email' => $name.'@example.test', 'password' => 'password', 'role' => $role]);
        $user->roles()->sync([Role::where('name', $role)->value('id')]);

        return $user;
    }

    private function as(User $user): self
    {
        $this->actingAs($user->fresh());
        BodyContext::flush();

        return $this;
    }

    /** One row of everything a school sends or is asked, filed where the school was. */
    private function past(Institution $school, Body $body): void
    {
        $both = ['institution_id' => $school->id, 'body_id' => $body->id];
        $now = now()->format('Y-m-d H:i:s');

        PeriodReport::withoutBodyScope()->create($both + [
            'period' => '2026-10', 'status' => 'provisional', 'sequence' => 1, 'is_current' => true, 'contract_version' => '1.10', 'currency' => 'XAF',
            'capabilities' => ['enrolment'], 'payload' => '{}', 'payload_hash' => 'x', 'signature' => 'x', 'key_id' => 'k', 'generated_at' => now(), 'received_at' => now(), 'enrolment' => 42,
        ]);
        DB::table('daybook_filings')->insert($both + ['id' => 1, 'period' => '2026-10', 'sequence' => 1, 'is_current' => true, 'currency' => 'XAF', 'money_in' => 150000, 'money_out' => 0, 'line_count' => 1, 'payload_hash' => 'a', 'generated_at' => $now, 'received_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('daybook_lines')->insert($both + ['daybook_filing_id' => 1, 'line_date' => '2026-10-05', 'ref' => 'RCP-001', 'party' => 'Example Parent', 'description' => 'Tuition', 'heading' => 'Tuition', 'kind' => 'fee', 'direction' => 'in', 'amount' => 150000, 'source_id' => 'p1']);
        DB::table('budget_sheets')->insert($both + ['period' => '2026-10', 'sequence' => 1, 'is_current' => true, 'currency' => 'XAF', 'budget_title' => '2026/2027', 'budget_starts' => '2026-09-01', 'budget_ends' => '2027-08-31', 'income_budget' => 1000, 'income_to_date' => 200, 'expenditure_budget' => 800, 'expenditure_to_date' => 100, 'payload' => '{}', 'payload_hash' => 'b', 'generated_at' => $now, 'received_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('findings')->insert($both + ['rule' => 'cash_unbanked', 'severity' => 'high', 'status' => 'open', 'title' => 'Cash kept at St Jerome', 'explanation' => 'x', 'period' => '2026-10', 'first_detected_at' => $now, 'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('institution_notes')->insert($both + ['kind' => 'visit', 'noted_on' => '2026-10-05', 'body' => 'Visited the school.', 'created_at' => $now, 'updated_at' => $now]);
    }

    private function form(Institution $school, array $with = []): array
    {
        return $with + ['name' => $school->name, 'body_id' => $school->body_id, 'type' => $school->type, 'system' => $school->system, 'connectivity_mode' => 'push', 'contract_version' => '1.10', 'is_active' => 1];
    }

    public function test_a_moved_school_takes_everything_it_sent_with_it(): void
    {
        $this->past($this->school, $this->north);
        $admin = $this->person('admin', $this->diocese, 'body_admin');

        $this->as($admin)->put(route('body.manage.institutions.update', $this->school), $this->form($this->school, ['body_id' => $this->south->id]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($said) => str_contains($said, 'St Jerome is now part of South Deanery'));

        foreach (['period_reports', 'daybook_filings', 'daybook_lines', 'budget_sheets', 'findings', 'institution_notes'] as $table) {
            $this->assertSame([$this->south->id], DB::table($table)->pluck('body_id')->map('intval')->all(), $table);
        }

        // The people of the new deanery read its past, and those of the old one no longer do.
        $this->as($this->person('south', $this->south, 'bursary_head'));
        $this->get(route('body.institutions.show', ['institution' => $this->school, 'period' => '2026-10']))->assertOk()
            ->assertSee('Cash kept at St Jerome')->assertSee('Visited the school.');
        $this->get(route('body.institutions.daybook', ['institution' => $this->school, 'period' => '2026-10']))->assertOk()->assertSee('150 000');

        $this->as($this->person('north', $this->north, 'bursary_head'));
        $this->get(route('body.institutions.show', $this->school))->assertNotFound();
        $this->get(route('body.findings.index'))->assertOk()->assertDontSee('Cash kept at St Jerome');

        // Both parts have it in their record of who did what.
        $this->assertSame([$this->north->id], AuditLog::where('action', 'institution.moved')->pluck('body_id')->all());
        $this->get(route('body.activity'))->assertOk()->assertSee('moved a school from North Deanery to another part');
        $this->assertSame([$this->south->id], AuditLog::where('action', 'updated')->where('model_type', Institution::class)->pluck('body_id')->all());
    }

    /** A table added next year must move too, or this fault comes back with it. */
    public function test_every_table_naming_both_a_school_and_a_body_is_on_the_list(): void
    {
        $tables = app(InstitutionMoveService::class)->tables();

        foreach (['budget_sheets', 'daybook_filings', 'daybook_lines', 'findings', 'indicator_submissions', 'institution_notes', 'period_reports', 'shop_positions', 'shop_stocks', 'shop_stock_items', 'trade_days'] as $table) {
            $this->assertContains($table, $tables);
        }

        $this->assertNotContains('users', $tables, 'People are looked at one by one.');
        $this->assertNotContains('regulations', $tables);
        $this->assertNotContains('indicator_datasets', $tables);
        $this->assertNotContains('audit_logs', $tables, 'What was done is filed where it was done.');
    }

    public function test_rules_and_forms_stay_with_the_body_that_made_them(): void
    {
        $rule = Regulation::withoutBodyScope()->create(['body_id' => $this->north->id, 'title' => 'PTA meets each term', 'area' => 'other', 'check_type' => Regulation::ATTESTATION, 'effective_from' => '2026-01-01', 'is_active' => true]);
        $wide = Regulation::withoutBodyScope()->create(['body_id' => $this->diocese->id, 'title' => 'Books kept daily', 'area' => 'other', 'check_type' => Regulation::ATTESTATION, 'effective_from' => '2026-01-01', 'is_active' => true]);
        $ended = ComplianceCase::create(['regulation_id' => $rule->id, 'institution_id' => $this->school->id, 'status' => 'open', 'note' => 'Hold the meeting']);
        $kept = ComplianceCase::create(['regulation_id' => $wide->id, 'institution_id' => $this->school->id, 'status' => 'open', 'note' => 'Write it daily']);

        $dataset = IndicatorDataset::withoutGlobalScopes()->create(['body_id' => $this->north->id, 'code' => 'TEST', 'name_en' => 'Test form', 'name_fr' => 'Test', 'period_type' => 'monthly', 'is_active' => true]);
        $given = IndicatorDatasetAssignment::create(['indicator_dataset_id' => $dataset->id, 'institution_id' => $this->school->id]);
        $sent = IndicatorSubmission::withoutGlobalScopes()->create(['body_id' => $this->north->id, 'institution_id' => $this->school->id, 'indicator_dataset_id' => $dataset->id, 'period' => '2026-10', 'sequence' => 1, 'is_current' => true, 'status' => 'complete', 'channel' => 'console', 'submitted_at' => now()]);

        $this->school->update(['body_id' => $this->south->id]);

        $this->assertSame($this->north->id, $rule->fresh()->body_id);
        $this->assertSame($this->north->id, $dataset->fresh()->body_id);
        $this->assertNull($given->fresh()->body_id);
        $this->assertSame($this->south->id, $sent->fresh()->body_id, 'What it reported is its own.');

        // A follow-up under a rule that no longer binds it could never be closed by anybody.
        $this->assertSame('closed', $ended->fresh()->status);
        $this->assertSame('St Jerome is no longer part of North Deanery, whose rule this was.', $ended->fresh()->outcome);
        $this->assertSame('open', $kept->fresh()->status, 'The rule of the diocese still binds it.');
    }

    public function test_people_held_to_the_school_follow_it_and_others_stay(): void
    {
        $liaison = $this->person('liaison', $this->north, 'institution_liaison', $this->school);
        $central = $this->person('central', $this->diocese, 'bursary_head', $this->school);
        $dean = $this->person('dean', $this->north, 'education_secretary');

        $this->school->update(['body_id' => $this->south->id]);

        $this->assertSame($this->south->id, $liaison->fresh()->body_id);
        $this->assertSame($this->diocese->id, $central->fresh()->body_id);
        $this->assertSame($this->north->id, $dean->fresh()->body_id);
        $this->as($liaison)->get(route('body.institutions.show', $this->school))->assertOk();
    }

    public function test_schools_moved_before_this_are_put_right_once(): void
    {
        $this->past($this->school, $this->north);
        $untouched = Institution::withoutBodyScope()->create(['body_id' => $this->north->id, 'name' => 'St Bede', 'type' => 'school_secondary', 'system' => 'edutrustshsm']);
        PeriodReport::withoutBodyScope()->create(['institution_id' => $untouched->id, 'body_id' => $this->north->id] + PeriodReport::withoutBodyScope()->sole()->makeHidden('id')->getAttributes());
        $seen = DB::table('findings')->value('updated_at');

        // As the console did it: the school alone.
        DB::table('institutions')->where('id', $this->school->id)->update(['body_id' => $this->south->id]);

        $migration = require database_path('migrations/2026_12_25_000013_bring_the_past_of_moved_schools_along.php');
        $migration->up();
        $migration->up();

        foreach (['daybook_filings', 'daybook_lines', 'budget_sheets', 'findings', 'institution_notes'] as $table) {
            $this->assertSame([$this->south->id], DB::table($table)->pluck('body_id')->map('intval')->all(), $table);
        }
        $this->assertSame([$this->school->id => $this->south->id, $untouched->id => $this->north->id], DB::table('period_reports')->pluck('body_id', 'institution_id')->map('intval')->all());
        $this->assertSame($seen, DB::table('findings')->value('updated_at'), 'Nothing but where it is filed.');
    }

    public function test_saving_a_school_without_moving_it_moves_nothing(): void
    {
        $this->past($this->school, $this->north);

        $this->as($this->person('admin', $this->diocese, 'body_admin'))
            ->put(route('body.manage.institutions.update', $this->school), $this->form($this->school, ['city' => 'Bamenda']))
            ->assertSessionHas('success', 'Saved.');

        $this->assertSame(0, AuditLog::where('action', 'institution.moved')->count());
        $this->assertSame([$this->north->id], DB::table('findings')->pluck('body_id')->map('intval')->all());
    }

    // --------------------------------------------------------------- names

    public function test_a_name_already_used_anywhere_in_the_body_is_refused_with_what_to_do(): void
    {
        $admin = $this->person('admin', $this->diocese, 'body_admin');
        $new = $this->form($this->school, ['body_id' => $this->south->id]);

        foreach (['St Jerome', 'st. jerome', ' ST  JERÔME '] as $same) {
            $this->as($admin)->post(route('body.manage.institutions.store'), ['name' => $same] + $new)
                ->assertSessionHasErrors(['name' => 'There is already a school called St Jerome in Archdiocese of Bamenda. Add the town to the name so that the two can be told apart.']);
        }

        $this->post(route('body.manage.institutions.store'), ['city' => 'Njinikom'] + $new)
            ->assertSessionHasErrors(['name' => 'There is already a school called St Jerome in Archdiocese of Bamenda. Add the town so that the two can be told apart, for example: St Jerome, Njinikom.']);

        $this->assertSame(1, Institution::withoutBodyScope()->count());

        $this->post(route('body.manage.institutions.store'), ['name' => 'St Jerome, Njinikom'] + $new)->assertSessionHasNoErrors();
        $this->assertSame(2, Institution::withoutBodyScope()->count());
    }

    public function test_renaming_is_checked_and_a_name_shared_already_does_not_block_other_changes(): void
    {
        $admin = $this->person('admin', $this->diocese, 'body_admin');
        $bede = Institution::withoutBodyScope()->create(['body_id' => $this->south->id, 'name' => 'St Bede', 'type' => 'school_secondary', 'system' => 'edutrustshsm']);

        $this->as($admin)->put(route('body.manage.institutions.update', $bede), $this->form($bede, ['name' => 'St Jerome']))->assertSessionHasErrors('name');
        $this->assertSame('St Bede', $bede->fresh()->name);

        // Two that share a name from before: the phone number can still be put right.
        $bede->updateQuietly(['name' => 'St Jerome']);
        $this->put(route('body.manage.institutions.update', $bede), $this->form($bede->fresh(), ['contact_phone' => '677 00 00 00']))->assertSessionHasNoErrors();
        $this->assertSame('677 00 00 00', $bede->fresh()->contact_phone);
    }

    public function test_a_name_used_in_another_diocese_or_by_a_hospital_is_free(): void
    {
        $buea = Body::create(['name' => 'Diocese of Buea', 'type' => 'diocese', 'sector' => 'schools']);
        $admin = $this->person('admin', $buea, 'body_admin');

        $this->as($admin)->post(route('body.manage.institutions.store'), $this->form($this->school, ['body_id' => $buea->id]))->assertSessionHasNoErrors();

        // Trying a body one may not see says nothing about what is in it.
        $this->post(route('body.manage.institutions.store'), $this->form($this->school, ['body_id' => $this->south->id]))
            ->assertSessionHasErrors('body_id')->assertSessionDoesntHaveErrors('name');

        $this->diocese->update(['sector' => 'both']);
        $this->as($this->person('second', $this->diocese, 'body_admin'))
            ->post(route('body.manage.institutions.store'), $this->form($this->school, ['body_id' => $this->diocese->id, 'type' => 'health', 'system' => 'posinnova']))->assertSessionHasNoErrors();
    }
}
