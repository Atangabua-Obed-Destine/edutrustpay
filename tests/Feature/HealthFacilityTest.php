<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyInstitutionSignature as Sig;
use App\Models\Body;
use App\Models\Finding;
use App\Models\IndicatorDataset;
use App\Models\IndicatorDatasetAssignment;
use App\Models\Institution;
use App\Models\InstitutionCredential;
use App\Models\PeriodReport;
use App\Models\Role;
use App\Models\User;
use App\Support\Ai\BodyAssistant;
use App\Support\BodyContext;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Money;
use EdutrustPay\Contract\PayloadBuilder;
use EdutrustPay\Contract\Signer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * A diocesan health director over mission hospitals: a hospital's system sends
 * its patients, pharmacy, insurance claims and cash controls (contract 1.5);
 * the director sees each facility's month, the facilities side by side, and
 * what needs acting on, with no patient named.
 */
class HealthFacilityTest extends TestCase
{
    use RefreshDatabase;

    private Body $body;

    private Institution $hospital;

    private Institution $school;

    private array $keys = [];

    protected function setUp(): void
    {
        parent::setUp();
        BodyContext::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        // Over both a school and a hospital: it works in separate panels.
        $this->body = Body::create(['name' => 'Archdiocese of Bamenda', 'type' => 'archdiocese', 'sector' => 'both']);

        foreach (['hospital' => ['St Blaise Hospital', 'health', 'posinnova'], 'school' => ['St Jerome', 'school_secondary', 'edutrustshsm']] as $key => [$name, $type, $system]) {
            $this->{$key} = Institution::withoutBodyScope()->create(['body_id' => $this->body->id, 'name' => $name, 'type' => $type, 'system' => $system]);
            $this->keys[$key] = InstitutionCredential::issue($this->{$key}, 'Test');
        }
    }

    private function hospitalReport(): array
    {
        $m = fn (string $v) => Money::of($v);

        return PayloadBuilder::for($this->hospital->uuid, '2026-10')
            ->status('provisional')->sequence(1)->generatedAt(now()->toIso8601String())->currency('XAF')
            ->ledger(
                ['70' => $m('18000000.00')],
                ['60' => $m('15000000.00')],
                $m('3000000.00'),
                ['opening' => $m('1000000.00'), 'movement' => $m('3000000.00'), 'closing' => $m('4000000.00')],
                ['total_debits' => $m('40000000.00'), 'total_credits' => $m('40000000.00'), 'journal_entry_count' => 900, 'unposted_count' => 0]
            )
            ->healthActivity(
                [
                    'outpatients_new' => 1260, 'outpatients_returning' => 1745, 'consultations' => 3005,
                    'admissions' => 312, 'discharges' => 298, 'deaths' => 9, 'maternal_deaths' => 1,
                    'beds' => 80, 'bed_days' => 1736,
                    'deliveries_normal' => 60, 'deliveries_caesarean' => 35,
                    'referrals_out' => 17, 'emergencies' => 141, 'lab_tests' => 4120, 'imaging' => 386,
                ],
                [
                    ['code' => 'B54', 'name' => 'Malaria, unspecified', 'cases' => 642],
                    ['code' => 'O14', 'name' => 'Pre-eclampsia', 'cases' => 3],
                ],
                [['disease' => 'Measles', 'cases' => 2]]
            )
            ->pharmacy($m('10000000.00'), $m('400000.00'), $m('800000.00'), $m('50000.00'), ['Oxytocin 10 IU injection'])
            ->insurance([
                ['name' => 'BEPHA', 'billed' => $m('2000000.00'), 'submitted' => $m('1900000.00'), 'paid' => $m('1200000.00'), 'refused' => $m('85000.00'), 'outstanding' => $m('2000000.00'),
                    'ageing' => ['0_30' => $m('900000.00'), '31_60' => $m('300000.00'), '61_90' => $m('100000.00'), '90_plus' => $m('700000.00')]],
            ])
            ->healthControls([
                'cash_shortfalls' => ['count' => 2, 'value' => $m('37500.00')],
                'voided_receipts' => ['count' => 14, 'value' => $m('450000.00')],
                'discounts' => ['count' => 41, 'value' => $m('265000.00')],
                'unpaid_emergencies' => ['count' => 6, 'value' => $m('214000.00')],
                'after_hours_files' => 23,
            ])
            ->build();
    }

    private function push(string $who, array $payload): void
    {
        $json = Canonical::encode($payload);
        // The signature is checked against the real clock, which a test that
        // travels in time does not move.
        $timestamp = gmdate('Y-m-d\TH:i:s\Z');

        $this->call('POST', '/api/v1/reports', [], [], [], [
            'HTTP_'.str_replace('-', '_', strtoupper(Sig::KEY_HEADER)) => $this->keys[$who]['credential']->key_id,
            'HTTP_'.str_replace('-', '_', strtoupper(Sig::TIMESTAMP_HEADER)) => $timestamp,
            'HTTP_'.str_replace('-', '_', strtoupper(Sig::SIGNATURE_HEADER)) => Signer::signRaw($json, $timestamp, $this->keys[$who]['secret']),
            'CONTENT_TYPE' => 'application/json',
        ], $json)->assertStatus(202);
    }

    /** An institution's system is nobody signed in to the console. */
    private function signOut(): void
    {
        $this->app['auth']->forgetGuards();
        BodyContext::flush();
    }

