<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Headcount;
use App\Models\Institution;
use App\Models\InstitutionNote;
use App\Models\PeriodReport;
use App\Models\Role;
use App\Models\StaffMember;
use App\Models\User;
use App\Services\PeopleService;
use App\Services\ReportIngestService;
use App\Support\BodyContext;
use App\Support\Term;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Money;
use EdutrustPay\Contract\PayloadBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The people of all the schools at once: pupils and staff counted, one staff
 * list across them, who is new and who is gone, and the visits and calls.
 */
class PeopleAcrossSchoolsTest extends TestCase
{
    use RefreshDatabase;

    private Body $top;

    private Body $deanery;

    private Institution $jerome;

    private Institution $paul;

    private Institution $silent;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 09:00:00');
        BodyContext::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->top = Body::create(['name' => 'Archdiocese', 'type' => 'archdiocese', 'sector' => 'schools']);
        $this->deanery = Body::create(['name' => 'Njinikom', 'type' => 'deanery', 'parent_body_id' => $this->top->id]);
        $this->jerome = $this->school('St Jerome', $this->top);
        $this->paul = $this->school('St Paul', $this->deanery, 'school_primary');
        $this->silent = $this->school('St Silent', $this->top);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function school(string $name, Body $body, string $type = 'school_secondary'): Institution
    {
        return Institution::withoutBodyScope()->create(['body_id' => $body->id, 'name' => $name, 'type' => $type, 'system' => 'edutrustshsm']);
    }

    /**
     * A report as the ingest keeps it, then processed as the queue would.
     *
     * @param  array<string, int>|null  $classes
     * @param  list<array{0: ?string, 1: string, 2?: ?string, 3?: ?string}>|null  $staff  number, name, department, post
     */
    private function report(Institution $school, string $period, ?array $classes, ?array $staff = null, ?int $neverCharged = null, string $session = '2026/2027', int $sequence = 1, ?int $enrolment = null): PeriodReport
    {
        $builder = PayloadBuilder::for($school->uuid, $period)->status('provisional')->sequence($sequence)
            ->generatedAt(now()->toIso8601String())->currency('XAF');

        if ($classes !== null) {
            $builder->students($session, array_map(fn ($level, $n) => ['level' => $level, 'students' => $n], array_keys($classes), $classes));
        }
        if ($staff !== null) {
            $builder->staff(array_map(fn ($p) => ['number' => $p[0], 'name' => $p[1], 'department' => $p[2] ?? null, 'designation' => $p[3] ?? null], $staff));
        }
        if ($enrolment !== null) {
            $builder->enrolment($enrolment, Money::of('1000.00'), Money::of('500.00'), '0.50', '0.00');
        }
        if ($neverCharged !== null) {
            $builder->fees($session, [], ['paid' => 0, 'part_paid' => 0, 'not_paid' => 0, 'not_charged' => $neverCharged]);
        }

        $payload = $builder->build();
        $json = Canonical::encode($payload);
        $report = PeriodReport::withoutBodyScope()->create([
            'institution_id' => $school->id, 'body_id' => $school->body_id, 'period' => $period, 'status' => 'provisional',
            'sequence' => $sequence, 'is_current' => false, 'contract_version' => '1.4', 'currency' => 'XAF',
            'capabilities' => $payload['capabilities'], 'payload' => $json, 'payload_hash' => hash('sha256', $json), 'signature' => 'x',
            'generated_at' => now(), 'received_at' => now(),
        ]);
        app(ReportIngestService::class)->process($report);

        return $report->refresh();
    }

    private function as(string $role, ?Body $body = null, ?Institution $only = null): self
    {
        $user = User::firstOrCreate(['email' => $role.($body?->id).'@example.test'], [
            'body_id' => ($body ?? $this->top)->id, 'name' => ucfirst($role), 'password' => 'password', 'role' => $role, 'institution_id' => $only?->id,
        ]);
        $user->roles()->sync([Role::where('name', $role)->value('id')]);
        $this->actingAs($user);
        BodyContext::flush();

        return $this;
    }

