<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Finding;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Models\User;
use App\Services\ActivityService;
use App\Services\FindingEngine;
use App\Services\OnboardingChecklistService;
use App\Support\BodyContext;
use App\Support\ReportingState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\BuildsSchools;
use Tests\TestCase;

/**
 * Is it late? The Overview, the bubble, All schools, the set-up checklist and
 * the nightly question give one answer about one school on one day.
 */
class OneLatenessTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    private Body $body;

    private User $secretary;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startSchoolsConsole();
        $this->body = $this->makeBody('Archdiocese of Bamenda');
        $this->secretary = $this->person('Education Secretary', 'education_secretary', $this->body);
    }

    /** @param  array<string, string>  $months  period => when it arrived */
    private function sends(string $name, array $months, array $more = []): Institution
    {
        $school = $this->makeSchool($this->body, $name, ['contact_name' => 'Principal of '.$name, 'contact_phone' => '677000001']);

        foreach ($months as $period => $at) {
            // A month sent while it ran is still open in the school's system, unless a test closes it.
            $this->sendReport($school, period: $period)->forceFill(['received_at' => $at, 'generated_at' => $at, 'status' => ReportingState::endOf($period)->gt($at) ? 'provisional' : 'final'])->saveQuietly();
        }

        $school->forceFill($more + [
            'created_at' => '2025-12-01 08:00:00',
            'last_report_at' => $months ? max($months) : null,
            'last_period_received' => $months ? max(array_keys($months)) : null,
        ])->saveQuietly();

        return $school->refresh();
    }

    private function overview(?string $period = null): object
    {
        return $this->as($this->secretary)->get(route('body.dashboard', array_filter(['period' => $period])))->assertOk()->viewData('overview');
    }

    private function row(object $overview, Institution $school): object
    {
        return $overview->rows->first(fn ($row) => $row->institution->is($school))->report;
    }

    private function bubble(): \Illuminate\Support\Collection
    {
        $this->as($this->secretary);

        return collect(app(ActivityService::class)->for($this->secretary)['items'])->where('group', 'unfinished');
    }

    private function ticked(Institution $school): array
    {
        $step = collect(app(OnboardingChecklistService::class)->for($school->fresh())['steps'])->firstWhere('key', 'last_month');

        return [$step->label, $step->done];
    }

    public function test_a_month_sent_only_in_part_is_received_nowhere(): void
    {
        $school = $this->sends('St Martin', ['2026-10' => '2026-11-01 03:00:00', '2026-11' => '2026-11-12 03:00:00']);
        $this->sends('St Paul', ['2026-10' => '2026-11-01 03:00:00', '2026-11' => '2026-12-01 03:00:00']);

        $overview = $this->overview();
        $row = $this->row($overview, $school);
        $this->assertSame([ReportingState::PART, 'warn', 'November 2026 only in part, sent on 12 November', true], [$row->key, $row->tone, $row->text, $row->call]);
        $this->assertSame(['St Martin'], $overview->attention->map(fn ($r) => $r->institution->name)->all());
        $this->assertSame('1 of 2', $overview->tiles[0]->value);
        $this->assertStringContainsString('1 of 2 schools sent their report for November 2026. Still missing: St Martin (only in part).', $overview->tiles[0]->hint);

        // The same words on the list, and whom to call on both.
        $this->get(route('body.institutions.index'))->assertSee('November 2026 only in part, sent on 12 November')->assertSee('Principal of St Martin')->assertDontSee('Principal of St Paul');
        $this->get(route('body.dashboard'))->assertSee('Principal of St Martin')->assertDontSee('Principal of St Paul');

        $line = $this->bubble()->first(fn ($i) => str_starts_with($i['id'], 'missing:'));
        $this->assertSame('1 of 2 have a month missing', $line['title']);
        $this->assertSame('St Martin (November 2026 only in part, sent on 12 November)', $line['text']);

        $this->assertSame(['The report for November 2026 received', false], $this->ticked($school));
        $this->assertFalse($school->isSilent(), '33 days, with a limit of 35.');
        $this->travelTo('2026-12-20 09:00:00');
        $this->assertTrue($school->fresh()->isSilent());
    }

    public function test_an_earlier_month_missing_needs_a_call_though_the_last_one_came(): void
    {
        $school = $this->sends("St Albert", ['2026-09' => '2026-10-01 03:00:00', '2026-11' => '2026-12-01 03:00:00']);
        $this->sends('St Paul', ['2026-10' => '2026-11-01 03:00:00', '2026-11' => '2026-12-01 03:00:00']);

        $overview = $this->overview();
        $row = $this->row($overview, $school);
        $this->assertSame(['October 2026 not received', 'November 2026 received on 1 December 2026', true], [$row->text, $row->note, $row->call]);
        $this->assertSame(['St Albert'], $overview->attention->map(fn ($r) => $r->institution->name)->all());

        // November did come from both; that another month is missing is said beside it, and it is not green.
        $this->assertSame(['2 of 2', 'warn'], [$overview->tiles[0]->value, $overview->tiles[0]->tone]);
        $this->assertSame('Both schools sent their report for November 2026. At 1 school another month is missing.', $overview->tiles[0]->hint);

        // On the page of October, the month itself is the one missing.
        $row = $this->row($this->overview('2026-10'), $school);
        $this->assertSame([ReportingState::MISSING, 'October 2026 not received', null], [$row->key, $row->text, $row->note]);

        $this->assertStringContainsString('St Albert (October 2026 not received)', $this->bubble()->first(fn ($i) => str_starts_with($i['id'], 'missing:'))['text']);
        $this->get(route('body.institutions.index'))->assertSee('October 2026 not received');
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function days(): array
    {
        return [
            'the 1st' => ['2027-01-01 09:00:00', true],
            'the 2nd' => ['2027-01-02 09:00:00', true],
            'the 5th' => ['2027-01-05 09:00:00', true],
            // By the clock in Cameroon it is the 6th an hour before it is in London.
            'late on the 5th' => ['2027-01-05 23:30:00', false],
            'the 6th' => ['2027-01-06 09:00:00', false],
            'the 31st' => ['2027-01-31 09:00:00', false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('days')]
    public function test_nothing_is_late_until_the_fifth_is_over(string $now, bool $grace): void
    {
        $sent = ['2026-10' => '2026-11-01 03:00:00', '2026-11' => '2026-12-01 03:00:00'];
        $school = $this->sends('St Bede', $sent);
        $half = $this->sends('St Martin', $sent + ['2026-12' => '2026-12-20 03:00:00']);
        $this->sends('St Paul', $sent + ['2026-12' => '2027-01-01 03:00:00']);
        $this->travelTo($now);

        $overview = $this->overview();
        $this->assertSame('Reports for December 2026', $overview->tiles[0]->label);
        $this->assertSame('1 of 3', $overview->tiles[0]->value);
        $list = $this->get(route('body.institutions.index'))->assertOk();
        $line = $this->bubble()->first(fn ($i) => str_starts_with($i['id'], 'missing:'));

        if ($grace) {
            $this->assertSame([ReportingState::DUE, 'muted', 'Due by 5 January', false], [$this->row($overview, $school)->key, $this->row($overview, $school)->tone, $this->row($overview, $school)->text, $this->row($overview, $school)->call]);
            $this->assertSame('Due by 5 January', $this->row($overview, $half)->text);
            $this->assertCount(0, $overview->attention);
            $this->assertSame(['muted', '1 of 3 schools sent their report for December 2026. The others have until 5 January.'], [$overview->tiles[0]->tone, $overview->tiles[0]->hint]);
            $list->assertSee('December 2026 is due by 5 January')->assertDontSee('not received');
            $this->assertNull($line);
            $this->assertSame(['The report for November 2026 received', true], $this->ticked($school));
        } else {
            $this->assertSame([ReportingState::MISSING, 'December 2026 not received', true], [$this->row($overview, $school)->key, $this->row($overview, $school)->text, $this->row($overview, $school)->call]);
            $this->assertSame('December 2026 only in part, sent on 20 December', $this->row($overview, $half)->text);
            $this->assertCount(2, $overview->attention);
            $this->assertStringContainsString('Still missing: St Bede, St Martin (only in part)', $overview->tiles[0]->hint);
            $list->assertSee('December 2026 not received')->assertDontSee('is due by');
            $this->assertSame('2 of 3 have a month missing', $line['title']);
            $this->assertSame(['The report for December 2026 received', false], $this->ticked($school));
        }
    }

    public function test_no_report_at_all_in_the_first_days_is_due_and_not_missing(): void
    {
        $sent = ['2026-10' => '2026-11-01 03:00:00', '2026-11' => '2026-12-01 03:00:00'];
        $this->sends('St Bede', $sent);
        $this->sends('St Paul', $sent);
        $this->travelTo('2027-01-03 09:00:00');

        $tile = $this->overview()->tiles[0];
        $this->assertSame(['0 of 2', 'muted', 'No report has arrived for December 2026 yet. It is due by 5 January.'], [$tile->value, $tile->tone, $tile->hint]);
    }

    public function test_a_missing_month_does_not_hide_behind_the_running_one(): void
    {
        // December, still running, came on the 1st; November never did.
        $this->travelTo('2026-12-25 09:00:00');
        $school = $this->sends('St Pius', ['2026-10' => '2026-11-01 03:00:00', '2026-12' => '2026-12-01 03:00:00'], ['not_reporting_days' => 10]);

        $this->assertTrue($school->isSilent());
        app(FindingEngine::class)->sweep();
        $this->assertStringContainsString('November 2026 has not arrived.', Finding::withoutBodyScope()->sole()->explanation);
        app(FindingEngine::class)->sweep();
        $this->assertTrue(Finding::withoutBodyScope()->sole()->isOpen());

        // Shown on the running month too, which nobody owes yet.
        $row = $this->row($overview = $this->overview('2026-12'), $school);
        $this->assertSame([ReportingState::RUNNING, 'bad', 'November 2026 not received', 'December 2026 is still running, last sent on 1 December 2026'], [$row->key, $row->tone, $row->text, $row->note]);
        $this->assertSame('not due', $overview->tiles[0]->value);
        $this->assertSame('December 2026 has not finished, so no report is due yet. Another month is missing.', $overview->tiles[0]->hint);

        // December arrives in the days of grace; November is still what is asked for.
        $this->assertSame(['The report for November 2026 received', false], $this->ticked($school));
        $this->travelTo('2027-01-03 09:00:00');
        $this->assertSame(['The report for November 2026 received', false], $this->ticked($this->sends('St Leo', ['2026-10' => '2026-11-01 03:00:00', '2026-12' => '2027-01-01 03:00:00'])));
    }

    public function test_a_gap_long_ago_is_named_and_is_not_silence(): void
    {
        // It sent its last month and has a short limit: September is missing, and it is not quiet.
        $school = $this->sends('St Bede', ['2026-08' => '2026-09-01 03:00:00', '2026-10' => '2026-11-01 03:00:00', '2026-11' => '2026-12-01 03:00:00'], ['not_reporting_days' => 7]);

        $this->assertFalse($school->isSilent());
        $this->assertSame(['September 2026 not received', 'warn'], [ReportingState::of($school)->text, ReportingState::of($school)->tone]);
        $this->assertTrue(ReportingState::of($school)->needsACall());
    }

    public function test_a_school_is_not_asked_for_months_before_its_first(): void
    {
        $school = $this->sends('New School', ['2026-12' => '2026-12-02 03:00:00']);
        $this->sends('St Paul', ['2026-10' => '2026-11-01 03:00:00', '2026-11' => '2026-12-01 03:00:00']);

        $overview = $this->overview();
        $this->assertSame([ReportingState::BEFORE, 'muted', 'Not expected: its first month here is December 2026', false], [$this->row($overview, $school)->key, $this->row($overview, $school)->tone, $this->row($overview, $school)->text, $this->row($overview, $school)->call]);
        $this->assertSame('1 of 1', $overview->tiles[0]->value);
        $this->assertSame(['The report for December 2026 received', false], $this->ticked($school));
        $this->get(route('body.institutions.show', ['institution' => $school, 'period' => '2026-11']))->assertOk()
            ->assertSee('Its first month here, December 2026, has not finished yet.')->assertDontSee('That is missing information');

        // Nor in the days of grace of the month it started in.
        $this->travelTo('2026-12-03 09:00:00');
        $this->assertSame('December 2026, its first month, is still running', ReportingState::of($school)->text);

        $this->travelTo('2027-01-04 09:00:00');
        $this->assertSame('December 2026 is due by 5 January', ReportingState::of($school)->text);
        $school->forceFill(['last_heartbeat_at' => now()->subHour()])->saveQuietly();
        $this->assertSame(['The report for December 2026 received', true], $this->ticked($school));
    }

    public function test_every_page_says_the_same_of_every_school_all_the_year_round(): void
    {
        $this->travelTo('2027-02-10 09:00:00');
        $whole = fn (array $months) => collect($months)->mapWithKeys(fn ($m) => [$m => Carbon::createFromFormat('!Y-m', $m)->addMonth()->addHours(3)->toDateTimeString()])->all();
        $schools = [
            $this->sends('Good', $whole(['2026-10', '2026-11', '2026-12', '2027-01'])),
            $this->sends('Late', $whole(['2026-10', '2026-11'])),
            $this->sends('Gap', $whole(['2026-10', '2026-12', '2027-01'])),
            $this->sends('Never', []),
            $this->sends('Moving', [], ['live_from' => '2030-01-01']),
            $this->sends('Half', ['2027-01' => '2027-01-20 03:00:00'] + $whole(['2026-10', '2026-11', '2026-12'])),
        ];

        foreach (['2027-01-31 09:00', '2027-02-01 09:00', '2027-02-05 09:00', '2027-02-06 09:00', '2027-02-28 09:00', '2027-03-05 09:00', '2027-03-06 09:00', '2027-03-31 09:00'] as $day) {
            $this->travelTo($day);
            $overview = $this->overview();
            $late = $overview->rows->filter(fn ($row) => $row->report->call)->map(fn ($row) => $row->institution->name)->sort()->values()->all();
            $list = $this->get(route('body.institutions.index'))->assertOk();
            $states = $list->viewData('states');
            $this->assertSame(collect($schools)->filter(fn ($s) => $states[$s->id]->needsACall())->pluck('name')->sort()->values()->all(), $late, $day);
            $this->assertSame($late, $overview->attention->map(fn ($row) => $row->institution->name)->sort()->values()->all(), $day);

            $line = $this->bubble()->first(fn ($i) => str_starts_with($i['id'], 'missing:'));
            $this->assertStringStartsWith(count($late).' of 5 ', $line['title'], $day);

            foreach ($schools as $school) {
                // Nobody is asked about at night who is not to be called by day.
                $this->assertTrue(! $school->fresh()->isSilent() || $states[$school->id]->needsACall(), $day.' '.$school->name);
                $row = $this->row($overview, $school);
                if ($row->call) {
                    $this->assertSame(\Illuminate\Support\Str::ucfirst($states[$school->id]->text), $row->text, $day.' '.$school->name);
                }
            }
        }
    }

    /** Half of November came, and then nothing: December does not make it forgotten. */
    public function test_a_month_sent_only_in_part_is_still_asked_for_when_the_next_is_missing_too(): void
    {
        $half = $this->sends('St Pius', ['2026-10' => '2026-11-01 03:00:00', '2026-11' => '2026-11-20 03:00:00']);
        $this->sends('St Paul', ['2026-10' => '2026-11-01 03:00:00', '2026-11' => '2026-12-01 03:00:00', '2026-12' => '2027-01-01 03:00:00', '2027-01' => '2027-02-01 03:00:00']);
        $words = 'December 2026 not received; November 2026 only in part';

        foreach (['2027-01-05 09:00', '2027-01-06 09:00', '2027-01-31 09:00', '2027-02-05 09:00', '2027-02-06 09:00'] as $day) {
            $this->travelTo($day);
            $state = ReportingState::of($half->fresh());
            $expected = match (true) {
                $day < '2027-01-06' => 'November 2026 only in part, sent on 20 November',
                $day < '2027-02-06' => $words,
                default => 'December 2026 and January 2027 not received; November 2026 only in part',
            };
            $this->assertSame($expected, $state->text, $day);
            $this->assertTrue($state->callIsAbout('2026-11') && $state->isBehind(), $day);
            $this->assertStringContainsString('November 2026 was sent on 20 November, before the month ended', $state->sentence, $day);
            $this->assertSame($expected, $this->row($this->overview(), $half)->text, $day);
            $this->get(route('body.institutions.index'))->assertOk()->assertSee($expected);
            $this->get(route('body.institutions.show', $half))->assertOk()->assertSee('November 2026 was sent on 20 November, before the month ended');
            $this->assertStringContainsString('November 2026 only in part', $this->bubble()->first(fn ($i) => str_starts_with($i['id'], 'missing:'))['text'], $day);
        }

        // The question at night, and the page of the month itself.
        app(FindingEngine::class)->sweep();
        $this->assertStringContainsString('December 2026 and January 2027 have not arrived. The latest finished month received is October 2026. November 2026 was sent on 20 November', Finding::withoutBodyScope()->sole()->explanation);
        $row = $this->row($this->overview('2026-11'), $half);
        $this->assertSame([ReportingState::PART, null], [$row->key, $row->note]);
    }

    /** As far back as a missing month is named, and no further. */
    public function test_half_a_month_of_more_than_a_year_ago_is_not_named(): void
    {
        $this->travelTo('2027-12-15 09:00:00');
        $school = $this->sends('St Pius', ['2026-10' => '2026-11-01 03:00:00', '2026-11' => '2026-11-20 03:00:00']);
        $this->assertSame('December 2026 to November 2027 not received', ReportingState::of($school)->text);
    }

    /** Closed for Christmas on the 20th, and the computer off since: nothing more will come of December, and nothing is missing. */
    public function test_a_month_the_school_closed_before_it_ended_is_whole(): void
    {
        $sent = ['2026-10' => '2026-11-01 03:00:00', '2026-11' => '2026-12-01 03:00:00', '2026-12' => '2026-12-20 15:00:00'];
        $closed = $this->sends('St Benedict', $sent);
        $open = $this->sends('St Martin', $sent);
        PeriodReport::withoutBodyScope()->where('period', '2026-12')->where('institution_id', $closed->id)->update(['status' => 'final']);

        foreach (['2027-01-01 09:00', '2027-01-05 09:00', '2027-01-06 09:00', '2027-01-31 09:00'] as $day) {
            $this->travelTo($day);
            $state = ReportingState::of($closed->fresh());
            $this->assertSame([ReportingState::UP_TO_DATE, false, true], [$state->key, $state->needsACall(), $state->isWhole('2026-12')], $day);
            $this->assertSame('December 2026 was closed in its system before the month ended, and sent on 20 December.', $state->note, $day);
            $this->assertFalse($closed->fresh()->isSilent());
            $this->assertSame('Received 20 December 2026', $this->row($this->overview(), $closed)->text, $day);
            $this->assertSame(['The report for December 2026 received', true], $this->ticked($closed), $day);
            $this->get(route('body.institutions.show', ['institution' => $closed, 'period' => '2026-12']))->assertOk()
                ->assertSee('The month is closed.')->assertDontSee('The end of the month is missing')->assertDontSee('has sent no change');
        }

        $this->assertSame('December 2026 only in part, sent on 20 December', ReportingState::of($open->fresh())->text);

        // Opened again in the school's system and sent so: then it is judged as any other.
        PeriodReport::withoutBodyScope()->where('period', '2026-12')->where('institution_id', $closed->id)->update(['status' => 'provisional']);
        $this->assertSame('December 2026 only in part, sent on 20 December', ReportingState::of($closed->fresh())->text);

        // The month after is asked for as ever.
        PeriodReport::withoutBodyScope()->where('period', '2026-12')->where('institution_id', $closed->id)->update(['status' => 'final']);
        $this->travelTo('2027-02-06 09:00:00');
        $this->assertSame('January 2027 not received', ReportingState::of($closed->fresh())->text);
        $this->assertStringContainsString('The latest finished month received is December 2026.', ReportingState::of($closed->fresh())->sentence);
    }

    /** One that never sent anything owes neither a month that is still running nor one from before its start. */
    public function test_a_school_that_never_sent_owes_no_month_still_running_or_before_its_start(): void
    {
        $this->travelTo('2026-12-25 09:00:00');
        $never = $this->sends('St Agnes', []);
        $later = $this->sends('St Agatha', [], ['live_from' => '2027-01-01']);

        // December is not over: nobody has missed it, and nothing but the first report is missing.
        $overview = $this->overview('2026-12');
        $this->assertSame(['not due', 'muted', 'December 2026 has not finished, so no report is due yet. 1 is still being set up.'], [$overview->tiles[0]->value, $overview->tiles[0]->tone, $overview->tiles[0]->hint]);
        $this->assertSame([ReportingState::RUNNING, 'Has not sent anything yet', true, false], [($row = $this->row($overview, $never))->key, $row->text, $row->call, $row->other]);
        // November is owed, by the one that is live.
        $this->assertStringStartsWith('No report has arrived for November 2026 yet. Still missing: St Agnes.', $this->overview('2026-11')->tiles[0]->hint);

        foreach (['2027-01-01 09:00', '2027-01-05 09:00', '2027-01-06 09:00', '2027-01-31 09:00', '2027-02-06 09:00'] as $day) {
            $this->travelTo($day);
            foreach (['2026-11', '2026-12'] as $before) {
                $overview = $this->overview($before);
                $this->assertSame('0 of 1', $overview->tiles[0]->value, $day.' '.$before);
                $this->assertStringNotContainsString('St Agatha', $overview->tiles[0]->hint, $day);
                $this->assertStringNotContainsString('nother month is missing', $overview->tiles[0]->hint, $day);
                $this->assertSame([ReportingState::BEFORE, 'Has not sent anything yet', false], [($row = $this->row($overview, $later))->key, $row->text, $row->other], $day);
                $this->get(route('body.institutions.show', ['institution' => $later, 'period' => $before]))->assertOk()
                    ->assertSee('Not expected: its first month here is January 2027.')->assertDontSee('That is missing information');
            }
            $this->assertSame('not due', $this->overview($day < '2027-02' ? '2027-02' : '2027-03')->tiles[0]->value, $day);
        }

        // From the 6th of February January is owed by both.
        $this->assertSame('No report has arrived for January 2027 yet. Still missing: St Agatha, St Agnes.', $this->overview('2027-01')->tiles[0]->hint);
    }

    /** Nor does the bubble say that it has not sent a month from before its start. */
    public function test_the_bubble_does_not_say_a_school_missed_a_month_before_its_start(): void
    {
        $this->travelTo('2027-01-10 09:00:00');
        $this->sends('St Agatha', [], ['live_from' => '2027-01-01']);
        $this->sends('St Paul', ['2026-12' => '2027-01-01 03:00:00']);
        $line = $this->bubble()->first(fn ($i) => str_starts_with($i['id'], 'missing:'));
        $this->assertSame(['1 of 2 need a call about their reports', 'St Agatha (has not sent anything yet)'], [$line['title'], $line['text']]);

        // Once January is over, it is January that is missing.
        $this->travelTo('2027-02-06 09:00:00');
        $this->sends('St Mark', ['2026-12' => '2027-01-01 03:00:00', '2027-01' => '2027-02-01 03:00:00']);
        PeriodReport::withoutBodyScope()->where('period', '2026-12')->delete();
        $line = $this->bubble()->first(fn ($i) => str_starts_with($i['id'], 'missing:'));
        $this->assertSame('2 of 3 have not sent January 2027 yet', $line['title']);
    }
}