    private function asDirector(string $panel = 'health'): self
    {
        $user = User::firstOrCreate(['email' => 'hd@example.test'], ['body_id' => $this->body->id, 'name' => 'Health Director', 'password' => 'password', 'role' => 'education_secretary']);
        $user->roles()->sync([Role::where('name', 'education_secretary')->value('id')]);

        $this->actingAs($user);
        BodyContext::flush();
        if ($this->body->fresh()->sector === 'both') {
            $this->post(route('body.panel', $panel))->assertRedirect(route('body.dashboard'));
        }

        return $this;
    }

    public function test_a_hospital_sends_its_days_and_the_director_reads_them_day_by_day(): void
    {
        // A key issued after the clock moves, so it is in force on the day the test is set.
        $this->travelTo('2026-12-05 09:00');
        $this->keys['hospital'] = InstitutionCredential::issue($this->hospital, 'Days');
        $this->asDirector()->get(route('body.health.days'))->assertOk()
            ->assertSee('No facility sends its days yet')->assertSee('Last 7 days');

        $m = fn (string $v) => Money::of($v);
        $day = fn (string $date, int $opd, array $cases = [], array $out = []) => [
            'date' => $date, 'money_in' => $m('500000.00'), 'money_out' => $m('120000.00'),
            'outpatients' => $opd, 'admissions' => 10, 'deliveries' => 3, 'deaths' => 0, 'maternal_deaths' => 0, 'emergencies' => 4, 'referrals_out' => 1,
            'notifiable' => $cases, 'out_of_stock' => $out,
        ];
        $report = fn (int $sequence, array $days) => PayloadBuilder::for($this->hospital->uuid, '2026-12')
            ->status('provisional')->sequence($sequence)->generatedAt(now()->toIso8601String())->currency('XAF')
            ->daily(['money', 'patients', 'stock'], $days)->build();

        $this->signOut();
        $this->push('hospital', $report(1, [
            $day('2026-12-01', 90),
            $day('2026-12-02', 100, [['disease' => 'Cholera', 'cases' => 3]]),
            $day('2026-12-03', 80, [], ['Oxytocin 10 IU injection']),
            $day('2026-12-04', 70, [], ['Oxytocin 10 IU injection']),
        ]));

        $page = $this->asDirector()->get(route('body.health.days', ['range' => 'last_7']))->assertOk()
            ->assertSee('1 of 1 facility sends its days')->assertSee('4 of 7 days')
            ->assertSee('Cholera')->assertSee('St Blaise Hospital (3)')
            ->assertSee('Oxytocin 10 IU injection · out since Thu 3 Dec')
            ->assertSee('Money in and out, each day');
        $this->assertStringContainsString('340', $page->getContent(), '90 + 100 + 80 + 70 outpatient visits.');

        // The same days in the hospital's own system, a click away.
        $this->hospital->update(['endpoint' => 'https://pos.innovakickstarter.com/oversight/15']);
        $this->get(route('body.health.days', ['range' => 'last_7']))->assertOk()
            ->assertSee('In its own system')->assertSee('Patients, day by day ↗', false)
            ->assertSee('https://pos.innovakickstarter.com/oversight/15/activity?start_date=2026-11-28&amp;end_date=2026-12-04', false)
            ->assertSee('https://pos.innovakickstarter.com/oversight/15/stock?date=2026-12-04', false);

        // The overview: yesterday in a line, and the cholera before the month has closed.
        $this->get(route('body.dashboard'))->assertOk()
            ->assertSee('Yesterday')->assertSee('70 outpatient visits · 10 admissions · 3 deliveries · no death')
            ->assertSee('Cholera in the last 7 days: 3 cases at St Blaise Hospital, last on Wed 2 Dec')->assertSee(route('body.health.days'));

        // The next morning the month comes again with a day more, the 2nd corrected and the
        // oxytocin back on the shelf: the latest report's days count.
        $this->travelTo('2026-12-06 07:00');
        $this->keys['hospital'] = InstitutionCredential::issue($this->hospital, 'Days again');
        $this->signOut();
        $this->push('hospital', $report(2, [
            $day('2026-12-01', 90), $day('2026-12-02', 110), $day('2026-12-03', 80, [], ['Oxytocin 10 IU injection']), $day('2026-12-04', 70, [], ['Oxytocin 10 IU injection']), $day('2026-12-05', 60),
        ]));
        $this->asDirector()->get(route('body.health.days', ['range' => 'custom', 'from' => '2026-12-01', 'to' => '2026-12-05']))->assertOk()
            ->assertSee('410')->assertSee('No notifiable disease reported in these days.')
            ->assertSee('Out during these days, back since: Oxytocin 10 IU injection', false);

        // The same days by week and by month: nothing is sent weekly, the weeks are added up from the days.
        $this->get(route('body.health.days', ['range' => 'custom', 'from' => '2026-11-23', 'to' => '2026-12-05', 'by' => 'week']))->assertOk()
            ->assertSee('Each week')->assertSee('Week of 30 Nov')->assertSeeInOrder(['Week of 30 Nov', '5 of 6', '1 of 1', '410'], false)
            ->assertSeeInOrder(['Week of 23 Nov', '0 of 7', '0 of 1', '—'], false);
        $this->get(route('body.health.days', ['range' => 'custom', 'from' => '2026-11-01', 'to' => '2026-12-05', 'by' => 'month']))->assertOk()
            ->assertSee('Each month')->assertSeeInOrder(['Dec 2026', '5 of 5', '1 of 1', '410'], false);

        // Someone who may not see the books sees the patients, not the money.
        $role = Role::create(['name' => 'health_officer', 'display_name' => 'Health officer', 'body_id' => $this->body->id]);
        $role->permissions()->sync(\App\Models\Permission::whereIn('name', ['body.view', 'institution.view'])->pluck('id'));
        $officer = User::create(['body_id' => $this->body->id, 'name' => 'Officer', 'email' => 'officer@example.test', 'password' => 'password', 'role' => 'health_officer']);
        $officer->roles()->sync([$role->id]);
        $this->actingAs($officer);
        BodyContext::flush();
        $this->post(route('body.panel', 'health'));
        $this->get(route('body.health.days'))->assertOk()->assertSee('Outpatient visits')->assertDontSee('Money in and out, each day');
    }

