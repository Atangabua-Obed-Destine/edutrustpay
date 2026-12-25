<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Body;
use App\Models\Institution;
use App\Models\InstitutionCredential;
use App\Models\PeriodReport;
use App\Models\Role;
use App\Models\User;
use App\Services\OnboardingChecklistService;
use App\Support\BodyContext;
use App\Support\HandOver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * From "a key was issued" to "its reports come every month": the sheet that is
 * handed over, the steps that tick themselves, and whom to call when they stop.
 */
class SettingUpASchoolTest extends TestCase
{
    use RefreshDatabase;

    private Body $body;

    private Institution $school;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 09:00:00');
        BodyContext::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->body = Body::create(['name' => 'Archdiocese of Bamenda', 'type' => 'archdiocese', 'sector' => 'schools']);
        $this->school = $this->institution('St Jerome');
    }

    private function institution(string $name, string $type = 'school_secondary', string $system = 'edutrustshsm'): Institution
    {
        return Institution::withoutBodyScope()->create(['body_id' => $this->body->id, 'name' => $name, 'type' => $type, 'system' => $system, 'city' => 'Bamenda'])->fresh();
    }

    private function as(string $role, ?Institution $only = null): self
    {
        $user = User::create(['body_id' => $this->body->id, 'institution_id' => $only?->id, 'name' => ucfirst($role), 'email' => $role.'@example.test', 'password' => 'password', 'role' => $role]);
        $user->roles()->sync([Role::where('name', $role)->value('id')]);
        $this->actingAs($user);
        BodyContext::flush();

        return $this;
    }

    private function receive(Institution $school, string $period): void
    {
        PeriodReport::withoutBodyScope()->create([
            'institution_id' => $school->id, 'body_id' => $school->body_id, 'period' => $period, 'status' => 'provisional', 'sequence' => 1, 'is_current' => true,
            'contract_version' => '1.10', 'currency' => 'XAF', 'capabilities' => ['enrolment'], 'payload' => '{}', 'payload_hash' => md5($period), 'signature' => 'x', 'key_id' => 'k',
            'generated_at' => now(), 'received_at' => now(), 'enrolment' => 100,
        ]);
        $school->forceFill(['last_report_at' => now(), 'last_period_received' => $period])->saveQuietly();
    }

    // ----------------------------------------------------------- the sheet

    public function test_the_sheet_with_a_new_key_goes_on_past_the_test_and_can_be_printed(): void
    {
        $page = $this->as('body_admin')->followingRedirects()->post(route('body.manage.credentials.store', $this->school))->assertOk();

        $page->assertSeeInOrder([
            'Connecting St Jerome to the console of ', 'Console address', $this->school->uuid, 'Print this sheet',
            'Tick “Send reports for this branch” and save', 'Then click “Test connection”',
            'Make sure its nightly job runs', 'php artisan schedule:run', 'powershell -ExecutionPolicy Bypass -File "C:\path\to\edutrustpay\scripts\windows\install-tasks.ps1" -Schools "C:\path\to\its\system"', 'fee reminders to parents',
            // Right with a system that says "Running" for the script alone, and with one that does not yet.
            'an older version of its system goes on saying “Not set up on this computer” although it sends', '“Last check-in” must be less than a day old',
            'Send the past months, once',
            'php artisan edutrustpay:report --months=12 --send', 'php artisan edutrustpay:daybook --months=12 --send', 'php artisan edutrustpay:budget-sheet --months=12 --send',
            'See it arrive',
        ]);

        // Opened again, the secret is gone and the steps are still there.
        $secret = $this->school->credentials()->sole()->secret();
        $page->assertSee($secret);
        $this->get(route('body.manage.institutions.show', $this->school))->assertOk()
            ->assertDontSee($secret)->assertDontSee('Copy secret')
            ->assertSee('What to do at its computer')->assertSee('php artisan edutrustpay:report --months=12 --send');
    }

    /** The commands on the sheet and those of the manual are the same, or one of them is wrong. */
    public function test_the_sheet_says_what_the_manual_says(): void
    {
        $manual = file_get_contents(base_path('docs/operations.md'));
        $commands = collect(HandOver::steps($this->school)[2]->commands)->pluck(1);

        $this->assertCount(3, $commands);
        $commands->each(fn (string $command) => $this->assertStringContainsString($command, $manual));
        $script = collect(HandOver::steps($this->school)[1]->commands)->pluck(1)->last();
        $this->assertStringStartsWith('powershell -ExecutionPolicy Bypass -File "', $script);
        $this->assertStringContainsString($script, $manual);
        // The label in both school systems begins with these words, one of them goes on "(scheduler)".
        $this->assertStringContainsString('beside “Automatic sending”:', HandOver::steps($this->school)[1]->text);
    }

    public function test_a_hospital_and_a_shop_get_the_words_and_commands_of_their_own_system(): void
    {
        $text = fn (Institution $i) => json_encode(HandOver::steps($i), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $hospital = $text($this->institution('St Blaise Hospital', 'health', 'posinnova'));
        $this->assertStringContainsString('Send monthly reports', $hospital);
        $this->assertStringContainsString('php artisan edutrustpay:report --months=12 --send', $hospital);
        $shop = $text($this->institution('Douala', 'business', 'posinnova'));
        $this->assertStringContainsString('php artisan edutrustpay:trade --now', $shop);

        foreach ([$hospital, $shop] as $said) {
            $this->assertDoesNotMatchRegularExpression('/school|pupil|\bfees?\b|install-tasks|daybook --months/i', $said);
        }

        $this->assertStringContainsString('Send reports for this institution', $text($this->institution('PAXHI', 'school_higher', 'paxhitestbed')));
    }

    // ------------------------------------------------------- the checklist

    public function test_the_steps_that_prove_it_works_tick_themselves(): void
    {
        $done = fn () => collect(app(OnboardingChecklistService::class)->for($this->school->fresh())['steps'])->where('manual', false)->mapWithKeys(fn ($s) => [$s->label => $s->done])->all();

        $this->assertSame([
            'Connection key issued' => false, 'First report received' => false, 'The report for November 2026 received' => false,
            'First daybook received' => false, 'First budget sheet received' => false,
        ], $done());

        // An old month is a first report, and not yet the one that shows its nightly job runs.
        InstitutionCredential::issue($this->school, 'Test');
        $this->receive($this->school, '2026-08');
        $this->assertSame([true, true, false, false, false], array_values($done()));

        $this->receive($this->school, '2026-11');
        $both = ['institution_id' => $this->school->id, 'body_id' => $this->body->id, 'period' => '2026-11', 'sequence' => 1, 'is_current' => true, 'currency' => 'XAF', 'payload_hash' => 'a', 'generated_at' => now(), 'received_at' => now(), 'created_at' => now(), 'updated_at' => now()];
        DB::table('daybook_filings')->insert($both + ['money_in' => 1, 'money_out' => 0, 'line_count' => 1]);
        DB::table('budget_sheets')->insert($both + ['budget_title' => 'x', 'budget_starts' => '2026-09-01', 'budget_ends' => '2027-08-31', 'income_budget' => 1, 'income_to_date' => 1, 'expenditure_budget' => 1, 'expenditure_to_date' => 1, 'payload' => '{}']);
        $this->assertSame([true, true, true, true, true], array_values($done()));

        // The first days of January: December is not late yet, so November still holds. After them it opens again.
        Carbon::setTestNow('2027-01-04 09:00:00');
        $this->assertTrue($done()['The report for November 2026 received']);
        Carbon::setTestNow('2027-01-10 09:00:00');
        $this->assertFalse($done()['The report for December 2026 received']);
    }

    public function test_a_shop_is_not_asked_for_months_it_never_sends(): void
    {
        $keys = collect(app(OnboardingChecklistService::class)->for($this->institution('Douala', 'business', 'posinnova'))['steps'])->pluck('key');

        $this->assertSame([], $keys->intersect(['last_month', 'first_daybook', 'first_budget_sheet'])->all());
        $this->assertContains('first_push', $keys);
    }

    public function test_the_set_up_page_judges_sending_on_reports_like_every_other_page(): void
    {
        $this->receive($this->school, '2026-08');
        $this->school->forceFill(['last_heartbeat_at' => now()->subHour(), 'last_report_at' => now()->subDays(20)])->saveQuietly();

        $this->as('body_admin')->get(route('body.manage.institutions.show', $this->school))->assertOk()
            ->assertSee('September to November 2026 not received')
            ->assertDontSee('up to date');
    }

    // ------------------------------------------------------- whom to call

    public function test_whoever_does_the_calls_keeps_the_contact_right_and_nothing_else(): void
    {
        $this->as('education_secretary')->get(route('body.institutions.show', $this->school))->assertOk()
            ->assertSee('action="'.route('body.institutions.contact', $this->school).'"', false);

        $this->put(route('body.institutions.contact', $this->school), [
            'contact_name' => 'Example Bursar', 'contact_phone' => '677 00 00 00', 'contact_email' => 'bursar@example.test',
            // Slipped in: the rest of the set-up is not theirs to change.
            'name' => 'Renamed', 'body_id' => 999, 'is_active' => 0, 'not_reporting_days' => 365,
        ])->assertRedirect(route('body.institutions.show', $this->school).'#contact')->assertSessionHas('success', 'Saved whom to call at St Jerome.');

        $school = $this->school->fresh();
        $this->assertSame(['Example Bursar', '677 00 00 00', 'bursar@example.test'], [$school->contact_name, $school->contact_phone, $school->contact_email]);
        $this->assertSame(['St Jerome', $this->body->id, true, null], [$school->name, $school->body_id, $school->is_active, $school->not_reporting_days]);

        $entry = AuditLog::where('action', 'updated')->where('model_type', Institution::class)->sole();
        $this->assertSame('Example Bursar', $entry->new_values['contact_name']);
        $this->assertNull($entry->old_values['contact_name']);
        $this->assertSame('education_secretary', $entry->user->role);

        $this->get(route('body.institutions.show', $this->school))->assertSee('href="tel:677000000"', false);
        // Beside its name on the list, because it has sent nothing.
        $this->get(route('body.institutions.index'))->assertOk()->assertSee('Example Bursar')->assertSee('href="tel:677000000"', false);

        // Somebody left: emptied, it says nobody is recorded.
        $this->put(route('body.institutions.contact', $this->school), ['contact_name' => '', 'contact_phone' => '', 'contact_email' => ''])->assertSessionHasNoErrors();
        $this->assertNull($this->school->fresh()->contact_name);
    }

    public function test_a_number_or_address_that_cannot_be_used_is_refused_and_kept_on_the_form(): void
    {
        $this->as('bursary_head')->from(route('body.institutions.show', $this->school))
            ->put(route('body.institutions.contact', $this->school), ['contact_name' => 'Example Bursar', 'contact_phone' => 'ask at the office', 'contact_email' => 'nobody'])
            ->assertSessionHasErrorsIn('contact', ['contact_phone', 'contact_email']);

        $this->assertNull($this->school->fresh()->contact_name);
        $this->get(route('body.institutions.show', $this->school))->assertSee('Write the phone number with digits only, such as 677 00 00 00.');
    }

    public function test_an_auditor_and_a_liaison_read_the_contact_and_cannot_change_it(): void
    {
        $this->school->updateQuietly(['contact_name' => 'Example Bursar']);

        foreach (['auditor' => null, 'institution_liaison' => $this->school] as $role => $only) {
            $this->as($role, $only)->get(route('body.institutions.show', $this->school))->assertOk()
                ->assertSee('Example Bursar')->assertDontSee(route('body.institutions.contact', $this->school));
            $this->put(route('body.institutions.contact', $this->school), ['contact_name' => 'Somebody else'])->assertForbidden();
        }

        $this->assertSame('Example Bursar', $this->school->fresh()->contact_name);
    }
}
