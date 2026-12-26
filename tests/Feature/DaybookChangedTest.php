<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Finding;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Models\User;
use App\Services\DaybookCheck;
use App\Services\FindingEngine;
use App\Services\LeftBehind;
use App\Support\Ai\BodyAssistant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsSchools;
use Tests\Concerns\SchoolBooks;
use Tests\TestCase;

/**
 * A school whose reports carry no ledger can put spending into a month that is
 * over, or take a receipt out as another comes in, and its report stays the
 * same. The daybook shows it, so the daybook is asked about.
 */
class DaybookChangedTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    private Body $body;

    private User $bursar;

    protected function setUp(): void
    {
        parent::setUp();
        config(['findings.rules.daybook_changed.enabled' => true]); // Off on the console until it accuses no honest school.
        $this->startSchoolsConsole();
        $this->body = $this->makeBody('Archdiocese of Bamenda', null, ['sector' => 'schools']);
        $this->bursar = $this->person('Fr Bursar', 'bursary_head', $this->body);
    }

    public function test_spending_put_into_a_closed_month_is_asked_about_and_again_after_an_answer(): void
    {
        $school = $this->school();
        $this->travelTo('2026-12-10 03:00:00');
        $school->spend('2026-06-21', 2000000, 'Building');
        $this->assertSame([], $school->send(['2026-05', '2026-06']), 'The report of a school without a ledger says nothing of it.');

        $question = $school->daybookQuestions()->sole();
        $this->assertSame(['2026-06', 'critical', 'The daybook of a closed month was changed'], [$question->period, $question->severity, $question->title]);
        $this->assertSame('School A sent the daybook of June 2026 again on 10 December 2026, as version 2. The money in it is not the same as in version 1 of 2 December 2026. '
            .'The report of the month did not change with it, so only the daybook shows this. Money paid out went from 80 000 to 2 080 000. '
            .'New: 2 000 000 paid out on 21 June 2026 for Building (cash). A closed month should not change, so ask who changed it and why.', $question->explanation);
        $this->assertSame(['Month', 'Earlier version of the daybook', 'New version of the daybook', 'Money received, before', 'Money received, after', 'Money paid out, before', 'Money paid out, after'], array_keys($question->figureLines()));

        // It is about money: not for a person who may not see it. Whoever may, can open the daybook from it.
        $this->as($this->bursar)->get(route('body.findings.show', $question))->assertOk()->assertSee('Open the daybook of this month');
        $this->assertContains('daybook_changed', Finding::MONEY_RULES);

        // Looked at again in the morning: the same question, seen once.
        $this->artisan('edutrustpay:sweep')->assertSuccessful();
        $this->assertSame([1, 1], [$school->daybookQuestions()->count(), $question->fresh()->occurrences]);

        $question->resolve(Finding::EXPLAINED, $this->bursar, 'The invoice of the builder came late.');
        $this->artisan('edutrustpay:sweep')->assertSuccessful();
        $this->assertFalse($question->fresh()->isOpen());

        // Another amount for the same work, from what was answered for.
        $this->travelTo('2026-12-14 03:00:00');
        end($school->spent)->amount = 2500000;
        $school->send(['2026-06']);
        $question = $question->fresh();
        $this->assertTrue($question->isOpen());
        $this->assertStringContainsString('Paid out on 21 June 2026 for Building (cash): 2 000 000 before, 2 500 000 now.', $question->explanation);
        $this->assertSame('The invoice of the builder came late.', $question->earlier_answers[0]['note']);

        // And back again before anybody answers.
        $this->travelTo('2026-12-15 03:00:00');
        end($school->spent)->amount = 2000000;
        $school->send(['2026-06']);
        $this->assertSame('medium', $question->fresh()->severity);
        $this->assertStringContainsString('later came back to what it was', $question->fresh()->explanation);
    }

    public function test_a_receipt_taken_out_behind_a_late_one_of_the_same_amount_is_asked_about(): void
    {
        $school = $this->school();
        $this->travelTo('2026-12-10 03:00:00');
        $school->pay('2026-05-20', 50000);
        collect($school->receipts)->firstWhere('date', '2026-06-12')->amount = 0;
        $school->send(['2026-05', '2026-06']);

        $june = $school->daybookQuestions()->firstWhere('period', '2026-06');
        $this->assertStringContainsString('Money received went from 150 000 to 100 000. No longer there: 50 000 received on 12 June 2026 for Tuition (bank).', $june->explanation);
        // The late one alone is what the question about the report of May tells already.
        $this->assertSame(['2026-06'], $school->daybookQuestions()->pluck('period')->all());
        $this->assertStringContainsString('Fees collected so far went from 150 000 to 200 000.', $school->open()->firstWhere('period', '2026-05')->explanation);
    }

    public function test_one_late_receipt_gives_one_question_and_two_that_are_not_the_same_matter_say_so(): void
    {
        foreach ([false, true] as $ledger) {
            $school = $this->school('School '.(int) $ledger, $ledger);
            $this->travelTo('2026-12-10 03:00:00');
            $school->pay('2026-05-20', 50000, booked: '2026-12-09');
            $school->send(['2026-05', '2026-06']);
            $this->assertSame([[], ['2026-05', '2026-06']], [$school->daybookQuestions()->all(), $school->open()->pluck('period')->all()]);

            // As much taken out of May, with something put into April: the report of May stays, or moves by another amount.
            $this->travelTo('2026-12-11 03:00:00');
            collect($school->receipts)->firstWhere('date', '2026-05-05')->amount -= 30000;
            $school->pay('2026-04-20', 100000, booked: '2026-12-10');
            $school->send(['2026-05', '2026-06']);
            $question = $school->daybookQuestions()->sole();
            $this->assertStringContainsString('The report of the month changed as well, and has a question of its own.', $question->explanation);
            $this->assertStringContainsString('Received on 5 May 2026 for Tuition (cash): 100 000 before, 70 000 now.', $question->explanation);
        }
    }

    /** The daybook does not go again after a last day without money: it still stood when the month was closed. */
    public function test_a_month_whose_last_days_were_quiet_is_asked_about(): void
    {
        $unsent = 'Version 1 was made on 25 June 2026, before the month was over, so this can also be money of its last days that was never sent. Ask when it was entered';
        $waited = 'No daybook came on the night the month was closed, and nothing else before the next one, so this can also be money that was entered by then. Ask when it was entered';

        foreach ([['2026-06-21', true, 'critical', 'A closed month should not change'], ['2026-06-29', true, 'high', $unsent], ['2026-06-21', false, 'high', $waited]] as [$day, $heard, $severity, $words]) {
            $school = new SchoolBooks($this->makeSchool($this->body, "School $day $severity"), ledger: false, daybook: true);
            $school->ordinary(['2026-06']);
            foreach (['2026-06-25', '2026-06-27', '2026-07-10'] as $night) {
                $this->travelTo("$night 03:00:00");
                $report = ['status' => $night > '2026-07' ? 'final' : 'provisional'] + $school->report('2026-06');
                $school->deliver($report);
                $school->sendDaybook('2026-06');
            }
            if ($heard) {
                $this->travelTo('2026-08-05 03:00:00');
                $school->ordinary(['2026-07'])->send(['2026-07']);
            }
            $this->travelTo('2026-09-09 03:00:00');
            $school->spend($day, 2000000, 'Building');
            $school->send(['2026-06']);
            $question = $school->daybookQuestions()->sole();
            $this->assertSame([1, 2, $severity], [$question->figures['previous_daybook'], $question->figures['new_daybook'], $question->severity], $day);
            $this->assertStringContainsString($words, $question->explanation, $day);
        }
    }

    /** Made that night, and brought days later when the line was back. */
    public function test_a_daybook_that_was_delivered_late_accuses_nobody(): void
    {
        $school = $this->school();
        $school->ordinary(['2026-08']);
        $this->travelTo('2026-09-01 03:00:00');
        $school->sendDaybook('2026-08');
        $this->travelTo('2026-09-11 03:00:00');
        $school->spend('2026-08-30', 65000);
        $school->deliver($school->report('2026-08'));
        $daybook = $school->daybookOf('2026-08');
        $this->travelTo('2026-09-12 09:00:00');
        $school->deliverDaybook($daybook);
        $this->assertCount(0, $school->daybookQuestions());
    }

    /** The school's program makes a daybook that did not get through anew every night, with the date of that night. */
    public function test_a_daybook_that_missed_the_night_of_the_closing_accuses_nobody(): void
    {
        foreach ([[true, 'fees'], [false, 'fees'], [false, 'spending']] as $n => [$ledger, $what]) {
            $school = new SchoolBooks($this->makeSchool($this->body, "School $n"), $ledger, daybook: true);
            $school->ordinary(['2026-08']);
            foreach (['2026-09-01' => 'provisional', '2026-09-11' => 'final'] as $night => $status) {
                $this->travelTo("$night 03:00:00");
                $school->deliver(['status' => $status] + $school->report('2026-08'));
                $status === 'provisional' && $school->sendDaybook('2026-08');
                $status === 'provisional' && ($what === 'fees' ? $school->pay('2026-08-29', 35000) : $school->spend('2026-08-29', 35000));
            }
            $this->travelTo('2026-09-12 03:15:00');
            $school->sendDaybook('2026-08');

            // The report of the closing had the fees already. What was spent is in no report: asked, and nobody is accused.
            $question = $school->daybookQuestions()->first();
            $this->assertSame($what === 'fees' ? null : 'high', $question?->severity, "$n");

            if ($question) {
                $this->assertStringContainsString('nothing else before the next one, so this can also be money that was entered by then. Ask when it was entered, and by whom.', $question->explanation);
                $this->assertStringNotContainsString('The report of the month', $question->explanation);
            }

            // Whatever comes after that is after the closing. The entries in the ledger stay.
            $this->travelTo('2026-10-12 03:00:00');
            $school->receipts[] = (object) ['date' => '2026-08-20', 'amount' => 40000, 'how' => 'cash'];
            collect($school->receipts)->firstWhere('date', '2026-08-05')->amount -= 40000;
            $school->send(['2026-08']);
            $this->assertSame('critical', $school->daybookQuestions()->sole()->severity);
        }
    }

    public function test_late_receipts_on_several_nights_are_asked_about_by_the_report_alone(): void
    {
        foreach ([[false, false], [false, true], [true, false], [true, true]] as [$ledger, $answered]) {
            $school = $this->school('School '.(int) $answered, $ledger);
            foreach (['2026-12-10' => ['2026-06-20', 50000], '2026-12-14' => ['2026-06-22', 30000], '2026-12-18' => ['2026-05-22', 20000]] as $night => [$date, $amount]) {
                $this->travelTo("$night 03:00:00");
                $school->pay($date, $amount, booked: '2026-12-09');
                $school->send(['2026-05', '2026-06']);
                $this->artisan('edutrustpay:sweep')->assertSuccessful();
                $this->assertCount(0, $school->daybookQuestions(), $night);
                $this->assertTrue($school->open()->contains('period', '2026-06'));
                $answered && $school->open()->each(fn (Finding $question) => $question->resolve(Finding::EXPLAINED, $this->bursar, 'A parent paid late.'));
            }

            // Taken out of May now. Told whole where the others were answered for. Else the reports show what is left of both, and what came into June is told nowhere.
            $this->travelTo('2026-12-20 03:00:00');
            collect($school->receipts)->firstWhere('date', '2026-05-05')->amount -= 90000;
            $school->send(['2026-05', '2026-06']);
            $this->artisan('edutrustpay:sweep')->assertSuccessful();
            $this->assertSame($answered ? [] : ['2026-05', '2026-06'], $school->daybookQuestions()->pluck('period')->all());
        }
    }

    public function test_closing_an_old_month_hides_nothing_that_was_put_into_it_before(): void
    {
        // Changed and closed on the same day: late, but not after it was closed.
        $school = new SchoolBooks($this->makeSchool($this->body, 'School B'), ledger: false, daybook: true);
        $provisional = fn () => $school->deliver(['status' => 'provisional'] + $school->report('2026-08'));
        $school->ordinary(['2026-08']);
        $this->travelTo('2026-09-02 03:00:00');
        $provisional();
        $school->sendDaybook('2026-08');
        $this->travelTo('2026-11-25 03:00:00');
        $school->spend('2026-08-20', 2000000);
        $school->deliver($school->report('2026-08'));
        $school->sendDaybook('2026-08');
        $question = $school->daybookQuestions()->sole();
        $this->assertSame(['high', 'The daybook of an old month was changed'], [$question->severity, $question->title]);

        // More of it after the closing: the first amount is still told, because nobody answered for it.
        $this->travelTo('2026-11-28 03:00:00');
        $school->spend('2026-08-21', 5000, 'Chalk');
        $school->sendDaybook('2026-08');
        $question = $question->fresh();
        $this->assertSame(['critical', 1, 3], [$question->severity, $question->figures['previous_daybook'], $question->figures['new_daybook']]);
        $this->assertStringContainsString('New: 2 000 000 paid out on 20 August 2026 for Repairs (cash). New: 5 000 paid out on 21 August 2026 for Chalk (cash).', $question->explanation);
    }

    /** The programs send the names of today, so every month changes on the day a heading gets another one. */
    public function test_another_name_for_a_heading_is_no_change_and_one_payment_moved_to_another_is_a_small_one(): void
    {
        $school = $this->school();
        $this->travelTo('2026-12-10 03:00:00');
        array_map(fn (object $one) => $one->heading = 'Repairs and maintenance', $school->spent);
        $school->send(['2026-05', '2026-06']);
        $this->assertCount(0, $school->daybookQuestions());

        // After it, only the real change is told. In the same night, the new name is said beside it.
        $this->travelTo('2026-12-11 03:00:00');
        $school->spend('2026-06-03', 40000, 'Repairs and maintenance');
        $school->send(['2026-06']);
        $this->assertStringContainsString('80 000 to 120 000. New: 40 000 paid out on 3 June 2026 for Repairs and maintenance (cash). A closed month', $school->daybookQuestions()->sole()->explanation);
        $both = $this->school('School C');
        $this->travelTo('2026-12-11 03:00:00');
        array_map(fn (object $one) => $one->heading = 'Upkeep', $both->spent);
        $both->spend('2026-06-03', 40000, 'Fuel');
        $both->send(['2026-06']);
        $this->assertStringContainsString('New: 40 000 paid out on 3 June 2026 for Fuel (cash). What was called “Repairs” is called “Upkeep” now. A closed month', $both->daybookQuestions()->sole()->explanation);
        $school->spent[count($school->spent) - 1]->heading = 'Fuel';
        $this->travelTo('2026-12-11 04:30:00');
        $school->send(['2026-06']);
        $school->daybookQuestions()->sole()->resolve(Finding::EXPLAINED, $this->bursar, 'The invoice came late.');

        $this->travelTo('2026-12-12 03:00:00');
        $school->spend('2026-06-04', 90000, 'Fuel');
        $school->send(['2026-06']);
        $school->daybookQuestions()->sole()->resolve(Finding::EXPLAINED, $this->bursar, 'The invoice came late.');
        $this->travelTo('2026-12-13 03:00:00');
        end($school->spent)->heading = 'Travel';
        $school->send(['2026-06']);
        $question = $school->daybookQuestions()->sole();
        $this->assertSame([true, 'medium'], [$question->isOpen(), $question->severity]);
        $this->assertStringContainsString('The amounts are the same as in version 5 of 12 December 2026, but some of the money stands under another heading.', $question->explanation);
        $this->assertStringContainsString('No longer there: 90 000 paid out on 4 June 2026 for Fuel (cash). New: 90 000 paid out on 4 June 2026 for Travel (cash). Ask why it was moved.', $question->explanation);

        // The only payment of a heading, moved to one the school had been using: that is no new name.
        $other = $this->school('School B', more: fn (SchoolBooks $school) => $school->spend('2026-05-03', 30000, 'Travel'));
        $this->travelTo('2026-12-14 03:00:00');
        end($other->spent)->heading = 'Travel';
        $this->assertSame('2026-06-25', end($other->spent)->date);
        $other->send(['2026-06']);
        $this->assertStringContainsString('some of the money stands under another heading. The report of the month did not change with it, so only the daybook shows this. No longer there: 80 000 paid out on 25 June 2026 for Repairs (cash).', $other->daybookQuestions()->sole()->explanation);
    }

    /** Neither the kind of a line nor a part of a franc is anything a reader could see. */
    public function test_what_would_read_the_same_is_not_asked_about(): void
    {
        $school = $this->school();
        $this->travelTo('2026-12-10 03:00:00');
        $daybook = $school->daybookOf('2026-06');
        $daybook['lines'][0]['kind'] = 'income';
        $daybook['lines'][2]['amount'] = '80000.40';
        $daybook['money_out'] = '80000.40';
        $school->deliverDaybook($daybook);
        $this->assertCount(0, $school->daybookQuestions());

        // Two headings that differ only in capitals are two, whatever the database thinks.
        $school->spend('2026-06-25', 7000, 'REPAIRS');
        $this->travelTo('2026-12-11 03:00:00');
        $school->sendDaybook('2026-06');
        $this->assertStringContainsString('New: 7 000 paid out on 25 June 2026 for REPAIRS (cash).', $school->daybookQuestions()->sole()->explanation);
    }

    public function test_money_in_the_daybook_that_the_entries_do_not_tell_is_asked_about_with_a_ledger_too(): void
    {
        $school = $this->school(ledger: true);
        $add = function (SchoolBooks $school, string $day, int $amount) {
            $this->travelTo("$day 03:00:00");
            $daybook = $school->daybookOf('2026-06');
            $daybook['lines'][] = ['date' => '2026-06-21', 'ref' => 'N-9', 'description' => 'Builder', 'party' => null, 'heading' => 'Building', 'kind' => 'expense', 'direction' => 'out', 'amount' => $amount.'.00', 'method' => 'cash', 'source_id' => 'exp:9'];
            $daybook['money_out'] = $amount.'.00';
            $school->deliverDaybook($daybook);
        };
        $add($school, '2026-12-10', 2000000);
        $question = $school->daybookQuestions()->sole();
        $this->assertSame('critical', $question->severity);
        $this->assertStringContainsString('The report of the month did not change with it, so only the daybook shows this.', $question->explanation);

        // The night the entries change, the report is asked about. What comes into the daybook alone after that is not in it.
        $other = $this->school('School B', ledger: true);
        $this->travelTo('2026-12-10 03:00:00');
        $other->spend('2026-06-21', 100);
        $other->send(['2026-06']);
        $add($other, '2026-12-10', 100);
        $this->assertSame([0, 1], [$other->daybookQuestions()->count(), $other->open()->count()]);
        $add($other, '2026-12-14', 3000100);
        $this->assertSame([2, 3], [$other->daybookQuestions()->sole()->figures['previous_daybook'], $other->daybookQuestions()->sole()->figures['new_daybook']]);
    }

    public function test_a_month_without_a_report_says_that_none_came(): void
    {
        $school = new SchoolBooks($this->makeSchool($this->body, 'School C'), ledger: false, daybook: true);
        $school->ordinary(['2026-08']);
        $this->travelTo('2026-09-02 03:00:00');
        $school->sendDaybook('2026-08');
        $this->travelTo('2026-11-02 03:00:00');
        $school->spend('2026-08-27', 90000);
        $school->sendDaybook('2026-08');
        $this->assertStringContainsString('No report came for the month, so only the daybook shows this.', $school->daybookQuestions()->sole()->explanation);
    }

    /** Lost with the queue, behind another school's daybook that has nothing to ask. */
    public function test_the_morning_look_goes_through_all_of_them(): void
    {
        $quiet = $this->school('School A');
        $school = $this->school('School B');
        config(['queue.default' => 'database']);
        $this->travelTo('2026-12-10 03:00:00');
        array_map(fn (object $one) => $one->heading = 'Upkeep', $quiet->spent);
        $quiet->send(['2026-05', '2026-06']);
        $school->spend('2026-06-21', 2000000);
        $school->send(['2026-06']);
        DB::table('jobs')->delete();
        $this->artisan('edutrustpay:sweep')->assertSuccessful();
        $this->assertSame([0, 1], [$quiet->daybookQuestions()->count(), $school->daybookQuestions()->count()]);

        // One that cannot be looked at does not keep the others from it, nor the rest of the morning.
        $school->daybookQuestions()->sole()->delete();
        $this->app->bind(DaybookCheck::class, fn () => new class(app(FindingEngine::class), $quiet->school->id) extends DaybookCheck
        {
            public function __construct(FindingEngine $engine, private int $broken)
            {
                parent::__construct($engine);
            }

            public function look(Institution $institution, string $period): ?Finding
            {
                return $institution->id === $this->broken ? throw new \RuntimeException('Cannot be read.') : parent::look($institution, $period);
            }
        });
        $this->artisan('edutrustpay:sweep')->assertSuccessful();
        $this->assertSame(1, $school->daybookQuestions()->count());
    }

    /** The console promises that lines of a daybook never go to the assistant's service. */
    public function test_the_assistant_gets_the_totals_and_no_line(): void
    {
        $school = $this->school('S');
        $this->travelTo('2026-12-10 03:00:00');
        $school->spend('2026-06-21', 2000000, 'Building');
        $school->send(['2026-06']);
        $this->as($this->bursar);
        $brief = json_encode(app(BodyAssistant::class)->brief($this->bursar), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Money paid out, after: 2 080 000', $brief);
        $this->assertStringNotContainsString('21 June', $brief);
        $this->assertStringNotContainsString('Building', $brief);
    }

    public function test_other_words_are_no_change_and_neither_is_anything_a_ledger_tells(): void
    {
        $school = $this->school();
        $this->travelTo('2026-12-10 03:00:00');
        $daybook = $school->daybookOf('2026-06');
        $daybook['lines'][0]['description'] = 'School fees, second instalment';
        $daybook['lines'][0]['party'] = 'Somebody Else';
        $school->deliverDaybook($daybook);
        $this->assertCount(0, $school->daybookQuestions());

        $with = $this->school(ledger: true);
        $this->travelTo('2026-12-12 03:00:00');
        $with->spend('2026-06-21', 2000000);
        $with->pay('2026-06-22', 70000);
        $with->send(['2026-06']);
        $this->assertCount(0, $with->daybookQuestions());
        $this->assertSame('final_restated', $with->open()->sole()->rule);
    }

    /** Late entries are ordinary for thirty days in a month nobody closed, and the days of the month itself are no change. */
    public function test_a_month_never_closed_is_asked_about_when_it_changes_late(): void
    {
        $school = new SchoolBooks($this->makeSchool($this->body, 'School B'), ledger: false, daybook: true);
        $school->ordinary(['2026-10']);
        $send = function (string $day) use ($school) {
            $this->travelTo("$day 03:00:00");
            $school->sendDaybook('2026-10');
        };

        $send('2026-10-20');
        $school->spend('2026-10-28', 10000);
        $send('2026-11-02');
        $school->spend('2026-10-29', 20000);
        $send('2026-11-25');
        $this->assertCount(0, $school->daybookQuestions());

        $school->spend('2026-10-30', 40000);
        $send('2026-12-12');
        $question = $school->daybookQuestions()->sole();
        $this->assertSame(['high', 'The daybook of an old month was changed', 3], [$question->severity, $question->title, $question->figures['previous_daybook']]);
        $this->assertStringContainsString('New: 40 000 paid out on 30 October 2026 for Repairs (cash).', $question->explanation);
        $this->assertStringContainsString('Late entries can be honest catching up', $question->explanation);
    }

    /** Last heard of while the month still ran: the rest of the month is not a change. */
    public function test_a_school_that_was_silent_when_the_month_ended_is_not_accused_of_the_rest_of_it(): void
    {
        $school = new SchoolBooks($this->makeSchool($this->body, 'School C'), ledger: false, daybook: true);
        $school->ordinary(['2026-08']);
        $this->travelTo('2026-08-10 03:00:00');
        $school->sendDaybook('2026-08');
        $this->travelTo('2026-12-01 03:00:00');
        $school->spend('2026-08-27', 90000);
        $school->send(['2026-08']);
        $this->assertCount(0, $school->daybookQuestions());

        $this->travelTo('2026-12-05 03:00:00');
        $school->spend('2026-08-28', 91000);
        $school->send(['2026-08']);
        $this->assertSame([2, 3], [$school->daybookQuestions()->sole()->figures['previous_daybook'], $school->daybookQuestions()->sole()->figures['new_daybook']]);
    }

    public function test_an_update_of_the_schools_system_makes_it_less_serious_only_in_its_days(): void
    {
        foreach ([[2, 'high', 'Its system was updated in the days before'], [30, 'critical', 'ask who changed it and why']] as [$days, $severity, $words]) {
            $school = $this->school('School '.$days);
            PeriodReport::withoutBodyScope()->where('institution_id', $school->school->id)->update(['contract_version' => '1.10']);
            $this->travelTo('2026-12-05 03:00:00');
            $school->ordinary(['2026-11'])->send(['2026-11']);

            $this->travel($days)->days();
            $school->spent[0]->amount = 81000;
            $school->send(['2026-05', '2026-06']);
            $question = $school->daybookQuestions()->sole();
            $this->assertSame($severity, $question->severity, "$days days after the update");
            $this->assertStringContainsString($words, $question->explanation);
        }
    }

    public function test_many_lines_are_counted_the_largest_first_and_a_facility_reads_no_word_of_schools(): void
    {
        $school = $this->school('Mbingo Clinic');
        $school->school->forceFill(['type' => 'health', 'name' => 'Mbingo Clinic'])->save();
        $this->travelTo('2026-12-10 03:00:00');
        foreach (range(1, 9) as $n) {
            $school->spend(sprintf('2026-06-%02d', $n), $n * 1000, 'Drugs');
        }
        $school->sendDaybook('2026-06');
        $question = $school->daybookQuestions()->sole();
        $this->assertStringContainsString('80 000 to 125 000. New: 9 000 paid out on 9 June 2026 for Drugs (cash). New: 8 000', $question->explanation);
        $this->assertStringContainsString('3 more lines changed.', $question->explanation);
        $this->assertDoesNotMatchRegularExpression('/school|pupil|student|fees/i', $question->title.$question->explanation.implode(array_keys($question->figureLines())));
    }

    public function test_the_console_as_delivered_asks_nothing_about_a_daybook_and_its_help_says_so(): void
    {
        $delivered = require config_path('findings.php');
        $this->assertFalse($delivered['rules']['daybook_changed']['enabled']);
        config(['findings.rules' => $delivered['rules']]);

        $school = $this->school();
        $school->spend('2026-06-21', 5000);
        $this->travelTo('2026-12-10 03:00:00');
        $school->sendDaybook('2026-06');
        app(LeftBehind::class)->pickUp();
        $this->assertNull(app(DaybookCheck::class)->look($school->school, '2026-06'));
        $this->assertCount(0, $school->daybookQuestions());

        $help = fn () => implode(' ', (require app_path('Support/PageHelp/oversight.php'))['body.findings.show']['read']);
        $this->assertStringContainsString('no question is asked about it here', $help());
        $this->assertStringNotContainsString('The daybook is then asked about', $help());
        config(['findings.rules.daybook_changed.enabled' => true]);
        $this->assertStringContainsString('The daybook is then asked about', $help());
    }

    private function school(string $name = 'School A', bool $ledger = false, ?\Closure $more = null): SchoolBooks
    {
        $school = new SchoolBooks($this->makeSchool($this->body, $ledger ? $name.' with a ledger' : $name), $ledger, daybook: true);
        $this->travelTo('2026-12-02 03:00:00');
        $more && $more($school);
        $school->ordinary(['2026-05', '2026-06'])->send(['2026-05', '2026-06']);

        return $school;
    }
}