    public function test_a_closed_month_sent_again_only_to_add_its_days_raises_nothing(): void
    {
        $closed = $this->hospitalReport();
        $closed['status'] = 'final';
        $this->push('hospital', $closed);
        $before = Finding::withoutBodyScope()->where('institution_id', $this->hospital->id)->orderBy('id')->get(['id', 'rule', 'status'])->toArray();

        // The same month again, its figures untouched, now carrying its 31 days.
        $withDays = $closed;
        $withDays['sequence'] = 2;
        $withDays['contract_version'] = '1.10';
        $withDays['capabilities'][] = 'daily';
        $withDays['operational']['daily'] = ['days' => array_map(fn (int $d) => [
            'admissions' => 10, 'date' => sprintf('2026-10-%02d', $d), 'deaths' => 0, 'deliveries' => 3, 'emergencies' => 4,
            'maternal_deaths' => 0, 'notifiable' => [], 'outpatients' => 97, 'referrals_out' => 0,
        ], range(1, 31)), 'parts' => ['patients']];
        $this->push('hospital', $withDays);

        $current = PeriodReport::withoutBodyScope()->where('period', '2026-10')->where('is_current', true)->sole();
        $this->assertSame(2, $current->sequence, 'The days are on the report that counts.');
        $this->assertSame($before, Finding::withoutBodyScope()->where('institution_id', $this->hospital->id)->orderBy('id')->get(['id', 'rule', 'status'])->toArray(), 'No finding raised, none repeated, none closed.');
        $this->assertSame(0, Finding::withoutBodyScope()->where('rule', 'final_restated')->count());

        $this->asDirector()->get(route('body.health.days', ['range' => 'custom', 'from' => '2026-10-01', 'to' => '2026-10-31', 'by' => 'week']))->assertOk()
            ->assertSee('1 of 1 facility sends its days')->assertSee('3 007', false);
    }

    public function test_a_hospital_report_is_accepted_with_its_four_parts(): void
    {
        $this->push('hospital', $this->hospitalReport());

        $report = PeriodReport::withoutBodyScope()->sole();

        foreach (['health_activity', 'pharmacy', 'insurance', 'health_controls'] as $part) {
            $this->assertTrue($report->declares($part), $part);
        }
    }

    public function test_the_hospital_month_shows_patients_pharmacy_insurers_and_controls_and_no_school_parts(): void
    {
        $this->push('hospital', $this->hospitalReport());

        $this->asDirector()
            ->get(route('body.institutions.monthly', ['institution' => $this->hospital, 'period' => '2026-10']))
            ->assertOk()
            ->assertSee('Patients in October 2026')
            ->assertSeeInOrder(['Outpatient visits', '3 005', '1 260 new, 1 745 returning'], false)
            // 1 736 bed-days over 80 beds in a 31-day month.
            ->assertSeeInOrder(['Beds used', '70%'], false)
            ->assertSee('One maternal death')
            ->assertSee('37% by caesarean')
            ->assertSeeInOrder(['B54', 'Malaria, unspecified', '642', 'O14', 'Pre-eclampsia', 'fewer than 5'], false)
            ->assertSeeInOrder(['Notifiable diseases', 'Measles', '2 cases'], false)
            ->assertSeeInOrder(['Stock value at month end', '10 000 000', 'Oxytocin 10 IU injection'], false)
            ->assertSeeInOrder(['BEPHA', '2 000 000', '1 200 000', '85 000', '2 000 000', '700 000'], false)
            ->assertSeeInOrder(['Cash counts that came up short', '37 500', '2 times'], false)
            ->assertDontSee('Students per class')
            ->assertDontSee('Fees for the year')
            ->assertDontSee('Students and fees collected');
    }

    public function test_what_needs_acting_on_is_raised_and_nothing_more(): void
    {
        $this->push('hospital', $this->hospitalReport());

        $raised = Finding::withoutBodyScope()->where('institution_id', $this->hospital->id)->pluck('severity', 'rule')->all();

        $this->assertSame('critical', $raised['notifiable_disease'] ?? null);
        $this->assertSame('critical', $raised['maternal_death'] ?? null);
        $this->assertSame('high', $raised['cash_shortfall'] ?? null);
        $this->assertSame('high', $raised['essential_stockout'] ?? null);
        // 400 000 of 10 000 000 is 4%, over the 2% line.
        $this->assertArrayHasKey('expired_stock', $raised);
        // 700 000 of 2 000 000 owed is 35% over 90 days.
        $this->assertArrayHasKey('insurer_arrears', $raised);
        // 450 000 voided against 18 000 000 income is 2.5%.
        $this->assertArrayHasKey('voided_receipts', $raised);
        // 35 of 95 deliveries.
        $this->assertArrayHasKey('caesarean_rate', $raised);
        // No earlier month to compare after-hours files with.
        $this->assertArrayNotHasKey('after_hours_files', $raised);
    }

