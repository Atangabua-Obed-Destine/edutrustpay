<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Body;
use App\Models\Finding;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Models\Role;
use App\Models\User;
use App\Services\FindingEngine;
use App\Support\BodyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * An answer is about the figures the person saw. When a later version of the
 * month changes them, the question is asked again and the old answer is kept.
 * The same facts seen again never reopen it.
 */
class AskAgainTest extends TestCase
{
    use RefreshDatabase;

    private Body $body;

    private Institution $school;

    private User $bursar;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-07 10:00:00');
        BodyContext::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->body = Body::create(['name' => 'Archdiocese of Bamenda', 'type' => 'archdiocese']);
        $this->school = Institution::withoutBodyScope()->create(['body_id' => $this->body->id, 'name' => 'PAXHI', 'type' => 'school_higher', 'system' => 'paxhitestbed']);
        $this->bursar = User::create(['body_id' => $this->body->id, 'name' => 'Fr Bursar', 'email' => 'bursar@example.test', 'password' => 'password', 'role' => 'bursary_head']);
        $this->bursar->roles()->sync([Role::where('name', 'bursary_head')->value('id')]);
    }

    /** A version of September, received now, as the ingest service leaves it. */
    private function version(int $sequence, string $surplus, string $hash, array $with = []): PeriodReport
    {
        $previous = PeriodReport::withoutBodyScope()->where('institution_id', $this->school->id)->where('period', '2026-09')->where('is_current', true)->first();
        $previous?->forceFill(['is_current' => false])->saveQuietly();

        return PeriodReport::withoutBodyScope()->forceCreate($with + [
            'institution_id' => $this->school->id, 'body_id' => $this->school->body_id, 'period' => '2026-09', 'status' => 'provisional', 'sequence' => $sequence, 'is_current' => true,
            'supersedes_id' => $previous?->id, 'contract_version' => '1.10', 'currency' => 'XAF', 'capabilities' => ['ledger'],
            'payload' => json_encode(['operational' => ['n' => $sequence]]), 'payload_hash' => md5((string) $sequence), 'signature' => 'x', 'key_id' => 'k',
            'generated_at' => now(), 'received_at' => now(), 'surplus_deficit' => $surplus, 'ledger_hash' => $hash, 'total_debits' => '1.00', 'total_credits' => '1.00',
        ]);
    }

    private function check(PeriodReport $report): void
    {
        app(FindingEngine::class)->evaluateReport($report->fresh());
    }

    private function question(string $rule = 'final_restated'): Finding
    {
        return Finding::withoutBodyScope()->where('rule', $rule)->sole();
    }

    public function test_a_month_changed_again_after_the_answer_is_asked_again_and_the_answer_is_kept(): void
    {
        Carbon::setTestNow('2026-10-10 10:00:00');
        $this->check($this->version(1, '637080.00', 'a'));
        Carbon::setTestNow('2026-11-07 10:00:00');
        $this->check($this->version(2, '1492978.00', 'b'));

        $question = $this->question();
        $this->assertTrue($question->isOpen());
        $question->resolve(Finding::ACCEPTED, $this->bursar, 'Late invoices, seen with the school.');

        // Sent again with the same books: nothing to ask.
        Carbon::setTestNow('2026-11-20 10:00:00');
        $this->check($this->version(3, '1492978.00', 'b'));
        // The very same version looked at a second time: nothing either.
        $this->check(PeriodReport::withoutBodyScope()->where('sequence', 2)->sole());
        $this->assertSame(Finding::ACCEPTED, $this->question()->status);

        // Now the result moves by 600 000.
        Carbon::setTestNow('2026-12-03 10:00:00');
        $this->check($this->version(4, '2092978.00', 'c'));

        $question = $this->question();
        $this->assertSame(Finding::OPEN, $question->status);
        $this->assertNull($question->resolved_by);
        $this->assertSame(['1492978.00', '2092978.00'], [$question->figures['previous_surplus'], $question->figures['new_surplus']]);
        $this->assertStringContainsString('2 092 978', $question->explanation);

        $answer = $question->earlier_answers[0];
        $this->assertSame(['accepted', 'Fr Bursar', 'Late invoices, seen with the school.', '1492978.00'], [$answer['status'], $answer['by'], $answer['note'], $answer['figures']['new_surplus']]);
        $this->assertSame(1, AuditLog::where('action', 'finding.asked_again')->count());

        $this->actingAs($this->bursar);
        BodyContext::flush();
        $this->get(route('body.findings.show', $question))->assertOk()
            ->assertSeeInOrder(['Answered before, then the figures changed', 'Fr Bursar', 'Late invoices, seen with the school.', '1 492 978']);
    }

    public function test_a_question_of_size_is_asked_again_only_when_it_became_much_bigger(): void
    {
        $this->school->forceFill(['created_at' => '2026-01-01'])->saveQuietly();
        $this->check($this->version(1, '1.00', 'a', ['backdated_entries' => 4, 'journal_entry_count' => 100]));
        $this->question('backdated_entries')->resolve(Finding::EXPLAINED, $this->bursar, 'Invoices that came late.');

        $this->check($this->version(2, '1.00', 'a', ['backdated_entries' => 4, 'journal_entry_count' => 140]));
        $this->check($this->version(3, '1.00', 'a', ['backdated_entries' => 3, 'journal_entry_count' => 140]));
        $this->assertSame(Finding::EXPLAINED, $this->question('backdated_entries')->status);

        $this->check($this->version(4, '1.00', 'a', ['backdated_entries' => 40, 'journal_entry_count' => 180]));
        $question = $this->question('backdated_entries');
        $this->assertSame(Finding::OPEN, $question->status);
        $this->assertSame('40 entries were added after the month ended', $question->title);
        $this->assertSame('Invoices that came late.', $question->earlier_answers[0]['note']);
    }

    public function test_months_changed_before_this_was_brought_in_are_asked_about_once(): void
    {
        Carbon::setTestNow('2026-10-10 10:00:00');
        $this->check($this->version(1, '637080.00', 'a'));
        Carbon::setTestNow('2026-11-07 10:00:00');
        $this->check($this->version(2, '1492978.00', 'b'));
        // As the console left it then: answered, then seen again with other figures and nothing said.
        $this->question()->forceFill(['status' => Finding::ACCEPTED, 'resolved_at' => now(), 'resolution_note' => 'Raised in error.', 'last_seen_at' => '2026-12-03 10:00:00'])->saveQuietly();
        Carbon::setTestNow('2026-12-03 10:00:00');
        $this->version(3, '2092978.00', 'c');
        $this->version(4, '2092978.00', 'c');

        $migration = require database_path('migrations/2026_12_25_000023_ask_again_about_months_changed_since_the_answer.php');
        $migration->up();
        $migration->up();

        $question = $this->question();
        $this->assertSame(Finding::OPEN, $question->status);
        $this->assertSame('2092978.00', $question->figures['new_surplus']);
        $this->assertCount(1, $question->earlier_answers);
        $this->assertNull($question->earlier_answers[0]['by']);
    }

    public function test_an_open_question_asked_about_other_figures_is_not_waiting_for_a_reply_any_more(): void
    {
        $this->school->forceFill(['created_at' => '2026-01-01'])->saveQuietly();
        Carbon::setTestNow('2026-10-10 10:00:00');
        $this->check($this->version(1, '637080.00', 'a', ['backdated_entries' => 40, 'journal_entry_count' => 140]));
        Carbon::setTestNow('2026-11-07 10:00:00');
        $this->check($this->version(2, '636080.00', 'b', ['backdated_entries' => 42, 'journal_entry_count' => 142]));

        foreach (['final_restated', 'backdated_entries'] as $rule) {
            $this->question($rule)->ask($this->bursar, 'The accountant', now()->addDays(7), 'Why 1 000 less?');
        }

        // Sent again as it was, and with a little more of the same: what was asked still stands.
        Carbon::setTestNow('2026-11-08 10:00:00');
        $this->check($this->version(3, '636080.00', 'b', ['backdated_entries' => 43, 'journal_entry_count' => 143]));
        app(FindingEngine::class)->askAgainWhereChangedSinceTheAnswer();
        foreach (['final_restated', 'backdated_entries'] as $rule) {
            $this->assertTrue($this->question($rule)->isWaiting(), $rule);
        }
        $this->assertSame('Why 1 000 less?', $this->question()->asked_note);

        // 500 000 less is another question: nobody at the school was asked about it.
        Carbon::setTestNow('2026-11-09 10:00:00');
        $this->check($this->version(4, '136080.00', 'c', ['backdated_entries' => 90, 'journal_entry_count' => 190]));
        foreach (['final_restated', 'backdated_entries'] as $rule) {
            $question = $this->question($rule);
            $this->assertTrue($question->isOpen() && ! $question->isWaiting(), $rule);
            $this->assertSame([null, null, null, null], [$question->asked_who, $question->asked_note, $question->asked_at, $question->reply_by]);
        }
        $this->assertSame(2, AuditLog::where('action', 'finding.changed_since_asked')->count());
        $this->assertSame('Why 1 000 less?', AuditLog::where('action', 'finding.changed_since_asked')->first()->old_values['note']);
        $this->actingAs($this->bursar)->get(route('body.findings.show', $this->question()))->assertOk()->assertDontSee('waiting for the reply')->assertDontSee('Why 1 000 less?');
        $this->get(route('body.activity'))->assertOk()->assertDontSee('changed since asked');
    }
}
