<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyInstitutionSignature as Sig;
use App\Models\Body;
use App\Models\Indicator;
use App\Services\IndicatorService;
use App\Models\IndicatorDataset;
use App\Models\IndicatorDatasetAssignment;
use App\Models\IndicatorSubmission;
use App\Models\Institution;
use App\Models\InstitutionCredential;
use App\Models\Role;
use App\Models\User;
use App\Support\BodyContext;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Indicators;
use EdutrustPay\Contract\PayloadBuilder;
use EdutrustPay\Contract\Signer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A diocesan health director defines his indicators, every facility pulls them
 * signed, reports them in its monthly report or has them typed in, and he sees
 * who has reported, the totals and their trend, and downloads them.
 */
class IndicatorsTest extends TestCase
{
    use RefreshDatabase;

    private Body $body;

    private Institution $hospital;

    private Institution $clinic;

    private array $key;

    protected function setUp(): void
    {
        parent::setUp();
        BodyContext::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->body = Body::create(['name' => 'Catholic Health Service', 'type' => 'health_services']);
        $this->hospital = Institution::withoutBodyScope()->create(['body_id' => $this->body->id, 'name' => 'St Blaise Hospital', 'type' => 'health', 'system' => 'posinnova', 'contact_name' => 'Sr Mary', 'contact_phone' => '+237600000001']);
        $this->clinic = Institution::withoutBodyScope()->create(['body_id' => $this->body->id, 'name' => 'Njinikom Health Centre', 'type' => 'health', 'system' => 'none']);
        $this->key = InstitutionCredential::issue($this->hospital, 'Test');
    }

    private function as(string $role, ?Institution $institution = null): User
    {
        $user = User::firstOrCreate(['email' => $role.'@example.test'], ['body_id' => $this->body->id, 'institution_id' => $institution?->id, 'name' => ucfirst($role), 'password' => 'password', 'role' => $role]);
        $user->roles()->sync([Role::where('name', $role)->value('id')]);
        $this->actingAs($user);
        BodyContext::flush();

        return $user;
    }

    private function headers(string $signed): array
    {
        $timestamp = now()->toIso8601String();

        return [
            'HTTP_'.str_replace('-', '_', strtoupper(Sig::KEY_HEADER)) => $this->key['credential']->key_id,
            'HTTP_'.str_replace('-', '_', strtoupper(Sig::TIMESTAMP_HEADER)) => $timestamp,
            'HTTP_'.str_replace('-', '_', strtoupper(Sig::SIGNATURE_HEADER)) => Signer::signRaw($signed, $timestamp, $this->key['secret']),
            'CONTENT_TYPE' => 'application/json',
        ];
    }

    private function loadStarter(): IndicatorDataset
    {
        $this->as('education_secretary');
        $this->post(route('body.indicators.starter'))->assertRedirect();

        return IndicatorDataset::withoutGlobalScopes()->where('code', 'CHS-MONTHLY')->sole();
    }

    private function pullCatalogue(): array
    {
        $response = $this->call('GET', '/api/v1/indicators', [], [], [], $this->headers(Indicators::signedTarget('GET', Indicators::CATALOGUE_PATH)));
        $response->assertOk();

        return json_decode($response->getContent(), true);
    }

    private function report(string $version, array $values): array
    {
        return PayloadBuilder::for($this->hospital->uuid, '2026-11')
            ->status('provisional')->sequence(1)->generatedAt(now()->toIso8601String())->currency('XAF')
            ->indicators($version, ['CHS-MONTHLY' => $values])
            ->build();
    }

    private function send(array $payload)
    {
        $json = Canonical::encode($payload);

        return $this->call('POST', '/api/v1/reports', [], [], [], $this->headers($json), $json);
    }

    public function test_the_starter_set_is_loaded_and_only_the_service_set_goes_to_everyone(): void
    {
        $chs = $this->loadStarter();

        $this->assertSame(31, $chs->indicators()->count());
        $this->assertSame(2, IndicatorDataset::withoutGlobalScopes()->count());
        $this->assertSame(['Njinikom Health Centre', 'St Blaise Hospital'], $chs->assignedInstitutions()->pluck('name')->all());
        $this->assertCount(0, IndicatorDataset::withoutGlobalScopes()->where('code', 'GF-MALARIA')->sole()->assignedInstitutions());
    }

    public function test_a_facility_pulls_its_catalogue_signed_on_the_method_and_path(): void
    {
        $this->loadStarter();
        $catalogue = $this->pullCatalogue();

        $this->assertSame(['CHS-MONTHLY'], array_column($catalogue['datasets'], 'code'), 'The project set is not assigned to it.');
        $this->assertSame(Indicators::catalogueVersion($catalogue['datasets']), $catalogue['catalogue_version']);
        $this->assertSame([], Indicators::catalogueErrors($catalogue['datasets']));

        // Signed as if it had a body, it is refused.
        $this->call('GET', '/api/v1/indicators', [], [], [], $this->headers(''))->assertStatus(401);
    }