    /** What was answered about measles says nothing of cholera, however few the cases. The same holds for drugs. */
    public function test_another_disease_or_drug_after_the_answer_is_asked_about(): void
    {
        $this->push('hospital', $report = $this->hospitalReport());
        $question = fn (string $rule) => Finding::withoutBodyScope()->where('institution_id', $this->hospital->id)->where('rule', $rule)->sole();
        $director = User::create(['name' => 'Sr Mary', 'email' => 'mary@example.test', 'password' => 'password', 'role' => 'health_coordinator', 'body_id' => $this->hospital->body_id]);
        $answer = fn (string $rule) => $question($rule)->resolve(Finding::EXPLAINED, $director, 'The district was told.');
        $this->assertSame('Measles', $question('notifiable_disease')->figureLines()['Which']);
        $answer('notifiable_disease');
        $answer('essential_stockout');

        // Asked before the names were kept: the update gives an open one its names, with the words as they were.
        foreach (['notifiable_disease' => 'diseases', 'essential_stockout' => 'drugs'] as $rule => $names) {
            $was = $question($rule);
            $was->forceFill(['status' => Finding::OPEN, 'figures' => collect($was->figures)->except($names)->all()])->saveQuietly();
        }
        $words = $question('notifiable_disease')->explanation;
        $this->assertSame(2, app(\App\Services\FindingEngine::class)->tellAgain());
        $this->assertSame([$words, ['Measles']], [$question('notifiable_disease')->explanation, $question('notifiable_disease')->figures['diseases']]);
        $answer('notifiable_disease');
        $answer('essential_stockout');

        // As many cases, and as many drugs, of something else.
        $report['operational']['health_activity']['notifiable'] = [['disease' => 'Cholera', 'cases' => 2]];
        $report['operational']['pharmacy']['out_of_stock'] = ['Amoxicillin 500 mg'];
        $this->push('hospital', ['sequence' => 2] + $report);
        $this->assertSame([true, 'Notifiable disease: Cholera'], [$question('notifiable_disease')->isOpen(), $question('notifiable_disease')->title]);
        $this->assertTrue($question('essential_stockout')->isOpen());
        $answer('notifiable_disease');
        $answer('essential_stockout');

        // One asked about before is not news, whatever comes after it.
        $report['operational']['health_activity']['notifiable'] = [['disease' => 'measles', 'cases' => 1], ['disease' => 'Cholera', 'cases' => 1]];
        $this->push('hospital', ['sequence' => 3] + $report);
        $this->assertFalse($question('notifiable_disease')->isOpen());
        $this->assertFalse($question('essential_stockout')->isOpen());
    }

    public function test_a_maternal_death_is_told_as_one_and_two_as_two(): void
    {
        $this->push('hospital', $report = $this->hospitalReport());

        $question = fn () => Finding::withoutBodyScope()->where('institution_id', $this->hospital->id)->where('rule', 'maternal_death')->sole();
        $one = $this->hospital->name.' reported 1 maternal death in October 2026, among 95 deliveries. It calls for a maternal death review: ask for it, and for what the facility found.';
        $this->assertSame($one, $question()->explanation);

        // One still open in the older words is told again at the update, and only its words change.
        $question()->forceFill(['explanation' => 'reported 1 maternal death(s)'])->saveQuietly();
        app(\App\Services\FindingEngine::class)->tellAgain();
        $this->assertSame($one, $question()->explanation);

        $report['operational']['health_activity']['maternal_deaths'] = 2;
        [$report['sequence'], $report['generated_at']] = [2, now()->addHour()->toIso8601String()];
        $question()->delete();
        $this->push('hospital', $report);
        $this->assertSame($this->hospital->name.' reported 2 maternal deaths in October 2026, among 95 deliveries. Each one calls for a maternal death review: ask for it, and for what the facility found.', $question()->explanation);
    }

