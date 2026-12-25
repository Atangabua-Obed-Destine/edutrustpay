<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Indicator;
use App\Models\IndicatorDataset;
use App\Models\IndicatorDatasetAssignment;
use App\Models\Institution;
use App\Models\Regulation;
use App\Models\Role;
use App\Models\User;
use App\Support\BodyContext;
use App\Support\CapabilityText;
use App\Support\PageHelp;
use EdutrustPay\Contract\Capability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A secretary reads of schools, a health director of facilities, and neither of
 * the other's: on the help of every page, in the guide, on What they send and
 * on every page of the statistics. And What schools send says what each missing
 * part costs the reader.
 */
class PanelWordsTest extends TestCase
{
    use RefreshDatabase;

    /** What a schools page never says. "health" alone is left out: a school may have a health club. */
    private const NOT_FOR_SCHOOLS = '/\b(facilit(y|ies)|patients?|RMA|OPD|malaria|DHIS2|hospitals?|consultations?|caesarean|donors?)\b/i';

    private const NOT_FOR_HEALTH = '/\b(schools?|pupils?|bursars?|principals?|deaner(y|ies))\b/i';

    private Body $body;

    private Institution $school;

    private Institution $hospital;

    protected function setUp(): void
    {
        parent::setUp();
        config(['platform.page_help' => true]);
        BodyContext::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->travelTo('2026-12-10 10:00:00');
        $this->body = Body::create(['name' => 'Archdiocese', 'type' => 'archdiocese', 'sector' => 'both']);
        $this->school = Institution::withoutBodyScope()->create(['body_id' => $this->body->id, 'name' => 'St Jerome', 'type' => 'school_secondary', 'system' => 'edutrustshsm']);
        $this->hospital = Institution::withoutBodyScope()->create(['body_id' => $this->body->id, 'name' => 'St Blaise', 'type' => 'health', 'system' => 'posinnova']);
    }

    private function in(string $panel, string $role = 'education_secretary'): self
    {
        $user = User::firstOrCreate(['email' => $role.'@example.test'], ['body_id' => $this->body->id, 'name' => 'Reader', 'password' => 'password', 'role' => $role]);
        $user->roles()->sync([Role::where('name', $role)->value('id')]);
        $this->actingAs($user);
        BodyContext::flush();
        $this->post(route('body.panel', $panel));

        return $this;
    }

    /** What a person reads: no tags, no scripts, and not the switch at the top that names the two panels. */
    private function read(string $url): string
    {
        $html = $this->get($url)->assertOk()->getContent();
        $html = preg_replace(['#<script\b.*?</script>#si', '#<style\b.*?</style>#si', '#<head>.*?</head>#si', '#<form[^>]*/body/panel/.*?</form>#si', '#<textarea\b.*?</textarea>#si'], ' ', $html);
        preg_match('#<main\b.*</main>#si', $html, $main);

        return html_entity_decode(strip_tags(str_replace('<', ' <', $main[0] ?? $html)), ENT_QUOTES);
    }

    /** @return list<string> */
    private function statisticsPages(IndicatorDataset $form, Indicator $line, Institution $institution): array
    {
        $pages = [route('body.indicators.index'), route('body.indicators.create')];
        foreach (['show', 'results', 'report', 'analyse', 'edit', 'indicators.create'] as $page) {
            $pages[] = route('body.indicators.'.$page, ['dataset' => $form]);
        }
        $pages[] = route('body.indicators.report', ['dataset' => $form, 'range' => 'custom', 'from' => '2026-09', 'to' => '2026-11']);
        $pages[] = route('body.indicators.analyse', ['dataset' => $form, 'view' => 'units']);
        $pages[] = route('body.indicators.analyse', ['dataset' => $form, 'view' => 'reporting']);
        $pages[] = route('body.indicators.results', ['dataset' => $form, 'indicator' => $line->id]);
        $pages[] = route('body.indicators.indicators.edit', [$form, $line]);
        $pages[] = route('body.indicators.entry', ['dataset' => $form, 'institution' => $institution]);

        return $pages;
    }

    private function form(string $sector, string $name): IndicatorDataset
    {
        $form = IndicatorDataset::withoutGlobalScopes()->create(['body_id' => $this->body->id, 'code' => 'FORM', 'name_en' => $name, 'name_fr' => $name, 'period_type' => 'monthly', 'sector' => $sector, 'is_active' => true]);
        foreach ([['A', 'integer', 'sex'], ['B', 'number', 'none']] as $i => [$code, $type, $by]) {
            $form->indicators()->create(['code' => $code, 'name_en' => 'Line '.$code, 'name_fr' => 'Ligne '.$code, 'value_type' => $type, 'scale' => $type === 'number' ? 1 : null, 'disaggregation' => $by, 'sort_order' => $i, 'is_active' => true]);
        }
        IndicatorDatasetAssignment::create(['indicator_dataset_id' => $form->id, 'body_id' => $this->body->id]);

        return $form;
    }

