<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Finding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsSchools;
use Tests\TestCase;

/**
 * To look into, with many schools and years of months: one line is one
 * question, whole, on one page, and the tab, the pages and the foot count the
 * same thing.
 */
class QuestionListTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    private Body $body;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startSchoolsConsole();
        $this->body = $this->makeBody('Archdiocese of Bamenda', null, ['sector' => 'schools']);
        $this->as($this->person('Fr Bursar', 'bursary_head', $this->body));
    }

    /** One question of each kind for each school, asked in this many months. */
    private function fill(int $schools, int $months, array $rules = ['cash_share_high', 'collection_gap'], array $more = []): void
    {
        $rows = [];
        for ($s = 0; $s < $schools; $s++) {
            $school = $this->makeSchool($this->body, sprintf('School %s%03d', $more['severity'] ?? 'm', $s));
            foreach ($rules as $rule) {
                for ($m = 0; $m < $months; $m++) {
                    $period = now()->startOfMonth()->subMonths($m + 1)->format('Y-m');
                    $rows[] = $more + ['body_id' => $this->body->id, 'institution_id' => $school->id, 'period' => $period, 'rule' => $rule, 'severity' => 'medium', 'title' => $rule.' in '.$period, 'explanation' => 'Because.', 'figures' => '[]', 'status' => Finding::OPEN, 'first_detected_at' => now(), 'last_seen_at' => now()->subMinutes($m), 'occurrences' => 1];
                }
            }
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('findings')->insert($chunk);
        }
    }

    public function test_a_question_is_whole_on_one_page_and_the_foot_counts_questions(): void
    {
        $this->fill(30, 12);
        $this->assertSame(720, Finding::query()->count());

        $seen = collect();
        foreach ([1 => 50, 2 => 10] as $page => $lines) {
            $answer = $this->get(route('body.findings.index', ['page' => $page]))->assertOk();
            $groups = $answer->viewData('groups');
            $this->assertCount($lines, $groups);
            $this->assertSame([12], $groups->map(fn ($g) => $g->findings->count())->unique()->values()->all(), 'All its months, and not those of a page.');
            $this->assertSame('2026-11', $groups->first()->latest->period);
            $seen = $seen->concat($groups->map(fn ($g) => $g->latest->institution_id.$g->latest->rule));
        }
        $this->assertCount(60, $seen->unique());

        $page = $this->get(route('body.findings.index'))->assertViewHas('counts', fn ($counts) => $counts['open'] === 60)->assertViewHas('openFindingCount', 60)->assertSee('12 months');
        $this->assertStringContainsString('of 60 results', preg_replace('/\s+/', ' ', strip_tags($page->getContent())));
        // A page that is not there shows the last one, not "nothing here".
        $this->assertCount(10, $this->get(route('body.findings.index', ['page' => 9]))->viewData('groups'));
        // A page keeps the choice of the kind.
        $this->assertSame(30, $this->get(route('body.findings.index', ['rule' => 'collection_gap']))->viewData('findings')->total());
    }

    public function test_the_most_serious_come_first_and_the_asked_last_over_all_the_pages(): void
    {
        $this->fill(26, 2);
        $this->fill(3, 1, ['collection_gap'], ['severity' => 'critical']);
        $this->fill(2, 1, ['collection_gap'], ['severity' => 'critical', 'awaiting_reply' => true, 'asked_who' => 'The bursar', 'asked_at' => now(), 'reply_by' => '2026-12-20']);

        $first = $this->get(route('body.findings.index'))->assertOk()->assertDontSee('Asked, waiting for the reply (');
        $this->assertSame(['critical', 'critical', 'critical', 'medium'], $first->viewData('groups')->take(4)->pluck('severity')->all());
        $this->assertSame(0, $first->viewData('groups')->where('waiting', true)->count());

        $second = $this->get(route('body.findings.index', ['page' => 2]))->assertOk()->assertSee('Asked, waiting for the reply (2)');
        $this->assertCount(7, $second->viewData('groups'));
        $this->assertTrue($second->viewData('groups')->last()->waiting);

        $waiting = $this->get(route('body.findings.index', ['status' => 'waiting']))->assertOk();
        $this->assertSame([2, 2], [$waiting->viewData('findings')->total(), $waiting->viewData('counts')['waiting']]);
    }

    public function test_one_question_partly_answered_stands_under_both_tabs_with_its_own_months(): void
    {
        $school = $this->makeSchool($this->body, 'St Bede');
        $this->question($school, 'cash_share_high', '2026-11');
        $this->question($school, 'cash_share_high', '2026-10');
        $this->question($school, 'cash_share_high', '2026-09', ['status' => Finding::EXPLAINED, 'resolved_at' => now(), 'resolution_note' => 'Known.']);

        foreach (['open' => 2, 'explained' => 1, 'all' => 3] as $tab => $months) {
            $page = $this->get(route('body.findings.index', ['status' => $tab]))->assertOk();
            $this->assertSame([1, $months], [$page->viewData('findings')->total(), $page->viewData('groups')->sole()->findings->count()], $tab);
        }
    }

    public function test_two_silences_of_one_school_are_two_times_and_not_two_months(): void
    {
        $school = $this->makeSchool($this->body, 'St Bede');
        foreach (['2026-06-01', '2026-10-01'] as $day) {
            $this->question($school, 'not_reporting', '2026-11', ['period' => null, 'status' => Finding::EXPLAINED, 'title' => 'No report for 40 days', 'resolved_at' => $day.' 08:00:00', 'resolution_note' => 'A report came.']);
        }

        $page = $this->get(route('body.findings.index', ['status' => 'explained']))->assertOk()->assertSee('2 times')->assertDontSee('2 months')->assertSeeInOrder(['Closed on 1 October 2026', 'Closed on 1 June 2026']);
        $this->assertSame('2026-10-01', $page->viewData('groups')->sole()->latest->resolved_at->toDateString());
    }

    public function test_more_schools_and_months_do_not_mean_more_queries(): void
    {
        $count = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('body.findings.index'))->assertOk();

            // Of the questions themselves: the frame of the page asks its own about every school.
            return tap(collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from "findings"'))->count(), fn () => DB::disableQueryLog());
        };

        $this->fill(5, 2);
        // With one that needs action from the start: the bubble in the frame reads the months of the few it lists, in one query however many there are.
        $this->fill(1, 1, more: ['severity' => 'critical']);
        $few = $count();
        $this->fill(35, 6, more: ['severity' => 'high']);
        $this->assertSame($few, $count());
    }
}