    public function test_the_overview_sets_the_facilities_side_by_side_and_leaves_schools_alone(): void
    {
        $this->push('hospital', $this->hospitalReport());
        $this->push('school', PayloadBuilder::for($this->school->uuid, '2026-10')
            ->status('provisional')->sequence(1)->generatedAt(now()->toIso8601String())->currency('XAF')
            ->enrolment(40, Money::of('400000.00'), Money::of('300000.00'), '0.75', '0.50')
            ->build());

        $this->asDirector()
            ->get(route('body.dashboard', ['period' => '2026-10']))
            ->assertOk()
            ->assertSee('Health facilities in October 2026')
            ->assertSeeInOrder(['St Blaise Hospital', 'Measles', '3 005', '312', '70%', '9', '1 maternal', '95', '37% caesarean', '1', '2 000 000', '700 000 over 90 days', '37 500'], false)
            // Its own overview: who reported, the service's figures, alerts, medicines.
            ->assertSeeInOrder(['Reported for October 2026', '1', 'of 1', 'Disease alerts', 'Measles'], false)
            ->assertSeeInOrder(['Key figures', 'Outpatient visits', '3 005', 'Maternal deaths', '1'], false)
            ->assertSeeInOrder(['Disease alerts', 'Measles', 'St Blaise Hospital'], false)
            ->assertSeeInOrder(['Insurers owe', 'Cash short'], false)
            // The Health panel has no school in it, and no fees.
            ->assertDontSee('St Jerome')
            ->assertDontSee('Fees for the school year');

        // The Schools panel has the school and its fees, and no hospital.
        $this->asDirector('schools')
            ->get(route('body.dashboard', ['period' => '2026-10']))
            ->assertOk()
            ->assertSee('Fees for the school year, as at the end of October 2026')
            ->assertSee('St Jerome')
            ->assertDontSee('St Blaise Hospital')
            ->assertDontSee('Health facilities in October 2026');
        $this->get(route('body.institutions.monthly', ['institution' => $this->hospital, 'period' => '2026-10']))->assertNotFound();

        // No health part, rule or section for a school.
        $this->assertSame(0, Finding::withoutBodyScope()->where('institution_id', $this->school->id)->whereIn('rule', ['notifiable_disease', 'cash_shortfall'])->count());
        $this->get(route('body.institutions.monthly', ['institution' => $this->school, 'period' => '2026-10']))
            ->assertOk()->assertDontSee('Patients in October 2026')->assertSee('Students and fees collected');
    }

    public function test_a_body_of_health_facilities_only_is_worded_for_them(): void
    {
        $this->school->forceFill(['is_active' => false])->saveQuietly();
        $this->school->delete();
        $this->push('hospital', $this->hospitalReport());

        $this->asDirector()
            ->get(route('body.dashboard', ['period' => '2026-10']))
            ->assertOk()
            ->assertSee('health facilit')
            ->assertDontSee('Fees for the school year')
            ->assertDontSee('Fees collected so far');
    }

    public function test_a_health_director_never_reads_school_on_any_of_their_pages(): void
    {
        $this->school->delete();
        $this->body->update(['sector' => 'health']);
        $this->push('hospital', $this->hospitalReport());
        $this->asDirector();

        $pages = [
            route('body.dashboard', ['period' => '2026-10']),
            route('body.health.dashboard', ['period' => '2026-10']),
            route('body.consolidation', ['period' => '2026-10']),
            route('body.institutions.index'),
            route('body.institutions.show', ['institution' => $this->hospital, 'period' => '2026-10']),
            route('body.institutions.monthly', ['institution' => $this->hospital, 'period' => '2026-10']),
            route('body.institutions.annual', ['institution' => $this->hospital, 'period' => '2026-10']),
            route('body.findings.index'),
            route('body.capabilities'),
            route('body.compliance.index'),
            route('body.daybook.compare', ['period' => '2026-10']),
            route('body.budgets.compare', ['period' => '2026-10']),
            route('body.guide'),
            route('body.activity'),
            route('body.institutions.staff', ['institution' => $this->hospital, 'period' => '2026-10']),
            route('body.institutions.daybook', ['institution' => $this->hospital, 'period' => '2026-10']),
            route('body.institutions.budget', ['institution' => $this->hospital, 'period' => '2026-10']),
        ];

        foreach ($pages as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            // Visible text only: scripts, styles and HTML comments are not read.
            $text = strip_tags(preg_replace('#<(script|style)\b.*?</\1>|<!--.*?-->#si', '', $html));

            preg_match_all('/[^.\n]{0,60}\bschools?\b[^.\n]{0,60}/i', $text, $found);
            $this->assertSame([], array_values(array_unique(array_map('trim', $found[0]))), 'School wording on '.$url);
        }
    }

    private function asRole(string $role): self
    {
        $user = User::firstOrCreate(['email' => $role.'@example.test'], ['body_id' => $this->body->id, 'name' => ucfirst($role), 'password' => 'password', 'role' => $role]);
        $user->roles()->sync([Role::where('name', $role)->value('id')]);
        $this->actingAs($user);
        BodyContext::flush();

        return $this;
    }