    private function twoMonths(): void
    {
        $mary = ['A1001', 'Mary Example', 'Sciences', 'Teacher'];
        $this->report($this->jerome, '2026-09', ['Form 1' => 20, 'Form 2' => 10], [$mary], 4);
        $this->report($this->jerome, '2026-10', ['Form 1' => 25, 'Form 2' => 10], [$mary, ['A1002', 'Peter Sample', 'Office', 'Bursar']], 4);
        $this->report($this->jerome, '2026-11', ['Form 1' => 22, 'Form 2' => 10], [$mary, ['A1003', 'Joan Fictional', null, null]], 3);
        // St Paul starts sending in November: its 100 pupils are not growth.
        $this->report($this->paul, '2026-11', ['Class 1' => 60, 'Class 2' => 40], [['P2001', 'EXAMPLE, Mary', 'sciences', 'Teacher'], ['A1003', 'Bih Other', 'Office', 'Clerk']]);
    }

    private function all()
    {
        return Institution::withoutBodyScope()->orderBy('name')->get();
    }

    // What is kept

    public function test_the_current_report_is_copied_and_a_correction_replaces_it(): void
    {
        $this->report($this->jerome, '2026-11', ['Form 1' => 22], [['A1001', 'Mary Example']]);
        $this->report($this->jerome, '2026-11', ['Form 1' => 30], [['A1001', 'Mary Example'], ['A1002', 'Peter Sample']], sequence: 2);

        $this->assertSame([30, 2], [Headcount::sole()->pupils, Headcount::sole()->staff]);
        $this->assertSame(2, StaffMember::count());

        // Version 1 again, late: the newer one stands.
        app(ReportIngestService::class)->process(PeriodReport::withoutBodyScope()->where('sequence', 1)->sole());
        $this->assertSame(30, Headcount::sole()->pupils);
    }

    public function test_the_filling_migration_reads_the_reports_already_here_and_can_run_twice(): void
    {
        $this->twoMonths();

        // A report nobody can read must not stop the others.
        $broken = $this->report($this->silent, '2026-11', ['Form 1' => 9]);
        $broken->forceFill(['payload' => 'not json'])->saveQuietly();
        Headcount::query()->delete();
        StaffMember::query()->delete();

        $migration = require database_path('migrations/2026_12_25_000051_fill_headcounts_and_staff_members.php');
        $migration->up();
        $migration->up();

        $this->assertSame(4, Headcount::count());
        $this->assertSame(7, StaffMember::count());
        $this->assertSame(['name' => 'Form 1', 'pupils' => 22], Headcount::where('institution_id', $this->jerome->id)->where('period', '2026-11')->sole()->classes[0]);
    }

    // Pupils and staff

    public function test_totals_say_what_they_cover_and_one_more_school_is_not_growth(): void
    {
        $this->twoMonths();

        $o = app(PeopleService::class)->overview($this->all(), '2026-11');
        $this->assertSame([132, 2, 3], [$o->pupils->value, $o->pupils->from, $o->pupils->of]);
        // Only St Jerome sent both months: 32 against 35.
        $this->assertSame([-3, 1], [$o->change->value, $o->change->from]);
        $this->assertSame([2, 1, '2026-09'], [$o->year->value, $o->year->from, $o->year_from]);
        $this->assertSame(['St Silent'], $o->no_pupils->map(fn ($row) => $row->institution->name)->all());

        $this->as('education_secretary')->get(route('body.people.index', ['period' => '2026-11']))
            ->assertOk()
            ->assertSeeInOrder(['Pupils', '132', 'From 2 of 3 schools.'])
            ->assertSeeInOrder(['1 school sent no pupil numbers for November 2026', 'St Silent', 'No report arrived.'])
            ->assertSee('Pupils never charged a fee')
            ->assertSee('Form 1')->assertSee('Class 2')
            // Counts only: nobody is named here, whoever is reading.
            ->assertDontSee('Mary')->assertDontSee('Joan Fictional');
    }

    public function test_the_chart_follows_the_same_schools_throughout(): void
    {
        $this->twoMonths();

        $trend = app(PeopleService::class)->trend($this->all(), '2026-11');
        // Two schools sent November; one of them sent every month since September.
        $this->assertSame([1, '2026-09'], [$trend->same, $trend->from]);
        $this->assertSame([30, 35, 32], $trend->months->pluck('same')->all());
        $this->assertSame([30, 35, 132], $trend->months->pluck('pupils')->all());
        $this->assertSame([1, 1, 2], $trend->months->pluck('schools')->all());
    }

