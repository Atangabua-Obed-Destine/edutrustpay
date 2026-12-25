<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyInstitutionSignature as Sig;
use App\Models\Body;
use App\Models\Indicator;
use App\Models\IndicatorDataset;
use App\Models\IndicatorDatasetAssignment;
use App\Models\IndicatorSubmission;
use App\Models\Institution;
use App\Models\InstitutionCredential;
use App\Models\Role;
use App\Models\User;
use App\Services\IndicatorService;
use App\Support\BodyContext;
use App\Support\FormCalendar;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Indicators;
use EdutrustPay\Contract\PayloadBuilder;
use EdutrustPay\Contract\Signer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The statistics of an education secretariat: its own forms for its own
 * schools, beside a health service's in the same archdiocese; head counts that
 * are not added up month after month; forms filled once a term or once a year;
 * and an example form to start from.
 */
class SchoolStatisticsTest extends TestCase
{
    use RefreshDatabase;

    private Body $body;

    private Body $east;

    private Body $west;

    private Institution $jerome;

    private Institution $agnes;

    private Institution $hospital;

    private array $key;

    protected function setUp(): void
    {
        parent::setUp();
        BodyContext::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->travelTo('2026-12-10 10:00:00');

        $this->body = Body::create(['name' => 'Archdiocese', 'type' => 'archdiocese', 'sector' => 'both']);
        $this->east = Body::create(['name' => 'East Deanery', 'type' => 'deanery', 'parent_body_id' => $this->body->id]);
        $this->west = Body::create(['name' => 'West Deanery', 'type' => 'deanery', 'parent_body_id' => $this->body->id]);
        $make = fn (Body $body, string $name, string $type, string $phone) => Institution::withoutBodyScope()->create(['body_id' => $body->id, 'name' => $name, 'type' => $type, 'system' => 'none', 'contact_name' => 'Head of '.$name, 'contact_phone' => $phone]);
        $this->jerome = $make($this->east, 'St Jerome', 'school_secondary', '+237600000001');
        $this->agnes = $make($this->west, 'St Agnes', 'school_primary', '+237600000002');
        $this->hospital = $make($this->body, 'St Blaise Hospital', 'health', '+237600000003');
        $this->key = InstitutionCredential::issue($this->jerome, 'Test');
    }

    private function as(string $role, ?Body $body = null, ?Institution $institution = null, string $panel = 'schools'): self
    {
        $body ??= $this->body;
        $user = User::firstOrCreate(['email' => $role.$body->id.'@example.test'], ['body_id' => $body->id, 'institution_id' => $institution?->id, 'name' => ucfirst($role), 'password' => 'password', 'role' => $role]);
        $user->roles()->sync([Role::where('name', $role)->value('id')]);
        $this->actingAs($user);
        BodyContext::flush();
        if (! $institution) {
            $this->post(route('body.panel', $panel));
        }

        return $this;
    }

    private function form(array $form = [], array $lines = [], ?Body $givenTo = null): IndicatorDataset
    {
        $dataset = IndicatorDataset::withoutGlobalScopes()->create($form + ['body_id' => $this->body->id, 'code' => 'PUPILS', 'name_en' => 'Pupils', 'name_fr' => 'Élèves', 'period_type' => 'monthly', 'sector' => 'schools', 'is_active' => true]);
        foreach ($lines ?: [['code' => 'ROLL', 'name_en' => 'Pupils on roll', 'over_months' => 'last']] as $i => $line) {
            $dataset->indicators()->create($line + ['name_en' => $line['code'], 'name_fr' => $line['code'], 'value_type' => 'integer', 'disaggregation' => 'none', 'sort_order' => $i, 'is_active' => true]);
        }
        if ($givenTo) {
            IndicatorDatasetAssignment::create(['indicator_dataset_id' => $dataset->id, 'body_id' => $givenTo->id]);
        }

        return $dataset;
    }

    private function sent(IndicatorDataset $dataset, Institution $institution, string $period, array $byCode): IndicatorSubmission
    {
        return app(IndicatorService::class)->record($institution, $dataset->fresh(), $period, array_map(fn ($v) => ['value' => $v, 'by' => null, 'reason' => $v === null ? 'not_recorded' : null, 'source' => 'manual'], $byCode), 'console');
    }

    private function lineOf(IndicatorDataset $dataset, string $code): Indicator
    {
        return $dataset->indicators()->where('code', $code)->sole();
    }

    private function newLine(array $over = []): array
    {
        return $over + ['code' => 'DESKS', 'name_en' => 'Desks', 'name_fr' => 'Tables-bancs', 'value_type' => 'integer', 'disaggregation' => 'none', 'is_active' => 1];
    }