    public function test_indicators_in_a_report_are_checked_against_their_catalogue_and_recorded(): void
    {
        $chs = $this->loadStarter();
        $version = $this->pullCatalogue()['catalogue_version'];

        $this->send($this->report($version, [
            'OPD.ALL' => ['value' => 120, 'by' => ['m' => 50, 'f' => 68, 'x' => 2], 'reason' => null, 'source' => 'auto'],
            'MAL.POS' => ['value' => 37, 'by' => null, 'reason' => null, 'source' => 'auto'],
            'FIN.OCCUPANCY' => ['value' => '64.5', 'by' => null, 'reason' => null, 'source' => 'auto'],
        ]))->assertStatus(202);

        $submission = IndicatorSubmission::withoutGlobalScopes()->sole();
        $this->assertSame(['complete', 'report', '2026-11'], [$submission->status, $submission->channel, $submission->period]);
        $this->assertCount(3, $submission->values);

        // Against a catalogue never served, or broken down the wrong way, it is refused.
        $this->send($this->report('sha256:'.str_repeat('a', 64), ['MAL.POS' => ['value' => 1, 'by' => null, 'reason' => null, 'source' => 'auto']]))
            ->assertStatus(422)->assertJsonFragment(['error' => 'invalid_indicators']);
        $wrong = $this->send($this->report($version, ['MAL.POS' => ['value' => 3, 'by' => ['m' => 1, 'f' => 2, 'x' => 0], 'reason' => null, 'source' => 'auto']]));
        $wrong->assertStatus(422);
        $this->assertStringContainsString('has no breakdown', $wrong->getContent());

        // The director sees who reported, the totals, and can download them.
        $this->as('education_secretary');
        $this->get(route('body.indicators.index', ['period' => '2026-11']))->assertOk()->assertSeeInOrder(['CHS-MONTHLY', '1', 'of 2']);
        $this->get(route('body.indicators.show', ['dataset' => $chs, 'period' => '2026-11']))->assertOk()
            ->assertSeeInOrder(['Njinikom Health Centre', 'not yet']);
        $this->get(route('body.indicators.results', ['dataset' => $chs, 'period' => '2026-11']))->assertOk()
            ->assertSee('Not in these totals, because they have not reported November 2026: Njinikom Health Centre')
            ->assertSeeInOrder(['All consultations', '120', 'Malaria tests positive', '37'], false);

        $book = $this->workbook($this->get(route('body.indicators.export', ['dataset' => $chs, 'period' => '2026-11']))
            ->assertOk()->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')->streamedContent());
        $this->assertSame(['About this file', 'Report', 'Sex and age', 'By facility', 'Who reported'], array_keys($book));
        $this->assertWorkbookRow($book['About this file'], ['Reports received', '1 of 2 facilities (50%).']);
        $this->assertWorkbookRow($book['Report'], ['All consultations (new and returning)', 120, 'added up', 1]);
        $this->assertWorkbookRow($book['By facility'], ['St Blaise Hospital', 'Catholic Health Service', 'complete', 'not recorded', 120]);
        $this->assertWorkbookRow($book['By facility'], ['Njinikom Health Centre', 'Catholic Health Service', 'not sent']);
        $this->assertWorkbookRow($book['Who reported'], ['Njinikom Health Centre', 'Catholic Health Service', 'not sent', '0 of 1']);
    }

    public function test_a_facility_with_no_computer_has_its_figures_typed_in_and_blanks_stay_missing(): void
    {
        $chs = $this->loadStarter();
        $opd = $chs->indicators()->where('code', 'OPD.ALL')->sole();
        $mal = $chs->indicators()->where('code', 'MAL.POS')->sole();

        $this->get(route('body.indicators.entry', ['dataset' => $chs, 'institution' => $this->clinic, 'period' => '2026-11']))->assertOk()->assertSee('All consultations');

        $this->post(route('body.indicators.entry.save', ['dataset' => $chs, 'institution' => $this->clinic, 'period' => '2026-11']), [
            'v' => [$opd->id => ['m' => '10', 'f' => '14', 'x' => ''], $mal->id => '6'],
        ])->assertRedirect();

        $submission = IndicatorSubmission::withoutGlobalScopes()->where('institution_id', $this->clinic->id)->sole();
        $values = $submission->values->keyBy('indicator_id');

        $this->assertSame(['partial', 'console'], [$submission->status, $submission->channel], 'Everything left blank is "not recorded".');
        $this->assertSame('24', \App\Http\Controllers\Body\IndicatorController::plain($values[$opd->id]->value));
        $this->assertSame(['f' => 14, 'm' => 10, 'x' => 0], collect($values[$opd->id]->by)->sortKeys()->all());
        $this->assertNull($values->firstWhere('indicator.code', 'COM.OUTREACH')?->value);

        // A facility's own contact may type in only its own figures.
        $this->as('institution_liaison', $this->hospital);
        // Another facility is out of its sight altogether: refused or not even found.
        $this->assertContains($this->get(route('body.indicators.entry', ['dataset' => $chs, 'institution' => $this->clinic, 'period' => '2026-11']))->status(), [403, 404]);
    }

    public function test_a_line_marked_not_applicable_is_answered_and_leaves_the_month_complete(): void
    {
        $chs = $this->loadStarter();
        $v = [];
        $missing = [];
        foreach ($chs->indicators()->get() as $line) {
            if ($line->code === 'FIN.OCCUPANCY') {
                $missing[$line->id] = 'not_applicable';
            } else {
                $v[$line->id] = $line->cells() === [] ? '0' : array_fill_keys($line->cells(), '0');
            }
        }

        $this->post(route('body.indicators.entry.save', ['dataset' => $chs, 'institution' => $this->clinic, 'period' => '2026-11']), ['v' => $v, 'missing' => $missing])
            ->assertSessionHas('success', 'Saved for November 2026. Every figure is filled in.');

        $submission = IndicatorSubmission::withoutGlobalScopes()->where('institution_id', $this->clinic->id)->sole();
        $this->assertSame('complete', $submission->status, 'No beds, so no occupancy rate: answered, not a gap.');
        $occupancy = $submission->values->firstWhere('indicator.code', 'FIN.OCCUPANCY');
        $this->assertSame([null, 'not_applicable'], [$occupancy->value, $occupancy->reason], 'Still missing, never zero.');
    }

    private function typeIn(IndicatorDataset $dataset, Institution $institution, array $byCode)
    {
        $ids = $dataset->indicators()->pluck('id', 'code');
        $v = [];
        foreach ($byCode as $code => $value) {
            $v[$ids[$code]] = $value;
        }

        return $this->post(route('body.indicators.entry.save', ['dataset' => $dataset, 'institution' => $institution, 'period' => '2026-11']), ['v' => $v]);
    }

    public function test_figures_that_break_a_check_are_saved_and_flagged_never_refused(): void
    {
        $chs = $this->loadStarter();
        $sentences = $chs->validationRules()->with(['left', 'right'])->get()->map->sentence()->all();
        $this->assertCount(9, $sentences);
        $this->assertFalse($chs->validationRules()->whereHas('left', fn ($q) => $q->where('code', 'MAT.ANC4'))->exists(), 'ANC4 visits are no part of the same month\'s ANC1.');
        $this->assertTrue(collect($sentences)->contains(fn ($s) => str_contains($s, 'Babies born under 2.5 kg')), 'Low birth weight against live births.');
        $this->assertFalse($chs->validationRules()->whereHas('left', fn ($q) => $q->where('code', 'MAT.LIVEBIRTH'))->exists(), 'Live births may pass deliveries: twins.');

        $this->typeIn($chs, $this->clinic, ['MAL.TESTED' => '5', 'MAL.POS' => '9'])
            ->assertRedirect()->assertSessionHas('broken', fn ($lines) => count($lines) === 1 && str_contains($lines[0], '(9 / 5)'));
        $this->assertSame(1, IndicatorSubmission::withoutGlobalScopes()->count(), 'Saved all the same.');

        $this->get(route('body.indicators.show', ['dataset' => $chs, 'period' => '2026-11']))->assertOk()->assertSee('1 check broken');

        // The director adds and removes a check of his own; both are audited.
        $ids = $chs->indicators()->pluck('id', 'code');
        $this->post(route('body.indicators.rules.store', $chs), ['left_indicator_id' => $ids['HOSP.REFOUT'], 'operator' => '<=', 'right_indicator_id' => $ids['OPD.ALL']])->assertRedirect();
        $rule = $chs->validationRules()->latest('id')->first();
        $this->assertSame($ids['HOSP.REFOUT'], $rule->left_indicator_id);
        $this->delete(route('body.indicators.rules.destroy', [$chs, $rule]))->assertRedirect();
        $this->assertSame(9, $chs->validationRules()->count());
        $this->assertSame(2, \App\Models\AuditLog::whereIn('action', ['indicator.rule_added', 'indicator.rule_removed'])->count());
    }

    public function test_on_time_counts_only_once_a_due_day_is_set(): void
    {
        $chs = $this->loadStarter();
        $this->assertNull($chs->due_day, 'Unset until the service or the district states it.');
        $this->assertNull($chs->deadline('2026-11'));

        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-08 10:00'));
        $this->typeIn($chs, $this->clinic, ['OPD.NEW' => '3']);
        $this->get(route('body.indicators.show', ['dataset' => $chs, 'period' => '2026-11']))->assertOk()
            ->assertSee('Set a due day on the dataset')->assertDontSee('late');

        $chs->update(['due_day' => 5]);
        $this->get(route('body.indicators.show', ['dataset' => $chs, 'period' => '2026-11']))->assertOk()
            ->assertSee('on time 0%')->assertSee('late');
        $chs->update(['due_day' => 10]);
        $this->assertSame(1, app(\App\Services\IndicatorService::class)->completeness($chs->fresh(), '2026-11')['on_time']);
    }

    public function test_the_data_set_report_covers_several_months_each_line_read_as_it_counts(): void
    {
        $chs = $this->loadStarter();
        $line = fn (string $code, string $type, array $rule) => $chs->indicators()->create(['code' => $code, 'name_en' => $code, 'name_fr' => $code, 'value_type' => $type, 'scale' => $type === 'number' ? 1 : null, 'disaggregation' => 'none', 'rule' => ['rule_version' => 1] + $rule, 'sort_order' => 900, 'is_active' => true]);
        $line('ORS.OPEN', 'integer', ['kind' => 'stock', 'product_tag' => 'ors', 'measure' => 'opening']);
        $line('ORS.CLOSE', 'integer', ['kind' => 'stock', 'product_tag' => 'ors', 'measure' => 'closing']);
        $line('ORS.CMM', 'number', ['kind' => 'stock', 'product_tag' => 'ors', 'measure' => 'cmm']);
        $line('BEDS', 'integer', ['kind' => 'beds_available']);

        $record = app(IndicatorService::class);
        $month = fn (int $cases, int $open, int $close, string $cmm, int $beds) => [
            'MAL.POS' => ['value' => $cases, 'by' => null, 'reason' => null, 'source' => 'auto'],
            'ORS.OPEN' => ['value' => $open, 'by' => null, 'reason' => null, 'source' => 'auto'],
            'ORS.CLOSE' => ['value' => $close, 'by' => null, 'reason' => null, 'source' => 'auto'],
            'ORS.CMM' => ['value' => $cmm, 'by' => null, 'reason' => null, 'source' => 'auto'],
            'BEDS' => ['value' => $beds, 'by' => null, 'reason' => null, 'source' => 'auto'],
        ];
        $record->record($this->hospital, $chs->fresh(), '2026-09', $month(10, 100, 80, '20.0', 40), 'report');
        $record->record($this->hospital, $chs->fresh(), '2026-10', $month(20, 80, 50, '30.0', 40), 'report');
        $record->record($this->hospital, $chs->fresh(), '2026-11', $month(30, 50, 120, '40.0', 42), 'report');
        $record->record($this->clinic, $chs->fresh(), '2026-11', $month(5, 10, 7, '3.0', 6), 'console');

        $this->as('education_secretary');
        $totals = fn (array $query) => $this->get(route('body.indicators.report', ['dataset' => $chs] + $query))->assertOk();
        $value = fn (string $code, array $query) => app(IndicatorService::class)->totalsOver($chs, \App\Support\MonthRange::custom($query[0], $query[1])->months(), collect([$this->hospital->id, $this->clinic->id]))[$chs->indicators()->where('code', $code)->value('id')]['total'];

        // September to November: cases added up; opening stock the first month's, closing the last's,
        // the monthly consumption averaged, beds the last month's; each facility first, then added up.
        $this->assertSame(65.0, (float) $value('MAL.POS', ['2026-09', '2026-11']));
        $this->assertSame(110.0, (float) $value('ORS.OPEN', ['2026-09', '2026-11']), '100 at St Blaise in September, 10 at the clinic in November.');
        $this->assertSame(127.0, (float) $value('ORS.CLOSE', ['2026-09', '2026-11']));
        $this->assertSame(33.0, (float) $value('ORS.CMM', ['2026-09', '2026-11']), '(20 + 30 + 40) / 3 + 3.');
        $this->assertSame(48.0, (float) $value('BEDS', ['2026-09', '2026-11']));

        $totals(['range' => 'custom', 'from' => '2026-09', 'to' => '2026-11'])
            ->assertSee('September 2026 – November 2026')
            ->assertSee('Over 3 months, facilities sent 4 of the 6 monthly reports expected (67%).')
            ->assertSee('at the end')->assertSee('at the start')->assertSee('monthly average')->assertSee('Last quarter')
            ->assertSee('They come from 2 of 2 facilities.');
        // The same form for the same months, in the hospital's own system.
        $this->hospital->update(['endpoint' => 'https://pos.innovakickstarter.com/oversight/15']);
        $totals(['range' => 'custom', 'from' => '2026-09', 'to' => '2026-11'])
            ->assertSee('This form for these dates in the facility')
            ->assertSee('https://pos.innovakickstarter.com/oversight/15/statistics/CHS-MONTHLY?start_date=2026-09-01&amp;end_date=2026-11-30', false);

        // A link naming one month still opens that month alone.
        $totals(['period' => '2026-11'])->assertSee('Reporting rate 2 of 2')->assertDontSee('Over 3 months');

        // The DHIS2 export gives each month its own values, never a total.
        $chs->update(['dhis2_code' => 'DS_CHS']);
        $this->hospital->update(['dhis2_code' => 'OU_BLAISE']);
        $chs->indicators()->where('code', 'MAL.POS')->update(['dhis2_code' => 'DE_MAL_POS']);
        $json = $this->get(route('body.indicators.dhis2', ['dataset' => $chs, 'format' => 'json', 'range' => 'custom', 'from' => '2026-09', 'to' => '2026-11', 'unit' => 'i'.$this->hospital->id]))->assertOk()->json();
        $this->assertArrayNotHasKey('period', $json);
        $this->assertSame(['202609' => '10', '202610' => '20', '202611' => '30'], collect($json['dataValues'])->where('dataElement', 'DE_MAL_POS')->pluck('value', 'period')->all());

        // Analyse reads closing stock the same way, not as twelve closings added up.
        $close = 'i'.$chs->indicators()->where('code', 'ORS.CLOSE')->value('id');
        $page = $this->get(route('body.indicators.analyse', ['dataset' => $chs, 'item' => $close, 'range' => 'custom', 'from' => '2026-09', 'to' => '2026-11']))->assertOk();
        $this->assertStringContainsString('3 months: 127, from 2 of 2 facilities.', $page->getContent());
    }

    public function test_the_data_set_report_says_from_how_many_facilities_a_figure_comes_and_the_export_does_not_change(): void
    {
        $third = Institution::withoutBodyScope()->create(['body_id' => $this->body->id, 'name' => 'St Monica Clinic', 'type' => 'health', 'system' => 'none']);
        $chs = $this->loadStarter();
        $chs->indicators()->where('code', 'MAL.POS')->update(['dhis2_code' => 'DE_MAL_POS']);
        $this->hospital->update(['dhis2_code' => 'OU_BLAISE']);
        $record = fn (Institution $i, string $month, array $values) => app(IndicatorService::class)->record($i, $chs->fresh(), $month, array_map(fn ($v) => ['value' => $v, 'by' => null, 'reason' => $v === null ? 'not_applicable' : null, 'source' => 'manual'], $values), 'console');
        foreach (['2026-09', '2026-10', '2026-11'] as $month) {
            $record($this->hospital, $month, ['MAL.POS' => 10, 'MAL.TESTED' => 40]);
        }
        $record($this->clinic, '2026-11', ['MAL.POS' => 5, 'MAL.TESTED' => null]);
        $this->as('education_secretary');
        $over = ['dataset' => $chs, 'range' => 'custom', 'from' => '2026-09', 'to' => '2026-11'];

        // St Monica gave nothing: four reports of nine do not say that they come from two of three.
        $page = $this->get(route('body.indicators.report', $over))->assertOk()
            ->assertSee('facilities sent 4 of the 9 monthly reports expected (44%).')->assertSee('They come from 2 of 3 facilities.')->getContent();
        $this->assertSame(1, substr_count($page, 'from 2 of 3 facilities'), 'Said once: a line both gave does not repeat it.');
        $this->assertSame(1, substr_count($page, 'from 1 of 3 facilities, does not apply to 1'));
        $this->assertDoesNotMatchRegularExpression('/school|pupil/i', strip_tags($page));

        // One month says it for the line alone, and one facility is not "1 of 1".
        $this->get(route('body.indicators.report', ['dataset' => $chs, 'period' => '2026-11']))->assertOk()->assertSee('Reporting rate 2 of 3')->assertSee('from 1 of 3 facilities')->assertDontSee('They come from');
        $this->get(route('body.indicators.report', $over + ['unit' => 'i'.$this->clinic->id]))->assertOk()->assertSee('· does not apply')->assertDontSee('of 1 facilities');

        // The export carries each month's own figure, and nothing about how many gave it.
        $json = $this->get(route('body.indicators.dhis2', $over + ['format' => 'json']))->assertOk()->json();
        $this->assertSame(['completeDate', 'dataValues', 'unmapped'], collect(array_keys($json))->reject('dataSet')->sort()->values()->all());
        $this->assertSame([['dataElement', 'period', 'orgUnit', 'categoryOptionCombo', 'value']], collect($json['dataValues'])->map(fn ($row) => array_keys($row))->unique()->values()->all());
        $this->assertSame(['202609' => '10', '202610' => '10', '202611' => '10'], collect($json['dataValues'])->pluck('value', 'period')->all());
    }

    public function test_the_dhis2_export_uses_only_codes_someone_entered(): void
    {
        $chs = $this->loadStarter();
        $this->typeIn($chs, $this->clinic, ['OPD.ALL' => ['m' => '4', 'f' => '6', 'x' => ''], 'MAL.POS' => '2']);

        // No codes yet: nothing exported, and the page says what is missing.
        $json = $this->get(route('body.indicators.dhis2', ['dataset' => $chs, 'format' => 'json', 'period' => '2026-11']))->assertOk()->json();
        $this->assertSame([], $json['dataValues']);
        $this->assertSame(['Njinikom Health Centre'], $json['unmapped']['orgUnits']);
        $this->get(route('body.indicators.report', ['dataset' => $chs, 'period' => '2026-11']))->assertOk()
            ->assertSee('Codes are never guessed')->assertSee('Reporting rate 1 of 2');

        $this->clinic->update(['dhis2_code' => 'OU_NJINIKOM']);
        $chs->indicators()->where('code', 'MAL.POS')->update(['dhis2_code' => 'DE_MAL_POS']);
        $chs->indicators()->where('code', 'OPD.ALL')->update(['dhis2_code' => 'DE_OPD_ALL']);
        $chs->update(['dhis2_code' => 'DS_CHS', 'dhis2_coc_map' => ['f' => 'COC_F']]);

        $json = $this->get(route('body.indicators.dhis2', ['dataset' => $chs, 'format' => 'json', 'period' => '2026-11']))->assertOk()->json();
        $this->assertSame('DS_CHS', $json['dataSet']);
        $this->assertSame('202611', $json['period']);
        $this->assertEqualsCanonicalizing([
            ['dataElement' => 'DE_MAL_POS', 'period' => '202611', 'orgUnit' => 'OU_NJINIKOM', 'categoryOptionCombo' => '', 'value' => '2'],
            ['dataElement' => 'DE_OPD_ALL', 'period' => '202611', 'orgUnit' => 'OU_NJINIKOM', 'categoryOptionCombo' => 'COC_F', 'value' => '6'],
        ], $json['dataValues']);
        $this->assertEqualsCanonicalizing(['m', 'x'], $json['unmapped']['cells'], 'Cells nobody mapped are left out.');

        $csv = $this->get(route('body.indicators.dhis2', ['dataset' => $chs, 'format' => 'csv', 'period' => '2026-11']))->assertOk()->streamedContent();
        $this->assertStringStartsWith('dataelement,period,orgunit,categoryoptioncombo,attributeoptioncombo,value,', $csv);
        $this->assertStringContainsString('DE_MAL_POS,202611,OU_NJINIKOM,,,2,edutrustpay', $csv);

        // The report for one facility only.
        $this->get(route('body.indicators.report', ['dataset' => $chs, 'period' => '2026-11', 'unit' => 'i'.$this->hospital->id]))->assertOk()
            ->assertSee('St Blaise Hospital')->assertSee('Reporting rate 0 of 1');
    }

    public function test_age_groups_are_read_as_forms_print_them(): void
    {
        $c = \App\Http\Controllers\Body\IndicatorController::class;

        $this->assertSame([
            ['key' => '0_59m', 'from' => [0, 'm'], 'to' => [60, 'm']],
            ['key' => '5_14y', 'from' => [5, 'y'], 'to' => [15, 'y']],
            ['key' => '15yp', 'from' => [15, 'y'], 'to' => null],
        ], $c::parseAgeGroups("0-59m\n5-14y\n15y+"));
        $this->assertSame(['lt18m', '18m_4y', '50yp'], array_column($c::parseAgeGroups('<18m, 18m-4y, ≥50y'), 'key'));
        $this->assertSame("0m-59m\n5y-14y\n15y+", $c::ageGroupsText(['age_groups' => $c::parseAgeGroups("0-59m\n5-14y\n15y+")]));
        $this->assertSame([], \EdutrustPay\Contract\Indicators::breakdownErrors(['sex' => false, 'pregnancy' => false, 'age_groups' => $c::parseAgeGroups('<18m, 18m-4y, 5y-9y, 10y+')]));

        $this->expectException(\InvalidArgumentException::class);
        $c::parseAgeGroups('five to fourteen');
    }

    /** An RMA-style dataset built on the form: its own ages by sex, a choice, a quarterly line. */
    private function rmaDataset(): IndicatorDataset
    {
        $this->as('education_secretary');
        $this->post(route('body.indicators.store'), ['code' => 'RMA2', 'name_en' => 'Monthly activity report', 'name_fr' => 'Rapport mensuel', 'is_active' => '1'])->assertRedirect();
        $rma = IndicatorDataset::withoutGlobalScopes()->where('code', 'RMA2')->sole();

        $this->post(route('body.indicators.indicators.store', $rma), [
            'code' => 'RMA.CONS', 'name_en' => 'New consultations', 'name_fr' => 'Nouvelles consultations', 'value_type' => 'integer',
            'disaggregation' => 'custom', 'by_sex' => '1', 'by_pregnancy' => '0', 'age_groups' => "0-59m\n5-14y\n15y+", 'frequency' => 'monthly',
            'rule' => '{"rule_version": 2, "kind": "consultations", "case": "new"}',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('body.indicators.indicators.store', $rma), [
            'code' => 'RMA.LAB', 'name_en' => 'Laboratory', 'name_fr' => 'Laboratoire', 'value_type' => 'option', 'disaggregation' => 'none',
            'options' => "functional: Functional / Fonctionnel\nnot_functional: Not functional / Non fonctionnel", 'frequency' => 'monthly',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('body.indicators.indicators.store', $rma), [
            'code' => 'RMA.ART', 'name_en' => 'On antiretrovirals', 'name_fr' => 'Sous ARV', 'value_type' => 'integer', 'disaggregation' => 'sex', 'frequency' => 'quarterly',
        ])->assertRedirect()->assertSessionHasNoErrors();

        // A rule the registry does not know, or a breakdown with a gap, is refused with the reason.
        $this->post(route('body.indicators.indicators.store', $rma), ['code' => 'RMA.X', 'name_en' => 'x', 'name_fr' => 'x', 'value_type' => 'integer', 'disaggregation' => 'none', 'rule' => '{"rule_version": 2, "kind": "guess"}'])
            ->assertSessionHasErrors(['rule' => 'The rule has an unknown rule kind "guess".']);
        $this->post(route('body.indicators.indicators.store', $rma), ['code' => 'RMA.Y', 'name_en' => 'y', 'name_fr' => 'y', 'value_type' => 'integer', 'disaggregation' => 'custom', 'age_groups' => "0-4y\n6y+"])
            ->assertSessionHasErrors('age_groups');

        IndicatorDatasetAssignment::create(['indicator_dataset_id' => $rma->id, 'body_id' => $this->body->id]);

        $this->get(route('body.indicators.indicators.create', $rma))->assertOk()->assertSee('Its own breakdown')->assertSee('antenatal_visits');
        $this->get(route('body.indicators.indicators.edit', [$rma, $rma->indicators()->where('code', 'RMA.CONS')->sole()]))->assertOk()->assertSee("0m-59m\n5y-14y\n15y+", false);
        $this->get(route('body.indicators.show', $rma))->assertOk()->assertSee('sex and age')->assertSee('one of 2 options')->assertSee('quarterly');

        return $rma->fresh();
    }

    private function rmaReport(string $version, string $period, array $values): array
    {
        return PayloadBuilder::for($this->hospital->uuid, $period)
            ->status('provisional')->sequence(1)->generatedAt(now()->toIso8601String())->currency('XAF')
            ->indicators($version, ['RMA2' => $values])
            ->build();
    }

    public function test_a_1_7_dataset_reaches_only_an_institution_at_1_7_and_its_report_is_checked(): void
    {
        $rma = $this->rmaDataset();
        $this->assertSame(['0_59m', '5_14y', '15yp'], array_column($rma->indicators->firstWhere('code', 'RMA.CONS')->breakdown['age_groups'], 'key'));

        $this->hospital->update(['contract_version' => '1.6']);
        $this->assertSame([], $this->pullCatalogue()['datasets'], 'A 1.6 system could not read it.');

        $this->hospital->update(['contract_version' => '1.7']);
        $catalogue = $this->pullCatalogue();
        $this->assertSame([], Indicators::catalogueErrors($catalogue['datasets']));
        $served = collect($catalogue['datasets'][0]['indicators'])->keyBy('code');
        $this->assertSame('quarterly', $served['RMA.ART']['frequency']);
        $this->assertSame(['functional', 'not_functional'], array_column($served['RMA.LAB']['options'], 'code'));
        $this->assertCount(12, Indicators::cells('custom', $served['RMA.CONS']['breakdown']));
        $this->assertArrayNotHasKey('frequency', $served['RMA.CONS'], 'Monthly is the default and is left out.');

        $cons = array_fill_keys(Indicators::cells('custom', $served['RMA.CONS']['breakdown']), 0);
        $cons['f.15yp'] = 30;
        $cons['m.0_59m'] = 12;
        $good = ['RMA.CONS' => ['value' => 42, 'by' => $cons, 'reason' => null, 'source' => 'auto'], 'RMA.LAB' => ['value' => 'functional', 'by' => null, 'reason' => null, 'source' => 'manual']];

        // The quarterly line in November is refused; a choice not on the list too.
        $this->send($this->rmaReport($catalogue['catalogue_version'], '2026-11', $good + ['RMA.ART' => ['value' => 5, 'by' => ['m' => 2, 'f' => 3, 'x' => 0], 'reason' => null, 'source' => 'manual']]))
            ->assertStatus(422)->assertSee('quarterly');
        $this->send($this->rmaReport($catalogue['catalogue_version'], '2026-11', ['RMA.LAB' => ['value' => 'closed', 'by' => null, 'reason' => null, 'source' => 'manual']]))
            ->assertStatus(422)->assertSee('one of functional, not_functional');
        $this->send($this->rmaReport($catalogue['catalogue_version'], '2026-11', ['RMA.CONS' => ['value' => 3, 'by' => ['m' => 1, 'f' => 2, 'x' => 0], 'reason' => null, 'source' => 'auto']]))
            ->assertStatus(422)->assertSee('its own cells');

        $this->send($this->rmaReport($catalogue['catalogue_version'], '2026-11', $good))->assertStatus(202);
        $values = IndicatorSubmission::withoutGlobalScopes()->sole()->values->keyBy(fn ($v) => $v->indicator->code);
        $this->assertSame('functional', $values['RMA.LAB']->option);
        $this->assertNull($values['RMA.LAB']->value);
        $this->assertSame(30, $values['RMA.CONS']->by['f.15yp']);

        $this->as('education_secretary');
        $this->get(route('body.indicators.results', ['dataset' => $rma, 'period' => '2026-11']))->assertOk()
            ->assertSee('Functional')->assertSee('0–59 months')->assertSee('15 years and over');
        $this->get(route('body.indicators.report', ['dataset' => $rma, 'period' => '2026-11']))->assertOk()
            ->assertSee('quarterly: not due this month')->assertSee('5–14 years');
    }

    public function test_a_1_7_dataset_is_typed_in_with_its_own_grid_a_choice_and_quarterly_lines(): void
    {
        $rma = $this->rmaDataset();
        $ids = $rma->indicators->pluck('id', 'code');

        $this->get(route('body.indicators.entry', ['dataset' => $rma, 'institution' => $this->clinic, 'period' => '2026-11']))->assertOk()
            ->assertSee('quarterly: filled in March')->assertSee('name="v['.$ids['RMA.CONS'].'][f.5_14y]"', false)->assertSee('Not functional');

        $this->post(route('body.indicators.entry.save', ['dataset' => $rma, 'institution' => $this->clinic, 'period' => '2026-12']), ['v' => [
            $ids['RMA.CONS'] => ['m.0_59m' => '4', 'f.15yp' => '6'],
            $ids['RMA.LAB'] => 'not_functional',
            $ids['RMA.ART'] => ['m' => '7', 'f' => '9', 'x' => '0'],
        ]])->assertRedirect()->assertSessionHasNoErrors();

        $values = IndicatorSubmission::withoutGlobalScopes()->sole()->values->keyBy(fn ($v) => $v->indicator->code);
        $this->assertSame('10', \App\Http\Controllers\Body\IndicatorController::plain($values['RMA.CONS']->value));
        $this->assertCount(12, $values['RMA.CONS']->by);
        $this->assertSame('not_functional', $values['RMA.LAB']->option);
        $this->assertSame('16', \App\Http\Controllers\Body\IndicatorController::plain($values['RMA.ART']->value), 'Due in December.');

        // The DHIS2 export gives the quarterly line the quarter, and the choice its code.
        $this->clinic->update(['dhis2_code' => 'OU_NJ']);
        $rma->indicators()->where('code', 'RMA.ART')->update(['dhis2_code' => 'DE_ART']);
        $rma->indicators()->where('code', 'RMA.LAB')->update(['dhis2_code' => 'DE_LAB']);
        $rma->update(['dhis2_coc_map' => ['f' => 'F']]);
        $json = $this->get(route('body.indicators.dhis2', ['dataset' => $rma, 'format' => 'json', 'period' => '2026-12']))->assertOk()->json();
        $this->assertEqualsCanonicalizing([
            ['dataElement' => 'DE_LAB', 'period' => '202612', 'orgUnit' => 'OU_NJ', 'categoryOptionCombo' => '', 'value' => 'not_functional'],
            ['dataElement' => 'DE_ART', 'period' => '2026Q4', 'orgUnit' => 'OU_NJ', 'categoryOptionCombo' => 'F', 'value' => '9'],
        ], $json['dataValues']);

        // Answered options stay; renaming and adding are fine.
        $lab = $rma->indicators->firstWhere('code', 'RMA.LAB');
        $this->put(route('body.indicators.indicators.update', [$rma, $lab]), ['code' => 'RMA.LAB', 'name_en' => 'Laboratory', 'name_fr' => 'Laboratoire', 'value_type' => 'option', 'disaggregation' => 'none', 'options' => "functional: Working / Fonctionnel\nclosed: Closed / Fermé"])
            ->assertSessionHasErrors('options');
        $this->put(route('body.indicators.indicators.update', [$rma, $lab]), ['code' => 'RMA.LAB', 'name_en' => 'Laboratory', 'name_fr' => 'Laboratoire', 'value_type' => 'option', 'disaggregation' => 'none', 'options' => "functional: Working / Fonctionnel\nnot_functional: Not working / Non fonctionnel\nclosed: Closed / Fermé"])
            ->assertSessionHasNoErrors();
        $this->assertCount(3, $lab->fresh()->options);
    }

    public function test_a_rule_with_a_1_8_parameter_reaches_only_an_institution_at_1_8(): void
    {
        $rma = $this->rmaDataset();
        $this->post(route('body.indicators.indicators.store', $rma), [
            'code' => 'III.N14', 'name_en' => 'Newborns referred', 'name_fr' => 'Nouveau-nés référés', 'value_type' => 'integer', 'disaggregation' => 'none',
            'rule' => '{"rule_version": 2, "kind": "referrals_out", "who": {"age_to": [28, "d"]}}',
        ])->assertSessionHasNoErrors();
        $this->post(route('body.indicators.indicators.store', $rma), [
            'code' => 'III.BAD', 'name_en' => 'x', 'name_fr' => 'x', 'value_type' => 'integer', 'disaggregation' => 'none',
            'rule' => '{"rule_version": 2, "kind": "referrals_out", "who": {"sex": "x"}}',
        ])->assertSessionHasErrors('rule');

        $this->hospital->update(['contract_version' => '1.7']);
        $this->assertSame([], $this->pullCatalogue()['datasets'], 'A 1.7 system would refuse the "who" it cannot read.');

        $this->hospital->update(['contract_version' => '1.8']);
        $catalogue = $this->pullCatalogue();
        $this->assertSame(['RMA2'], array_column($catalogue['datasets'], 'code'));
        $this->assertSame([], Indicators::catalogueErrors($catalogue['datasets']));
    }

    public function test_the_ministry_rma_2026_loads_without_its_money_part_and_waits_to_be_assigned(): void
    {
        $this->as('education_secretary');
        $this->get(route('body.indicators.index'))->assertOk()->assertSee('Load the Ministry RMA 2026');
        $this->post(route('body.indicators.starter'), ['set' => 'rma2-2026'])->assertRedirect()->assertSessionHas('success');

        $sets = IndicatorDataset::withoutGlobalScopes()->withCount('indicators')->orderBy('code')->get();
        $this->assertSame(['RMA2-2026' => 312, 'RMA2-2026-MEDS' => 584], $sets->pluck('indicators_count', 'code')->all());
        $this->assertSame([5, 5], $sets->pluck('due_day')->all(), 'Due in DHIS2 by the 5th.');
        $this->assertCount(0, $sets[0]->assignedInstitutions(), 'It waits for the pilot facilities to be chosen.');
        $this->post(route('body.indicators.starter'), ['set' => 'rma2-2026'])->assertSessionHas('success', 'The RMA 2026 sets are already here.');
        $this->post(route('body.indicators.starter'), ['set' => 'nonsense'])->assertNotFound();

        // Served to a 1.7 facility once assigned, with a catalogue both sides accept.
        IndicatorDatasetAssignment::create(['indicator_dataset_id' => $sets[0]->id, 'institution_id' => $this->hospital->id]);
        $this->hospital->update(['contract_version' => '1.7']);
        $this->assertSame([], $this->pullCatalogue()['datasets'], 'Some of its lines are counted with 1.8 rules.');
        $this->hospital->update(['contract_version' => '1.8']);
        $this->assertSame([], $this->pullCatalogue()['datasets'], 'Suspected malaria (V3.01) is a 1.9 sum.');
        $this->hospital->update(['contract_version' => '1.9']);
        $catalogue = $this->pullCatalogue();
        $this->assertSame(['RMA2-2026'], array_column($catalogue['datasets'], 'code'));
        $this->assertSame([], Indicators::catalogueErrors($catalogue['datasets']));

        $this->as('education_secretary');
        $this->get(route('body.indicators.entry', ['dataset' => $sets[0], 'institution' => $this->hospital, 'period' => '2026-11']))->assertOk();
        $this->get(route('body.indicators.report', ['dataset' => $sets[0], 'period' => '2026-11']))->assertOk();
        $this->get(route('body.indicators.show', $sets[1]))->assertOk();
    }

    public function test_the_1_9_revision_of_the_rma_reaches_a_copy_loaded_before_it(): void
    {
        $this->as('education_secretary');
        $this->post(route('body.indicators.starter'), ['set' => 'rma2-2026']);
        $lines = Indicator::withoutGlobalScopes()->whereIn('code', ['V3.01', 'VII4.18.OUT', 'VII4.19.OPEN', 'VII4.19.OUT'])->get()->keyBy('code');
        $this->assertSame('sum', $lines['V3.01']->rule['kind']);
        $this->assertSame('tracer.sulfadoxine_pyrimethamine_500_25_mg', $lines['VII4.18.OUT']->rule['product_tag']);
        $this->assertSame('tracer.sulfadoxine_pyrimethamine_500_25_mg_2', $lines['VII4.19.OUT']->rule['product_tag'], 'SP for infants no longer shares the tag of SP for pregnant women.');

        // As loaded before 1.9: V3.01 counted diagnoses, both SP lines shared a tag.
        $old = function (Indicator $line, array $rule) {
            $line->forceFill(['rule' => $rule])->save();
            $line->forceFill(['starter_fingerprint' => $line->fresh()->fingerprint()])->save();
        };
        $old($lines['V3.01'], ['rule_version' => 2, 'kind' => 'diagnosis', 'case' => 'all', 'icd10_prefixes' => ['B50', 'B51', 'B52', 'B53', 'B54'], 'setting' => 'any']);
        foreach (Indicator::withoutGlobalScopes()->where('code', 'like', 'VII4.19.%')->get() as $line) {
            $old($line, ['product_tag' => 'tracer.sulfadoxine_pyrimethamine_500_25_mg'] + $line->rule);
        }

        $this->get(route('body.indicators.starter.update', 'rma2-2026'))->assertOk()->assertSee('Lines to update (9)')->assertSee('V3.01')->assertSee('VII4.19.CLOSE');
        $this->post(route('body.indicators.starter.apply', 'rma2-2026'))->assertSessionHas('success', "Updated from the Ministry's set: 0 lines added, 9 updated, 0 left as they are here.");
        $this->assertSame('sum', $lines['V3.01']->fresh()->rule['kind']);
        $this->assertSame(8, Indicator::withoutGlobalScopes()->where('rule->product_tag', 'tracer.sulfadoxine_pyrimethamine_500_25_mg_2')->count());
    }

    public function test_a_revised_ministry_set_updates_only_untouched_lines_and_never_deletes(): void
    {
        $this->as('education_secretary');
        $this->post(route('body.indicators.starter'), ['set' => 'rma2-2026']);
        $rma = IndicatorDataset::withoutGlobalScopes()->where('code', 'RMA2-2026')->sole();
        $this->assertSame('rma2-2026', $rma->starter);
        $this->get(route('body.indicators.index'))->assertSee('Check the Ministry RMA for changes');
        $this->get(route('body.indicators.starter.update', 'rma2-2026'))->assertOk()->assertSee('Nothing to change');

        // Since loading: the director renamed one line and added his own; one line got figures; another vanished from his copy.
        $lines = $rma->indicators()->get()->keyBy('code');
        $lines['II.01']->update(['name_en' => 'All consultations (our wording)']);
        $lines['III.04']->update(['rule' => ['rule_version' => 2, 'kind' => 'none']]);
        $lines['III.03']->delete();
        $rma->indicators()->create(['code' => 'OWN.1', 'name_en' => 'Our own', 'name_fr' => 'La nôtre', 'value_type' => 'integer', 'disaggregation' => 'none']);
        // Pretend the set changed for two untouched lines, one of which has figures sent with a different form.
        $lines['III.06']->forceFill(['name_en' => 'Old wording', 'starter_fingerprint' => null])->save();
        $lines['III.06']->forceFill(['starter_fingerprint' => $lines['III.06']->fresh()->fingerprint()])->save();
        $v5 = $lines['VI.05'];
        $v5->forceFill(['frequency' => 'quarterly'])->save();
        $v5->forceFill(['starter_fingerprint' => $v5->fresh()->fingerprint()])->save();
        app(\App\Services\IndicatorService::class)->record($this->hospital, $rma, '2026-11', ['VI.05' => ['value' => 3, 'by' => null, 'reason' => null, 'source' => 'manual']], 'console');

        $this->get(route('body.indicators.starter.update', 'rma2-2026'))->assertOk()
            ->assertSee('Lines to add (1)')->assertSee('III.03')
            ->assertSee('Lines to update (1)')->assertSee('III.06')
            ->assertSeeInOrder(['Left as they are here', 'II.01', 'changed here'])->assertSee('figures already sent, so its form stays');

        $this->post(route('body.indicators.starter.apply', 'rma2-2026'))->assertRedirect()
            ->assertSessionHas('success', 'Updated from the Ministry\'s set: 1 lines added, 1 updated, 3 left as they are here.');

        $after = $rma->indicators()->get()->keyBy('code');
        $this->assertSame('All consultations (our wording)', $after['II.01']->name_en);
        $this->assertSame('none', $after['III.04']->rule['kind']);
        $this->assertTrue($after->has('III.03'), 'Put back, as the set has it.');
        $this->assertTrue($after->has('OWN.1'), 'His own line stays.');
        $this->assertNotSame('Old wording', $after['III.06']->name_en);
        $this->assertSame('quarterly', $after['VI.05']->frequency, 'Figures were sent: its form stays.');
        $this->get(route('body.indicators.starter.update', 'rma2-2026'))->assertDontSee('Lines to update');
    }

    public function test_analyse_charts_any_line_or_rate_and_a_rate_is_never_an_average_of_rates(): void
    {
        $chs = $this->loadStarter();
        $this->assertSame(7, \App\Models\ComputedIndicator::where('indicator_dataset_id', $chs->id)->count(), 'The usual indicators come with the starter.');
        $rate = \App\Models\ComputedIndicator::where('indicator_dataset_id', $chs->id)->where('code', 'MAL_POS_RATE')->sole();

        $record = app(\App\Services\IndicatorService::class);
        $figures = fn (int $tested, int $pos) => ['MAL.TESTED' => ['value' => $tested, 'by' => null, 'reason' => null, 'source' => 'auto'], 'MAL.POS' => ['value' => $pos, 'by' => null, 'reason' => null, 'source' => 'auto']];
        $record->record($this->hospital, $chs, '2026-11', $figures(100, 30), 'report');
        $record->record($this->clinic, $chs, '2026-11', $figures(10, 9), 'console');
        $record->record($this->hospital, $chs, '2026-10', $figures(80, 20), 'report');

        $this->as('education_secretary');
        $page = $this->get(route('body.indicators.analyse', ['dataset' => $chs, 'item' => 'c'.$rate->id, 'period' => '2026-11']))->assertOk()
            ->assertSee('Malaria test positivity')->assertSee('<svg', false)
            // 39 of 110, not the 60 an average of 30 and 90 would give.
            ->assertSeeInOrder(['Total', '25.0', '35.5'], false)
            ->assertSee('from 2 of 2 facilities');
        $this->assertStringContainsString('12 months: 31.1, from 2 of 2 facilities.', $page->getContent(), '59 positives over 190 tests.');

        // Months of one's own: November alone is 39 of 110, the two months 59 of 190.
        $page = $this->get(route('body.indicators.analyse', ['dataset' => $chs, 'item' => 'c'.$rate->id, 'range' => 'custom', 'from' => '2026-11', 'to' => '2026-11']))->assertOk();
        $this->assertStringContainsString('1 month: 35.5, from 2 of 2 facilities.', $page->getContent());
        $page = $this->get(route('body.indicators.analyse', ['dataset' => $chs, 'item' => 'c'.$rate->id, 'range' => 'custom', 'from' => '2026-11', 'to' => '2026-10']))->assertOk()
            ->assertSee('October 2026 – November 2026')->assertSee('Months of your own')->assertSee('Last 6 months');
        $this->assertStringContainsString('2 months: 31.1, from 2 of 2 facilities.', $page->getContent(), 'A range given backwards is put the right way round.');

        // A line, compared facility by facility, and a month nobody reported left empty.
        $tested = $chs->indicators()->where('code', 'MAL.TESTED')->value('id');
        $this->get(route('body.indicators.analyse', ['dataset' => $chs, 'item' => 'i'.$tested, 'view' => 'units', 'period' => '2026-11']))->assertOk()
            ->assertSeeInOrder(['St Blaise Hospital', '180', 'Njinikom Health Centre', '10'], false);
        $this->get(route('body.indicators.analyse', ['dataset' => $chs, 'item' => 'i'.$tested, 'unit' => 'i'.$this->clinic->id, 'period' => '2026-11']))->assertOk()
            ->assertSeeInOrder(['Njinikom Health Centre', '—', '10'], false);

        // Reporting rates and the CSV behind the chart.
        $this->get(route('body.indicators.analyse', ['dataset' => $chs, 'view' => 'reporting', 'period' => '2026-11']))->assertOk()
            ->assertSee('Who sent it, and when')->assertSeeInOrder(['Reported', '1/2', '2/2'], false);
        $book = $this->workbook($this->get(route('body.indicators.analyse.xlsx', ['dataset' => $chs, 'item' => 'c'.$rate->id, 'period' => '2026-11']))->assertOk()->streamedContent());
        $this->assertSame(['About this file', 'Table', 'Reporting'], array_keys($book));
        $this->assertContains(31.1, array_map(fn ($v) => is_float($v) ? round($v, 1) : $v, array_merge(...$book['Table'])));

        // The director adds a rate of his own; lines it does not have are refused.
        $this->post(route('body.indicators.computed.store', $chs), ['code' => 'X1', 'name_en' => 'x', 'name_fr' => 'x', 'numerator' => 'MAL.POS', 'denominator' => 'NOPE.1', 'factor' => 100])
            ->assertSessionHasErrors(['denominator' => 'Not lines of this data set: NOPE.1']);
        $this->post(route('body.indicators.computed.store', $chs), ['code' => 'SEVERE_SHARE', 'name_en' => 'Severe malaria share', 'name_fr' => 'Part du paludisme grave', 'numerator' => 'mal.severe', 'denominator' => 'MAL.CASES', 'factor' => 100])
            ->assertSessionHasNoErrors();
        $this->assertSame(['MAL.SEVERE'], \App\Models\ComputedIndicator::where('code', 'SEVERE_SHARE')->sole()->numerator);

        // A side of several lines is bracketed, so "a / b + c" is never shown for "a / (b + c)".
        $sbr = new \App\Models\ComputedIndicator(['numerator' => ['V8.15'], 'denominator' => ['III.N01', 'V8.15'], 'factor' => 1000]);
        $this->assertSame('V8.15 / (III.N01 + V8.15) × 1 000', $sbr->formula());
    }

    public function test_totals_are_shown_by_level_under_the_director(): void
    {
        $deanery = Body::create(['name' => 'Wum Deanery', 'type' => 'health_services', 'parent_body_id' => $this->body->id]);
        $this->clinic->update(['body_id' => $deanery->id]);
        $chs = $this->loadStarter();
        $this->typeIn($chs, $this->clinic, ['OPD.ALL' => ['m' => '4', 'f' => '6', 'x' => '0']]);

        $this->get(route('body.indicators.results', ['dataset' => $chs, 'period' => '2026-11']))->assertOk()
            ->assertSee('By level')->assertSee('Wum Deanery')->assertSee('Directly under Catholic Health Service');
    }
}