    public function test_a_new_school_year_is_not_read_as_a_loss(): void
    {
        $this->report($this->jerome, '2026-08', ['Form 1' => 90], session: '2025/2026');
        $this->report($this->jerome, '2026-09', ['Form 1' => 12]);

        $o = app(PeopleService::class)->overview($this->all(), '2026-09');
        $this->assertNull($o->change->value);
        $this->assertSame(1, $o->new_year);

        $this->as('education_secretary')->get(route('body.people.index', ['period' => '2026-09']))->assertOk()->assertSee('new school year');
    }

    public function test_a_report_from_before_the_classes_still_counts_and_names_its_school_year(): void
    {
        $this->report($this->jerome, '2026-08', null, neverCharged: 0, session: '2025/2026', enrolment: 90);
        $this->report($this->jerome, '2026-09', null, neverCharged: 0, enrolment: 12);
        $this->report($this->jerome, '2026-10', ['Form 1' => 15]);

        $row = fn (string $period) => app(PeopleService::class)->overview($this->all(), $period)->rows[0];
        $this->assertSame([12, null, true, null], [$row('2026-09')->pupils, $row('2026-09')->change, $row('2026-09')->new_year, $row('2026-09')->classes]);
        $this->assertSame([3, 3, '2026-09'], [$row('2026-10')->change, $row('2026-10')->year_change, $row('2026-10')->year_from]);

        $this->as('education_secretary')->get(route('body.people.index', ['period' => '2026-09']))
            ->assertOk()->assertSee('not known yet');
    }

    public function test_a_school_that_sent_no_numbers_is_never_shown_as_nought(): void
    {
        // Staff but no pupils, and nought pupils: two different things.
        $this->report($this->jerome, '2026-11', null, [['A1001', 'Mary Example']]);
        $this->report($this->paul, '2026-11', []);

        $o = app(PeopleService::class)->overview($this->all(), '2026-11');
        $this->assertSame([0, 1], [$o->pupils->value, $o->pupils->from]);
        $this->assertSame([1, 1], [$o->staff->value, $o->staff->from]);
        $this->assertNull($o->rows[0]->per_staff);

        $this->as('education_secretary')->get(route('body.people.index', ['period' => '2026-11']))
            ->assertOk()->assertSee('Its report came without them.')->assertSee('not sent');
        $this->get(route('body.people.index', ['period' => '2026-10']))
            ->assertOk()->assertSee('No school sent this for October 2026.')->assertDontSee('The same 0');
    }

    public function test_pupils_never_charged_is_money_and_shown_only_with_the_money(): void
    {
        $this->twoMonths();
        $role = Role::create(['name' => 'inspector', 'display_name' => 'Inspector', 'body_id' => $this->top->id]);
        $role->permissions()->sync(\App\Models\Permission::whereIn('name', ['institution.view', 'report.view', 'report.export'])->pluck('id'));

        $this->as('inspector')->get(route('body.people.index', ['period' => '2026-11', 'order' => 'uncharged']))
            ->assertOk()->assertSee('132')->assertDontSee('ever charged');
        $book = $this->workbook($this->get(route('body.people.export', ['period' => '2026-11']))->assertOk()->streamedContent());
        $this->assertStringNotContainsStringIgnoringCase('never charged', json_encode($book));
    }

    public function test_a_deanery_sees_its_own_schools_and_a_liaison_his_own_school(): void
    {
        $this->twoMonths();

        $this->as('education_secretary', $this->deanery)->get(route('body.people.index', ['period' => '2026-11']))
            ->assertOk()->assertSee('St Paul')->assertDontSee('St Jerome')->assertSee('From the one school here.');
        $this->as('institution_liaison', null, $this->jerome)->get(route('body.people.index', ['period' => '2026-11']))
            ->assertOk()->assertSee('St Jerome')->assertDontSee('St Paul')->assertDontSee('Download for Excel');
        $this->get(route('body.people.export', ['period' => '2026-11']))->assertForbidden();
        $this->get(route('body.people.staff'))->assertForbidden();
    }