    public function test_a_health_coordinator_runs_the_health_console_without_the_money(): void
    {
        $this->school->delete();
        $this->body->update(['sector' => 'health']);
        $this->push('hospital', $this->hospitalReport());
        $this->asRole('health_coordinator');

        $overview = $this->get(route('body.dashboard', ['period' => '2026-10']))->assertOk()
            ->assertSee('Reported for October 2026')->assertSee('Disease alerts')->assertSee('Oxytocin 10 IU injection')
            ->assertSee('Statistics (RMA, CHS)')->assertSee('Pharmacy and stock')
            ->assertDontSee('Insurers owe')->assertDontSee('Cash short')->assertDontSee('Finances')
            ->assertDontSee('Income less spending');
        $this->assertStringNotContainsString('Signed in as Education Secretary', $overview->getContent());

        $this->get(route('body.institutions.monthly', ['institution' => $this->hospital, 'period' => '2026-10']))->assertOk()
            ->assertSee('Patients in October 2026')->assertSee('Essential drugs out of stock')
            ->assertDontSee('Money in and out')->assertDontSee('Insurance claims')->assertDontSee('Cash and billing controls')->assertDontSee('Stock value at month end');

        foreach (['body.consolidation', 'body.daybook.compare', 'body.budgets.compare'] as $page) {
            $this->get(route($page, ['period' => '2026-10']))->assertForbidden();
        }

        $this->get(route('body.health.diseases', ['period' => '2026-10']))->assertOk()
            ->assertSeeInOrder(['Measles', '2'], false)->assertSee('Facilities counted');
        $this->get(route('body.health.pharmacy', ['period' => '2026-10']))->assertOk()
            ->assertSee('Oxytocin 10 IU injection')->assertDontSee('Stock value')
            // The month button: a month either side, and the calendar under it.
            ->assertSee('Month before: September 2026')->assertSee('Same month a year before')
            ->assertSee(route('body.health.pharmacy', ['period' => '2025-10']), false);
        $this->get(route('body.health.diseases', ['range' => 'custom', 'from' => '2026-10', 'to' => '2026-10']))->assertOk()
            ->assertSee('October 2026')->assertSee('Last 3 months');

        // The facility's own page: its patients, births, deaths, diseases and medicines, and a year of them.
        $this->get(route('body.institutions.show', ['institution' => $this->hospital, 'period' => '2026-10']))->assertOk()
            ->assertSeeInOrder(['Patients and activity', 'Statistics (RMA, CHS)'], false)
            ->assertSeeInOrder(['Outpatient visits', '3 005', 'Deliveries', '95', '37% caesarean', 'Deaths', '9', '1 maternal death', 'Diseases and medicines', 'Measles (2)', 'Out of stock: Oxytocin 10 IU injection'], false)
            ->assertSee('Twelve months')
            ->assertDontSee('Income less spending')->assertDontSee('Owed by insurers')->assertDontSee('Budget sheet')->assertDontSee('By account class');
        $this->get(route('body.institutions.annual', $this->hospital))->assertForbidden();

        // Its own guide: its round and pages, no money.
        $this->get(route('body.guide'))->assertOk()
            ->assertSee('Has every facility reported?')->assertSee('Any disease to report?')->assertSee('the RMA is due in DHIS2 by the 5th')
            ->assertDontSee('How is the money?')->assertDontSee('Budgets compared');
        $this->get(route('body.institutions.index'))->assertOk()->assertSee('Health facility')->assertDontSee('Accounting system');
    }

    public function test_the_directors_dashboard_shows_the_service_in_charts_that_lead_on(): void
    {
        $this->school->delete();
        $this->body->update(['sector' => 'health']);
        $this->push('hospital', $this->hospitalReport());
        $this->asRole('health_coordinator');

        $this->get(route('body.dashboard', ['period' => '2026-10']))->assertOk()
            ->assertSee(route('body.health.dashboard', ['period' => '2026-10']), false);

        $page = $this->get(route('body.health.dashboard', ['period' => '2026-10']))->assertOk()
            ->assertSee('The service at a glance, October 2026')
            ->assertSeeInOrder(['The month at a glance', 'Reported for October 2026', 'Outpatient visits', '3 005', 'Deliveries', '95'], false)
            ->assertSeeInOrder(['Who reported, month by month', 'St Blaise Hospital'], false)
            ->assertSeeInOrder(['The service over twelve months', 'The facilities side by side', 'Most common diagnoses', 'Malaria, unspecified', '642'], false)
            // Seen fewer than 5 times: a place, never a number.
            ->assertSeeInOrder(['Pre-eclampsia', 'fewer than 5'], false)
            ->assertSeeInOrder(['Notifiable diseases', 'Measles'], false)
            ->assertSeeInOrder(['Essential drugs out of stock, month by month', 'St Blaise Hospital'], false)
            // It leads on: a month to that month, a facility to its month.
            ->assertSee(route('body.health.dashboard', ['period' => '2026-09']), false)
            ->assertSee(route('body.institutions.monthly', ['institution' => $this->hospital, 'period' => '2026-10']), false)
            ->assertSee('etp-zone-link', false)
            // Made to present: six slides and the button.
            ->assertSee('data-etp-present', false)
            // No money for a role not given it.
            ->assertDontSee('Stock value')->assertDontSee('Insurers owe')->assertDontSee('Income less spending');
        $this->assertSame(6, substr_count($page->getContent(), 'data-slide data-slide-title='));
        // A month nobody reported is grey, never a zero: September did not arrive.
        $this->assertStringContainsString('St Blaise Hospital · Sep 26: not sent', $page->getContent());

        // The menu has it.
        $page->assertSee('Dashboard');

        // A schools console has no such page.
        $this->body->update(['sector' => 'schools']);
        BodyContext::flush();
        $this->get(route('body.health.dashboard'))->assertNotFound();
    }

    public function test_the_money_appears_for_a_role_given_it(): void
    {
        $this->school->delete();
        $this->body->update(['sector' => 'health']);
        $this->push('hospital', $this->hospitalReport());
        $this->asRole('auditor');

        $this->get(route('body.dashboard', ['period' => '2026-10']))->assertOk()->assertSee('Insurers owe')->assertSee('Finances');
        $this->get(route('body.health.pharmacy', ['period' => '2026-10']))->assertOk()->assertSeeInOrder(['Stock value', '10 000 000'], false);
        $this->get(route('body.institutions.monthly', ['institution' => $this->hospital, 'period' => '2026-10']))->assertOk()->assertSee('Insurance claims');
        $this->get(route('body.consolidation', ['period' => '2026-10']))->assertOk();
        $this->get(route('body.institutions.show', ['institution' => $this->hospital, 'period' => '2026-10']))->assertOk()
            ->assertSee('Owed by insurers')->assertSee('The year so far');
        $this->get(route('body.guide'))->assertOk()->assertSee('How is the money?');
    }

