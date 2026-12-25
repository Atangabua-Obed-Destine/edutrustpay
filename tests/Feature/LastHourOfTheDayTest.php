<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\ComplianceCase;
use App\Models\IndicatorDataset;
use App\Models\IndicatorSubmission;
use App\Models\Institution;
use App\Models\InstitutionNote;
use App\Models\Regulation;
use App\Models\RegulationWaiver;
use App\Services\IndicatorService;
use App\Support\Ai\BodyAssistant;
use App\Support\DayRange;
use App\Support\FormPeriods;
use App\Support\MonthRange;
use App\Support\Term;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\BuildsSchools;
use Tests\TestCase;

/**
 * The server's clock is an hour behind Cameroon. From midnight to one there,
 * "today" and "this month" are the reader's: not the day or the month that has
 * just ended.
 */
class LastHourOfTheDayTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    private Body $body;

    private Institution $school;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startSchoolsConsole();
        $this->body = $this->makeBody('Archdiocese of Bamenda');
        $this->school = $this->makeSchool($this->body, 'St Bede');
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string}> now by the server's clock, today, last month, the first month of the quarter */
    public static function moments(): array
    {
        return [
            'the 1st, at noon' => ['2026-12-01 11:00:00', '2026-12-01', '2026-11', '2026-10'],
            'an ordinary night' => ['2026-12-15 23:30:00', '2026-12-16', '2026-11', '2026-10'],
            'half past midnight on 1 December' => ['2026-11-30 23:30:00', '2026-12-01', '2026-11', '2026-10'],
            'half past midnight on New Year\'s Day' => ['2026-12-31 23:30:00', '2027-01-01', '2026-12', '2027-01'],
            'half past midnight on 1 March' => ['2027-02-28 23:30:00', '2027-03-01', '2027-02', '2027-01'],
            '31 March, in the morning' => ['2027-03-31 09:00:00', '2027-03-31', '2027-02', '2027-01'],
        ];
    }

    #[DataProvider('moments')]
    public function test_the_ready_ranges_are_the_readers(string $now, string $today, string $lastMonth, string $quarter): void
    {
        $this->travelTo($now);
        $this->assertSame($today, local_today()->format('Y-m-d'));

        $months = MonthRange::presets(9);
        $year = substr($today, 0, 4);
        $this->assertSame([$lastMonth, $lastMonth], [$months['last_month']['from'], $months['last_month']['to']]);
        $this->assertSame($lastMonth, $months['last_12']['to']);
        $this->assertSame([$quarter, max($quarter, $lastMonth)], [$months['this_quarter']['from'], $months['this_quarter']['to']]);
        $this->assertSame([$year.'-01', ($year - 1).'-01'], [$months['this_year']['from'], $months['last_year']['from']]);
        $this->assertSame('2026-09', $months['this_financial']['from']);
        $this->assertSame(substr($today, 0, 7), MonthRange::custom($lastMonth, '2099-01')->to);

        $days = DayRange::presets();
        $yesterday = \Illuminate\Support\Carbon::parse($today)->subDay()->format('Y-m-d');
        $this->assertSame($yesterday, $days['yesterday']['to']);
        $this->assertSame(substr($today, 0, 7).'-01', $days['this_month']['from']);
        $this->assertSame($lastMonth.'-01', $days['last_month']['from']);
        $this->assertSame($today, DayRange::custom($yesterday, '2099-01-01')->to);
    }

    public function test_the_first_day_of_the_financial_year_begins_at_midnight_in_cameroon(): void
    {
        $this->travelTo('2027-08-31 23:30:00');
        $this->assertSame(['2027-09', '2026-09'], [MonthRange::presets(9)['this_financial']['from'], MonthRange::presets(9)['last_financial']['from']]);
    }

    public function test_the_months_a_page_offers_and_the_term_it_counts_from(): void
    {
        $this->as($this->person('Mr Tabi', 'bursary_head', $this->body));
        $this->travelTo('2026-12-31 23:30:00');

        $this->assertSame('2027-01', $this->get(route('body.dashboard'))->assertOk()->viewData('periodOptions')[0]);
        $this->assertSame('2027-01', $this->get(route('body.budgets.compare'))->assertOk()->viewData('periodOptions')[0]);
        // The month button: a month that has begun can be picked, and "Last month" is December.
        $this->get(route('body.people.index', ['period' => '2026-11']))->assertOk()->assertSee('period=2027-01', false)->assertSeeInOrder(['Last month', 'December 2026']);
        $this->get(route('body.institutions.monthly', [$this->school, '2026-12']))->assertOk()
            ->assertSee('No report has arrived for December 2026.')->assertDontSee('has not finished');

        $this->assertSame(['2027-01-01', '2027-01-01'], [Term::current(true)->from->format('Y-m-d'), Term::current(false)->from->format('Y-m-d')]);
    }

    public function test_a_visit_paid_today_can_be_written_down_and_one_tomorrow_cannot(): void
    {
        $this->travelTo('2026-12-15 23:30:00');
        $this->as($this->person('Sister Ruth', 'education_secretary', $this->body));
        $note = fn (string $on) => ['school' => $this->school->uuid, 'kind' => 'visit', 'noted_on' => $on, 'body' => 'Went to see the bursar.'];

        $this->get(route('body.visits.index'))->assertOk()->assertSee('value="2026-12-16" max="2026-12-16"', false);
        $this->get(route('body.institutions.show', $this->school))->assertOk()->assertSee('max="2026-12-16"', false);
        $this->post(route('body.visits.store'), $note('2026-12-16'))->assertSessionHasNoErrors();
        $this->post(route('body.visits.store'), $note('2026-12-17'))->assertSessionHasErrors(['noted_on' => 'The date cannot be in the future.']);
        $this->assertSame(1, InstitutionNote::query()->count());
    }

    public function test_what_was_due_yesterday_is_overdue_as_soon_as_the_day_has_changed(): void
    {
        $question = $this->question($this->school, more: ['awaiting_reply' => true, 'asked_who' => 'The bursar', 'asked_at' => '2026-12-10 09:00:00', 'reply_by' => '2026-12-15']);
        $rule = $this->schedule($this->body);
        $case = ComplianceCase::create(['regulation_id' => $rule->id, 'institution_id' => $this->school->id, 'status' => ComplianceCase::OPEN, 'note' => 'Bring the fees down.', 'due_on' => '2026-12-15']);
        $waiver = RegulationWaiver::create(['regulation_id' => $rule->id, 'institution_id' => $this->school->id, 'reason' => 'Agreed for a while.', 'expires_on' => '2026-12-15']);
        $overdue = fn () => [$question->fresh()->isReplyOverdue(), \App\Models\Finding::withoutBodyScope()->replyOverdue()->exists(), $case->fresh()->isOverdue(), ! RegulationWaiver::query()->active()->whereKey($waiver->id)->exists()];

        $this->travelTo('2026-12-15 22:30:00');
        $this->assertSame([false, false, false, false], $overdue());
        $this->travelTo('2026-12-15 23:30:00');
        $this->assertSame([true, true, true, true], $overdue());

        // A reply can be expected today at the earliest, and today is the 16th.
        $this->as($this->person('Sister Ruth', 'education_secretary', $this->body));
        $ask = fn (string $by) => $this->post(route('body.findings.ask', $question), ['asked_who' => 'The bursar', 'reply_by' => $by]);
        $ask('2026-12-15')->assertSessionHasErrors(['reply_by' => 'The day you expect the reply cannot be in the past.']);
        $ask('2026-12-16')->assertSessionHasNoErrors();
        $waive = fn (string $to) => $this->post(route('body.compliance.waiver', [$rule->id, $this->school]), ['reason' => 'Agreed again.', 'expires_on' => $to]);
        $waive('2026-12-15')->assertSessionHasErrors(['expires_on' => 'The end date cannot be in the past.']);
        $waive('2026-12-16')->assertSessionHasNoErrors();
    }

    public function test_a_rule_and_a_school_start_on_their_day(): void
    {
        $rule = $this->schedule($this->body, ['effective_from' => '2027-01-01', 'effective_to' => '2027-01-31']);
        $moving = $this->makeSchool($this->body, 'St Agatha', ['live_from' => '2027-01-01']);

        foreach (['2026-12-31 22:30:00' => [Regulation::UPCOMING, false], '2026-12-31 23:30:00' => [Regulation::IN_FORCE, true], '2027-01-31 22:30:00' => [Regulation::IN_FORCE, true], '2027-01-31 23:30:00' => [Regulation::ENDED, true]] as $now => [$standing, $live]) {
            $this->travelTo($now);
            $this->assertSame([$standing, $standing === Regulation::IN_FORCE, $live], [$rule->fresh()->standing(), $rule->fresh()->isInForce(), $moving->fresh()->isLive()], $now);
        }
    }

    public function test_the_statistics_open_on_the_month_that_has_ended_and_judge_the_due_day_by_the_same_clock(): void
    {
        $form = IndicatorDataset::withoutGlobalScopes()->create(['body_id' => $this->body->id, 'code' => 'PUPILS', 'name_en' => 'Pupils', 'name_fr' => 'Élèves', 'period_type' => 'monthly', 'sector' => 'schools', 'is_active' => true, 'due_day' => 5]);
        $form->indicators()->create(['code' => 'ROLL', 'name_en' => 'Pupils on roll', 'name_fr' => 'Élèves', 'value_type' => 'integer', 'disaggregation' => 'none', 'is_active' => true]);
        $form->assignments()->create(['body_id' => $this->body->id]);
        $this->as($this->person('Sister Ruth', 'education_secretary', $this->body));

        $this->travelTo('2026-12-31 23:30:00');
        foreach (['index', 'show', 'results', 'report', 'analyse'] as $page) {
            $this->assertSame('2026-12', $this->get(route('body.indicators.'.$page, $page === 'index' ? [] : $form))->assertOk()->viewData('period'), $page);
        }
        $this->assertSame('2027-03', array_key_first(FormPeriods::choices('termly')['one']), 'The term under way is January\'s.');

        // Typed in at half past midnight on the 6th: a day late. An hour before, on time.
        $record = fn () => app(IndicatorService::class)->record($this->school, $form->fresh(), '2026-12', ['ROLL' => ['value' => 70, 'by' => null, 'reason' => null, 'source' => 'manual']], 'console');
        $this->travelTo('2027-01-05 23:30:00');
        $record();
        $this->assertSame(0, app(IndicatorService::class)->completeness($form, '2026-12')['on_time']);
        $this->get(route('body.indicators.show', ['dataset' => $form, 'period' => '2026-12']))->assertOk()->assertSee('due by 5 January 2027');
        IndicatorSubmission::withoutGlobalScopes()->delete();
        $this->travelTo('2027-01-05 22:30:00');
        $record();
        $this->assertSame(1, app(IndicatorService::class)->completeness($form, '2026-12')['on_time']);
    }

    public function test_the_assistant_knows_the_date_and_gives_the_questions_of_the_new_day(): void
    {
        $user = $this->person('Sister Ruth', 'education_secretary', $this->body);
        $this->as($user);
        $asked = fn (string $at) => DB::table('ai_questions')->insert(['user_id' => $user->id, 'body_id' => $this->body->id, 'question' => 'Who is late?', 'ok' => true, 'created_at' => $at, 'updated_at' => $at]);

        $this->travelTo('2026-12-15 22:30:00');
        $all = BodyAssistant::left($user);
        $asked('2026-12-15 22:10:00');
        $this->assertSame($all - 1, BodyAssistant::left($user));

        $this->travelTo('2026-12-15 23:30:00');
        $this->assertSame($all, BodyAssistant::left($user));
        $this->assertSame('2026-12-16', app(BodyAssistant::class)->brief($user)['body']['today']);
        $asked('2026-12-15 23:20:00');
        $this->assertSame($all - 1, BodyAssistant::left($user));
    }

    public function test_no_page_asks_the_servers_clock_what_day_it_is(): void
    {
        $found = [];

        foreach (Finder::create()->files()->name('*.php')->in([app_path('Http'), app_path('Models'), app_path('Services'), app_path('Support'), resource_path('views')]) as $file) {
            foreach (explode("\n", $file->getContents()) as $n => $line) {
                // today(), now()->format('Y-m'), now()->startOfMonth(), "after_or_equal:today": an hour behind the reader.
                if (! preg_match('/^\s*(\*|\/\/)/', $line) && preg_match('/(?<![\w>:]|function )today\(\)|\bnow\(\)->(format\(|startOf(Day|Week|Month|Year)|toDateString|isoFormat)|_or_equal:today|\b(after|before):today|->isFuture\(\)/', $line)) {
                    $found[] = $file->getRelativePathname().':'.($n + 1).' '.trim($line);
                }
            }
        }

        $this->assertSame([], $found, 'Use local_today(), or ReportingState::lastFinishedMonth() for the month to open on.');
    }
}