    public function test_no_help_in_the_schools_panel_speaks_of_a_health_service(): void
    {
        $this->in('schools');
        foreach (array_keys(PageHelp::all()) as $key) {
            [$route, $sector] = array_pad(explode('|', $key, 2), 2, null);
            // The Ministry's sets and the health pages open in the health panel only.
            if ($sector === 'health' && ! array_key_exists($route.'|schools', PageHelp::all()) || str_starts_with($route, 'admin.') || str_starts_with($route, 'body.health.') || str_starts_with($route, 'body.business.')) {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression(self::NOT_FOR_SCHOOLS, json_encode(PageHelp::for($route, 'schools'), JSON_UNESCAPED_UNICODE), "Health wording in the schools help of $route");
        }

        foreach (['guide', 'capabilities', 'indicators.index', 'indicators.show', 'indicators.results', 'indicators.report', 'indicators.analyse', 'indicators.entry', 'indicators.create', 'indicators.edit', 'indicators.indicators.create', 'indicators.indicators.edit'] as $page) {
            foreach (['schools' => self::NOT_FOR_SCHOOLS, 'health' => self::NOT_FOR_HEALTH] as $panel => $never) {
                $help = PageHelp::for('body.'.$page, $panel);
                $this->assertNotNull($help, "$page has help in the $panel panel");
                $this->assertDoesNotMatchRegularExpression($never, json_encode($help, JSON_UNESCAPED_UNICODE), "$page, $panel");
            }
        }
        $this->assertNull(PageHelp::for('body.indicators.starter.update', 'schools'), 'The Ministry\'s sets are not a school page.');
    }

    public function test_every_statistics_page_the_guide_and_what_they_send_keep_to_their_own_panel(): void
    {
        $this->in('schools');
        $form = $this->form('schools', 'Our form');
        foreach ([...$this->statisticsPages($form, $form->indicators[0], $this->school), route('body.guide'), route('body.capabilities')] as $url) {
            $this->assertDoesNotMatchRegularExpression(self::NOT_FOR_SCHOOLS, $this->read($url), $url);
        }

        $form->update(['sector' => 'health']);
        $this->in('health');
        foreach ([...$this->statisticsPages($form->fresh(), $form->indicators[0], $this->hospital), route('body.guide'), route('body.capabilities')] as $url) {
            $this->assertDoesNotMatchRegularExpression(self::NOT_FOR_HEALTH, $this->read($url), $url);
        }
    }

    public function test_the_guide_names_statistics_and_activity_for_those_who_may_open_them(): void
    {
        $this->in('schools', 'auditor');
        $this->get(route('body.guide'))->assertOk()->assertSee(route('body.indicators.index'))->assertSee(route('body.activity'))->assertSee('Who did what in this console');
        $this->in('schools');
        $page = $this->get(route('body.guide'))->assertOk()->assertSee('Your own forms: figures you ask your schools for')->assertSee('Are your own forms filled in?');
        if (! auth()->user()->can('audit.view')) {
            $page->assertDontSee(route('body.activity'));
        }
    }

    public function test_what_schools_send_names_every_part_and_says_what_a_missing_one_costs(): void
    {
        $this->in('schools');
        foreach (Capability::all() as $part) {
            $this->assertArrayHasKey($part, CapabilityText::names(), "$part has a name");
            $this->assertArrayHasKey($part, CapabilityText::without(), "$part says what is lost without it");
        }

        $second = Institution::withoutBodyScope()->create(['body_id' => Body::create(['name' => 'East Deanery', 'type' => 'deanery', 'parent_body_id' => $this->body->id])->id, 'name' => 'St Agnes', 'type' => 'school_primary', 'system' => 'none']);
        $this->school->capabilities()->create(['capability' => Capability::LEDGER, 'source' => 'observed', 'declared_at' => now(), 'first_seen_at' => now()]);
        BodyContext::flush();

        $this->get(route('body.capabilities'))->assertOk()
            ->assertSee('Statistics forms')->assertDontSee('indicators')
            ->assertSee('Not sent by 1 of the 2 schools.')->assertSee('Income, spending, result and cash cannot be shown there, and no total of money includes them.')
            ->assertSee('Not sent by any of the 2 schools.')
            ->assertSee('print-wide', false)->assertSee('class="stack', false);

        // One deanery alone, and every count with it.
        $this->get(route('body.capabilities', ['part' => $second->body_id]))->assertOk()->assertSee('St Agnes</a>', false)->assertDontSee('St Jerome</a>', false)->assertSee('Only East Deanery')->assertSee('Not sent yet.');
    }

    public function test_the_dhis2_code_is_asked_of_health_facilities_and_not_of_schools(): void
    {
        foreach (['schools' => $this->school, 'health' => $this->hospital] as $panel => $institution) {
            $this->in($panel, 'body_admin');
            $page = $this->get(route('body.manage.institutions.edit', $institution))->assertOk();
            $panel === 'schools' ? $page->assertDontSee('dhis2_code', false) : $page->assertSee('name="dhis2_code"', false);
        }
    }

    /**
     * In the Health panel only the rules that can bind a health facility are
     * listed, opened and offered: the schools' fees are neither read nor
     * switched off from there.
     */
    public function test_the_rules_of_the_health_panel_are_those_a_health_facility_can_have(): void
    {
        $rule = fn (string $title, array $more = []) => Regulation::withoutBodyScope()->create($more + ['body_id' => $this->body->id, 'area' => 'other', 'check_type' => Regulation::ATTESTATION, 'title' => $title, 'effective_from' => '2026-09-01']);
        $fees = $rule('Amounts for the whole archdiocese', ['area' => 'fees', 'check_type' => Regulation::FEE_SCHEDULE]);
        $fees->feeItems()->create(['level' => 'Form 1', 'category' => 'Tuition', 'amount' => '100000.00']);
        $meeting = $rule('PTA meets each term', ['applies_to' => 'school_secondary', 'area' => 'calendar']);
        $nurse = $rule('A nurse on duty at night', ['applies_to' => 'health']);
        $everybody = $rule('Fire drill once a year');

        // With the money or without it: a health facility has no fee schedule.
        foreach (['education_secretary', 'health_coordinator', 'body_admin'] as $role) {
            $this->in('health', $role);

            $list = $this->get(route('body.compliance.regulations.index'))->assertOk();
            $this->assertSame([$nurse->title, $everybody->title], $list->viewData('regulations')->pluck('title')->all(), $role);
            foreach ([route('body.compliance.index'), route('body.compliance.regulations.index'), route('body.compliance.regulations.create'), route('body.compliance.regulations.create', ['type' => 'attestation']),
                route('body.compliance.regulations.edit', $nurse), route('body.compliance.regulations.edit', $everybody), route('body.compliance.regulations.next', $nurse), route('body.compliance.show', [$nurse->id, $this->hospital]), route('body.capabilities')] as $url) {
                $text = $this->read($url);
                $this->assertDoesNotMatchRegularExpression(self::NOT_FOR_HEALTH, $text, $role.' '.$url);
                $this->assertDoesNotMatchRegularExpression('/\b(fees?|PTA|tuition|(?<!account )class)\b/i', $text, $role.' '.$url);
            }
            $this->assertStringContainsString('Hospitals, health centres and pharmacies', $this->read(route('body.compliance.regulations.create')));

            foreach ([$fees, $meeting] as $other) {
                $this->get(route('body.compliance.regulations.edit', $other))->assertNotFound();
                $this->get(route('body.compliance.regulations.next', $other))->assertNotFound();
                $this->post(route('body.compliance.regulations.toggle', $other))->assertNotFound();
                $this->post(route('body.compliance.regulations.copy', $other), ['title' => 'Next', 'effective_from' => '2027-09-01'])->assertNotFound();
                $this->assertTrue($other->refresh()->is_active);
            }
            $written = ['title' => 'Written in the health panel', 'area' => 'other', 'effective_from' => '2026-09-01'];
            $this->post(route('body.compliance.regulations.store'), $written + ['check_type' => 'fee_schedule', 'items' => [['level' => 'A', 'category' => 'B', 'amount' => '1']]])->assertSessionHasErrors('check_type');
            $this->post(route('body.compliance.regulations.store'), $written + ['check_type' => 'attestation', 'applies_to' => 'school_primary'])->assertSessionHasErrors('applies_to');
        }
        // A fee schedule for all of them is for all the schools, so no hospital is held to it.
        $this->get(route('body.compliance.show', [$fees->id, $this->hospital]))->assertNotFound();

        // In the Schools panel nothing is missing.
        $this->in('schools');
        $this->assertEqualsCanonicalizing(['Amounts for the whole archdiocese', 'PTA meets each term', 'Fire drill once a year'],
            $this->get(route('body.compliance.regulations.index'))->assertOk()->viewData('regulations')->pluck('title')->reject(fn ($t) => $t === $nurse->title)->values()->all());
        $this->get(route('body.compliance.regulations.edit', $fees))->assertOk();
        $this->get(route('body.compliance.show', [$fees->id, $this->school]))->assertOk()->assertSee('Tuition');
        $this->get(route('body.compliance.regulations.create'))->assertOk()->assertSee('New fee schedule')->assertSee('Nursery and primary schools');
    }

    /** Adding a hospital from the Schools panel saved it, then said "This page does not exist". */
    public function test_a_new_institution_opens_in_the_panel_of_its_own_kind(): void
    {
        $form = ['body_id' => $this->body->id, 'system' => 'posinnova', 'connectivity_mode' => 'push', 'contract_version' => \EdutrustPay\Contract\ContractVersion::CURRENT, 'is_active' => 1];

        $this->in('schools', 'body_admin')->followingRedirects()
            ->post(route('body.manage.institutions.store'), $form + ['name' => 'St Vitus Health Centre', 'type' => 'health'])
            ->assertOk()->assertSee('St Vitus Health Centre has been added.');
        $this->assertTrue(\App\Support\Sector::isHealth());

        $this->followingRedirects()->post(route('body.manage.institutions.store'), ['system' => 'edutrustshsm'] + $form + ['name' => 'St Bede College', 'type' => 'school_secondary'])
            ->assertOk()->assertSee('St Bede College has been added.');
        $this->assertTrue(\App\Support\Sector::isSchools());

        // A type put right takes the reader along too.
        $school = Institution::withoutBodyScope()->where('name', 'St Bede College')->firstOrFail();
        $this->followingRedirects()->put(route('body.manage.institutions.update', $school), $form + ['name' => 'St Bede Clinic', 'type' => 'health'])
            ->assertOk()->assertSee('St Bede Clinic');
        $this->assertTrue(\App\Support\Sector::isHealth());
    }

    /** "All schools", chosen in the Schools panel, also bound every hospital: a PTA meeting stood on the hospital's board. */
    public function test_a_rule_for_all_schools_binds_no_hospital_and_one_for_all_facilities_no_school(): void
    {
        $write = fn (array $more) => $this->post(route('body.compliance.regulations.store'), $more + ['area' => 'other', 'check_type' => 'attestation', 'effective_from' => '2026-09-01'])->assertRedirect()->assertSessionHasNoErrors();
        $chosen = fn () => $this->get(route('body.compliance.regulations.create', ['type' => 'attestation']))->assertOk()->getContent();

        $this->in('schools');
        $this->assertMatchesRegularExpression('/<option value="schools"\s+selected[^>]*>\s*All schools/', $chosen());
        $write(['title' => 'PTA meets each term', 'applies_to' => 'schools']);
        $write(['title' => 'Fire drill once a year', 'applies_to' => '']);
        $this->in('health');
        $this->assertMatchesRegularExpression('/<option value="health"\s+selected/', $chosen());
        $write(['title' => 'A nurse on duty at night', 'applies_to' => 'health']);
        $this->post(route('body.compliance.regulations.store'), ['title' => 'x', 'area' => 'other', 'check_type' => 'attestation', 'effective_from' => '2026-09-01', 'applies_to' => 'schools'])->assertSessionHasErrors('applies_to');

        $here = fn () => $this->get(route('body.compliance.index'))->assertOk()->viewData('regulations')->pluck('title')->sort()->values()->all();
        $this->assertSame(['A nurse on duty at night', 'Fire drill once a year'], $here());
        $this->get(route('body.compliance.regulations.index'))->assertSee('All institutions')->assertDontSee('PTA');
        $this->in('schools');
        $this->assertSame(['Fire drill once a year', 'PTA meets each term'], $here());
        $this->get(route('body.compliance.regulations.index'))->assertSee('All institutions')->assertSee('All schools')->assertDontSee('A nurse on duty');

        // One written before, for everybody, can be put right: it is offered.
        $rule = Regulation::where('title', 'Fire drill once a year')->firstOrFail();
        $this->put(route('body.compliance.regulations.update', $rule), ['title' => $rule->title, 'area' => 'other', 'check_type' => 'attestation', 'effective_from' => '2026-09-01', 'applies_to' => 'schools'])->assertSessionHasNoErrors();
        $this->in('health');
        $this->assertSame(['A nurse on duty at night'], $here());
        $this->get(route('body.compliance.index'))->assertDontSee('Fire drill');
    }

    public function test_setting_up_a_hospital_speaks_of_no_bursar_and_no_class(): void
    {
        $this->in('health', 'body_admin');

        foreach ([route('body.manage.institutions.show', $this->hospital), route('body.manage.institutions.edit', $this->hospital)] as $url) {
            $this->assertDoesNotMatchRegularExpression('/\b(bursars?|bursary|pupils?|principals?|deaner(y|ies)|students per class)\b/i', $this->read($url), $url);
        }

        // At a school they are his words.
        $this->in('schools', 'body_admin');
        $this->get(route('body.manage.institutions.show', $this->school))->assertOk()->assertSee('Bursar trained')->assertSee('e.g. bursary computer');
    }
}
