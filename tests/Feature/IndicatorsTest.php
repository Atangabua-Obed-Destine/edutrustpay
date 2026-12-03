<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyInstitutionSignature as Sig;
use App\Models\Body;
use App\Models\IndicatorDataset;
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

        $csv = $this->get(route('body.indicators.export', ['dataset' => $chs, 'period' => '2026-11']))->assertOk()->streamedContent();
        $this->assertStringContainsString('"St Blaise Hospital",complete', $csv);
        $this->assertStringContainsString('"Njinikom Health Centre","not reported"', $csv);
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
        $this->assertCount(10, $sentences);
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
        $this->assertSame(10, $chs->validationRules()->count());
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
