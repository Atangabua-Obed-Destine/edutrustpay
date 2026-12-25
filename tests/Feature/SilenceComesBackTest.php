<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Finding;
use App\Models\Institution;
use App\Services\FindingEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSchools;
use Tests\TestCase;

/**
 * A question about silence that the console closed by itself answers nothing.
 * When the school is expected to report again and still has not, it is asked
 * again. What a person answered stands for as long as that silence lasts.
 */
class SilenceComesBackTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    private Body $body;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startSchoolsConsole();
        $this->body = $this->makeBody('Archdiocese of Bamenda', null, ['sector' => 'schools']);
    }

    /** Silent since 2 November, or never heard of. */
    private function silent(string $name, array $more = ['last_report_at' => '2026-11-02 08:00:00', 'last_period_received' => '2026-09']): Institution
    {
        $school = $this->makeSchool($this->body, $name);
        $school->forceFill($more + ['created_at' => '2026-01-10 08:00:00'])->saveQuietly();

        return $school->fresh();
    }

    private function sweep(): void
    {
        app(FindingEngine::class)->sweep();
    }

    /** @return list<array{0: string, 1: string}> */
    private function questions(Institution $school): array
    {
        return Finding::withoutBodyScope()->where('institution_id', $school->id)->where('rule', 'not_reporting')->orderBy('id')->get()->map(fn (Finding $f) => [$f->status, $f->title])->all();
    }

    public function test_a_school_switched_off_and_on_again_is_asked_about_again(): void
    {
        $school = $this->silent('St Frederick');
        $this->sweep();
        $this->assertSame([['open', 'No report for 43 days']], $this->questions($school));

        $school->update(['is_active' => false]);
        $this->sweep();
        $this->assertSame([['explained', 'No report for 43 days']], $this->questions($school));

        $this->travelTo('2027-01-14 10:00:00');
        $school->update(['is_active' => true]);
        $this->sweep();
        $this->sweep();
        $this->assertSame([['explained', 'No report for 43 days'], ['open', 'No report for 73 days']], $this->questions($school), 'Once, and with the days of today.');

        // The days keep up while it is open.
        $this->travelTo('2027-01-15 10:00:00');
        $this->sweep();
        $this->assertSame(['open', 'No report for 74 days'], $this->questions($school)[1]);
    }

    public function test_more_days_to_report_or_a_later_start_only_put_the_question_off(): void
    {
        $slow = $this->silent('St Jerome');
        $moving = $this->silent('St Joan of Arc', []);
        $this->sweep();
        $this->assertSame([['open', 'Never reported']], $this->questions($moving));

        $slow->update(['not_reporting_days' => 60]);
        $moving->update(['live_from' => '2026-12-20']);
        $this->sweep();
        $this->assertSame('explained', $this->questions($slow)[0][0]);
        $this->assertSame('explained', $this->questions($moving)[0][0]);

        $this->travelTo('2027-02-15 10:00:00');
        $this->sweep();
        $this->assertSame(['open', 'No report for 105 days'], $this->questions($slow)[1]);
        $this->assertSame(['open', 'Never reported'], $this->questions($moving)[1]);
    }

    public function test_an_answer_of_a_person_stands_and_the_days_since_are_said_beside_it(): void
    {
        $bursar = $this->person('Fr Bursar', 'bursary_head', $this->body);
        $school = $this->silent('St Bede');
        $this->sweep();
        $question = Finding::withoutBodyScope()->sole();
        $question->resolve(Finding::ACCEPTED, $bursar, 'The bursar is ill until February.');

        // Even when it was switched off for a while in between.
        $school->update(['is_active' => false]);
        $this->sweep();
        $school->update(['is_active' => true]);
        $this->travelTo('2027-01-14 10:00:00');
        $this->sweep();

        $this->assertSame([['accepted', 'No report for 43 days']], $this->questions($school));
        $this->assertSame('The bursar is ill until February.', $question->fresh()->resolution_note);
        $this->as($bursar)->get(route('body.findings.show', $question))->assertOk()
            ->assertSee('Still no report: 73 days now.')->assertSee('As they stood when this was answered, on 15 December 2026.');
        $this->get(route('body.findings.index', ['status' => 'accepted']))->assertOk()->assertSee('Still no report: 73 days now.');

        // It reported, and stopped again: another silence, and the old answer says nothing of today.
        $school->forceFill(['last_report_at' => '2027-01-20 08:00:00', 'last_period_received' => '2026-12'])->saveQuietly();
        $this->travelTo('2027-03-20 10:00:00');
        $this->sweep();
        $this->assertSame(['open', 'No report for 59 days'], $this->questions($school)[1]);
        $this->get(route('body.findings.show', $question))->assertOk()->assertDontSee('Still no report');
    }

    public function test_a_report_that_comes_ends_the_waiting_for_a_reply(): void
    {
        $bursar = $this->person('Fr Bursar', 'bursary_head', $this->body);
        $school = $this->silent('St Bede');
        $this->sweep();
        Finding::withoutBodyScope()->sole()->ask($bursar, 'The principal', now()->addDays(2));

        $school->forceFill(['last_report_at' => now(), 'last_period_received' => '2026-11', 'last_heartbeat_at' => now()])->saveQuietly();
        $this->sweep();

        $question = Finding::withoutBodyScope()->sole();
        $this->assertTrue($question->wasClosedByTheConsole());
        $this->assertFalse((bool) $question->awaiting_reply);
        $this->assertNull($question->reply_by);
        $this->assertSame('The principal', $question->asked_who);
    }

    public function test_a_shop_heard_again_and_quiet_again_is_another_silence(): void
    {
        $owner = $this->makeBody('Our shops', null, ['sector' => 'business']);
        $shop = $this->makeSchool($owner, 'Mile 4', ['type' => 'business', 'system' => 'posinnova']);
        $shop->forceFill(['last_heartbeat_at' => '2026-10-01 08:00:00', 'created_at' => '2026-01-10'])->saveQuietly();
        $this->sweep();
        Finding::withoutBodyScope()->sole()->resolve(Finding::ACCEPTED, $this->person('Owner', 'bursary_head', $owner), 'Closed for repairs.');
        $this->sweep();
        $this->assertCount(1, $this->questions($shop));

        $shop->forceFill(['last_heartbeat_at' => '2026-12-16 08:00:00'])->saveQuietly();
        $this->travelTo('2027-02-15 10:00:00');
        $this->sweep();
        $this->assertSame(['open', 'Nothing heard for 61 days'], $this->questions($shop)[1]);
    }

    public function test_the_sweep_says_that_questions_were_closed_and_not_why(): void
    {
        $school = $this->silent('St Frederick');
        $this->artisan('edutrustpay:sweep')->assertSuccessful()->doesntExpectOutputToContain('closed automatically');

        $school->update(['is_active' => false]);
        $this->artisan('edutrustpay:sweep')->assertSuccessful()
            ->expectsOutputToContain('1 question(s) about silence were closed automatically.')
            ->doesntExpectOutputToContain('resumed reporting');

        $this->travel(1)->minutes();
        $this->artisan('edutrustpay:sweep')->assertSuccessful()->doesntExpectOutputToContain('closed automatically');
    }
}
