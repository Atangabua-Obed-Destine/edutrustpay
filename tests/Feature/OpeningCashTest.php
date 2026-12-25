<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Finding;
use App\Models\Institution;
use App\Models\InstitutionCredential;
use App\Models\PeriodReport;
use App\Models\Role;
use App\Models\User;
use App\Simulator\PushClient;
use App\Support\BodyContext;
use EdutrustPay\Contract\Money;
use EdutrustPay\Contract\PayloadBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A month that starts with other cash than the month before ended with: asked
 * about, brought up to date, and closed by itself when the school sends the
 * earlier month again.
 */
class OpeningCashTest extends TestCase
{
    use RefreshDatabase;

    private Body $body;

    private Institution $school;

    private PushClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        BodyContext::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->travelTo('2026-12-10 09:00:00');

        $this->body = Body::create(['name' => 'Archdiocese of Bamenda', 'type' => 'archdiocese']);
        [$this->school, $this->client] = $this->enrol('PAXHI', 'school_higher');
    }

    public function test_the_gap_is_asked_about_with_both_amounts_and_closes_when_the_earlier_month_is_sent_again(): void
    {
        $this->push('2026-08', '9782960.00', '7931412.00');
        $this->push('2026-09', '22345412.00', '23683390.00');

        $question = $this->question('2026-09');
        $this->assertNotNull($question);
        $this->assertTrue($question->isOpen());
        $this->assertStringContainsString('September 2026 starts with 22 345 412 in cash, but August 2026 ended with 7 931 412: 14 414 000 more.', $question->explanation);
        $this->assertStringContainsString('Ask the school to send August 2026 again.', $question->explanation);
        $this->assertSame(['7931412.00', '22345412.00', '14414000.00'], [$question->figures['closing_before'], $question->figures['opening'], $question->figures['gap']]);

        $month = route('body.institutions.monthly', [$this->school, '2026-09']);
        $this->as('bursary_head')->get($month)->assertOk()->assertSeeInOrder(['Points to check in this report', '14 414 000 more']);
        $this->as('institution_liaison')->get($month)->assertOk()->assertDontSee('14 414 000')->assertDontSee('22 345 412');

        // The school sends August again, and it now ends where September starts.
        $this->push('2026-08', '9782960.00', '22345412.00', 2);

        $question->refresh();
        $this->assertSame(Finding::EXPLAINED, $question->status);
        $this->assertNull($question->resolved_by);
        $this->assertStringContainsString('The two months agree now', $question->resolution_note);
        $this->assertStringContainsString('not by a person', $question->resolution_note);
        $this->as('bursary_head')->get($month)->assertOk()->assertDontSee('Points to check in this report');

        // And if August changes once more, the question comes back.
        $this->push('2026-08', '9782960.00', '20000000.00', 3);

        $question->refresh();
        $this->assertTrue($question->isOpen());
        $this->assertStringContainsString('2 345 412 more', $question->explanation);
        $this->assertStringContainsString('This question was closed on', $question->explanation);
        $this->assertSame(1, Finding::withoutBodyScope()->where('rule', 'opening_cash_gap')->count());
    }

    public function test_a_missing_month_or_a_missing_amount_is_never_a_gap(): void
    {
        $this->push('2026-06', '100000.00', '200000.00');
        // July never came.
        $this->push('2026-08', '900000.00', '950000.00');
        // September came without its income and spending.
        $this->client->pushReport(PayloadBuilder::for($this->school->uuid, '2026-09')->status('final')->sequence(1)->generatedAt('2026-10-02T08:00:00Z')->currency('XAF')
            ->enrolment(10, Money::of('1000.00'), Money::of('1000.00'), '1.00', '0.10')->build());
        $this->push('2026-10', '5.00', '6.00');

        $this->assertNull($this->question('2026-08'));
        $this->assertNull($this->question('2026-10'));
    }

    public function test_an_amount_that_carries_over_and_a_health_facility_raise_nothing(): void
    {
        $this->push('2026-08', '100000.00', '200000.00');
        $this->push('2026-09', '200000.00', '300000.00');
        $this->assertSame(0, Finding::withoutBodyScope()->where('rule', 'opening_cash_gap')->count());

        [$clinic, $client] = $this->enrol('St Blaise', 'health');
        $this->push('2026-08', '100000.00', '200000.00', 1, $clinic, $client);
        $this->push('2026-09', '900000.00', '950000.00', 1, $clinic, $client);
        $this->assertSame(0, Finding::withoutBodyScope()->where('rule', 'opening_cash_gap')->count());
    }

    public function test_the_nightly_check_finds_months_already_here_and_leaves_a_persons_answer_alone(): void
    {
        $this->push('2026-08', '100000.00', '200000.00');
        $this->push('2026-09', '900000.00', '950000.00');
        // As on a console that held these months before the question existed.
        Finding::withoutBodyScope()->delete();

        $this->artisan('edutrustpay:sweep')->assertSuccessful()->expectsOutputToContain('1 question(s) raised');
        $question = $this->question('2026-09');
        $this->assertTrue($question->isOpen());

        $this->artisan('edutrustpay:sweep')->assertSuccessful();
        $this->assertSame(1, $question->fresh()->occurrences, 'The same two amounts seen again are not news.');

        $bursar = $this->person('bursary_head');
        $question->resolve(Finding::ACCEPTED, $bursar, 'A gift was put into the bank and booked late.');
        $this->artisan('edutrustpay:sweep')->assertSuccessful();
        $this->push('2026-08', '100000.00', '900000.00', 2);

        $question->refresh();
        $this->assertSame(Finding::ACCEPTED, $question->status);
        $this->assertSame('A gift was put into the bank and booked late.', $question->resolution_note);
    }

    public function test_an_answer_stands_for_the_difference_it_was_given_for_and_another_is_asked_about(): void
    {
        $this->push('2026-08', '100000.00', '200000.00');
        $this->push('2026-09', '900000.00', '950000.00');
        $bursar = $this->person('bursary_head');
        $question = $this->question('2026-09');
        $question->ask($bursar, 'Sr Example', now()->addWeek(), 'By telephone.');
        $question->resolve(Finding::ACCEPTED, $bursar, 'A gift booked late.');

        // September again, with other figures but the same start: the difference is the same.
        $this->push('2026-09', '900000.00', '990000.00', 2);
        $this->artisan('edutrustpay:sweep')->assertSuccessful();
        $this->assertSame(Finding::ACCEPTED, $this->question('2026-09')->status);

        // August again, ending with more: it does not agree yet, and the difference is another.
        $this->push('2026-08', '100000.00', '250000.00', 2);
        $question = $this->question('2026-09');
        $this->assertTrue($question->isOpen());
        $this->assertSame('650000.00', $question->figures['gap']);
        $answer = $question->earlier_answers[0];
        $this->assertSame(['A gift booked late.', 'Sr Example', '700000.00'], [$answer['note'], $answer['asked'], $answer['figures']['gap']]);
        // Nobody has been asked about the new difference.
        $this->assertFalse($question->isWaiting());
        $this->assertNull($question->askedLine());
        $this->assertSame(1, Finding::withoutBodyScope()->where('rule', 'opening_cash_gap')->count());
    }

    /** Whoever was asked was asked about the difference of that day, not about one that appears later. */
    public function test_a_question_that_closes_itself_waits_for_nobody_and_comes_back_clean(): void
    {
        $this->push('2026-08', '100000.00', '200000.00');
        $this->push('2026-09', '900000.00', '950000.00');
        $bursar = $this->person('bursary_head');
        $this->question('2026-09')->ask($bursar, 'Sr Example, bursar', now()->addDays(5), 'By telephone.');

        $this->push('2026-08', '100000.00', '900000.00', 2);
        $question = $this->question('2026-09');
        $this->assertTrue($question->wasClosedByTheConsole());
        $this->assertFalse((bool) $question->awaiting_reply);
        $this->assertSame('Asked on 10 December 2026: Sr Example, bursar', $question->askedLine(), 'Whom was asked stays on record; no reply is expected.');

        $this->travel(20)->days();
        $this->push('2026-08', '100000.00', '300000.00', 3);
        $question = $this->question('2026-09');
        $this->assertTrue($question->isOpen());
        $this->assertFalse($question->isWaiting());
        $this->assertNull($question->askedLine());
        $this->assertNull($question->reply_by);
        $this->as('bursary_head')->get(route('body.findings.show', $question))->assertOk()->assertDontSee('the reply is overdue')->assertDontSee('Sr Example');
        $this->assertStringContainsString('Cash does not carry over', json_encode(app(\App\Services\ActivityService::class)->for(auth()->user())), 'Nobody has asked yet, so it is in the bell.');
    }

    public function test_the_month_to_ask_for_is_the_one_sent_longer_ago(): void
    {
        $this->push('2026-08', '100000.00', '200000.00');
        $this->push('2026-09', '900000.00', '950000.00');
        $this->assertStringContainsString('Ask the school to send August 2026 again.', $this->question('2026-09')->explanation);

        // August comes again with the same amounts: now September is the older copy.
        $this->travelTo('2026-12-25 09:00:00');
        $this->push('2026-08', '100000.00', '200000.00', 2);
        $text = $this->question('2026-09')->explanation;
        $this->assertStringContainsString('PAXHI last sent August 2026 on 25 December 2026, after September 2026, which came on 10 December 2026.', $text);
        $this->assertStringContainsString('Ask the school to send September 2026 again.', $text);
        $this->assertStringNotContainsString('send August 2026 again', $text);
        $this->as('bursary_head')->get(route('body.institutions.monthly', [$this->school, '2026-09']))->assertOk()->assertSee('Ask the school to send September 2026 again.');

        // And with another amount.
        $this->travelTo('2026-12-26 09:00:00');
        $this->push('2026-08', '100000.00', '250000.00', 3);
        $this->assertStringContainsString('Ask the school to send September 2026 again.', $this->question('2026-09')->explanation);
    }

    public function test_the_sentence_under_the_figures_is_true_while_open_and_once_answered(): void
    {
        $this->push('2026-08', '100000.00', '200000.00');
        $this->push('2026-09', '900000.00', '950000.00');
        $page = route('body.findings.show', $this->question('2026-09'));
        $this->as('bursary_head')->get($page)->assertOk()
            ->assertSee('As they stood when this was last noticed, on 10 December 2026. Until it is answered, they change when the school sends the month again')->assertDontSee('kept as they were');

        $this->travelTo('2026-12-12 09:00:00');
        $this->push('2026-08', '100000.00', '250000.00', 2);
        $this->get($page)->assertSee('last noticed, on 12 December 2026')->assertSee('650 000');

        $this->question('2026-09')->resolve(Finding::ACCEPTED, auth()->user(), 'A gift booked late.');
        $this->get($page)->assertSee('As they stood when this was answered, on 12 December 2026. They are kept as they were, whatever the school sends later.');
    }

    // -------------------------------------------------------------- helpers

    private function push(string $period, string $opening, string $closing, int $sequence = 1, ?Institution $school = null, ?PushClient $client = null): void
    {
        $change = Money::of($closing)->subtract(Money::of($opening));
        $m = fn (string $v) => Money::of($v);

        $answer = ($client ?? $this->client)->pushReport(PayloadBuilder::for(($school ?? $this->school)->uuid, $period)
            ->status('provisional')->sequence($sequence)->generatedAt(now()->toIso8601ZuluString())->currency('XAF')
            ->ledger(['70' => $m('500000.00')], ['60' => $m('100000.00')], $m('400000.00'),
                ['opening' => $m($opening), 'movement' => $change, 'closing' => $m($closing)],
                ['total_debits' => $m('600000.00'), 'total_credits' => $m('600000.00'), 'journal_entry_count' => 5, 'unposted_count' => 0])
            ->build());

        $this->assertSame(202, $answer['status'], json_encode($answer['body']));
        $this->assertSame($sequence, PeriodReport::withoutBodyScope()->where('institution_id', ($school ?? $this->school)->id)->where('period', $period)->where('is_current', true)->value('sequence'));
    }

    private function question(string $period): ?Finding
    {
        return Finding::withoutBodyScope()->where('rule', 'opening_cash_gap')->where('period', $period)->first();
    }

    /** @return array{0: Institution, 1: PushClient} */
    private function enrol(string $name, string $type): array
    {
        $school = Institution::withoutBodyScope()->create(['body_id' => $this->body->id, 'name' => $name, 'type' => $type, 'system' => 'paxhitestbed']);
        $issued = InstitutionCredential::issue($school, 'Test');

        return [$school, new PushClient($issued['credential'], $issued['secret'])];
    }

    private function person(string $role): User
    {
        $user = User::create(['name' => ucfirst($role), 'email' => $role.uniqid().'@example.test', 'password' => 'password', 'role' => 'body_user', 'body_id' => $this->body->id,
            'institution_id' => $role === 'institution_liaison' ? $this->school->id : null]);
        $user->roles()->attach(Role::where('name', $role)->firstOrFail()->id);

        return $user;
    }

    private function as(string $role): self
    {
        $this->actingAs($this->person($role));
        BodyContext::flush();

        return $this;
    }
}
