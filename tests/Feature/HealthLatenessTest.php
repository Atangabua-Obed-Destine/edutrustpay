<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Institution;
use App\Models\User;
use App\Services\ActivityService;
use App\Support\Ai\BodyAssistant;
use App\Support\ReportingState;
use EdutrustPay\Contract\Canonical;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsSchools;
use Tests\TestCase;

/**
 * Is a hospital late? The health Overview and dashboard give the same answer
 * as the list of facilities and the bubble, on the same day.
 */
class HealthLatenessTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    private Body $body;

    private User $director;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startSchoolsConsole();
        $this->body = $this->makeBody('Bamenda Health Services', null, ['sector' => 'health']);
        $this->director = $this->person('Health Director', 'health_coordinator', $this->body);
    }

    /** @param  array<string, string>  $months  period => when it arrived */
    private function sends(string $name, array $months, array $more = []): Institution
    {
        $facility = $this->makeSchool($this->body, $name, ['type' => 'health', 'system' => 'posinnova', 'contact_name' => 'Matron of '.$name, 'contact_phone' => '677000001']);

        foreach ($months as $period => $at) {
            $payload = Canonical::encode(['period' => $period, 'operational' => ['health_activity' => ['outpatients_new' => 100, 'outpatients_returning' => 20, 'admissions' => 10, 'deaths' => 0]]]);
            $this->sendReport($facility, period: $period)->forceFill([
                'received_at' => $at, 'generated_at' => $at, 'status' => ReportingState::endOf($period)->gt($at) ? 'provisional' : 'final', 'capabilities' => ['health_activity'], 'payload' => $payload, 'payload_hash' => hash('sha256', $payload),
            ])->saveQuietly();
        }

        $facility->forceFill($more + ['created_at' => '2025-12-01 08:00:00', 'last_report_at' => $months ? max($months) : null])->saveQuietly();

        return $facility->refresh();
    }

    private function health(?string $period = null, string $page = 'body.dashboard'): object
    {
        return $this->as($this->director)->get(route($page, array_filter(['period' => $period])))->assertOk()->viewData('health');
    }

    private function bubble(): ?array
    {
        $this->as($this->director);

        return collect(app(ActivityService::class)->for($this->director)['items'])->first(fn ($i) => str_starts_with($i['id'], 'missing:'));
    }

    /** @return list<string> the names to call by the list of facilities */
    private function calledByTheList(): array
    {
        $list = $this->as($this->director)->get(route('body.institutions.index'))->assertOk();

        return $list->viewData('institutions')->filter(fn ($i) => $list->viewData('states')[$i->id]->needsACall())->pluck('name')->sort()->values()->all();
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function days(): array
    {
        return [
            'the 1st' => ['2027-01-01 09:00:00', true],
            'the 5th' => ['2027-01-05 09:00:00', true],
            'late on the 5th, the 6th in Cameroon' => ['2027-01-05 23:30:00', false],
            'the 6th' => ['2027-01-06 09:00:00', false],
            'the 31st' => ['2027-01-31 09:00:00', false],
        ];
    }

    #[DataProvider('days')]
    public function test_no_facility_is_late_until_the_fifth_is_over(string $now, bool $grace): void
    {
        $sent = ['2026-10' => '2026-11-01 03:00:00', '2026-11' => '2026-12-01 03:00:00'];
        $this->sends('St Blaise Hospital', $sent);
        $this->sends('St Luke Health Centre', $sent + ['2026-12' => '2026-12-20 03:00:00']);
        $this->sends('St Mary Hospital', $sent + ['2026-12' => '2027-01-01 03:00:00']);
        $this->travelTo($now);

        $health = $this->health();
        $this->assertSame([1, 3], [$health->reporting->received, $health->reporting->expected]);
        // From how many the figures come is another matter: the half-sent month is in them.
        $this->assertSame([2, 3], [$health->reported, $health->expected]);
        $this->assertSame($this->calledByTheList(), $health->reporting->toCall->map(fn ($row) => $row->institution->name)->sort()->values()->all());
        $page = $this->get(route('body.dashboard'))->assertSee('from 2 of 3 facilities');
        $dashboard = $this->get(route('body.health.dashboard'))->assertOk();

        if ($grace) {
            $this->assertNull($this->bubble());
            $page->assertSee('The others have until 5 January.')->assertSee('1 of 3 health facilities sent their report for December 2026. The others have until 5 January.')
                ->assertDontSee('still to call')->assertDontSee('Who to call</p>', false)->assertDontSee('not reported December 2026')->assertDontSee('Matron of');
            $dashboard->assertSee('The others have until 5 January.')->assertDontSee('still to call');
        } else {
            $this->assertSame('2 of 3 have a month missing', $this->bubble()['title']);
            $page->assertSee('2 still to call')->assertSee('2 facilities have a month missing')
                ->assertSeeInOrder(['Who to call</p>', 'St Blaise Hospital', 'December 2026 not received', 'Matron of St Blaise Hospital', 'St Luke Health Centre', 'December 2026 only in part, sent on 20 December', 'Matron of St Luke'], false)
                ->assertDontSee('Matron of St Mary Hospital')->assertDontSee('have until');
            $dashboard->assertSee('2 still to call')->assertSee('St Luke Health Centre · Dec 26: only in part')->assertSee('St Mary Hospital · Dec 26: reported')->assertSee('St Blaise Hospital · Dec 26: not sent');
        }
    }

    public function test_nothing_at_all_in_the_first_days_is_due_and_not_missing(): void
    {
        $this->sends('St Blaise Hospital', ['2026-11' => '2026-12-01 03:00:00']);
        $this->travelTo('2027-01-03 09:00:00');

        $this->assertSame(['muted', 'Due by 5 January.'], [$this->health()->reporting->tone, $this->health()->reporting->line]);
        $this->get(route('body.dashboard'))->assertSee('No report has arrived for December 2026 yet. It is due by 5 January.')->assertSee('Nothing waiting on you for December 2026.');
    }

    public function test_an_earlier_month_missing_is_called_about_though_the_last_one_came(): void
    {
        $this->sends('St Blaise Hospital', ['2026-09' => '2026-10-01 03:00:00', '2026-11' => '2026-12-01 03:00:00']);
        $this->sends('St Mary Hospital', ['2026-10' => '2026-11-01 03:00:00', '2026-11' => '2026-12-01 03:00:00']);

        $health = $this->health();
        $this->assertSame([2, 2, 'warn', '1 still to call'], [$health->reporting->received, $health->reporting->expected, $health->reporting->tone, $health->reporting->line]);
        $this->get(route('body.dashboard'))->assertSee('1 facility has a month missing')
            ->assertSeeInOrder(['Who to call</p>', 'October 2026 not received', 'November 2026 received on 1 December 2026', 'Matron of St Blaise Hospital'], false)
            ->assertDontSee('Every facility has reported.');
        $this->assertSame(['St Blaise Hospital'], $this->calledByTheList());
    }

    public function test_one_missing_month_is_named_and_everything_in_is_said_plainly(): void
    {
        $sent = ['2026-10' => '2026-11-01 03:00:00'];
        $late = $this->sends('St Blaise Hospital', $sent);
        $this->sends('St Mary Hospital', $sent + ['2026-11' => '2026-12-01 03:00:00']);
        $this->as($this->director)->get(route('body.dashboard'))->assertOk()->assertSee('1 facility has not reported November 2026');

        $this->sendReport($late)->forceFill(['received_at' => '2026-12-02 03:00:00'])->saveQuietly();
        $this->get(route('body.dashboard'))->assertOk()->assertSee('Every facility has reported.')
            ->assertSee('Both health facilities sent their report for November 2026.')->assertDontSee('still to call');
    }

    public function test_a_month_still_running_and_a_facility_being_set_up_are_waited_for_by_nobody(): void
    {
        $this->sends('St Blaise Hospital', ['2026-10' => '2026-11-01 03:00:00', '2026-11' => '2026-12-01 03:00:00']);
        $this->sends('St Agnes Clinic', [], ['live_from' => '2030-01-01']);

        $health = $this->health();
        $this->assertSame([1, 1, 1, 1], [$health->reporting->received, $health->reporting->expected, $health->reported, $health->expected]);
        $this->get(route('body.dashboard'))->assertSee('2 health facilities')->assertSee('Every facility has reported.')
            ->assertSee('1 is still being set up.')->assertDontSee('of 2 facilities')->assertDontSee('From 1 of 2 only');

        $running = $this->health('2026-12');
        $this->assertSame([0, 'muted', 'December 2026 has not finished, so no report is due yet. 1 is still being set up.'], [$running->reporting->expected, $running->reporting->tone, $running->reporting->line]);
        $this->get(route('body.health.dashboard', ['period' => '2026-12']))->assertOk()->assertSee('not due')->assertDontSee('still to call');
    }

    public function test_the_assistant_is_told_the_same(): void
    {
        $sent = ['2026-10' => '2026-11-01 03:00:00', '2026-11' => '2026-12-01 03:00:00'];
        $this->sends('St Blaise Hospital', $sent);
        $this->travelTo('2027-01-03 09:00:00');
        $this->as($this->director);

        $brief = app(BodyAssistant::class)->brief($this->director)['health_2026-12'];
        $this->assertSame(['0 of 1', 'No report has arrived for December 2026 yet. It is due by 5 January.', []], [$brief['facilities_reported'], $brief['reporting'], $brief['who_to_call']]);
        $this->assertSame(ReportingState::lastFinishedMonth(), '2026-12');
    }

    public function test_the_grid_of_months_keeps_its_hidden_words_inside_its_own_scroller(): void
    {
        $this->sends('St Mary Hospital', []);

        // The words "not sent" for a screen reader are placed freely: without a positioned
        // parent they widen the whole page on a phone.
        $page = $this->as($this->director)->get(route('body.health.dashboard'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<div class="([^"]*)">\s*<table(?:(?!</table>).)*<span class="sr-only">not sent</span>#s', $page, $grid));
        $this->assertContains('relative', explode(' ', $grid[1]));
    }

    public function test_no_school_word_on_any_of_it(): void
    {
        $this->sends('St Blaise Hospital', ['2026-09' => '2026-10-01 03:00:00', '2026-11' => '2026-11-12 03:00:00']);
        $this->sends('St Mary Hospital', []);

        foreach (['2026-12-15 09:00', '2027-01-03 09:00'] as $day) {
            $this->travelTo($day);
            foreach (['body.dashboard', 'body.health.dashboard'] as $page) {
                $text = strip_tags(preg_replace('#<(script|style)\b.*?</\1>|<!--.*?-->#si', '', $this->as($this->director)->get(route($page))->assertOk()->getContent()));
                $this->assertDoesNotMatchRegularExpression('/\b(schools?|pupils?|fees)\b/i', $text, $page.' '.$day);
            }
        }
    }

    public function test_a_facility_that_never_sent_has_missed_no_month_that_is_still_running(): void
    {
        $this->travelTo('2026-12-25 09:00:00');
        $this->sends('St Mary', []);
        $page = $this->as($this->director)->get(route('body.dashboard', ['period' => '2026-12']))->assertOk();
        $this->assertSame([0, 0], [$page->viewData('health')->reporting->received, $page->viewData('health')->reporting->expected]);
        $page->assertSee('1 facility to call about its reports')->assertDontSee('has not reported December')->assertDontSee('has a month missing');
        $this->get(route('body.dashboard', ['period' => '2026-11']))->assertOk()->assertSee('1 facility has not reported November 2026');
    }

    public function test_the_chart_of_who_reported_does_not_count_a_month_sent_only_in_part(): void
    {
        $this->travelTo('2026-12-15 10:00:00');
        $this->sends('St Blaise', ['2026-10' => '2026-11-01 03:00:00', '2026-11' => '2026-12-01 03:00:00']);
        $this->sends('St Camillus', ['2026-10' => '2026-11-01 03:00:00', '2026-11' => '2026-11-12 03:00:00']);

        $page = $this->as($this->director)->get(route('body.health.dashboard', ['period' => '2026-11']))->assertOk()
            ->assertSee('How many of the 2 facilities sent each whole month: one sent only in part is not counted.')->assertSee('only in part');
        $sent = array_combine($page->viewData('months'), $page->viewData('reportedBy'));
        $this->assertSame([2, 1, 0], [$sent['2026-10'], $sent['2026-11'], $sent['2026-01']]);
        // The same as the tile above it.
        $this->assertSame(1, $page->viewData('health')->reporting->received);
    }

    /** The dashboard showed a case of cholera in December and under it "0/1"; Disease alerts showed the same case with "1/1". */
    public function test_the_dashboard_and_disease_alerts_count_the_same_facilities_for_a_month_sent_in_part(): void
    {
        $this->travelTo('2026-12-25 10:00:00');
        $hospital = $this->sends('St Blaise', ['2026-11' => '2026-12-01 03:00:00', '2026-12' => '2026-12-02 03:00:00']);
        $this->sends('St Camillus', ['2026-11' => '2026-12-01 03:00:00']);
        // One still being set up is out of neither.
        $this->sends('St Luke', [], ['live_from' => '2027-06-01']);
        $payload = Canonical::encode(['period' => '2026-12', 'operational' => ['health_activity' => ['outpatients_new' => 4, 'outpatients_returning' => 0, 'notifiable' => [['disease' => 'Cholera', 'cases' => 1]]]]]);
        $hospital->reportFor('2026-12')->forceFill(['payload' => $payload, 'payload_hash' => hash('sha256', $payload)])->saveQuietly();

        $words = fn ($page) => trim(preg_replace('~\s+~', ' ', strip_tags(str_replace('<', ' <', $page->getContent()))));
        $dashboard = $this->as($this->director)->get(route('body.health.dashboard', ['period' => '2026-12']))->assertOk();
        $alerts = $this->get(route('body.health.diseases', ['range' => 'custom', 'from' => '2026-01', 'to' => '2026-12']))->assertOk();

        $line = 'Facilities counted 0/2 0/2 0/2 0/2 0/2 0/2 0/2 0/2 0/2 0/2 2/2 1/2';
        $this->assertStringContainsString('Cholera 1 '.$line, $words($dashboard));
        $this->assertStringContainsString($line, $words($alerts));
        $this->assertStringContainsString('a month sent only in part included', $words($dashboard));
        $this->assertStringContainsString('a month sent only in part included', $words($alerts));
        // Who reported keeps to whole months.
        $this->assertSame(0, last($dashboard->viewData('reportedBy')));
    }
}
