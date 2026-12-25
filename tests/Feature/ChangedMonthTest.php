<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Finding;
use App\Models\Institution;
use App\Models\InstitutionCredential;
use App\Models\PeriodReport;
use App\Models\Role;
use App\Models\User;
use App\Services\FindingEngine;
use App\Simulator\PushClient;
use App\Support\BodyContext;
use EdutrustPay\Contract\Money;
use EdutrustPay\Contract\PayloadBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A closed month sent again: the question tells the whole change since the last
 * answer (or since the month was first closed), for a school that sends its
 * ledger and for one that does not, and only the version that stands is asked about.
 */
class ChangedMonthTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private PushClient $client;

    private User $bursar;

    protected function setUp(): void
    {
        parent::setUp();
        BodyContext::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->travelTo('2026-12-05 09:00:00');

        $body = Body::create(['name' => 'Archdiocese of Bamenda', 'type' => 'archdiocese', 'sector' => 'schools']);
        $this->school = Institution::withoutBodyScope()->create(['body_id' => $body->id, 'name' => 'St Jerome', 'type' => 'school_secondary', 'system' => 'edutrustshsm']);
        $issued = InstitutionCredential::issue($this->school, 'Test');
        $this->client = new PushClient($issued['credential'], $issued['secret']);
        $this->bursar = User::create(['body_id' => $body->id, 'name' => 'Fr Bursar', 'email' => 'bursar@example.test', 'password' => 'password', 'role' => 'bursary_head']);
        $this->bursar->roles()->sync([Role::where('name', 'bursary_head')->value('id')]);
    }

    public function test_a_school_that_sends_no_ledger_is_asked_again_about_every_real_change(): void
    {
        $this->sendFees(1, '1000000.00');
        $this->assertNull($this->question());

        $this->travel(3)->days();
        $this->sendFees(2, '700000.00');

        $question = $this->question();
        $this->assertTrue($question->isOpen());
        $this->assertSame('critical', $question->severity);
        $this->assertStringContainsString('Fees collected so far went from 1 000 000 to 700 000.', $question->explanation);
        $this->assertSame('3', $question->figureLines()['Days between the two']);

        $question->resolve(Finding::ACCEPTED, $this->bursar, 'A receipt had been entered twice.');

        // The same figures once more, and what was billed for them: the answer stands.
        $this->travel(1)->days();
        $this->sendFees(3, '700000.00');
        $this->sendFees(4, '700000.00', '1500000.00');
        $this->assertSame(Finding::ACCEPTED, $this->question()->status);

        $this->travel(1)->days();
        $this->sendFees(5, '600000.00');

        $question = $this->question();
        $this->assertTrue($question->isOpen(), 'Another 100 000 less is another fact.');
        $this->assertStringContainsString('Fees collected so far went from 700 000 to 600 000.', $question->explanation);
        $this->assertStringContainsString('After the last answer, which was about version 2', $question->explanation);
        $this->assertSame('A receipt had been entered twice.', $question->earlier_answers[0]['note']);

        // Nothing changes until it is answered, and the page leads to every figure.
        $this->sendFees(6, '600000.00');
        $this->assertSame(5, $this->question()->figures['new_sequence'], 'The same figures sent once more are not news.');

        $this->actingAs($this->bursar);
        BodyContext::flush();
        $link = route('body.institutions.versions', ['institution' => $this->school, 'period' => '2026-10', 'from' => 2, 'to' => 5]);
        $this->get(route('body.findings.show', $question))->assertOk()->assertSee(e($link), false)->assertSee('Fees collected so far, before');
        $this->get($link)->assertOk()->assertSeeInOrder(['700 000', '600 000', '-100 000']);
    }

    public function test_a_month_changed_twice_before_anyone_looks_tells_the_whole_change(): void
    {
        $this->sendBooks(1, '2092978.00');
        $this->travel(2)->days();
        $this->sendBooks(2, '-2907022.00');
        $this->travel(2)->days();
        $this->sendBooks(3, '-2908022.00');

        $question = $this->question();
        $this->assertStringContainsString('The surplus moved from 2 092 978 to -2 908 022, a change of -5 001 000.', $question->explanation);
        $this->assertStringContainsString('This is the whole change from version 1 to version 3.', $question->explanation);
        $this->assertSame([1, 3, '-5001000.00'], [$question->figures['previous_sequence'], $question->figures['new_sequence'], $question->figures['surplus_movement']]);
        $this->assertSame(4, $question->figures['days_between']);
        $this->assertSame('critical', $question->severity);

        // Changed back before anybody answered: still open, and no longer telling of a movement.
        $this->travel(2)->days();
        $this->sendBooks(4, '2092978.00');
        $question = $this->question();
        $this->assertTrue($question->isOpen());
        $this->assertSame('medium', $question->severity);
        $this->assertStringContainsString('has since changed it back', $question->explanation);
        $this->assertStringNotContainsString('moved from', $question->explanation);

        // Answered there, and changed once more: told from the version that was answered for.
        $question->resolve(Finding::EXPLAINED, $this->bursar, 'A test entry, taken out again.');
        $this->sendBooks(5, '2000000.00');
        $question = $this->question();
        $this->assertTrue($question->isOpen());
        $this->assertSame([4, 5, '-92978.00'], [$question->figures['previous_sequence'], $question->figures['new_sequence'], $question->figures['surplus_movement']]);
    }

    public function test_a_month_never_closed_tells_the_whole_change_too_and_a_later_closing_does_not_hide_it(): void
    {
        $this->travelTo('2026-11-06 09:00:00');
        $this->sendBooks(1, '500000.00', status: 'provisional');
        $this->travelTo('2026-12-08 09:00:00');
        $this->sendBooks(2, '900000.00', status: 'provisional');
        $this->assertSame('high', $this->question()->severity);
        $this->travelTo('2026-12-09 09:00:00');
        $this->sendBooks(3, '901000.00', status: 'provisional');

        $this->assertStringContainsString('The surplus moved from 500 000 to 901 000', $this->question()->explanation);

        // Closed as it stood: nothing new. Changed after that: it is a closed month now.
        $this->sendBooks(4, '901000.00', status: 'final');
        $this->assertSame([3, 'high'], [$this->question()->figures['new_sequence'], $this->question()->severity]);
        $this->sendBooks(5, '800000.00', status: 'final');
        $this->assertSame('critical', $this->question()->severity);
        $this->assertStringContainsString('The surplus moved from 500 000 to 800 000', $this->question()->explanation);
    }

    public function test_a_version_that_comes_late_changes_no_question(): void
    {
        $this->sendBooks(8, '100000.00', unposted: 12);
        $this->sendBooks(10, '100000.00', unposted: 12);
        $question = $this->question('unposted_backlog');
        $question->resolve(Finding::EXPLAINED, $this->bursar, 'The bursar was on leave.');
        $before = $question->fresh()->toArray();

        $this->sendBooks(9, '-900000.00', unposted: 60, stands: false);

        $this->assertSame($before, $this->question('unposted_backlog')->toArray());
        $this->assertNull($this->question(), 'Version 10 stands, and it is the same as version 8.');
    }

    public function test_the_migration_puts_right_what_older_questions_tell(): void
    {
        $this->sendBooks(1, '2092978.00');
        $this->travel(2)->days();
        $this->sendBooks(2, '-2907022.00');
        $this->travel(2)->days();
        $this->sendBooks(3, '-2908022.00');
        // As the console stored it before: the last step only, and part days.
        $this->question()->forceFill([
            'explanation' => 'The surplus moved from -2 907 022 to -2 908 022, a change of -1 000.',
            'figures' => ['period' => '2026-10', 'previous_sequence' => 2, 'new_sequence' => 3, 'previous_surplus' => '-2907022.00', 'new_surplus' => '-2908022.00', 'surplus_movement' => '-1000.00', 'days_between' => 2.0486111111111],
        ])->saveQuietly();
        $this->assertSame('2', $this->question()->figureLines()['Days between the two']);

        $engine = app(FindingEngine::class);
        $this->assertSame(0, $engine->askAgainWhereChangedSinceTheAnswer(), 'It was open all along.');
        $this->assertStringContainsString('from 2 092 978 to -2 908 022', $this->question()->explanation);
        $seen = $this->question()->occurrences;
        $engine->askAgainWhereChangedSinceTheAnswer();
        $this->assertSame($seen, $this->question()->occurrences, 'Doing it twice changes nothing.');

        // One answered for version 2, before a change to a school's fees reopened anything.
        $this->question()->forceFill(['status' => Finding::EXPLAINED, 'resolved_by' => $this->bursar->id, 'resolved_at' => now()->subDays(2), 'resolution_note' => 'Known.', 'figures' => ['previous_sequence' => 1, 'new_sequence' => 2]])->saveQuietly();
        $this->assertSame(1, $engine->askAgainWhereChangedSinceTheAnswer());
        $this->assertSame([2, 3], [$this->question()->figures['previous_sequence'], $this->question()->figures['new_sequence']]);
    }

    // -------------------------------------------------------------- helpers

    private function question(string $rule = 'final_restated'): ?Finding
    {
        return Finding::withoutBodyScope()->where('rule', $rule)->first();
    }

    private function october(int $sequence, string $status = 'final'): PayloadBuilder
    {
        return PayloadBuilder::for($this->school->uuid, '2026-10')->status($status)->sequence($sequence)->generatedAt(now()->toIso8601ZuluString())->currency('XAF');
    }

    private function sendFees(int $sequence, string $collected, string $billed = '2000000.00'): void
    {
        $this->send($this->october($sequence)->enrolment(120, Money::of($billed), Money::of($collected), number_format((float) $collected / (float) $billed, 4, '.', ''), '0.10'), $sequence);
    }

    private function sendBooks(int $sequence, string $surplus, string $status = 'final', int $unposted = 0, bool $stands = true): void
    {
        $m = fn (string $v) => Money::of($v);
        $income = Money::of('5000000.00');
        $spent = $income->subtract($m($surplus));

        $this->send($this->october($sequence, $status)
            ->ledger(['70' => $income], ['60' => $spent], $m($surplus), ['opening' => $m('0.00'), 'movement' => $m($surplus), 'closing' => $m($surplus)],
                ['total_debits' => $m('9000000.00'), 'total_credits' => $m('9000000.00'), 'journal_entry_count' => 50, 'unposted_count' => $unposted])
            ->integrity('sha256:'.hash('sha256', $surplus), 1, 0, 0), $sequence, $stands);
    }

    private function send(PayloadBuilder $report, int $sequence, bool $stands = true): void
    {
        $answer = $this->client->pushReport($report->build());
        $this->assertSame(202, $answer['status'], json_encode($answer['body']));
        $current = PeriodReport::withoutBodyScope()->where('is_current', true)->sole()->sequence;
        $stands ? $this->assertSame($sequence, $current) : $this->assertGreaterThan($sequence, $current);
    }
}