    /**
     * The figure beside a line on Figures or on the report. Looked for in its
     * cell: three digits can stand in any address or key on the page.
     */
    private function figureOf(\Illuminate\Testing\TestResponse $page, string $line): string
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$page->getContent());
        $cells = (new \DOMXPath($dom))->query('//tr[td[1][contains(., "'.$line.'")]]/td[@data-label="Total"] | //div[p[contains(., "'.$line.'")]]/p[contains(@class, "font-semibold")]');
        $this->assertCount(1, $cells, 'One cell holds the figure of '.$line.'.');

        return trim(preg_replace('/\s+/u', ' ', $cells->item(0)->textContent));
    }

    // ── Whose form it is ────────────────────────────────────────────────

    public function test_each_panel_lists_only_its_own_forms_and_counts_only_its_own_institutions(): void
    {
        $this->as('education_secretary', panel: 'health');
        $this->post(route('body.indicators.starter'))->assertRedirect();
        $chs = IndicatorDataset::withoutGlobalScopes()->where('code', 'CHS-MONTHLY')->sole();

        // Given to the whole archdiocese, and still only to its hospital.
        $this->assertSame(['St Blaise Hospital'], $chs->assignedInstitutions()->pluck('name')->all());
        $this->assertCount(0, app(IndicatorService::class)->datasetsFor($this->jerome));
        $this->assertCount(1, app(IndicatorService::class)->datasetsFor($this->hospital));
        $this->get(route('body.indicators.index'))->assertOk()->assertSee('CHS-MONTHLY')->assertSee('0 complete, 0 with gaps, 1 not yet');

        $pupils = $this->form(givenTo: $this->body);
        $this->assertSame(['St Agnes', 'St Jerome'], $pupils->assignedInstitutions()->pluck('name')->all());
        $this->get(route('body.indicators.index'))->assertDontSee('PUPILS');
        $this->get(route('body.indicators.show', $pupils))->assertNotFound();

        $this->as('education_secretary');
        $this->get(route('body.indicators.index'))->assertOk()->assertSee('PUPILS')->assertSee('0 complete, 0 with gaps, 2 not yet')
            ->assertDontSee('CHS-MONTHLY')->assertDontSee('RMA')->assertDontSee('DHIS2')->assertDontSee('acilit');
        foreach (['show', 'results', 'report', 'analyse', 'edit', 'export'] as $page) {
            $this->get(route('body.indicators.'.$page, $chs))->assertNotFound();
        }
        $this->post(route('body.indicators.assign', $chs), ['bodies' => [$this->body->id]])->assertNotFound();
    }

    public function test_a_form_with_no_mark_is_judged_by_its_lines_and_by_whom_it_is_given_to(): void
    {
        $this->form(['code' => 'OLD-HEALTH', 'sector' => null], [['code' => 'X', 'rule' => ['rule_version' => 1, 'kind' => 'consultations']]], $this->body);
        $neutral = $this->form(['code' => 'OLD-ANY', 'sector' => null], [], $this->body);
        $this->form(['code' => 'OLD-NOBODY', 'sector' => null]);
        $hospitalOnly = $this->form(['code' => 'OLD-HOSPITAL', 'sector' => null]);
        IndicatorDatasetAssignment::create(['indicator_dataset_id' => $hospitalOnly->id, 'institution_id' => $this->hospital->id]);

        $this->as('education_secretary');
        $this->get(route('body.indicators.index'))->assertSee('OLD-ANY')->assertSee('OLD-NOBODY')->assertDontSee('OLD-HEALTH')->assertDontSee('OLD-HOSPITAL');
        // Its page counts and names the schools alone, though the hospital has it too.
        $this->get(route('body.indicators.show', $neutral))->assertOk()->assertSee('0 of 2 have reported')->assertDontSee('St Blaise');

        $this->as('education_secretary', panel: 'health');
        $this->get(route('body.indicators.index'))->assertSee('OLD-ANY')->assertSee('OLD-NOBODY')->assertSee('OLD-HEALTH')->assertSee('OLD-HOSPITAL');
        $this->get(route('body.indicators.show', $neutral))->assertOk()->assertSee('0 of 1 have reported')->assertDontSee('St Jerome');

        // The secretary says it is hers, and the hospital is no longer asked for it.
        $this->as('education_secretary');
        $this->get(route('body.indicators.edit', $neutral))->assertOk()->assertSee('Only for schools.');
        $this->put(route('body.indicators.update', $neutral), ['code' => 'OLD-ANY', 'name_en' => 'Pupils', 'name_fr' => 'Élèves', 'is_active' => 1, 'this_panel_only' => 1])->assertSessionHasNoErrors();
        $this->assertSame('schools', $neutral->fresh()->sector);
        $this->assertCount(0, app(IndicatorService::class)->datasetsFor($this->hospital)->where('code', 'OLD-ANY'));
        $this->get(route('body.indicators.edit', $neutral))->assertDontSee('Only for schools.');
        $this->as('education_secretary', panel: 'health');
        $this->get(route('body.indicators.index'))->assertDontSee('OLD-ANY');
    }

    public function test_the_ministry_sets_and_the_example_are_each_offered_in_their_own_panel_only(): void
    {
        $this->as('education_secretary');
        $page = $this->get(route('body.indicators.index'))->assertOk()->assertSee('Start from an example form')->getContent();
        $this->assertDoesNotMatchRegularExpression('/RMA|DHIS2|CHS|malaria/', strip_tags($page));
        $this->post(route('body.indicators.starter'))->assertNotFound();
        $this->post(route('body.indicators.starter'), ['set' => 'rma2-2026'])->assertNotFound();
        $this->get(route('body.indicators.starter.update', 'rma2-2026'))->assertNotFound();
        $this->post(route('body.indicators.starter.apply', 'chs'))->assertNotFound();
        $this->assertSame(0, IndicatorDataset::withoutGlobalScopes()->count());

        $this->as('education_secretary', panel: 'health');
        $this->get(route('body.indicators.index'))->assertDontSee('Start from an example form');
        $this->post(route('body.indicators.starter'), ['set' => 'schools-example'])->assertNotFound();
    }

    public function test_the_example_form_says_it_is_an_example_carries_no_official_code_and_waits_to_be_given(): void
    {
        $this->as('education_secretary');
        $this->post(route('body.indicators.starter'), ['set' => 'schools-example'])->assertRedirect()->assertSessionHas('success', fn ($m) => str_contains($m, 'only an example'));

        $example = IndicatorDataset::withoutGlobalScopes()->sole();
        $this->assertSame(['schools', 'schools-example', null], [$example->sector, $example->starter, $example->dhis2_code]);
        $this->assertSame([], $example->indicators->pluck('dhis2_code')->filter()->all());
        $this->assertCount(0, $example->assignedInstitutions(), 'No school has it until somebody says so.');
        $this->assertSame('last', $example->indicators->firstWhere('code', 'PUPILS.F1-3')->overTime());
        $this->assertSame('last', $example->indicators->firstWhere('code', 'TEACHERS')->overTime());
        $this->assertSame('sum', $example->indicators->firstWhere('code', 'DAYS.TAUGHT')->overTime());

        $this->get(route('body.indicators.show', $example))->assertOk()->assertSee('This is an example to change, not an official form.');
        // Loading it twice makes no second one.
        $this->post(route('body.indicators.starter'), ['set' => 'schools-example']);
        $this->assertSame(1, IndicatorDataset::withoutGlobalScopes()->count());

        // Given to a school whose own system asks, it is a catalogue the contract accepts.
        $this->post(route('body.indicators.assign', $example), ['bodies' => [$this->body->id]])->assertSessionHasNoErrors();
        $catalogue = app(IndicatorService::class)->catalogueFor($this->jerome);
        $this->assertSame([], Indicators::catalogueErrors($catalogue['datasets']));
        $this->assertSame(['EXAMPLE-SCHOOLS'], array_column($catalogue['datasets'], 'code'));
    }

    public function test_the_schools_forms_do_not_show_dhis2_and_do_not_wipe_it(): void
    {
        $form = $this->form(['dhis2_code' => 'DS_1', 'dhis2_coc_map' => ['m' => 'M']], [['code' => 'ROLL', 'dhis2_code' => 'DE_1', 'rule' => ['rule_version' => 1, 'kind' => 'staff', 'cadre' => 'teacher']]], $this->body);
        $line = $this->lineOf($form, 'ROLL');
        $this->as('education_secretary');

        foreach ([route('body.indicators.edit', $form), route('body.indicators.create'), route('body.indicators.indicators.create', $form), route('body.indicators.indicators.edit', [$form, $line]), route('body.indicators.report', $form)] as $url) {
            $page = $this->get($url)->assertOk()->getContent();
            $this->assertDoesNotMatchRegularExpression('/DHIS2|pregnan|malaria|OPD|facilit/i', strip_tags($page), $url);
        }
        $this->get(route('body.indicators.dhis2', ['dataset' => $form, 'format' => 'json']))->assertNotFound();

        $this->put(route('body.indicators.update', $form), ['code' => 'PUPILS', 'name_en' => 'Pupils now', 'name_fr' => 'Élèves', 'period_type' => 'monthly', 'is_active' => 1])->assertSessionHasNoErrors();
        $this->put(route('body.indicators.indicators.update', [$form, $line]), $this->newLine(['code' => 'ROLL', 'over_months' => 'last']))->assertSessionHasNoErrors();
        $this->assertSame(['Pupils now', 'DS_1', ['m' => 'M']], [$form->fresh()->name_en, $form->fresh()->dhis2_code, $form->fresh()->dhis2_coc_map]);
        $this->assertSame(['DE_1', 'staff', 'last'], [$line->fresh()->dhis2_code, $line->fresh()->rule['kind'], $line->fresh()->over_months]);
    }

    // ── Who sees which school ───────────────────────────────────────────

    public function test_a_deanery_sees_its_own_schools_on_a_form_of_the_archdiocese(): void
    {
        $form = $this->form(givenTo: $this->body);
        $this->sent($form, $this->jerome, '2026-11', ['ROLL' => 100]);
        $this->sent($form, $this->agnes, '2026-11', ['ROLL' => 40]);

        $this->as('education_secretary', $this->east);
        $this->get(route('body.indicators.index'))->assertOk()->assertSee('1 complete, 0 with gaps, 0 not yet');
        foreach (['show', 'results', 'report', 'analyse'] as $page) {
            $this->get(route('body.indicators.'.$page, ['dataset' => $form, 'period' => '2026-11']))->assertOk()->assertDontSee('St Agnes')->assertDontSee('+237600000002');
        }
        $page = $this->get(route('body.indicators.results', ['dataset' => $form, 'period' => '2026-11', 'indicator' => $this->lineOf($form, 'ROLL')->id]))->assertSee('St Jerome')->assertDontSee('St Agnes');
        $this->assertSame('100', $this->figureOf($page, 'Pupils on roll'), 'Without the 40 of St Agnes.');
        $sheets = json_encode($this->workbook($this->get(route('body.indicators.export', ['dataset' => $form, 'period' => '2026-11']))->assertOk()->streamedContent()));
        $this->assertStringContainsString('St Jerome', $sheets);
        $this->assertStringNotContainsString('St Agnes', $sheets);

        $this->as('institution_liaison', $this->west, $this->agnes);
        $this->get(route('body.indicators.show', ['dataset' => $form, 'period' => '2026-11']))->assertOk()->assertSee('St Agnes')->assertDontSee('St Jerome');
        $this->get(route('body.indicators.report', ['dataset' => $form, 'period' => '2026-11']))->assertOk()->assertSee('· St Agnes ·', false)->assertDontSee('Everything I oversee');
        $this->get(route('body.indicators.analyse', $form))->assertOk()->assertSee('St Agnes')->assertDontSee('Everything I oversee');
    }

    public function test_saving_who_fills_a_form_leaves_what_the_page_does_not_show(): void
    {
        $form = $this->form(['sector' => null]);
        foreach ([$this->hospital, $this->agnes] as $given) {
            IndicatorDatasetAssignment::create(['indicator_dataset_id' => $form->id, 'institution_id' => $given->id]);
        }
        $this->as('education_secretary');
        $this->post(route('body.indicators.assign', $form), ['institutions' => [$this->jerome->id]])->assertSessionHasNoErrors();

        $this->assertEqualsCanonicalizing([$this->hospital->id, $this->jerome->id], $form->assignments()->pluck('institution_id')->all(), 'The hospital stays: the schools panel never showed it.');
    }

    // ── Over several months ─────────────────────────────────────────────

    public function test_a_head_count_over_three_months_is_the_last_one_not_three_added_up(): void
    {
        $this->as('education_secretary');
        $form = $this->form(lines: [['code' => 'OLD', 'name_en' => 'Pupils, as counted before']], givenTo: $this->body);
        $this->post(route('body.indicators.indicators.store', $form), $this->newLine(['code' => 'ROLL', 'name_en' => 'Pupils on roll', 'over_months' => 'last']))->assertSessionHasNoErrors();
        $this->post(route('body.indicators.indicators.store', $form), $this->newLine(['code' => 'DAYS', 'name_en' => 'Days taught', 'over_months' => 'sum']))->assertSessionHasNoErrors();
        foreach (['2026-09', '2026-10', '2026-11'] as $month) {
            $this->sent($form, $this->jerome, $month, ['OLD' => 300, 'ROLL' => 300, 'DAYS' => 20]);
        }

        $query = ['dataset' => $form, 'range' => 'custom', 'from' => '2026-09', 'to' => '2026-11'];
        $totals = app(IndicatorService::class)->totalsOver($form, ['2026-09', '2026-10', '2026-11'], collect([$this->jerome->id]));
        $this->assertSame([300.0, 60.0, 900.0], array_map(fn ($code) => (float) $totals[$this->lineOf($form, $code)->id]['total'], ['ROLL', 'DAYS', 'OLD']), 'A line made before keeps what it did.');

        $this->get(route('body.indicators.report', $query))->assertOk()->assertSee('the last one given, not added up');
        $analyse = $this->get(route('body.indicators.analyse', $query + ['item' => 'i'.$this->lineOf($form, 'ROLL')->id]))->assertOk()->getContent();
        $this->assertStringContainsString('300, from 1 of 2 schools', $analyse);
        $rows = collect($this->workbook($this->get(route('body.indicators.export', $query))->assertOk()->streamedContent()))->flatten(1);
        $this->assertTrue($rows->contains(fn ($row) => in_array('Pupils on roll', $row, true) && in_array(300, $row) && ! in_array(900, $row)));

        // The old line is put right by choosing, with no figure typed again.
        $old = $this->lineOf($form, 'OLD');
        $this->get(route('body.indicators.indicators.edit', [$form, $old]))->assertOk()->assertSee('Over several months')->assertSee('Take the last month');
        $this->put(route('body.indicators.indicators.update', [$form, $old]), $this->newLine(['code' => 'OLD', 'name_en' => 'Pupils, as counted before', 'over_months' => 'last']))->assertSessionHasNoErrors();
        $this->assertSame(300.0, (float) app(IndicatorService::class)->totalsOver($form->fresh(), ['2026-09', '2026-10', '2026-11'], collect([$this->jerome->id]))[$old->id]['total']);
    }

    public function test_a_new_line_is_read_as_its_name_suggests_until_somebody_chooses(): void
    {
        foreach (['Pupils on roll' => 'last', 'Teachers' => 'last', 'Desks in good repair' => 'last', 'Élèves inscrits' => 'last', 'Teachers in post' => 'last',
            'Days taught' => 'sum', 'Pupils dismissed' => 'sum', 'Teachers trained' => 'sum', 'Pupils admitted this month' => 'sum', 'Meals served' => 'sum'] as $name => $over) {
            $this->assertSame($over, Indicator::suggestOverMonths($name), $name);
        }

        $this->as('education_secretary');
        $form = $this->form();
        $this->post(route('body.indicators.indicators.store', $form), $this->newLine())->assertSessionHasNoErrors();
        $this->assertSame('last', $this->lineOf($form, 'DESKS')->over_months);
        // One already here with nothing chosen is saved again without being changed.
        $old = $form->indicators()->create(['code' => 'OLD', 'name_en' => 'Pupils', 'name_fr' => 'Élèves', 'value_type' => 'integer', 'disaggregation' => 'none', 'sort_order' => 9, 'is_active' => true]);
        $this->put(route('body.indicators.indicators.update', [$form, $old]), $this->newLine(['code' => 'OLD', 'name_en' => 'Pupils']))->assertSessionHasNoErrors();
        $this->assertSame([null, 'sum'], [$old->fresh()->over_months, $old->fresh()->overTime()]);
    }

    public function test_what_a_school_counts_again_each_month_is_suggested_as_the_last_one(): void
    {
        $school = ['Girls' => 'last', 'Boys in Form 1' => 'last', 'Toilets' => 'last', 'Computers' => 'last', 'Sisters' => 'last', 'Children with disability' => 'last', 'Candidates registered' => 'last',
            'Candidates registered for the GCE' => 'last', 'Day pupils' => 'last', 'Day students' => 'last', 'Children in day care' => 'last', 'Garçons' => 'last', 'Filles' => 'last', 'Élèves' => 'last', 'Enfants handicapés' => 'last',
            'Candidats inscrits' => 'last', 'Sœurs' => 'last', 'Toilettes' => 'last', 'Ordinateurs' => 'last', 'Externes' => 'last', 'Enseignants' => 'last',
            // What happened to them in the month is still added up.
            'Girls absent' => 'sum', 'Day pupils dismissed' => 'sum', 'Days taught' => 'sum', 'Days lost' => 'sum', 'Candidates who passed' => 'sum', 'Computers bought' => 'sum', 'Meals given to girls' => 'sum', 'Children baptised' => 'sum',
            'Masses for children' => 'sum', 'Élèves renvoyés' => 'sum', 'Filles reçues' => 'sum', 'Garçons exclus' => 'sum', 'Ordinateurs achetés' => 'sum', 'Nouveaux élèves' => 'sum', 'Repas servis aux enfants' => 'sum', 'Boys trained' => 'sum', 'Sick children' => 'sum', 'Élèves malades' => 'sum'];
        // A hospital's names are read as before.
        $hospital = ['Children with malaria' => 'sum', 'Girls under 15 seen' => 'sum', 'Toilets' => 'sum', 'Sisters' => 'sum', 'Day cases' => 'sum', 'Beds' => 'last', 'Lits' => 'last', 'Staff in post' => 'last', 'Nurses trained' => 'sum', 'Deaths' => 'sum', 'Bed days' => 'sum'];

        foreach (['schools' => $school, 'health' => $hospital] as $panel => $names) {
            $this->as('education_secretary', panel: $panel);
            BodyContext::flush();
            foreach ($names as $name => $over) {
                $this->assertSame($over, Indicator::suggestOverMonths($name), $panel.': '.$name);
            }
        }

        // Saved without choosing, a line gets it; and the page suggests with the same words.
        $this->as('education_secretary');
        $form = $this->form();
        $this->post(route('body.indicators.indicators.store', $form), $this->newLine(['code' => 'GIRLS', 'name_en' => 'Girls']))->assertSessionHasNoErrors();
        $this->assertSame('last', $this->lineOf($form, 'GIRLS')->over_months);
        $this->get(route('body.indicators.indicators.create', $form))->assertOk()->assertSee('|garcons?|', false);
    }

    // ── How many schools a figure comes from ────────────────────────────

    public function test_the_report_over_several_months_says_from_how_many_schools_it_comes(): void
    {
        $monica = Institution::withoutBodyScope()->create(['body_id' => $this->east->id, 'name' => 'St Monica', 'type' => 'school_primary', 'system' => 'none']);
        $form = $this->form(lines: [['code' => 'ROLL', 'name_en' => 'Pupils on roll', 'over_months' => 'last'], ['code' => 'DESKS', 'name_en' => 'Desks', 'over_months' => 'last']], givenTo: $this->body);
        foreach (['2026-09', '2026-10', '2026-11'] as $month) {
            $this->sent($form, $this->jerome, $month, ['ROLL' => 300, 'DESKS' => 100]);
        }
        $this->sent($form, $monica, '2026-11', ['ROLL' => 50]);
        $this->as('education_secretary');

        // St Agnes gave nothing at all: four reports of nine do not say that.
        $page = $this->get(route('body.indicators.report', ['dataset' => $form, 'range' => 'custom', 'from' => '2026-09', 'to' => '2026-11']))->assertOk()
            ->assertSee('4 of the 9 monthly reports expected (44%).')->assertSee('They come from 2 of 3 schools.');
        $this->assertSame('350', $this->figureOf($page, 'Pupils on roll'));
        // A line fewer schools gave says so itself; one they all gave does not say it again.
        $this->assertSame(1, substr_count($page->getContent(), 'from 1 of 3 schools'));
        $this->assertSame(1, substr_count($page->getContent(), 'from 2 of 3 schools'), 'Said once, in the heading.');

        // One month: the rate is of schools already, and the line still says when it is fewer.
        $this->get(route('body.indicators.report', ['dataset' => $form, 'period' => '2026-11']))->assertOk()
            ->assertSee('Reporting rate 2 of 3 (67%).')->assertSee('from 1 of 3 schools')->assertDontSee('from 2 of 3 schools');

        // A form filled once a term says it too.
        $term = $this->form(['code' => 'TERM', 'period_type' => 'termly'], givenTo: $this->body);
        $this->travelTo('2027-09-10 10:00:00');
        $this->sent($term, $this->jerome, '2026-12', ['ROLL' => 300]);
        $this->sent($term, $this->jerome, '2027-03', ['ROLL' => 310]);
        $this->get(route('body.indicators.report', ['dataset' => $term, 'period' => 'last3']))->assertOk()
            ->assertSee('2 of the 9 expected (22%).')->assertSee('They come from 1 of 3 schools.');
    }

    public function test_a_line_that_does_not_apply_to_a_school_is_not_one_it_left_empty(): void
    {
        $form = $this->form(lines: [['code' => 'BOARD', 'name_en' => 'Boarders', 'over_months' => 'last'], ['code' => 'ROLL', 'name_en' => 'Pupils on roll', 'over_months' => 'last'], ['code' => 'WATER', 'name_en' => 'Water', 'value_type' => 'option', 'options' => [['code' => 'YES', 'en' => 'Yes', 'fr' => 'Oui']]]], givenTo: $this->body);
        $none = fn (string $reason) => ['value' => null, 'by' => null, 'reason' => $reason, 'source' => 'manual'];
        $service = app(IndicatorService::class);
        foreach (['2026-10', '2026-11'] as $month) {
            $service->record($this->jerome, $form->fresh(), $month, ['BOARD' => $none('not_applicable'), 'ROLL' => $none('not_recorded'), 'WATER' => $none('not_applicable')], 'console');
            $service->record($this->agnes, $form->fresh(), $month, ['BOARD' => $none('not_applicable'), 'ROLL' => $none('not_applicable'), 'WATER' => $none('not_applicable')], 'console');
        }
        $ids = collect([$this->jerome->id, $this->agnes->id]);
        foreach ([$service->totals($form, '2026-11', $ids), $service->totalsOver($form, ['2026-10', '2026-11'], $ids)] as $totals) {
            $this->assertSame([[0, 2], [1, 1], [0, 2]], array_map(fn ($code) => [$totals[$this->lineOf($form, $code)->id]['missing'], $totals[$this->lineOf($form, $code)->id]['not_applicable']], ['BOARD', 'ROLL', 'WATER']));
        }

        $this->as('education_secretary');
        $this->get(route('body.indicators.results', ['dataset' => $form, 'period' => '2026-11']))->assertOk()
            ->assertSee('1 not recorded')->assertDontSee('2 not recorded')->assertSee('does not apply to 2')->assertSee('does not apply to 1');
        $rows = collect($this->workbook($this->get(route('body.indicators.export', ['dataset' => $form, 'range' => 'custom', 'from' => '2026-10', 'to' => '2026-11']))->assertOk()->streamedContent())['Report']);
        $line = fn (string $name) => array_values(array_filter($rows->first(fn ($row) => ($row[0] ?? null) === $name || trim((string) ($row[0] ?? '')) === $name), fn ($cell) => $cell !== null));
        $this->assertSame('does not apply', $line('Boarders')[1]);
        $this->assertSame('does not apply', $line('Water')[1]);
        $this->assertSame('not recorded', $line('Pupils on roll')[1]);
        $this->assertNotContains(2, $line('Boarders'));
        $this->assertContains(1, $line('Pupils on roll'));

        // A school that recorded it in one month and said "does not apply" in the other is counted once, by its figure.
        $service->record($this->jerome, $form->fresh(), '2026-11', ['BOARD' => ['value' => 12, 'by' => null, 'reason' => null, 'source' => 'manual']], 'console');
        $over = $service->totalsOver($form, ['2026-10', '2026-11'], $ids)[$this->lineOf($form, 'BOARD')->id];
        $this->assertSame([1, 0, 1], [$over['reported'], $over['missing'], $over['not_applicable']]);
    }

    // ── Once a term, once a year ────────────────────────────────────────

    public function test_the_calendar_of_terms_and_years_can_be_stated(): void
    {
        $this->assertSame('The terms are September to December, January to March and April to August.', FormCalendar::rule('termly'));
        $this->assertSame('The school year runs from September to August.', FormCalendar::rule('yearly'));
        $this->assertSame(['2026-12', '2027-03', '2027-08', '2026-12'], array_map(fn ($m) => FormCalendar::periodOf('termly', $m), ['2026-09', '2027-01', '2027-04', '2026-12']));
        $this->assertSame(['2027-08', '2026-08', '2027-08'], array_map(fn ($m) => FormCalendar::periodOf('yearly', $m), ['2026-09', '2026-08', '2027-08']));
        $this->assertSame('September to December 2026', FormCalendar::name('termly', '2026-12'));
        $this->assertSame('September 2026 to August 2027', FormCalendar::name('yearly', '2027-08'));
        $this->assertSame(['2026-08', '2026-08'], [FormCalendar::before('termly', '2026-12'), FormCalendar::before('yearly', '2027-08')]);
    }

    public function test_a_termly_form_is_expected_once_a_term_and_not_every_month(): void
    {
        $this->as('education_secretary');
        $this->post(route('body.indicators.store'), ['code' => 'TERM', 'name_en' => 'Each term', 'name_fr' => 'Chaque trimestre', 'period_type' => 'termly', 'due_day' => 15, 'is_active' => 1])->assertSessionHasNoErrors();
        $form = IndicatorDataset::withoutGlobalScopes()->where('code', 'TERM')->sole();
        $this->assertSame(['termly', 'schools'], [$form->period_type, $form->sector]);
        $this->post(route('body.indicators.indicators.store', $form), $this->newLine(['code' => 'ROLL', 'name_en' => 'Pupils on roll']));
        $this->post(route('body.indicators.assign', $form), ['bodies' => [$this->body->id]]);

        // Looked at for November, it is the first term's; the term is not over, so nobody is late.
        $this->get(route('body.indicators.index', ['period' => '2026-11']))->assertOk()->assertSee('For September to December 2026.')->assertSee('Still open');
        $this->get(route('body.indicators.show', ['dataset' => $form, 'period' => '2026-10']))->assertOk()->assertSee('0 of 2 have reported for September to December 2026')->assertSee('The terms are September to December, January to March and April to August.');

        // Typed in from the first day of the term, under any of its months.
        $line = $this->lineOf($form, 'ROLL');
        $this->travelTo('2026-10-02 10:00:00');
        $this->get(route('body.indicators.entry', ['dataset' => $form, 'institution' => $this->jerome, 'period' => '2026-10']))->assertOk()->assertSee('September to December 2026');
        $this->post(route('body.indicators.entry.save', ['dataset' => $form, 'institution' => $this->jerome, 'period' => '2026-10']), ['v' => [$line->id => '300']])
            ->assertSessionHas('success', 'Saved for September to December 2026. Every figure is filled in.');
        $this->assertSame('2026-12', IndicatorSubmission::withoutGlobalScopes()->sole()->period);
        // The next term has not begun.
        $this->post(route('body.indicators.entry.save', ['dataset' => $form, 'institution' => $this->jerome, 'period' => '2027-02']), ['v' => [$line->id => '1']])->assertStatus(422);

        // Three terms of a year: 3 forms from each of 2 schools, not 12.
        $this->travelTo('2027-09-10 10:00:00');
        $this->sent($form, $this->jerome, '2027-03', ['ROLL' => 310]);
        $this->sent($form, $this->jerome, '2027-08', ['ROLL' => 305]);
        $page = $this->get(route('body.indicators.report', ['dataset' => $form, 'period' => 'last3']))->assertOk()->assertSee('3 of the 6');
        $this->assertSame('305', $this->figureOf($page, 'Pupils on roll'), 'The last one given, not the 915 of three terms added up.');
        $page = $this->get(route('body.indicators.results', ['dataset' => $form, 'period' => '2027-08']))->assertOk()->assertSee('April to August 2027');
        $this->assertSame('305', $this->figureOf($page, 'Pupils on roll'));
        $this->get(route('body.indicators.analyse', ['dataset' => $form, 'item' => 'i'.$line->id, 'period' => 'last3']))->assertOk()->assertSee('305, from 1 of 2 schools');
        $rows = collect($this->workbook($this->get(route('body.indicators.export', ['dataset' => $form, 'period' => 'last3']))->assertOk()->streamedContent()))->flatten(1);
        $this->assertTrue($rows->contains(fn ($row) => in_array('Pupils on roll', $row, true) && in_array(305, $row)));
    }

    public function test_a_yearly_line_on_a_monthly_form_is_asked_in_august_only(): void
    {
        $form = $this->form(lines: [['code' => 'DAYS'], ['code' => 'CENSUS', 'frequency' => 'yearly', 'over_months' => 'last'], ['code' => 'VISITS', 'frequency' => 'termly']], givenTo: $this->body);
        $this->as('education_secretary');

        $this->get(route('body.indicators.entry', ['dataset' => $form, 'institution' => $this->jerome, 'period' => '2026-11']))->assertOk()
            ->assertSee('name="v['.$this->lineOf($form, 'DAYS')->id, false)->assertDontSee('name="v['.$this->lineOf($form, 'CENSUS')->id, false);
        $this->post(route('body.indicators.entry.save', ['dataset' => $form, 'institution' => $this->jerome, 'period' => '2026-11']), ['v' => [$this->lineOf($form, 'DAYS')->id => '20']])->assertSessionHasNoErrors();
        $this->assertSame('complete', IndicatorSubmission::withoutGlobalScopes()->sole()->status, 'Nothing else was asked for in November.');

        $this->travelTo('2027-09-01 10:00:00');
        $this->get(route('body.indicators.entry', ['dataset' => $form, 'institution' => $this->jerome, 'period' => '2027-08']))
            ->assertSee('name="v['.$this->lineOf($form, 'CENSUS')->id, false)->assertSee('name="v['.$this->lineOf($form, 'VISITS')->id, false);
    }

    public function test_how_often_does_not_change_under_figures_already_in(): void
    {
        $form = $this->form(givenTo: $this->body);
        $this->sent($form, $this->jerome, '2026-10', ['ROLL' => 300]);
        $this->as('education_secretary');
        $save = fn (string $often) => $this->put(route('body.indicators.update', $form), ['code' => 'PUPILS', 'name_en' => 'Pupils', 'name_fr' => 'Élèves', 'period_type' => $often, 'is_active' => 1]);

        $save('termly')->assertSessionHasErrors('period_type');
        $this->assertSame('monthly', $form->fresh()->period_type);
        // December also ends a term and a quarter: the month alone must still not become the whole of either.
        IndicatorSubmission::withoutGlobalScopes()->update(['period' => '2026-12']);
        foreach (['termly', 'quarterly', 'yearly', 'weekly'] as $often) {
            $save($often)->assertSessionHasErrors('period_type');
        }
        $this->assertSame('monthly', $form->fresh()->period_type);
        // Nor a term or a year become one month of it, on whatever day it is tried.
        foreach (['termly' => 'April to August 2027', 'yearly' => 'September 2026 to August 2027'] as $was => $when) {
            IndicatorSubmission::withoutGlobalScopes()->update(['period' => '2027-08']);
            $form->update(['period_type' => $was]);
            foreach (['2027-09-01', '2027-09-05', '2027-09-06', '2027-10-31'] as $day) {
                $this->travelTo($day.' 10:00:00');
                foreach (array_diff(['monthly', 'quarterly', 'termly', 'yearly'], [$was]) as $often) {
                    $save($often)->assertSessionHasErrors(['period_type' => 'Figures are already in for '.$when.', so this cannot change any more. Make a new form for the other calendar.']);
                }
            }
            $save($was)->assertSessionHasNoErrors();
        }
        // The rest of the form can still be put right, and a form with nothing in may still change.
        $this->put(route('body.indicators.update', $form), ['code' => 'PUPILS', 'name_en' => 'Our pupils', 'name_fr' => 'Nos élèves', 'period_type' => 'yearly', 'is_active' => 1])->assertSessionHasNoErrors();
        $this->assertSame(['Our pupils', 'yearly'], [$form->fresh()->name_en, $form->fresh()->period_type]);
        IndicatorSubmission::withoutGlobalScopes()->delete();
        $save('termly')->assertSessionHasNoErrors();
        $this->assertSame('termly', $form->fresh()->period_type);
        $save('weekly')->assertSessionHasErrors('period_type');
    }

    // ── What schools already send ───────────────────────────────────────

    public function test_a_schools_own_system_is_asked_only_for_what_the_contract_knows(): void
    {
        $this->form(['code' => 'MONTHLY'], [['code' => 'DAYS'], ['code' => 'Q', 'frequency' => 'quarterly'], ['code' => 'T', 'frequency' => 'termly'], ['code' => 'Y', 'frequency' => 'yearly']], $this->body);
        $this->form(['code' => 'QUARTER', 'period_type' => 'quarterly'], [['code' => 'ROLL']], $this->body);
        $this->form(['code' => 'TERM', 'period_type' => 'termly'], [['code' => 'ROLL']], $this->body);
        $this->form(['code' => 'YEAR', 'period_type' => 'yearly'], [['code' => 'ROLL']], $this->body);
        $this->jerome->update(['contract_version' => '1.10']);

        $catalogue = app(IndicatorService::class)->catalogueFor($this->jerome->fresh());
        $this->assertSame([], Indicators::catalogueErrors($catalogue['datasets']));
        $this->assertSame(['MONTHLY', 'QUARTER'], array_column($catalogue['datasets'], 'code'));
        $this->assertSame(['monthly', 'monthly'], array_column($catalogue['datasets'], 'period_type'));
        $this->assertSame(['DAYS', 'Q'], array_column($catalogue['datasets'][0]['indicators'], 'code'));
        $this->assertSame('quarterly', $catalogue['datasets'][1]['indicators'][0]['frequency']);
    }

    public function test_a_schools_report_is_recorded_beside_what_was_typed_for_the_term(): void
    {
        $form = $this->form(['code' => 'MONTHLY'], [['code' => 'DAYS'], ['code' => 'VISITS', 'frequency' => 'termly']], $this->body);
        $this->travelTo('2027-01-05 10:00:00');
        $this->sent($form, $this->jerome, '2026-12', ['VISITS' => 4]);
        $version = app(IndicatorService::class)->catalogueFor($this->jerome->fresh())['catalogue_version'];

        $payload = PayloadBuilder::for($this->jerome->uuid, '2026-12')->status('provisional')->sequence(1)->generatedAt(now()->toIso8601String())->currency('XAF')
            ->indicators($version, ['MONTHLY' => ['DAYS' => ['value' => 12, 'source' => 'auto']]])->build();
        $json = Canonical::encode($payload);
        // The signature is checked against the real clock, which a test that travels in time does not move.
        $timestamp = gmdate('Y-m-d\TH:i:s\Z');
        $this->call('POST', '/api/v1/reports', [], [], [], [
            'HTTP_'.str_replace('-', '_', strtoupper(Sig::KEY_HEADER)) => $this->key['credential']->key_id,
            'HTTP_'.str_replace('-', '_', strtoupper(Sig::TIMESTAMP_HEADER)) => $timestamp,
            'HTTP_'.str_replace('-', '_', strtoupper(Sig::SIGNATURE_HEADER)) => Signer::signRaw($json, $timestamp, $this->key['secret']),
            'CONTENT_TYPE' => 'application/json',
        ], $json)->assertStatus(202);

        $now = IndicatorSubmission::withoutGlobalScopes()->where('is_current', true)->sole();
        $this->assertSame('report', $now->channel);
        $this->assertSame(['DAYS' => 12, 'VISITS' => 4], $now->values->mapWithKeys(fn ($v) => [$v->indicator->code => (int) $v->value])->sortKeys()->all());
    }

    public function test_more_of_what_a_school_has_and_has_again_next_month(): void
    {
        $this->as('education_secretary');

        foreach (['Repeaters' => 'last', 'Textbooks' => 'last', 'Books in the library' => 'last', 'Number of classes' => 'last', 'Streams' => 'last', 'Catholics' => 'last', 'Refugees' => 'last', 'Chairs' => 'last', 'Water points' => 'last',
            'Buildings' => 'last', 'Nurses' => 'last', 'Vacant posts' => 'last', 'Redoublants' => 'last', 'Redoublantes' => 'last', 'Manuels' => 'last', 'Nombre de classes' => 'last', 'Chaises' => 'last', "Points d'eau" => 'last', 'Points d’eau' => 'last',
            'Réfugiés' => 'last', 'Catholiques' => 'last', 'Bâtiments' => 'last', 'Postes vacants' => 'last', 'Pupils held back' => 'last',
            // What happened with them in the month is still added up.
            'Textbooks bought' => 'sum', 'Books given out' => 'sum', 'Classes held' => 'sum', 'Classes taught' => 'sum', 'Classes missed' => 'sum', 'Books lent' => 'sum', 'Chairs repaired' => 'sum', 'Visits by nurses' => 'sum', 'Buildings built' => 'sum',
            'Manuels achetés' => 'sum', 'Manuels prêtés' => 'sum', 'Classes manquées' => 'sum', 'Chaises réparées' => 'sum'] as $name => $over) {
            $this->assertSame($over, Indicator::suggestOverMonths($name), $name);
        }
    }
}