    public function test_one_deanery_can_be_chosen_and_the_order_changed(): void
    {
        $this->twoMonths();

        $this->as('education_secretary')->get(route('body.people.index', ['period' => '2026-11', 'part' => $this->deanery->id]))
            ->assertOk()->assertSee('Only Njinikom.')
            ->assertViewHas('rows', fn ($rows) => $rows->map(fn ($r) => $r->institution->name)->all() === ['St Paul']);
        $this->get(route('body.people.index', ['period' => '2026-11', 'order' => 'pupils']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->map(fn ($r) => $r->institution->name)->all() === ['St Paul', 'St Jerome', 'St Silent']);
    }

    public function test_the_excel_file_holds_the_same_figures_and_is_recorded(): void
    {
        $this->twoMonths();

        $book = $this->workbook($this->as('education_secretary')->get(route('body.people.export', ['period' => '2026-11']))->assertOk()->streamedContent());
        $this->assertWorkbookRow($book['Schools'], ['St Jerome', 'Secondary / High school', 32, -3, 2, 'September 2026', 3, 2, 16]);
        $this->assertWorkbookRow($book['Schools'], ['Total', 132, -3, 2, 3, 4]);
        $this->assertWorkbookRow($book['Classes'], ['St Paul', 'Class 1', 60]);
        $this->assertWorkbookRow($book['Departments'], ['St Jerome', 'Sciences', 1]);
        $this->assertWorkbookRow($book['Month by month'], ['November 2026', 132, 2, 32]);
        $this->assertStringNotContainsString('Mary', json_encode($book));

        $this->assertDatabaseHas('audit_logs', ['action' => 'people.exported']);
        $this->get(route('body.activity'))->assertOk()->assertSee('downloaded Pupils and staff for November 2026');
    }

    // All staff

    public function test_a_person_is_found_across_the_schools_and_the_opening_is_recorded(): void
    {
        $this->twoMonths();

        $this->as('education_secretary')->get(route('body.people.staff', ['period' => '2026-11', 'q' => 'joan']))
            ->assertOk()->assertSee('Joan Fictional')->assertSee('A1003')->assertDontSee('EXAMPLE, Mary')
            ->assertSee('on the lists of 2 of 3 schools.')->assertSee('1 school sent no staff list for November 2026');
        $this->get(route('body.people.staff', ['period' => '2026-11', 'q' => 'other clerk']))->assertSee('Clerk')->assertDontSee('EXAMPLE, Mary');
        $this->get(route('body.people.staff', ['period' => '2026-11', 'q' => 'P2001']))->assertSee('EXAMPLE, Mary')->assertDontSee('Clerk');
        $this->get(route('body.people.staff', ['period' => '2026-11', 'q' => '100%']))->assertSee('Nobody matches.');

        $this->assertDatabaseHas('audit_logs', ['action' => 'all_staff.viewed']);
        $this->get(route('body.activity'))->assertSee('opened the staff lists of all schools for November 2026');
    }

    public function test_the_same_name_or_number_on_two_lists_is_a_question(): void
    {
        $this->twoMonths();

        // "EXAMPLE, Mary" and "Mary Example" are one name; the numbers differ.
        $this->as('education_secretary')->get(route('body.people.staff', ['period' => '2026-11']))->assertOk()
            ->assertSee('Same name at St Paul.')->assertSee('Same name at St Jerome.')
            ->assertSee('Same number at St Paul, for Bih Other.')
            ->assertSee('a question to ask, not an accusation')->assertSee('two people can share a name')
            ->assertDontSee('Same name and number at');

        $this->get(route('body.people.staff', ['period' => '2026-11', 'mark' => 'number']))->assertSee('Bih Other')->assertDontSee('EXAMPLE, Mary');
        $this->get(route('body.people.staff', ['period' => '2026-11', 'mark' => 'both']))->assertDontSee('Bih Other')->assertDontSee('EXAMPLE, Mary');

        // October had only one list, so nothing is on two.
        $this->get(route('body.people.staff', ['period' => '2026-10', 'mark' => 'any']))->assertDontSee('Mary Example');

        $this->report($this->paul, '2026-11', null, [['a-1001', 'Mary Example']], sequence: 2);
        $this->get(route('body.people.staff', ['period' => '2026-11', 'mark' => 'both']))
            ->assertSee('Same name and number at St Paul.')->assertSee('1 person is on two or more lists');
    }

    public function test_a_deanery_is_not_told_of_a_name_elsewhere(): void
    {
        $this->twoMonths();

        $this->as('education_secretary', $this->deanery)->get(route('body.people.staff', ['period' => '2026-11']))
            ->assertOk()->assertSee('EXAMPLE, Mary')->assertDontSee('St Jerome')->assertDontSee('Same name')->assertDontSee('Joan Fictional');
    }

    public function test_the_staff_file_holds_the_people_shown_and_is_recorded(): void
    {
        $this->twoMonths();

        $book = $this->workbook($this->as('bursary_head')->get(route('body.people.staff.export', ['period' => '2026-11']))->assertOk()->streamedContent());
        $this->assertWorkbookRow($book['Staff'], ['St Jerome', 'Mary Example', 'A1001', 'Teacher', 'Sciences', 'Same name at St Paul.']);
        $this->assertWorkbookRow($book['Lists'], ['St Silent', 'no list sent']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'all_staff.exported']);
    }

