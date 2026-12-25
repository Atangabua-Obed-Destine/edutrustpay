<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\User;
use App\Services\ActivityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\Concerns\BuildsSchools;
use Tests\TestCase;

/** The bubble's number is the true one, and a list it cuts says how many more there are and leads to them. */
class BubbleTest extends TestCase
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

    /** @return array<string, mixed> */
    private function bubble(): array
    {
        $this->as($this->secretary);

        return app(ActivityService::class)->for($this->secretary);
    }

    private function more(array $bubble): Collection
    {
        return collect($bubble['items'])->filter(fn ($i) => isset($i['more']))->mapWithKeys(fn ($i) => [$i['id'] => [$i['group'], $i['more'], $i['title'], $i['url']]]);
    }

    public function test_a_long_list_is_counted_in_full_and_says_how_many_more(): void
    {
        foreach (range(1, 12) as $n) {
            $school = $this->makeSchool($this->body, sprintf('School %02d', $n));
            $this->sendReport($school);
            $this->question($school, 'final_restated', '2026-11', ['severity' => 'high']);
        }
        // Eleven that never sent anything, long after they were added.
        foreach (range(1, 11) as $n) {
            $this->makeSchool($this->body, sprintf('Silent %02d', $n))->forceFill(['created_at' => now()->subDays(100)])->saveQuietly();
        }

        $bubble = $this->bubble();
        $this->assertSame(12, $bubble['needs']);
        $this->assertCount(8, collect($bubble['items'])->filter(fn ($i) => $i['group'] === 'now' && ! isset($i['more'])));
        $this->assertSame([
            'more:findings' => ['now', 4, '4 more under To look into', route('body.findings.index')],
            'more:silent' => ['unfinished', 3, '3 more without a report for a long time', route('body.institutions.index')],
            'more:reports' => ['progress', 4, '4 more reports came in today', route('body.institutions.index')],
        ], $this->more($bubble)->all());
        // 12 questions, 11 silent, 1 line about the month missing, 12 reports today.
        $this->assertSame(36, $bubble['total']);

        // The menu inside the bubble counts all of the silent ones too.
        $this->get(route('body.dashboard'))->assertOk()->assertSee('<em>11</em>', false);
    }

    public function test_a_short_list_has_no_such_line(): void
    {
        $school = $this->makeSchool($this->body, 'St Bede');
        $this->sendReport($school);
        $this->question($school, 'final_restated', '2026-11', ['severity' => 'high']);

        $bubble = $this->bubble();
        $this->assertSame([], $this->more($bubble)->all());
        $this->assertSame([1, 2], [$bubble['needs'], $bubble['total']]);
    }

    public function test_replies_and_follow_ups_beyond_the_list_lead_to_their_own_pages(): void
    {
        $rule = $this->schedule($this->body);
        foreach (range(1, 6) as $n) {
            $school = $this->makeSchool($this->body, sprintf('School %02d', $n));
            $this->question($school, 'cash_share_high', '2026-11', ['awaiting_reply' => true, 'asked_at' => now()->subDays(20), 'reply_by' => '2026-12-01']);
            \App\Models\ComplianceCase::create(['regulation_id' => $rule->id, 'institution_id' => $school->id, 'note' => 'Ask the bursar', 'due_on' => '2026-12-31', 'assigned_to' => $this->secretary->id, 'opened_by' => $this->secretary->id, 'status' => 'open']);
        }

        // Late replies first, then two of the six follow-ups; four follow-ups are left.
        $more = $this->more($this->bubble());
        $this->assertSame(['unfinished', 4, '4 more follow-ups, at the foot of Compliance', route('body.compliance.index')], $more['more:cases']);
        $this->assertFalse($more->has('more:replies'));
    }

    public function test_it_counts_and_lists_questions_as_the_overview_and_to_look_into_do(): void
    {
        $many = $this->makeSchool($this->body, 'St Bede');
        $old = $this->makeSchool($this->body, 'St Clare');
        $asked = $this->makeSchool($this->body, 'St Denis');
        $late = $this->makeSchool($this->body, 'St Edith');

        // One question in three months, one of them asked about: one question that nobody has fully raised.
        $this->question($many, 'final_restated', '2026-09', ['severity' => 'critical', 'title' => 'September was changed']);
        $this->question($many, 'final_restated', '2026-10', ['severity' => 'high', 'title' => 'October was changed']);
        $this->question($many, 'final_restated', '2026-08', ['severity' => 'high', 'awaiting_reply' => true, 'asked_at' => now()->subDay(), 'reply_by' => '2027-01-10']);
        // Open, and not seen again for a long time: still open.
        $this->question($old, 'unbalanced_ledger', '2026-06', ['severity' => 'high', 'last_seen_at' => now()->subDays(90)]);
        // Asked, all of it, and in time: it waits quietly.
        $this->question($asked, 'final_restated', '2026-10', ['severity' => 'high', 'awaiting_reply' => true, 'asked_at' => now()->subDay(), 'reply_by' => '2027-01-10']);
        // Asked, and no reply by the day: it needs action again, once and not twice.
        $this->question($late, 'final_restated', '2026-10', ['severity' => 'high', 'awaiting_reply' => true, 'asked_who' => 'The bursar', 'asked_at' => now()->subDays(20), 'reply_by' => '2026-12-01']);
        // Not serious: under To look into, and no alarm.
        $this->question($asked, 'cash_share_high', '2026-11', ['severity' => 'medium']);

        $bubble = $this->bubble();
        $now = collect($bubble['items'])->where('group', 'now')->values();

        $tile = collect($this->get(route('body.dashboard'))->assertOk()->viewData('overview')->tiles)->firstWhere('label', 'To look into');
        $this->assertStringContainsString($bubble['needs'].' need action.', $tile->caveat.' '.$tile->hint);
        $this->assertSame(3, $bubble['needs']);
        $this->assertCount(3, $now);

        $this->assertSame(['October was changed', 'St Bede · Act now · 3 months'], [$now[0]['title'], $now[0]['text']]);
        $this->assertSame(1, $now->filter(fn ($i) => str_contains($i['title'].$i['text'], 'St Clare'))->count());
        $this->assertSame(1, collect($bubble['items'])->filter(fn ($i) => $i['title'] === 'No reply yet: St Edith')->count());
        $this->assertStringNotContainsString('St Denis', json_encode($now));
    }

    public function test_it_asks_the_database_as_often_whatever_the_number_of_months(): void
    {
        $schools = collect(range(1, 10))->map(fn ($n) => $this->makeSchool($this->body, sprintf('School %02d', $n)));
        $count = function () {
            $this->bubble();
            \Illuminate\Support\Facades\DB::enableQueryLog();
            \Illuminate\Support\Facades\DB::flushQueryLog();
            app(ActivityService::class)->for($this->secretary);

            return count(\Illuminate\Support\Facades\DB::getQueryLog());
        };
        $schools->each(fn ($school) => $this->question($school, 'final_restated', '2026-01', ['severity' => 'high']));
        $few = $count();
        foreach (range(2, 11) as $month) {
            $schools->each(fn ($school) => $this->question($school, 'final_restated', sprintf('2026-%02d', $month), ['severity' => 'high']));
        }
        $this->assertSame($few, $count());
        $this->assertSame(10, $this->bubble()['needs']);
    }
}