    public function test_health_pages_are_not_part_of_a_schools_console(): void
    {
        $this->hospital->delete();
        $this->body->update(['sector' => 'schools']);
        $this->asRole('education_secretary');

        $this->get(route('body.health.diseases'))->assertNotFound();
        $this->get(route('body.dashboard'))->assertOk()->assertDontSee('Disease alerts')->assertDontSee('Pharmacy and stock');
    }

    /** A tile by its name, as text: what stands between it and the next one. */
    private function tile(string $page, string $label): string
    {
        $html = $this->get($page)->assertOk()->getContent();
        $this->assertNotFalse($at = strpos($html, '>'.$label.'</p>'), $label.' is on '.$page);
        $end = min(array_filter([strpos($html, 'class="group flex min-w-0', $at), strpos($html, '</section>', $at)]));
        $tile = substr($html, $at + 1, strrpos(substr($html, 0, $end + 1), '<') - $at - 1);

        return trim(preg_replace('~\s+~', ' ', strip_tags(preg_replace('~<svg.*?</svg>~s', '', $tile))));
    }

    public function test_a_month_nobody_sent_never_looks_free_of_disease_or_of_shortages(): void
    {
        $this->push('hospital', $this->hospitalReport());
        $this->asDirector();

        foreach (['body.dashboard', 'body.health.dashboard'] as $page) {
            $november = route($page, ['period' => '2026-11']);
            $this->assertSame('Disease alerts — from 0 of 1 facility', $this->tile($november, 'Disease alerts'));
            $this->assertSame('Essential drugs out — from 0 of 1 facility', $this->tile($november, 'Essential drugs out'));
        }

        $this->get(route('body.dashboard', ['period' => '2026-11']))->assertOk()
            ->assertDontSee('No notifiable disease reported')->assertDontSee('Nothing out of stock')->assertDontSee('No essential drug reported out of stock')
            ->assertSee('No facility has reported November 2026, so it is not known whether there was a notifiable disease.')
            ->assertSee('No facility has sent its pharmacy figures for November 2026, so it is not known whether a drug ran out.');

        // Months in which nobody sent anything at all.
        $this->get(route('body.health.dashboard', ['period' => '2025-06']))->assertOk()->assertDontSee('No notifiable disease reported')
            ->assertSee('No facility has reported in these twelve months');
        $this->get(route('body.health.diseases', ['range' => 'custom', 'from' => '2025-01', 'to' => '2025-03']))->assertOk()
            ->assertDontSee('No notifiable disease reported')->assertSee('No facility has reported in these months');

        // The assistant is told that it was not sent, not that there was none.
        $this->travelTo('2026-12-10 09:00');
        $brief = app(\App\Support\Ai\BodyAssistant::class)->brief(auth()->user())['health_2026-11'];
        $this->assertSame([null, '0 of 1', null], [$brief['disease_alerts'], $brief['pharmacy_reported'], $brief['medicines_out_of_stock']]);
    }

    /** A statistics form given to every facility of the body. */
    private function form(string $code, string $en, string $fr, array $more = []): IndicatorDataset
    {
        $form = IndicatorDataset::withoutGlobalScopes()->create($more + ['body_id' => $this->body->id, 'code' => $code, 'sector' => 'health', 'name_en' => $en, 'name_fr' => $fr, 'period_type' => 'monthly', 'due_day' => 5, 'is_active' => true]);
        IndicatorDatasetAssignment::create(['indicator_dataset_id' => $form->id, 'body_id' => $this->body->id]);

        return $form;
    }

    public function test_a_statistics_form_does_not_cost_the_assistant_its_health_figures(): void
    {
        $this->school->delete();
        $this->body->update(['sector' => 'health']);
        $this->push('hospital', $this->hospitalReport());
        $this->form('TEST-A', 'Monthly activity', 'Activité du mois');
        $this->travelTo('2026-11-10 09:00');
        $this->asRole('health_coordinator');
        Log::spy();

        $brief = app(BodyAssistant::class)->brief(auth()->user());

        // Every part of the brief was made: a part that fails is left out and only the log says so.
        Log::shouldNotHaveReceived('warning');
        $this->assertArrayHasKey('health_2026-10', $brief);
        $month = $brief['health_2026-10'];
        $this->assertSame(['outpatients' => 3005, 'admissions' => 312, 'deliveries' => 95, 'deaths' => 9, 'maternal_deaths' => 1], $month['totals']);
        $this->assertSame([['facility' => 'St Blaise Hospital', 'disease' => 'Measles', 'cases' => 2, 'cases_month_before' => null]], $month['disease_alerts']);
        $this->assertSame([['facility' => 'St Blaise Hospital', 'medicine' => 'Oxytocin 10 IU injection', 'months_running' => 1]], $month['medicines_out_of_stock']);
        $this->assertSame(['2026-10', 95, 1], end($brief['health_last_12_months']['deliveries']));
        $this->assertSame(['Monthly activity', 0, 0, 1], array_map(fn ($k) => $month['statistics_forms'][0][$k], ['form', 'complete', 'partial', 'missing']));

        // In French, by its French name.
        app()->setLocale('fr');
        $this->assertSame('Activité du mois', app(BodyAssistant::class)->brief(auth()->user())['health_2026-10']['statistics_forms'][0]['form']);
    }

