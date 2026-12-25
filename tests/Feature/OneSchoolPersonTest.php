<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Body;
use App\Models\BranchMove;
use App\Models\Concerns\BelongsToBody;
use App\Models\DaybookFiling;
use App\Models\DaybookLine;
use App\Models\Finding;
use App\Models\IndicatorDataset;
use App\Models\IndicatorDatasetAssignment;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Models\Role;
use App\Models\User;
use App\Services\BusinessService;
use App\Support\Ai\BodyAssistant;
use App\Support\BodyContext;
use App\Support\ConsoleMenu;
use EdutrustPay\Contract\Money;
use EdutrustPay\Contract\PayloadBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A person held to one school sees that school only, whatever their roles.
 *
 * The choice used to be kept for an institution liaison and quietly thrown away
 * for everybody else: a school's own bursar, given "this school only", saw the
 * money and the staff of every school in the diocese.
 */
class OneSchoolPersonTest extends TestCase
{
    use RefreshDatabase;

    private const PERIOD = '2026-10';

    private Body $diocese;

    private Body $deanery;

    private Institution $mine;

    private Institution $other;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        BodyContext::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->diocese = Body::create(['name' => 'Archdiocese of Bamenda', 'type' => 'archdiocese', 'sector' => 'schools', 'currency' => 'XAF']);
        $this->deanery = Body::create(['name' => 'Njinikom Deanery', 'type' => 'Deanery', 'parent_body_id' => $this->diocese->id])->fresh();
        $this->mine = $this->school('St Jerome', $this->deanery, '1000000');
        $this->other = $this->school('St Bede', $this->diocese, '7000000');
        $this->admin = $this->person('admin', 'body_admin');
    }

    private function school(string $name, Body $body, string $takings): Institution
    {
        $school = Institution::withoutBodyScope()->create(['body_id' => $body->id, 'name' => $name, 'type' => 'school_secondary', 'system' => 'edutrustshsm']);

        $payload = PayloadBuilder::for($school->uuid, self::PERIOD)
            ->status('provisional')->sequence(1)
            ->generatedAt(now()->toIso8601String())->currency('XAF')
            ->enrolment(42, Money::of('4200000.00'), Money::of('2100000.00'), '0.50', '0.40')
            ->staff([['number' => 'STF001', 'name' => 'Example Teacher', 'department' => 'Sciences', 'designation' => 'Teacher']])
            ->build();

        $report = PeriodReport::withoutBodyScope()->create([
            'institution_id' => $school->id, 'body_id' => $body->id, 'period' => self::PERIOD, 'status' => 'provisional', 'sequence' => 1, 'is_current' => true,
            'contract_version' => '1.10', 'currency' => 'XAF', 'capabilities' => ['enrolment', 'staff'], 'payload' => json_encode($payload), 'payload_hash' => md5($name), 'signature' => 'x', 'key_id' => 'k',
            'generated_at' => now(), 'received_at' => now(), 'enrolment' => 42,
        ]);

        $filing = DaybookFiling::withoutGlobalScopes()->create([
            'body_id' => $body->id, 'institution_id' => $school->id, 'period' => self::PERIOD, 'sequence' => 1, 'is_current' => true,
            'currency' => 'XAF', 'money_in' => $takings, 'money_out' => 0, 'line_count' => 1, 'payload_hash' => str_repeat('a', 64), 'generated_at' => now(), 'received_at' => now(),
        ]);
        DaybookLine::withoutGlobalScopes()->create([
            'daybook_filing_id' => $filing->id, 'body_id' => $body->id, 'institution_id' => $school->id,
            'line_date' => self::PERIOD.'-05', 'ref' => 'RCP-001', 'description' => 'Tuition', 'party' => 'Example Parent',
            'heading' => 'Tuition', 'kind' => 'fee', 'direction' => 'in', 'amount' => $takings, 'method' => 'cash', 'source_id' => 'p1',
        ]);
        Finding::withoutGlobalScopes()->create([
            'body_id' => $body->id, 'institution_id' => $school->id, 'period_report_id' => $report->id, 'rule' => 'test.'.$school->id, 'severity' => 'medium',
            'status' => Finding::OPEN, 'title' => 'Something at '.$name, 'explanation' => 'Test', 'period' => self::PERIOD,
            'first_detected_at' => now(), 'last_seen_at' => now(),
        ]);

        return $school->fresh();
    }

    private function person(string $name, string $role, ?Institution $only = null): User
    {
        $user = User::create(['body_id' => $this->diocese->id, 'institution_id' => $only?->id, 'name' => ucfirst($name), 'email' => $name.'@example.test', 'password' => 'password', 'role' => $role]);
        $user->roles()->sync([Role::where('name', $role)->value('id')]);

        return $user;
    }

    private function as(User $user): self
    {
        $this->actingAs($user->fresh());
        BodyContext::flush();

        return $this;
    }

    private function roleId(string $name): int
    {
        return (int) Role::where('name', $name)->value('id');
    }

    public function test_the_choice_of_one_school_is_kept_for_any_role_and_said_on_the_page(): void
    {
        $this->as($this->admin)->get(route('body.manage.users.create'))->assertOk()
            ->assertSee('One school only, or all of them')
            ->assertSee('this person sees that school and nothing of the others, whatever their roles');

        $this->post(route('body.manage.users.store'), [
            'name' => 'Example Bursar', 'email' => 'bursar@example.test', 'body_id' => $this->diocese->id,
            // The school is in a deanery of the diocese the person is added to.
            'role_ids' => [$this->roleId('bursary_head')], 'institution_id' => $this->mine->id,
            'how' => 'password', 'password' => 'a-first-password', 'password_confirmation' => 'a-first-password',
        ])->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($said) => str_contains($said, 'They see St Jerome and nothing else.'));

        $bursar = User::where('email', 'bursar@example.test')->sole();
        $this->assertSame($this->mine->id, $bursar->institution_id);
        $this->assertSame($this->mine->id, AuditLog::where('action', 'user.created')->sole()->new_values['institution_id'], 'The record says so too.');

        $this->get(route('body.manage.users.index'))->assertOk()->assertSee('sees St Jerome only');
        $this->get(route('body.manage.users.edit', $bursar))->assertOk()
            ->assertSee('<option value="'.$this->mine->id.'" selected>', false);

        // Emptied, it is lifted, and the record keeps both.
        $this->put(route('body.manage.users.update', $bursar), ['role_ids' => [$this->roleId('bursary_head')], 'institution_id' => ''])->assertSessionHasNoErrors();
        $this->assertNull($bursar->fresh()->institution_id);
        $changed = AuditLog::where('action', 'user.roles_changed')->sole();
        $this->assertSame($this->mine->id, $changed->old_values['institution_id']);
        $this->assertArrayNotHasKey('institution_id', $changed->new_values);
    }

    public function test_the_school_must_be_in_the_part_the_person_is_added_to(): void
    {
        $this->as($this->admin)->post(route('body.manage.users.store'), [
            'name' => 'Example Bursar', 'email' => 'bursar@example.test', 'body_id' => $this->deanery->id,
            'role_ids' => [$this->roleId('bursary_head')], 'institution_id' => $this->other->id,
            'how' => 'password', 'password' => 'a-first-password', 'password_confirmation' => 'a-first-password',
        ])->assertSessionHasErrors('institution_id');

        $this->assertDatabaseMissing('users', ['email' => 'bursar@example.test']);
    }

    public function test_a_bursar_of_one_school_opens_nothing_of_another(): void
    {
        $this->as($this->person('bursar', 'bursary_head', $this->mine));
        $month = ['period' => self::PERIOD];

        $pages = ['body.institutions.show', 'body.institutions.staff', 'body.institutions.daybook', 'body.institutions.daybook.xlsx', 'body.institutions.staff.xlsx', 'body.institutions.monthly'];

        foreach ($pages as $page) {
            $this->get(route($page, ['institution' => $this->mine] + $month))->assertOk();
            $this->get(route($page, ['institution' => $this->other] + $month))->assertNotFound();
        }

        foreach (['body.institutions.annual', 'body.institutions.budget', 'body.institutions.budget.xlsx'] as $page) {
            $this->get(route($page, ['institution' => $this->other] + $month))->assertNotFound();
        }

        $theirs = Finding::withoutGlobalScopes()->where('institution_id', $this->other->id)->sole();
        $this->get(route('body.findings.show', $theirs))->assertNotFound();
        $this->post(route('body.findings.resolve', $theirs), ['status' => 'accepted', 'note' => 'Seen and agreed'])->assertNotFound();
        $this->post(route('body.institutions.notes.store', $this->other), ['kind' => 'note', 'noted_on' => now()->toDateString(), 'body' => 'x'])->assertNotFound();
        $this->put(route('body.institutions.contact', $this->other), ['contact_name' => 'x'])->assertNotFound();
    }

    public function test_every_list_and_total_of_such_a_person_covers_their_school_alone(): void
    {
        $this->as($this->person('bursar', 'bursary_head', $this->mine));

        $lists = [
            route('body.dashboard'), route('body.institutions.index'), route('body.findings.index'), route('body.capabilities'),
            route('body.consolidation', ['period' => self::PERIOD]), route('body.budgets.compare', ['period' => self::PERIOD]),
            route('body.daybook.compare', ['period' => self::PERIOD]), route('body.compliance.index'), route('body.activity'),
        ];

        foreach ($lists as $address) {
            $this->get($address)->assertOk()->assertDontSee('St Bede')->assertDontSee('7 000 000');
        }

        $this->get(route('body.daybook.compare', ['period' => self::PERIOD]))->assertSee('1 000 000');
        $this->assertStringNotContainsString('St Bede', (string) $this->getJson(route('body.live'))->assertOk()->getContent());
    }

    /** An administrator held to one school could otherwise make a second account that is not. */
    public function test_what_is_for_the_whole_body_is_closed_to_a_person_of_one_school(): void
    {
        $head = $this->person('head', 'body_admin', $this->mine);
        $this->as($head);

        $this->get(route('body.manage.users.index'))->assertForbidden();
        $this->post(route('body.manage.users.store'), ['name' => 'Second', 'email' => 'second@example.test', 'body_id' => $this->diocese->id, 'role_ids' => [$this->roleId('body_admin')]])->assertForbidden();
        $this->put(route('body.manage.users.update', $head), ['role_ids' => [$this->roleId('body_admin')]])->assertForbidden();
        $this->post(route('body.manage.institutions.store'), [])->assertForbidden();
        $this->post(route('body.manage.roles.store'), ['display_name' => 'x'])->assertForbidden();
        $this->post(route('body.compliance.regulations.store'), [])->assertForbidden();
        $this->post(route('body.indicators.store'), [])->assertForbidden();

        // Their own school is still theirs to run.
        $this->get(route('body.manage.institutions.edit', $this->mine))->assertOk();
        $this->get(route('body.manage.institutions.edit', $this->other))->assertNotFound();
        $this->get(route('body.guide'))->assertOk();
    }

    /** The form says what such a person can still decide, and it is so: in a body of schools and in one of health facilities. */
    public function test_the_hint_beside_sees_only_says_what_they_can_still_decide(): void
    {
        $service = Body::create(['name' => 'Health Service', 'type' => 'Health service', 'sector' => 'health', 'currency' => 'XAF']);
        $hospital = Institution::withoutBodyScope()->create(['body_id' => $service->id, 'name' => 'St Blaise Hospital', 'type' => 'health', 'system' => 'posinnova']);
        $second = Institution::withoutBodyScope()->create(['body_id' => $service->id, 'name' => 'St Camillus', 'type' => 'health', 'system' => 'posinnova']);

        foreach ([[$this->diocese, $this->mine, $this->other, 'education_secretary', 'school'], [$service, $hospital, $second, 'health_coordinator', 'health facility']] as $n => [$body, $own, $others, $role, $word]) {
            $admin = $this->person('chief'.$n, 'body_admin');
            $admin->forceFill(['body_id' => $body->id])->saveQuietly();
            $said = 'If their role allows it, they can still answer the questions about that '.$word.', follow up on it, and record that it keeps a rule or is excused from it.';
            $this->as($admin)->get(route('body.manage.users.create'))->assertOk()->assertSee($said);
            $held = $this->person('held'.$n, $role, $own);
            $held->forceFill(['body_id' => $body->id])->saveQuietly();
            $this->get(route('body.manage.users.edit', $held))->assertOk()->assertSee($said);

            $rule = \App\Models\Regulation::withoutBodyScope()->create(['body_id' => $body->id, 'area' => 'other', 'check_type' => \App\Models\Regulation::ATTESTATION, 'title' => 'A board meets each term', 'effective_from' => '2026-09-01']);
            $ask = fn (Institution $of) => Finding::withoutBodyScope()->create(['body_id' => $of->body_id, 'institution_id' => $of->id, 'period' => self::PERIOD, 'rule' => 'not_reporting', 'severity' => 'medium', 'title' => 'Question', 'explanation' => 'Because.', 'figures' => [], 'status' => Finding::OPEN, 'first_detected_at' => now(), 'last_seen_at' => now(), 'occurrences' => 1]);
            [$question, $anothers] = [$ask($own), $ask($others)];

            // Of their own one, yes; of another, never.
            $this->as($held);
            $until = now()->addMonth()->toDateString();
            $this->post(route('body.findings.resolve', $question), ['status' => Finding::EXPLAINED, 'note' => 'The bank was closed.'])->assertSessionHasNoErrors()->assertRedirect();
            $this->assertSame(Finding::EXPLAINED, $question->fresh()->status);
            $this->post(route('body.compliance.attest', [$rule->id, $own]), ['outcome' => 'complies', 'note' => 'Saw the minutes of it', 'valid_until' => $until])->assertSessionHasNoErrors()->assertRedirect();
            $this->post(route('body.compliance.waiver', [$rule->id, $own]), ['reason' => 'Excused for this month', 'expires_on' => $until])->assertSessionHasNoErrors()->assertRedirect();
            $this->post(route('body.findings.resolve', $anothers), ['status' => Finding::EXPLAINED, 'note' => 'The bank was closed.'])->assertNotFound();
            $this->post(route('body.compliance.attest', [$rule->id, $others]), ['outcome' => 'complies', 'note' => 'Saw the minutes of it', 'valid_until' => $until])->assertNotFound();
            $this->post(route('body.compliance.waiver', [$rule->id, $others]), ['reason' => 'Excused for this month', 'expires_on' => $until])->assertNotFound();
        }

        // An owner of shops has no such questions or rules on his pages, and is told of none.
        $owner = Body::create(['name' => 'Maison Test', 'type' => 'Business', 'sector' => 'business']);
        Institution::withoutBodyScope()->create(['body_id' => $owner->id, 'name' => 'Douala', 'type' => 'business', 'system' => 'posinnova']);
        $boss = $this->person('boss', 'body_admin');
        $boss->forceFill(['body_id' => $owner->id])->saveQuietly();
        $this->as($boss)->get(route('body.manage.users.create'))->assertOk()->assertSee('A person who sees only one cannot add branches')->assertDontSee('they can still answer');
    }

    /** Statistics are read by another road than the rest, so they are checked on their own. */
    public function test_statistics_of_other_schools_are_not_shown_or_counted(): void
    {
        $dataset = IndicatorDataset::withoutGlobalScopes()->create(['body_id' => $this->diocese->id, 'code' => 'TEST', 'name_en' => 'Test form', 'name_fr' => 'Test', 'period_type' => 'monthly', 'is_active' => true]);
        IndicatorDatasetAssignment::create(['indicator_dataset_id' => $dataset->id, 'body_id' => $this->diocese->id]);
        $this->assertCount(2, $dataset->assignedInstitutions());

        $this->as($this->person('bursar', 'bursary_head', $this->mine));

        $this->assertSame(['St Jerome'], $dataset->assignedInstitutions()->pluck('name')->all());

        foreach (['body.indicators.show', 'body.indicators.results', 'body.indicators.report', 'body.indicators.analyse'] as $page) {
            $this->get(route($page, ['dataset' => $dataset, 'period' => self::PERIOD, 'view' => 'reporting']))->assertOk()->assertDontSee('St Bede');
        }
    }

    /** The assistant's figures are kept a quarter of an hour, and never handed from one to the other. */
    public function test_the_assistant_never_gives_them_the_brief_of_a_person_who_sees_all(): void
    {
        $all = $this->person('everybody', 'bursary_head');
        $one = $this->person('bursar', 'bursary_head', $this->mine);

        $this->as($all);
        $this->assertStringContainsString('St Bede', json_encode(app(BodyAssistant::class)->brief($all->fresh())));

        $this->as($one);
        $brief = app(BodyAssistant::class)->brief($one->fresh());
        $this->assertStringNotContainsString('St Bede', json_encode($brief));
        $this->assertSame('St Jerome', $brief['body']['person_sees_only']);
    }

    /** A body over schools and health opens in Schools: someone of one hospital would have seen an empty console. */
    public function test_a_person_of_one_hospital_opens_in_the_health_panel(): void
    {
        $this->diocese->update(['sector' => 'both']);
        $hospital = Institution::withoutBodyScope()->create(['body_id' => $this->diocese->id, 'name' => 'St Blaise Hospital', 'type' => 'health', 'system' => 'posinnova']);

        $this->as($this->person('matron', 'health_coordinator', $hospital));

        $this->get(route('body.institutions.index'))->assertOk()->assertSee('St Blaise Hospital')->assertDontSee('St Jerome');
        $this->get(route('body.institutions.show', $hospital))->assertOk();
        $this->get(route('body.institutions.show', $this->mine))->assertNotFound();

        // And the list of people says so in either panel.
        $this->as($this->admin)->get(route('body.manage.users.index'))->assertOk()->assertSee('sees St Blaise Hospital only');
        $matron = User::where('email', 'matron@example.test')->sole();
        $this->get(route('body.manage.users.edit', $matron))->assertOk()->assertSee('<option value="'.$hospital->id.'" selected>', false);
    }

    public function test_a_person_of_one_shop_sees_only_the_goods_it_sends_or_receives(): void
    {
        $owner = Body::create(['name' => 'Maison Test', 'type' => 'Business', 'sector' => 'business']);
        $shops = collect(['Douala', 'Yaounde', 'Garoua'])->mapWithKeys(fn ($n) => [$n => Institution::withoutBodyScope()->create(['body_id' => $owner->id, 'name' => $n, 'type' => 'business', 'system' => 'posinnova'])]);

        foreach ([['Douala', 'Yaounde'], ['Yaounde', 'Garoua']] as [$from, $to]) {
            BranchMove::withoutGlobalScopes()->create([
                'uuid' => (string) \Illuminate\Support\Str::uuid(), 'body_id' => $owner->id, 'kind' => 'ask', 'state' => 'asked',
                'from_institution_id' => $shops[$from]->id, 'to_institution_id' => $shops[$to]->id, 'started_by_institution_id' => $shops[$to]->id,
                'lines' => [['name' => 'Sofa', 'qty' => '1']], 'history' => [], 'at' => now()->toIso8601String(), 'asked_at' => now(),
            ]);
        }

        $manager = User::create(['body_id' => $owner->id, 'institution_id' => $shops['Douala']->id, 'name' => 'Manager', 'email' => 'manager@example.test', 'password' => 'password', 'role' => 'bursary_head']);
        $manager->roles()->sync([$this->roleId('bursary_head')]);
        $this->as($manager);

        $moves = app(BusinessService::class)->moves();
        $this->assertSame([['Douala', 'Yaounde']], $moves->map(fn ($m) => [$m->from->name, $m->to->name])->all());
        $this->get(route('body.business.moves'))->assertOk()->assertSee('Yaounde')->assertDontSee('Garoua');
    }

    /** Every page of their own menu, for a person of one hospital, one school and one shop, in a body over both kinds too. */
    public function test_every_page_of_the_menu_opens_for_a_person_of_one_place(): void
    {
        $service = Body::create(['name' => 'Health Service', 'type' => 'health_service', 'sector' => 'health', 'currency' => 'XAF']);
        $owner = Body::create(['name' => 'Maison Test', 'type' => 'Business', 'sector' => 'business']);
        $both = tap($this->diocese)->update(['sector' => 'both']);
        $place = fn (Body $body, string $name, string $type) => Institution::withoutBodyScope()->create(['body_id' => $body->id, 'name' => $name, 'type' => $type, 'system' => 'posinnova']);

        // A form of the body's own is on the first page of a health console.
        foreach ([$both, $service] as $body) {
            $form = IndicatorDataset::withoutGlobalScopes()->create(['body_id' => $body->id, 'code' => 'RMA', 'sector' => 'health', 'name_en' => 'Monthly activity', 'name_fr' => 'Activite', 'period_type' => 'monthly', 'is_active' => true]);
            IndicatorDatasetAssignment::create(['indicator_dataset_id' => $form->id, 'body_id' => $body->id]);
        }

        $people = [
            [$both, $place($both, 'St Blaise Hospital', 'health'), ['body.health.dashboard', 'body.health.pharmacy']],
            [$service, $place($service, 'St Luke Health Centre', 'health'), ['body.health.dashboard', 'body.health.pharmacy']],
            [$both, $this->mine, ['body.institutions.index', 'body.capabilities']],
            [$owner, $place($owner, 'Douala', 'business'), ['body.business.stock', 'body.business.checks']],
        ];

        foreach ($people as $n => [$body, $only, $expected]) {
            foreach (['institution_liaison', 'bursary_head', 'health_coordinator', 'body_admin'] as $role) {
                $who = User::create(['body_id' => $body->id, 'institution_id' => $only->id, 'name' => 'Person', 'email' => $role.$n.'@example.test', 'password' => 'password', 'role' => $role]);
                $who->roles()->sync([$this->roleId($role)]);
                $this->as($who);

                $urls = collect(ConsoleMenu::groups())->flatMap(fn ($group) => $group['items'])->pluck('url');
                foreach ($expected as $page) {
                    $this->assertContains(route($page), $urls->all(), $role.' at '.$only->name);
                }

                foreach ($urls->push(route('body.institutions.show', $only)) as $url) {
                    $this->assertSame(200, $this->get($url)->getStatusCode(), $role.' at '.$only->name.' opens '.$url);
                }
            }
        }
    }

    /** What the body scope narrows by must be a column the table has: a model added later is caught here. */
    public function test_every_model_of_a_body_can_be_read_by_a_person_of_one_place(): void
    {
        $this->diocese->update(['sector' => 'both']);
        $hospital = Institution::withoutBodyScope()->create(['body_id' => $this->diocese->id, 'name' => 'St Blaise Hospital', 'type' => 'health', 'system' => 'posinnova']);
        $models = collect(glob(app_path('Models/*.php')))->map(fn ($file) => 'App\\Models\\'.basename($file, '.php'))
            ->filter(fn ($class) => in_array(BelongsToBody::class, class_uses_recursive($class), true));
        $this->assertGreaterThan(10, $models->count());

        foreach ([$hospital, $this->mine, null] as $only) {
            $this->as($this->person('reader'.($only?->id ?? 0), 'bursary_head', $only));

            foreach ($models as $class) {
                $model = new $class;
                $column = $model->getInstitutionColumn();
                $this->assertTrue($column === null || Schema::hasColumn($model->getTable(), $column), "{$class} is narrowed by {$column}, which its table does not have.");
                $this->assertIsInt($class::query()->count());
            }
        }
    }
}