    public function test_a_long_list_is_shown_a_page_at_a_time(): void
    {
        $this->report($this->jerome, '2026-11', null, array_map(fn ($n) => [sprintf('N%05d', $n), 'Person Number'.$n], range(1, 120)));

        $this->as('education_secretary')->get(route('body.people.staff', ['period' => '2026-11']))
            ->assertOk()->assertViewHas('list', fn ($list) => $list->count() === 50 && $list->total() === 120);
    }

    // New and gone

    public function test_a_schools_staff_list_says_who_is_new_and_who_is_gone(): void
    {
        $this->twoMonths();

        $this->as('education_secretary')->get(route('body.institutions.staff', ['institution' => $this->jerome, 'period' => '2026-11']))
            ->assertOk()->assertSeeInOrder(['Since October 2026', '1 person is new', '1 person is gone:', 'Peter Sample'])
            ->assertDontSee('No list came for the months between');
        $this->get(route('body.institutions.staff', ['institution' => $this->jerome, 'period' => '2026-11', 'only' => 'new']))
            ->assertSee('Joan Fictional')->assertDontSee('Mary Example');
        $this->get(route('body.institutions.staff', ['institution' => $this->jerome, 'period' => '2026-09']))
            ->assertSee('This is the first staff list it sent');
    }

    public function test_an_older_list_is_used_when_months_between_are_missing(): void
    {
        $this->report($this->jerome, '2026-08', null, [['A1001', 'Mary Example']]);
        $this->report($this->jerome, '2026-11', null, [['A1001', 'Mary Example']]);

        $this->as('education_secretary')->get(route('body.institutions.staff', ['institution' => $this->jerome, 'period' => '2026-11']))
            ->assertSee('Since August 2026')->assertSee('Nobody is new and nobody is gone.')->assertSee('No list came for the months between');
    }

    public function test_people_are_matched_by_number_or_name_and_a_passed_on_number_shows(): void
    {
        $p = fn (?string $number, string $name) => ['number' => $number, 'name' => $name];
        $before = [$p('A1001', 'Mary Example'), $p('A1002', 'Peter Sample'), $p(null, 'Rev. Élie Test'), $p('A1004', 'Ann Old')];

        // A corrected name, a new number for the same name, and titles and accents aside.
        $same = PeopleService::changes([$p('a-1001', 'Mary Example Bih'), $p('B9999', 'Sample Peter'), $p(null, 'Test Elie'), $p('A1004', 'Ann Old')], $before);
        $this->assertSame([[], []], [$same->new, $same->gone]);

        // The number went to somebody else altogether: one gone, one new.
        $passed = PeopleService::changes([$p('A1001', 'Mary Example'), $p('A1002', 'Peter Sample'), $p(null, 'Rev. Élie Test'), $p('A1004', 'Joseph Newman')], $before);
        $this->assertSame([3], $passed->new);
        $this->assertSame('Ann Old', $passed->gone[0]['name']);
    }

    // Visits and calls