    public function test_the_assistant_is_told_which_months_a_form_counts_and_when_it_is_due(): void
    {
        $this->school->delete();
        $this->body->update(['sector' => 'health']);
        $this->form('TEST-A', 'Monthly activity', 'Activité du mois');
        $this->form('TEST-B', 'Quarterly return', 'Relevé du trimestre', ['period_type' => 'quarterly']);
        $this->form('TEST-C', 'No day agreed', 'Sans date', ['due_day' => null]);
        $this->travelTo('2026-11-03 09:00');
        $this->asRole('health_coordinator');

        // A quarter still running, and a month not due yet, are not late: "missing" alone would read so.
        $forms = app(BodyAssistant::class)->brief(auth()->user())['health_2026-10']['statistics_forms'];
        $this->assertSame([
            ['form' => 'Monthly activity', 'for' => 'October 2026', 'complete' => 0, 'partial' => 0, 'missing' => 1, 'due_by' => '2026-11-05'],
            ['form' => 'Quarterly return', 'for' => 'October to December 2026', 'complete' => 0, 'partial' => 0, 'missing' => 1, 'due_by' => '2027-01-05'],
            ['form' => 'No day agreed', 'for' => 'October 2026', 'complete' => 0, 'partial' => 0, 'missing' => 1],
        ], $forms);
    }

    public function test_a_month_some_sent_says_from_how_many_and_shows_no_tick(): void
    {
        Institution::withoutBodyScope()->create(['body_id' => $this->body->id, 'name' => 'St Luke Health Centre', 'type' => 'health', 'system' => 'posinnova']);
        $report = $this->hospitalReport();
        $this->push('hospital', $report);
        $this->asDirector();

        $october = route('body.dashboard', ['period' => '2026-10']);
        $this->assertSame('Disease alerts 1 Measles, from 1 of 2 facilities', $this->tile($october, 'Disease alerts'));
        $this->assertStringContainsString('from 1 of 2 facilities', $this->tile($october, 'Essential drugs out'));

        // The next month: patients and no disease, and the pharmacy's part did not come.
        $this->signOut();
        $this->push('hospital', PayloadBuilder::for($this->hospital->uuid, '2026-11')
            ->status('provisional')->sequence(1)->generatedAt(now()->toIso8601String())->currency('XAF')
            ->healthActivity($report['operational']['health_activity'] ? array_intersect_key($report['operational']['health_activity'], array_flip([
                'outpatients_new', 'outpatients_returning', 'consultations', 'admissions', 'discharges', 'deaths', 'maternal_deaths', 'beds', 'bed_days',
                'deliveries_normal', 'deliveries_caesarean', 'referrals_out', 'emergencies', 'lab_tests', 'imaging',
            ])) : [])->build());
        $this->asDirector();

        $november = route('body.dashboard', ['period' => '2026-11']);
        $this->assertSame('Disease alerts 0 No notifiable disease reported, from 1 of 2 facilities', $this->tile($november, 'Disease alerts'));
        $this->assertSame('Essential drugs out — from 0 of 2 facilities', $this->tile($november, 'Essential drugs out'));
        $this->get($november)->assertSee('From 1 of 2 facilities; the others have not sent it.')->assertDontSee('No essential drug reported out of stock');
        $this->get(route('body.health.diseases', ['range' => 'custom', 'from' => '2026-11', 'to' => '2026-11']))->assertOk()
            ->assertSee('No notifiable disease reported in these months.')->assertSee('1 of the 2 monthly reports expected have arrived.');
    }

    public function test_days_nobody_sent_do_not_read_as_days_without_disease_or_death(): void
    {
        $this->travelTo('2026-12-05 09:00');
        $this->keys['hospital'] = InstitutionCredential::issue($this->hospital, 'Days');
        $this->push('hospital', PayloadBuilder::for($this->hospital->uuid, '2026-12')
            ->status('provisional')->sequence(1)->generatedAt(now()->toIso8601String())->currency('XAF')
            ->daily(['money', 'patients'], [[
                'date' => '2026-12-01', 'money_in' => Money::of('500000.00'), 'money_out' => Money::of('120000.00'),
                'outpatients' => 90, 'admissions' => 10, 'deliveries' => 3, 'deaths' => 0, 'maternal_deaths' => 0, 'emergencies' => 4, 'referrals_out' => 1, 'notifiable' => [],
            ]])->build());
        $this->asDirector();

        $sent = route('body.health.days', ['range' => 'custom', 'from' => '2026-12-01', 'to' => '2026-12-01']);
        $this->assertStringContainsString('No notifiable disease in these days.', $this->tile($sent, 'Disease alerts'));
        $this->assertStringContainsString('No maternal death.', $this->tile($sent, 'Deaths'));

        $not = route('body.health.days', ['range' => 'custom', 'from' => '2026-12-02', 'to' => '2026-12-04']);
        $this->assertSame('Disease alerts — no facility sent these days', $this->tile($not, 'Disease alerts'));
        $this->assertStringContainsString('Deaths — no trend yet no facility sent these days', $this->tile($not, 'Deaths'));
        $this->get($not)->assertDontSee('No notifiable disease')->assertDontSee('In 0 · out 0')
            ->assertSee('No facility has sent these days, so it is not known whether there was a notifiable disease.');
    }
}
