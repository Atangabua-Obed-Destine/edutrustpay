<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\DaybookFiling;
use App\Models\Finding;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Models\Regulation;
use App\Models\RegulationAttestation;
use App\Models\RegulationWaiver;
use App\Models\Role;
use App\Models\SyncEvent;
use App\Models\User;
use App\Services\ConsolidationService;
use App\Services\FindingEngine;
use App\Support\BodyContext;
use App\Support\ReportingState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Is a school sending its monthly reports? Judged on the reports that arrived:
 * a computer that checks in every day while its reports stopped in August was
 * shown in green as up to date.
 */
class ReportingStateTest extends TestCase
{
    use RefreshDatabase;

    private Body $body;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 09:00:00');
        BodyContext::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->body = Body::create(['name' => 'Archdiocese of Bamenda', 'type' => 'archdiocese']);
    }

    /** @param  array<int|string, string>  $months  period, or period => when it arrived */
    private function school(string $name, array $months = [], array $with = [], string $type = 'school_secondary'): Institution
    {
        $school = Institution::withoutBodyScope()->create(['body_id' => $this->body->id, 'name' => $name, 'type' => $type, 'system' => 'edutrustshsm']);
        $arrivals = [];

        foreach ($months as $key => $value) {
            $period = is_int($key) ? $value : $key;
            $at = is_int($key) ? Carbon::createFromFormat('!Y-m', $period)->addMonth()->addHours(3) : Carbon::parse($value);
            $arrivals[$period] = $at;
            PeriodReport::withoutBodyScope()->create([
                'institution_id' => $school->id, 'body_id' => $school->body_id, 'period' => $period, 'status' => 'provisional', 'sequence' => 1, 'is_current' => true,
                'contract_version' => '1.10', 'currency' => 'XAF', 'capabilities' => ['enrolment'], 'payload' => '{}', 'payload_hash' => md5($name.$period), 'signature' => 'x', 'key_id' => 'k',
                'generated_at' => $at, 'received_at' => $at, 'enrolment' => 100,
            ]);
        }

        $school->forceFill($with + [
            'created_at' => now()->subYear(),
            'last_report_at' => $arrivals ? max($arrivals) : null,
            'last_period_received' => $arrivals ? max(array_keys($arrivals)) : null,
            // Its computer says "still here" every night, whatever its reports do.
            'last_heartbeat_at' => now()->subHours(4),
        ])->saveQuietly();

        return $school->refresh();
    }

    private function as(string $role): self
    {
        $user = User::create(['body_id' => $this->body->id, 'name' => 'X', 'email' => $role.'@example.test', 'password' => 'password', 'role' => $role]);
        $user->roles()->sync([Role::where('name', $role)->value('id')]);
        $this->actingAs($user);
        BodyContext::flush();

        return $this;
    }

    public function test_months_are_said_as_a_reader_says_them(): void
    {
        $this->assertSame('November 2026', ReportingState::months(['2026-11']));
        $this->assertSame('October and November 2026', ReportingState::months(['2026-11', '2026-10']));
        $this->assertSame('August to November 2026', ReportingState::months(['2026-08', '2026-09', '2026-10', '2026-11']));
        $this->assertSame('June, October and November 2026', ReportingState::months(['2026-06', '2026-10', '2026-11']));
        $this->assertSame('December 2025 and January 2026', ReportingState::months(['2025-12', '2026-01']));
        $this->assertSame('November 2025 to January 2026 and March 2026', ReportingState::months(['2025-11', '2025-12', '2026-01', '2026-03']));
        $this->assertSame('', ReportingState::months([]));
    }

    public function test_green_means_the_last_finished_month_is_in(): void
    {
        $state = ReportingState::of($this->school('St Bede', ['2026-09', '2026-10', '2026-11']));

        $this->assertSame([ReportingState::UP_TO_DATE, 'good', 'up to date'], [$state->key, $state->tone, $state->text]);
        $this->assertSame('2026-11', $state->last);
    }

    public function test_a_computer_that_checks_in_does_not_make_up_for_missing_reports(): void
    {
        $school = $this->school('St Bede', ['2026-07', '2026-08', '2026-09']);
        $state = ReportingState::of($school);

        $this->assertSame(ReportingState::LATE, $state->key);
        $this->assertSame('bad', $state->tone, '75 days since a report, with a threshold of 35.');
        $this->assertSame('October and November 2026 not received', $state->text);
        $this->assertSame('October and November 2026 have not arrived. The latest finished month received is September 2026.', $state->sentence);
        $this->assertTrue($school->checksInWithoutReporting());
        $this->assertStringContainsString('last in touch on 15 December 2026, 06:00', $state->inTouchText());

        // Its own page says so first, and nothing on it is green.
        $this->as('education_secretary')->get(route('body.institutions.show', $school))->assertOk()
            ->assertSeeInOrder(['October and November 2026 have not arrived.', 'The report for September 2026 arrived on', 'so ask about the reports, not the computer'])
            ->assertDontSee('Nothing about it needs looking into')
            ->assertDontSee('bg-emerald-500', false);

        $this->get(route('body.institutions.index'))->assertOk()
            ->assertSee('October and November 2026 not received')->assertDontSee('>up to date<', false)->assertDontSee('are up to date');

        $this->school('St Cyril', ['2026-10', '2026-11']);
        $this->get(route('body.institutions.index'))->assertOk()->assertSee('1 of 2 schools are up to date.');
    }

    public function test_a_month_missing_in_the_middle_is_named_too(): void
    {
        $state = ReportingState::of($this->school('St Bede', ['2026-08', '2026-10', '2026-11']));

        $this->assertSame('September 2026 not received', $state->text);
        $this->assertSame('warn', $state->tone, 'It is still sending, so amber and not red.');
    }

    public function test_in_the_first_days_of_a_month_the_month_before_is_due_and_not_late(): void
    {
        $school = $this->school('St Bede', ['2026-09', '2026-10']);

        Carbon::setTestNow('2026-12-05 09:00:00');
        $state = ReportingState::of($school);
        $this->assertSame([ReportingState::DUE, 'muted', 'November 2026 is due by 5 December'], [$state->key, $state->tone, $state->text]);

        Carbon::setTestNow('2026-12-06 09:00:00');
        $this->assertSame('November 2026 not received', ReportingState::of($school)->text);
    }

    public function test_a_school_that_never_sent_anything_says_so_and_is_never_green(): void
    {
        $new = $this->school('New School', [], ['created_at' => now()->subDays(10), 'last_heartbeat_at' => null]);
        $old = $this->school('Old School', [], ['created_at' => now()->subDays(60)]);

        $this->assertSame([ReportingState::NEVER, 'warn', 'has not sent anything yet'], [ReportingState::of($new)->key, ReportingState::of($new)->tone, ReportingState::of($new)->text]);
        $this->assertSame('bad', ReportingState::of($old)->tone, 'Connected and never sent anything, 60 days on.');

        $this->as('education_secretary')->get(route('body.institutions.show', $new))->assertOk()
            ->assertSee('It has not sent anything yet. It was added here on 5 December 2026.')
            // Once is enough: that it never sent anything covers every month.
            ->assertDontSee('No report has arrived for')
            ->assertSee('Its computer has never been in touch either.')
            ->assertSee('Nothing can be looked into until it has sent a report.')
            ->assertDontSee('Nothing about it needs looking into')
            ->assertDontSee('bg-emerald-500', false);
    }

    public function test_a_report_without_its_money_says_missing_and_points_to_the_daybook(): void
    {
        $school = $this->school('St Bede', ['2026-10', '2026-11']);
        $filing = DaybookFiling::withoutGlobalScopes()->create([
            'body_id' => $school->body_id, 'institution_id' => $school->id, 'period' => '2026-11', 'sequence' => 1, 'is_current' => true, 'currency' => 'XAF',
            'money_in' => 150000, 'money_out' => 0, 'line_count' => 3, 'payload_hash' => str_repeat('a', 64), 'generated_at' => now(), 'received_at' => now(),
        ]);

        $page = $this->as('education_secretary')->get(route('body.institutions.show', $school).'?period=2026-11')->assertOk()
            ->assertSee('The report for November 2026 does not carry its income and spending. They are missing, not zero.')
            ->assertSee('received. No payment out is written in it.')
            ->assertDontSee('paid out')
            ->assertSee('No income or spending has arrived for any of these months. They are missing, not zero.')
            ->assertDontSee('Green is more income than spending');
        $page->assertSee(route('body.institutions.daybook', ['institution' => $school, 'period' => '2026-11']));

        $filing->update(['money_out' => 40000]);
        $this->get(route('body.institutions.show', $school).'?period=2026-11')->assertOk()->assertSee('paid out.')->assertDontSee('No payment out');
    }

    public function test_following_the_rules_is_said_only_when_a_rule_was_met(): void
    {
        $school = $this->school('St Bede', ['2026-10', '2026-11']);
        $rule = Regulation::withoutBodyScope()->create(['body_id' => $this->body->id, 'area' => 'other', 'check_type' => Regulation::ATTESTATION, 'title' => 'PTA meeting each term', 'effective_from' => '2026-01-01']);
        $page = route('body.institutions.show', $school);

        $this->as('education_secretary')->get($page)->assertOk()->assertSee('1 of your rules cannot be checked for it yet.')->assertDontSee('It is following your rules');

        $waiver = RegulationWaiver::create(['regulation_id' => $rule->id, 'institution_id' => $school->id, 'reason' => 'New principal', 'expires_on' => '2027-01-31', 'granted_by' => auth()->id()]);
        $this->get($page)->assertOk()->assertSee('Your rule is waived for it, so nothing was checked.')->assertDontSee('It is following your rules');

        $waiver->delete();
        RegulationAttestation::create(['regulation_id' => $rule->id, 'institution_id' => $school->id, 'outcome' => 'complies', 'note' => 'Minutes seen', 'valid_until' => '2027-06-30', 'attested_by' => auth()->id()]);
        $this->get($page)->assertOk()->assertSee('It is following your rules, going by what its system records.');
    }

    public function test_a_school_still_moving_or_switched_off_is_not_late(): void
    {
        $moving = $this->school('Moving', ['2026-06'], ['live_from' => '2027-01-01']);
        $off = $this->school('Closed', ['2026-06'], ['is_active' => false]);

        $this->assertFalse($moving->isSilent());
        $this->assertFalse($off->isSilent());
        $this->assertSame('being migrated, not checked until 1 January 2027', ReportingState::of($moving)->text);
        $this->assertSame('switched off', ReportingState::of($off)->text);

        app(FindingEngine::class)->sweep();
        $this->assertSame(0, Finding::withoutBodyScope()->count());

        $this->as('education_secretary')->get(route('body.institutions.show', $moving))->assertOk()
            ->assertSee('Being migrated, not checked until 1 January 2027.')
            ->assertDontSee('It is following your rules')
            ->assertDontSee('None of your rules applies');
    }

    public function test_a_month_sent_while_it_ran_and_then_silence_is_only_part_of_the_month(): void
    {
        $died = $this->school('St Bede', ['2026-10' => '2026-11-01 03:00', '2026-11' => '2026-11-08 03:00'], ['last_heartbeat_at' => '2026-11-08 05:00:00']);
        $this->assertSame('November 2026 only in part, sent on 8 November', ReportingState::of($died)->text);
        $this->assertTrue($died->isSilent());

        // In touch since the end of the month, and nothing changed: the month is whole.
        $quiet = $this->school('St Paul', ['2026-10' => '2026-11-01 03:00', '2026-11' => '2026-11-20 03:00']);
        $this->assertSame(ReportingState::UP_TO_DATE, ReportingState::of($quiet)->key);
        $this->assertStringContainsString('last sent on 20 November', ReportingState::of($quiet)->note);
        $this->assertFalse($quiet->isSilent());
    }

    public function test_the_sweep_asks_about_a_school_that_checks_in_but_stopped_reporting(): void
    {
        $school = $this->school('St Bede', ['2026-08', '2026-09' => '2026-10-02 03:00']);
        app(FindingEngine::class)->sweep();

        $finding = Finding::withoutBodyScope()->sole();
        $this->assertSame('Connected, but no report for 74 days', $finding->title);
        $this->assertSame(74, $finding->figures['days_silent']);
        $this->assertStringContainsString('October and November 2026 have not arrived', $finding->explanation);
        $this->assertStringContainsString('ask about the reports, not the computer', $finding->explanation);

        // The bodies' own threshold decides when.
        $this->body->update(['not_reporting_days' => 90]);
        $this->assertFalse($school->fresh()->isSilent());

        $row = app(ConsolidationService::class)->notReporting(collect([tap($school->fresh(), fn () => $this->body->update(['not_reporting_days' => null]))->fresh()]))[0];
        $this->assertSame([74, false, '2026-09', true], [$row->days_silent, $row->never_reported, $row->last_period, $row->alive_but_silent]);
    }

    public function test_a_school_whose_last_month_is_in_is_never_called_quiet(): void
    {
        // A low threshold set when check-ins counted: November came on 1 December and nothing is due since.
        $school = $this->school('St Bede', ['2026-10', '2026-11'], ['not_reporting_days' => 7]);

        $this->assertSame(14, $school->daysSilent());
        $this->assertFalse($school->isSilent());
    }

    public function test_the_title_moves_with_the_text_while_the_question_is_open(): void
    {
        $this->school('St Bede', ['2026-09' => '2026-10-02 03:00']);
        app(FindingEngine::class)->sweep();

        Carbon::setTestNow('2026-12-25 09:00:00');
        app(FindingEngine::class)->sweep();

        $finding = Finding::withoutBodyScope()->sole();
        $this->assertSame('No report for 84 days', $finding->title, 'Its computer has not been in touch for ten days either.');
        $this->assertSame(84, $finding->figures['days_silent']);
    }

    public function test_reports_coming_again_close_the_question_in_whole_days(): void
    {
        $school = $this->school('St Bede', ['2026-09' => '2026-10-02 03:00']);
        $engine = app(FindingEngine::class);
        $engine->sweep();

        $school->forceFill(['last_report_at' => now()->addHours(5), 'last_period_received' => '2026-11'])->saveQuietly();
        Carbon::setTestNow(now()->addHours(8));
        $engine->sweep();

        $finding = Finding::withoutBodyScope()->sole();
        $this->assertSame(Finding::EXPLAINED, $finding->status);
        $this->assertStringContainsString('after 74 days without one', $finding->resolution_note);
        $this->assertSame('Reports have started again, after 74 days without one.', SyncEvent::where('type', SyncEvent::RECOVERED)->sole()->summary);
        $this->assertSame('Reports have started again, after 1 day without one.', \App\Support\EventText::resumed(1));
    }

    public function test_a_question_closed_without_a_report_does_not_say_that_reports_came(): void
    {
        $school = $this->school('St Bede', ['2026-09' => '2026-10-02 03:00']);
        $engine = app(FindingEngine::class);
        $engine->sweep();

        $school->update(['is_active' => false]);
        $engine->sweep();

        $finding = Finding::withoutBodyScope()->sole();
        $this->assertSame(Finding::EXPLAINED, $finding->status);
        $this->assertStringContainsString('It was switched off', $finding->resolution_note);
        $this->assertSame(0, SyncEvent::where('type', SyncEvent::RECOVERED)->count());
    }

    public function test_a_second_silence_is_asked_about_and_the_first_answer_stays(): void
    {
        $school = $this->school('St Bede', ['2026-08' => '2026-09-02 03:00']);
        $engine = app(FindingEngine::class);
        $engine->sweep();
        Finding::withoutBodyScope()->sole()->update(['status' => Finding::ACCEPTED, 'resolved_at' => now(), 'resolution_note' => 'The bursar was ill.']);

        // The same silence, seen again: the answer stands.
        $engine->sweep();
        $this->assertSame(1, Finding::withoutBodyScope()->count());

        // It sent September, and then stopped once more.
        $school->forceFill(['last_report_at' => now()->subDays(40), 'last_period_received' => '2026-09'])->saveQuietly();
        $engine->sweep();

        $this->assertSame([Finding::ACCEPTED, Finding::OPEN], Finding::withoutBodyScope()->orderBy('id')->pluck('status')->all());
        $this->assertSame('The bursar was ill.', Finding::withoutBodyScope()->orderBy('id')->first()->resolution_note);
    }

    public function test_a_shop_is_judged_on_anything_heard_as_before(): void
    {
        $shop = $this->school('Shop', [], ['last_heartbeat_at' => now()->subDays(3)], 'business');

        $this->assertFalse($shop->isSilent());
        $this->assertSame(3, $shop->daysSilent());
        $this->assertSame('up to date', ReportingState::of($shop)->text);

        $shop->forceFill(['last_heartbeat_at' => now()->subDays(50)])->saveQuietly();
        $this->assertTrue($shop->isSilent());
        $this->assertSame('quiet for 50 days', ReportingState::of($shop)->text);
    }

    public function test_a_shop_that_never_sent_anything_is_not_up_to_date(): void
    {
        $shop = $this->school('Bafoussam', [], ['last_heartbeat_at' => null, 'created_at' => now()->subDays(2)], 'business');
        $state = ReportingState::of($shop);

        $this->assertFalse($shop->isSilent());
        $this->assertSame([ReportingState::NEVER, 'warn', 'has not sent anything yet'], [$state->key, $state->tone, $state->text]);
        $this->assertSame('It has not sent anything yet. It was added here on 13 December 2026.', $state->sentence);

        // Its first check-in puts it right; a long time without any is silence, in red.
        $shop->forceFill(['last_heartbeat_at' => now()])->saveQuietly();
        $this->assertSame('up to date', ReportingState::of($shop)->text);
        $shop->forceFill(['last_heartbeat_at' => null, 'created_at' => now()->subDays(60)])->saveQuietly();
        $this->assertSame(['bad', 'never sent anything'], [ReportingState::of($shop)->tone, ReportingState::of($shop)->text]);

        // Its sales came, though it never checked in: it has been heard from.
        \App\Models\TradeDay::withoutGlobalScopes()->create(['body_id' => $shop->body_id, 'institution_id' => $shop->id, 'date' => '2026-12-14', 'currency' => 'XAF', 'categories' => [], 'sellers' => [], 'checks' => [], 'generated_at' => '2026-12-14T09:00:00Z', 'received_at' => now()->subDay()]);
        $this->assertFalse($shop->fresh()->isSilent());
        $this->assertSame('up to date', ReportingState::of($shop->fresh())->text);
    }

    public function test_a_month_sent_only_in_part_is_not_named_as_the_latest_received(): void
    {
        Carbon::setTestNow('2027-01-10 09:00:00');
        $school = $this->school('St Bede', ['2026-10' => '2026-11-01 03:00', '2026-12' => '2026-12-02 03:00'], ['last_heartbeat_at' => null]);
        $state = ReportingState::of($school);

        $this->assertSame('November 2026 not received; December 2026 only in part', $state->text);
        $this->assertSame('November 2026 has not arrived. The latest finished month received is October 2026. December 2026 was sent on 2 December, before the month ended, and the end of it is missing.', $state->sentence);

        // In the days of grace December is due, and November alone is late.
        Carbon::setTestNow('2027-01-04 09:00:00');
        $state = ReportingState::of($school->fresh());
        $this->assertSame('November 2026 not received', $state->text);
        $this->assertSame('November 2026 has not arrived. The latest finished month received is October 2026. December 2026 is due by 5 January.', $state->sentence);
    }

    public function test_a_start_date_moved_later_names_that_month_as_the_first(): void
    {
        $school = $this->school('St Bede', ['2026-03', '2026-04', '2026-05', '2026-06', '2026-07', '2026-08', '2026-09', '2026-10'], ['live_from' => '2026-12-01']);
        $state = ReportingState::of($school);

        $this->assertSame([ReportingState::DUE, 'December 2026, its first month, is still running', 'Its first month here, December 2026, has not finished yet.'], [$state->key, $state->text, $state->sentence]);

        Carbon::setTestNow('2027-01-03 09:00:00');
        $this->assertSame('December 2026 is due by 5 January', ReportingState::of($school->fresh())->text);
        Carbon::setTestNow('2027-01-06 09:00:00');
        $this->assertSame('December 2026 not received', ReportingState::of($school->fresh())->text);
    }

    public function test_old_texts_with_fractions_of_a_day_are_put_right(): void
    {
        $school = $this->school('St Bede');
        SyncEvent::record($school->id, SyncEvent::RECOVERED, null, 'Reporting resumed after 4.0000925925926 days of silence.');
        SyncEvent::record($school->id, SyncEvent::RECOVERED, null, 'Something else.');

        (require database_path('migrations/2026_12_25_000011_whole_days_in_silence_texts.php'))->up();

        $this->assertSame(['Reports have started again, after 4 days without one.', 'Something else.'], SyncEvent::orderBy('id')->pluck('summary')->all());
    }
}