    private function note(Institution $school, string $on, string $kind = 'visit', string $body = 'Went through the books.'): InstitutionNote
    {
        return InstitutionNote::create(['body_id' => $school->body_id, 'institution_id' => $school->id, 'user_id' => auth()->id(), 'kind' => $kind, 'noted_on' => $on, 'body' => $body]);
    }

    public function test_the_notes_are_listed_and_the_schools_nobody_reached_this_term_are_counted(): void
    {
        $this->as('education_secretary');
        $this->note($this->jerome, '2026-10-02', body: 'Saw the new laboratory.');
        $this->note($this->paul, '2026-06-01', 'call', 'Rang about the roof.');
        $this->note($this->silent, '2026-11-20', 'note', 'Only a remark.');

        $this->get(route('body.visits.index'))->assertOk()
            ->assertSee('This term, 2 of 3 schools have no visit, call or meeting written here.')
            ->assertSee('1 September to 31 December 2026')
            ->assertSeeInOrder(['Only a remark.', 'Saw the new laboratory.', 'Rang about the roof.']);
        $this->get(route('body.visits.index', ['school' => $this->paul->uuid]))->assertSee('Rang about the roof.')->assertDontSee('Saw the new laboratory.');
        $this->get(route('body.visits.index', ['type' => 'visit']))->assertDontSee('Rang about the roof.');
        $this->get(route('body.visits.index', ['by' => auth()->id()]))->assertSee('Rang about the roof.');
        $this->get(route('body.visits.index', ['by' => 99999]))->assertSee('Nothing was written that matches.');

        // Nobody reached first: never, then June, then the one visited this term.
        $this->get(route('body.visits.index', ['view' => 'schools']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->map(fn ($r) => $r->institution->name)->all() === ['St Silent', 'St Paul', 'St Jerome'])
            ->assertSee('2 Oct 2026')->assertSee('1 Jun 2026')->assertSee('none this term')->assertSee('no number recorded');
    }

    public function test_a_note_is_written_from_the_list_on_a_school_one_may_see(): void
    {
        $note = ['kind' => 'call', 'noted_on' => '2026-12-09', 'body' => 'They will send the list on Monday.'];

        $this->as('education_secretary', $this->deanery)
            ->post(route('body.visits.store'), $note + ['school' => $this->paul->uuid])->assertRedirect(route('body.visits.index'))->assertSessionHasNoErrors();
        $this->assertSame([$this->paul->id, $this->deanery->id, 'call'], [InstitutionNote::sole()->institution_id, InstitutionNote::sole()->body_id, InstitutionNote::sole()->kind]);

        // Another deanery's school is not one of his to write on.
        $this->post(route('body.visits.store'), $note + ['school' => $this->jerome->uuid])->assertSessionHasErrors('school');
        $this->post(route('body.visits.store'), $note)->assertSessionHasErrors('school');
        // A day that has not come, from the list and from the school's own page.
        $tomorrow = ['noted_on' => now()->addDay()->toDateString()] + $note;
        $this->post(route('body.visits.store'), $tomorrow + ['school' => $this->paul->uuid])->assertSessionHasErrors(['noted_on' => 'The date cannot be in the future.']);
        $this->post(route('body.institutions.notes.store', $this->paul), $tomorrow)->assertSessionHasErrors(['noted_on' => 'The date cannot be in the future.']);
        $this->assertSame(1, InstitutionNote::count());

        // An auditor reads and does not write.
        $this->as('auditor')->get(route('body.visits.index'))->assertOk()->assertSee('They will send the list on Monday.')->assertDontSee('Save note');
        $this->post(route('body.visits.store'), $note + ['school' => $this->paul->uuid])->assertForbidden();
    }

    public function test_a_deanery_reads_only_the_notes_on_its_own_schools(): void
    {
        $this->as('education_secretary');
        $this->note($this->jerome, '2026-10-02', body: 'Not for the deanery.');

        $this->as('education_secretary', $this->deanery)->get(route('body.visits.index'))->assertOk()
            ->assertDontSee('Not for the deanery.')->assertDontSee('St Jerome')
            ->assertSee('This term, no visit, call or meeting with this school is written here.');
    }

    public function test_the_term_is_by_whole_months_and_the_quarter_for_health(): void
    {
        $dates = fn (bool $schools, string $day) => Term::current($schools, Carbon::parse($day))->dates();

        $this->assertSame('1 September to 31 December 2026', $dates(true, '2026-12-25'));
        $this->assertSame('1 January to 31 March 2027', $dates(true, '2027-01-04'));
        $this->assertSame('1 April to 31 August 2027', $dates(true, '2027-06-30'));
        $this->assertSame('1 October to 31 December 2026', $dates(false, '2026-12-25'));
        $this->assertSame(['1 January to 31 March 2027', '1 September to 31 December 2026', '1 October to 31 December 2026'], [$dates(true, '2027-03-31'), $dates(true, '2026-10-31'), $dates(false, '2026-10-31')]);
    }

    public function test_the_terms_are_the_ones_the_statistics_forms_go_by(): void
    {
        config(['platform.school_terms' => [[10, 11], [12, 2], [3, 9]]]);
        $dates = fn (string $day) => Term::current(true, Carbon::parse($day))->dates();

        foreach (['2026-10-01', '2026-10-05', '2026-10-31', '2026-11-30'] as $day) {
            $this->assertSame('1 October to 30 November 2026', $dates($day), $day);
        }
        $this->assertSame('1 March to 30 September 2027', $dates('2027-09-06'));
        // One that runs over the new year names both.
        $this->assertSame('1 December 2026 to 28 February 2027', $dates('2027-01-31'));
        $this->assertSame('1 December 2026 to 28 February 2027', $dates('2026-12-06'));
        $this->assertSame('1 October to 31 December 2026', Term::current(false, Carbon::parse('2026-12-31'))->dates(), 'A quarter is not a term.');
        $this->travelTo('2026-11-15 10:00:00');
        $this->as('education_secretary')->get(route('body.visits.index'))->assertOk()->assertSee('1 October to 30 November 2026');
    }

    // Which consoles have them

    public function test_the_health_panel_has_its_own_words_and_no_pupils(): void
    {
        $health = Body::create(['name' => 'Health Services', 'type' => 'Health Services', 'sector' => 'health']);
        $clinic = $this->school('Clinic A', $health, 'health');
        $this->school('Clinic B', $health, 'health');
        $this->report($clinic, '2026-11', null, [['H3001', 'Mary Example', 'Ward', 'Nurse']]);

        $this->as('health_coordinator', $health);
        $this->note($clinic, '2026-10-02');
        $this->get(route('body.people.index'))->assertNotFound();
        $this->get(route('body.people.export'))->assertNotFound();

        config(['platform.page_help' => true]);
        foreach ([['body.people.staff', ['period' => '2026-11']], ['body.people.staff', ['period' => '2026-09']], ['body.visits.index', []], ['body.visits.index', ['view' => 'schools']]] as [$route, $query]) {
            $html = $this->get(route($route, $query))->assertOk()->getContent();
            $text = html_entity_decode(strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#s', ' ', $html)));
            $this->assertDoesNotMatchRegularExpression('/\b(schools?|pupils?|fees|terms?)\b/i', $text, 'A school word on '.$route.' in the health panel');
        }
        $this->assertStringNotContainsStringIgnoringCase('school', json_encode($this->workbook($this->get(route('body.people.staff.export', ['period' => '2026-11']))->assertOk()->streamedContent())));
        $this->get(route('body.dashboard'))->assertOk()->assertSee('All staff')->assertSee('Visits and calls')->assertDontSee('Pupils and staff');
    }

    public function test_a_business_body_has_none_of_them(): void
    {
        $shops = Body::create(['name' => 'Example Shops', 'type' => 'Business', 'sector' => 'business']);
        $this->school('Shop A', $shops, 'business');

        $this->as('body_admin', $shops);
        foreach (['body.people.index', 'body.people.export', 'body.people.staff', 'body.people.staff.export', 'body.visits.index'] as $route) {
            $this->get(route($route))->assertNotFound();
        }
        $this->post(route('body.visits.store'), [])->assertNotFound();
        $this->get(route('body.dashboard'))->assertOk()->assertDontSee('All staff')->assertDontSee('Visits and calls');
    }
}
