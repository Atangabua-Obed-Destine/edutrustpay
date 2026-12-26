<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Finding;
use App\Models\PeriodReport;
use App\Models\User;
use App\Services\CarriedTotalsCheck;
use App\Services\FindingEngine;
use EdutrustPay\Contract\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSchools;
use Tests\Concerns\SchoolBooks;
use Tests\TestCase;

/**
 * A change of a closed month's own books is always asked about, whatever else
 * moved the same night; and one late payment is still one question.
 */
class HiddenChangeTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    private const MONTHS = ['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06', '2026-07'];

    private Body $body;

    private User $bursar;

    protected function setUp(): void
    {
        parent::setUp();
        config(['findings.rules.carried_totals.enabled' => true]);
        $this->startSchoolsConsole();
        $this->body = $this->makeBody('Archdiocese of Bamenda', null, ['sector' => 'schools']);
        $this->bursar = $this->person('Fr Bursar', 'bursary_head', $this->body);
    }

    // ------------------------------------------- one late payment is one question

    public function test_one_late_payment_after_eleven_closed_months_is_one_question_with_and_without_a_ledger_and_a_daybook(): void
    {
        $months = array_map(fn (int $m) => sprintf('2026-%02d', $m), range(1, 11));

        foreach ([[true, false], [true, true], [false, false], [false, true]] as [$ledger, $daybook]) {
            $what = ($ledger ? 'with' : 'without').' a ledger, '.($daybook ? 'with' : 'without').' a daybook';
            $school = $this->books($ledger, $daybook);
            $this->travelTo('2026-12-02 03:00:00');
            $school->ordinary($months)->send($months);
            $this->assertCount(0, $school->open());

            // Written down in January's own books it is a change of January, and still one question.
            $this->travelTo('2026-12-20 03:00:00');
            $school->pay('2026-01-20', 60000);
            $this->assertCount(11, $school->send($months), $what);

            $question = $school->open()->sole();
            $this->assertSame(['final_restated', '2026-01', 'critical'], $this->summary($question), $what);
            $this->assertSame(0, $school->questions()->where('rule', 'carried_totals')->count(), $what);
            $question->resolve(Finding::EXPLAINED, $this->bursar, 'A parent paid late.');

            // The second one, dated in a month the console has not as a closed one: asked once, under the first that shows it.
            if ($ledger) {
                $this->travelTo('2026-12-27 03:00:00');
                $school->pay('2026-02-20', 45000, 'bank', booked: '2026-12-26');
                $this->assertCount(10, $school->send($months), $what);

                if ($daybook) {
                    $this->assertSame([['final_restated', '2026-02', 'critical']], $school->open()->map($this->summary(...))->all(), $what);
                } else {
                    $this->assertSame([['carried_totals', '2026-02', 'medium']], $school->open()->map($this->summary(...))->all(), $what);
                    $this->assertStringStartsWith('45 000 more was recorded as received after February 2026 was closed, with a date in February 2026 or before it. ', $school->open()->sole()->explanation);
                }
            }
        }
    }

    // ------------------------------------------- months that come after an answer

    public function test_a_change_in_months_that_first_arrive_after_the_answer_is_asked_about(): void
    {
        $school = $this->books(ledger: true);
        $june = $school->ordinary(self::MONTHS)->pay('2026-06-08', 1500000, 'bank');
        $this->travelTo('2026-08-02 03:00:00');
        $school->send(self::MONTHS);

        // All built in one night. The line drops after May.
        $this->travelTo('2026-12-15 03:00:00');
        $school->pay('2026-01-20', 60000, booked: '2026-12-14');
        $june->amount = 500000;
        $built = array_map($school->report(...), self::MONTHS);
        array_map($school->deliver(...), array_slice($built, 0, 5));

        $this->travelTo('2026-12-15 10:00:00');
        $school->answer('2026-01', 'carried_totals', $this->bursar);
        $this->travelTo('2026-12-16 03:00:00');
        array_map($school->deliver(...), array_slice($built, 5));

        $question = $school->open()->sole();
        $this->assertSame(['carried_totals', '2026-06', 'medium'], $this->summary($question));
        $this->assertSame('A payment with an older date was cancelled or corrected later', $question->title);
        // What was answered is not told as if it were new.
        $this->assertStringStartsWith('1 000 000 of what was received in June 2026 or before it was taken out after June 2026 was closed.', $question->explanation);
        $this->assertStringContainsString('The rest of that change, 60 000 more, comes from earlier months.', $question->explanation);
    }

    public function test_months_that_were_still_on_their_way_with_the_answered_change_alone_are_not_asked_about(): void
    {
        $school = $this->books(ledger: true);
        $this->travelTo('2026-08-02 03:00:00');
        $school->ordinary(self::MONTHS)->send(self::MONTHS);

        $this->travelTo('2026-12-15 03:00:00');
        $school->pay('2026-01-20', 60000, booked: '2026-12-14');
        $built = array_map($school->report(...), self::MONTHS);
        array_map($school->deliver(...), array_slice($built, 0, 4));
        $this->travelTo('2026-12-15 10:00:00');
        $school->answer('2026-01', 'carried_totals', $this->bursar);
        $this->travelTo('2026-12-16 03:00:00');
        array_map($school->deliver(...), array_slice($built, 4));

        $this->assertCount(0, $school->open());
    }

    // ------------------------------------------- the bank balance

    public function test_another_bank_balance_in_the_books_of_a_closed_month_is_asked_about_with_and_without_a_late_payment(): void
    {
        foreach ([true, false] as $late) {
            $school = $this->books(ledger: true);
            $school->bank['2026-06'] = [7000000, 10000000];
            $this->travelTo('2026-08-02 03:00:00');
            $school->ordinary(self::MONTHS)->send(self::MONTHS);

            $this->travelTo('2026-12-15 03:00:00');
            $school->bank['2026-06'] = [7000000, 7000000];
            $late && $school->pay('2026-01-20', 60000, booked: '2026-12-14');
            $school->send(self::MONTHS);

            $this->assertSame(array_merge($late ? [['carried_totals', '2026-01', 'medium']] : [], [['final_restated', '2026-06', 'critical']]), $school->open()->map($this->summary(...))->all());
            $this->assertStringContainsString('The bank balance in the books went from 10 000 000 to 7 000 000.', $school->open()->last()->explanation);
        }
    }

    public function test_the_cash_a_month_ends_with_is_its_own_where_it_does_not_follow_from_what_it_starts_with(): void
    {
        $school = $this->books(ledger: true);
        $this->travelTo('2026-08-02 03:00:00');
        $school->ordinary(self::MONTHS)->send(self::MONTHS);

        $this->travelTo('2026-12-15 03:00:00');
        $report = $school->report('2026-06');
        $report['financial']['cash']['closing'] = Money::of('9000000.00');
        $school->deliver($report);

        $question = $school->open()->sole();
        $this->assertSame(['final_restated', '2026-06', 'critical'], $this->summary($question));
        $this->assertStringContainsString('The cash the month ends with went from', $question->explanation);
        $this->assertStringNotContainsString('changed them back', $question->explanation);
    }

    // ------------------------------------------- a school without a ledger

    public function test_spending_added_behind_a_late_payment_is_asked_about_where_the_daybook_began_later_than_the_reports(): void
    {
        $school = $this->books(ledger: false);
        $this->travelTo('2026-08-02 03:00:00');
        $school->ordinary(self::MONTHS)->send(self::MONTHS);
        $this->travelTo('2026-08-05 03:00:00');
        $school->daybook = true;
        $school->send(self::MONTHS);

        $this->travelTo('2026-12-15 03:00:00');
        $school->pay('2026-01-20', 60000);
        $school->spend('2026-03-28', 2000000);
        $school->send(self::MONTHS);

        $this->assertSame([['final_restated', '2026-01', 'critical'], ['final_restated', '2026-03', 'critical']], $school->open()->map($this->summary(...))->all());
        $this->assertStringContainsString('The money in its daybook for the month changed as well.', $school->open()->last()->explanation);

        // The same with a daybook that comes only days after the report of the change.
        $this->travelTo('2026-12-15 10:00:00');
        $school->answer('2026-01', 'final_restated', $this->bursar);
        $school->answer('2026-03', 'final_restated', $this->bursar);
        $this->travelTo('2026-12-20 03:00:00');
        $school->pay('2026-02-20', 30000);
        $school->daybook = false;
        $school->send(self::MONTHS);
        $this->assertSame(['2026-02'], $school->open()->pluck('period')->all());
        $this->travelTo('2026-12-24 03:00:00');
        $school->spend('2026-05-28', 700000);
        $school->daybook = true;
        $school->send(self::MONTHS);
        $this->assertSame(['2026-02', '2026-05'], $school->open()->pluck('period')->all());
    }

    public function test_an_expense_put_under_another_heading_is_a_change_of_the_books_where_there_is_no_ledger(): void
    {
        $school = $this->books(ledger: false, daybook: true);
        $expense = $school->ordinary(self::MONTHS)->spend('2026-03-10', 300000);
        $this->travelTo('2026-08-02 03:00:00');
        $school->send(self::MONTHS);

        $this->travelTo('2026-12-15 03:00:00');
        $school->pay('2026-01-20', 60000);
        $expense->heading = 'Travel';
        $school->send(self::MONTHS);

        $this->assertSame(['2026-01', '2026-03'], $school->open()->where('severity', 'critical')->pluck('period')->all());
    }

    public function test_money_turned_from_bank_to_cash_behind_a_late_payment_is_asked_about(): void
    {
        foreach ([true, false] as $late) {
            $school = $this->books(ledger: false);
            $june = $school->ordinary(self::MONTHS)->pay('2026-06-08', 1200000, 'bank');
            $this->travelTo('2026-08-02 03:00:00');
            $school->send(self::MONTHS);

            $this->travelTo('2026-12-15 03:00:00');
            $late && $school->pay('2026-01-20', 60000);
            $june->how = 'cash';
            $school->send(self::MONTHS);

            $this->assertSame(array_merge($late ? [['final_restated', '2026-01', 'critical']] : [], [['final_restated', '2026-06', 'critical']]), $school->open()->map($this->summary(...))->all());
            $this->assertStringContainsString('The share of fees paid in cash went from', $school->open()->last()->explanation);
        }
    }

    public function test_the_late_payment_question_of_a_school_with_a_ledger_says_that_the_way_of_payment_changed_too(): void
    {
        $school = $this->books(ledger: true);
        $june = $school->ordinary(self::MONTHS)->pay('2026-06-08', 1200000, 'bank');
        $this->travelTo('2026-08-02 03:00:00');
        $school->send(self::MONTHS);

        $this->travelTo('2026-12-15 03:00:00');
        $school->pay('2026-01-20', 60000, booked: '2026-12-14');
        $june->how = 'cash';
        $school->send(self::MONTHS);

        $question = $school->open()->sole();
        $this->assertSame(['carried_totals', '2026-01', 'medium'], $this->summary($question));
        $this->assertSame(['2026-06'], array_keys($question->figures['further_paid_in_cash']));
        $this->assertStringContainsString('The part that counts as paid in cash changed by more than what came or went: about 1 200 000 more from June 2026. So the way a payment was made was probably changed as well.', $question->explanation);
        $this->assertStringContainsString('Ask as well which payment was moved to cash or away from it.', $question->explanation);
        $this->assertStringNotContainsString('The change is not the same in all of them', $question->explanation);

        // Its own doing in June, alone and after the answer: told by itself.
        $this->travelTo('2026-12-15 10:00:00');
        $school->answer('2026-01', 'carried_totals', $this->bursar);
        $this->travelTo('2026-12-22 03:00:00');
        $june->how = 'bank';
        $school->send(self::MONTHS);
        $question = $school->open()->sole();
        $this->assertSame(['carried_totals', '2026-06', 'medium'], $this->summary($question));
        $this->assertStringStartsWith('Of what was received in June 2026 or before it, about 1 200 000 less counts as paid in cash than when June 2026 was closed.', $question->explanation);
        $this->assertStringContainsString('This happens when the way a payment was made is corrected later.', $question->explanation);
    }

    public function test_the_same_total_does_not_prove_that_a_month_received_the_same(): void
    {
        $school = $this->books(ledger: false);
        $march = $school->ordinary(self::MONTHS)->pay('2026-03-08', 60000, 'bank');
        $this->travelTo('2026-08-02 03:00:00');
        $school->send(self::MONTHS);

        // As much more in January as is taken out of March: from March on the total is the same.
        $this->travelTo('2026-12-15 03:00:00');
        $school->pay('2026-01-20', 60000);
        $march->amount = 0;
        $school->send(self::MONTHS);

        $this->assertSame([['final_restated', '2026-01', 'critical'], ['final_restated', '2026-03', 'critical']], $school->open()->map($this->summary(...))->all());
    }

    public function test_a_month_before_that_changes_later_does_not_excuse_a_month(): void
    {
        $school = $this->books(ledger: false);
        $this->travelTo('2026-08-02 03:00:00');
        $school->ordinary(self::MONTHS)->send(self::MONTHS);

        $this->travelTo('2026-12-15 03:00:00');
        $april = $school->pay('2026-04-20', 60000);
        $school->send(self::MONTHS);
        $this->assertSame(['2026-04'], $school->open()->pluck('period')->all());

        // A week later the payment stands in March: April's total stays, and April is not sent again.
        $this->travelTo('2026-12-22 03:00:00');
        $april->date = '2026-03-20';
        $this->assertSame(['2026-03'], $school->send(self::MONTHS));

        $this->assertSame([['final_restated', '2026-03', 'critical'], ['final_restated', '2026-04', 'critical']], $school->open()->map($this->summary(...))->all());
    }

    // ------------------------------------------- the words

    public function test_each_late_payment_is_told_by_its_own_amount_and_none_that_nobody_made(): void
    {
        $school = $this->books(ledger: true);
        $june = $school->ordinary(self::MONTHS)->pay('2026-06-08', 1500000, 'bank');
        $this->travelTo('2026-08-02 03:00:00');
        $school->send(self::MONTHS);

        $this->travelTo('2026-12-15 03:00:00');
        $school->pay('2026-01-20', 60000, booked: '2026-12-14');
        $school->pay('2026-04-20', 40000, booked: '2026-12-14');
        $june->amount = 500000;
        $school->send(self::MONTHS);

        $question = $school->open()->sole();
        $this->assertSame('Payments with older dates were recorded or taken out later', $question->title);
        $this->assertStringStartsWith('60 000 more was recorded as received after January 2026 was closed, with a date in January 2026 or before it.', $question->explanation);
        $this->assertStringContainsString('The change is not the same in all of them: 40 000 more from April 2026, 1 000 000 less from June 2026. So more than one payment was recorded late or corrected.', $question->explanation);
        $this->assertStringContainsString('Ask which payments they were, and why each was recorded late or changed.', $question->explanation);
        $this->assertSame('April 2026: 40 000, June 2026: -1 000 000', $question->figureLines()['What changed besides in later months']);
    }

    public function test_older_months_that_come_a_night_later_do_not_make_two_payments_of_one(): void
    {
        $school = $this->books(ledger: true);
        $this->travelTo('2026-08-02 03:00:00');
        $school->ordinary(self::MONTHS)->send(self::MONTHS);

        // Only the last three get through the first night.
        $this->travelTo('2026-12-10 03:00:00');
        $school->pay('2026-02-20', 60000, booked: '2026-12-09');
        $school->send(['2026-05', '2026-06', '2026-07']);
        $this->assertSame([['carried_totals', '2026-05', 'medium']], $school->open()->map($this->summary(...))->all());

        $this->travelTo('2026-12-11 03:00:00');
        $this->assertSame(['2026-02', '2026-03', '2026-04'], $school->send(self::MONTHS));
        $question = $school->open()->sole();
        $this->assertSame(['carried_totals', '2026-02', 'medium'], $this->summary($question));
        $this->assertSame('A payment was recorded later, with an older date', $question->title);
        $this->assertStringContainsString('The 5 closed months after it changed with it, and are not asked about one by one. Both versions are kept. Ask which payment it was', $question->explanation);
        $this->assertArrayNotHasKey('further_changes', $question->figures);

        // A second one is still told, by its own amount.
        $this->travelTo('2026-12-12 03:00:00');
        $school->pay('2026-06-20', 40000, booked: '2026-12-11');
        $school->send(self::MONTHS);
        $this->assertSame(['2026-06' => '40000.00'], $school->open()->sole()->figures['further_changes']);
    }

    public function test_a_late_payment_behind_a_refiled_month_is_told_without_what_that_month_tells(): void
    {
        $school = $this->books(ledger: true);
        $this->travelTo('2026-08-02 03:00:00');
        $school->ordinary(self::MONTHS)->send(self::MONTHS);

        $this->travelTo('2026-12-15 03:00:00');
        $school->pay('2026-01-20', 60000);
        $school->pay('2026-04-20', 40000, booked: '2026-12-14');
        $school->send(self::MONTHS);

        $this->assertSame([['final_restated', '2026-01', 'critical'], ['carried_totals', '2026-04', 'medium']], $school->open()->map($this->summary(...))->all());
        $question = $school->open()->last();
        $this->assertStringStartsWith('40 000 more was recorded as received after April 2026 was closed', $question->explanation);
        $this->assertStringContainsString('The rest of that change, 60 000 more, comes from earlier months and is asked about under January 2026.', $question->explanation);
        $this->assertSame(3, $question->figures['later_months']);
    }

    public function test_a_question_about_a_month_that_is_as_it_was_again_is_told_with_an_older_one(): void
    {
        $school = $this->books(ledger: true);
        $this->travelTo('2026-08-02 03:00:00');
        $school->ordinary(self::MONTHS)->send(self::MONTHS);

        $this->travelTo('2026-12-15 03:00:00');
        $april = $school->pay('2026-04-20', 40000, booked: '2026-12-14');
        $school->send(self::MONTHS);
        $this->assertSame(['2026-04'], $school->open()->pluck('period')->all());

        $this->travelTo('2026-12-18 03:00:00');
        $april->amount = 0;
        $school->send(self::MONTHS);
        $this->assertStringContainsString('has since changed them back', $school->open()->sole()->explanation);

        // Something new, in a month before it.
        $this->travelTo('2026-12-22 03:00:00');
        $school->bank['2026-07'] = [1, 1];
        $school->pay('2026-02-20', 25000, booked: '2026-12-21');
        $school->send(['2026-02', '2026-03']);
        $question = $school->open()->sole();
        $this->assertSame('2026-02', $question->period);
        $this->assertStringContainsString('What had changed in April 2026 was changed back before anybody answered.', $question->explanation);
        $this->assertStringContainsString('The totals of April 2026 are as they were again.', $school->questions()->firstWhere('period', '2026-04')->resolution_note);
    }

    // ------------------------------------------- the update of the console

    public function test_a_second_late_payment_that_came_before_the_update_is_asked_about_where_everything_was_answered(): void
    {
        $school = $this->books(ledger: true);
        $this->travelTo('2026-08-02 03:00:00');
        $school->ordinary(self::MONTHS)->send(self::MONTHS);
        $this->travelTo('2026-12-15 03:00:00');
        $school->pay('2026-01-20', 60000, booked: '2026-12-14');
        $school->send(self::MONTHS);
        $this->travelTo('2026-12-15 10:00:00');
        $school->answer('2026-01', 'carried_totals', $this->bursar);

        // As the console before the update left it: every month answered, and nobody asked again.
        config(['findings.rules.carried_totals.enabled' => false, 'findings.rules.final_restated.enabled' => false]);
        $this->travelTo('2026-12-18 03:00:00');
        $school->pay('2026-04-20', 40000, booked: '2026-12-17');
        $school->send(self::MONTHS);
        $this->assertCount(0, $school->open());

        config(['findings.rules.carried_totals.enabled' => true, 'findings.rules.final_restated.enabled' => true]);
        app(CarriedTotalsCheck::class)->all();
        $question = $school->open()->sole();
        $this->assertSame(['carried_totals', '2026-04', 'medium'], $this->summary($question));
        $this->assertStringStartsWith('40 000 more was recorded as received', $question->explanation);

        $before = $school->questions()->toArray();
        app(CarriedTotalsCheck::class)->all();
        $this->assertSame($before, $school->questions()->toArray(), 'Doing it twice changes nothing.');
    }

    public function test_an_older_question_about_fees_collected_gets_the_title_of_its_own_figures(): void
    {
        $school = $this->books(ledger: false);
        $school->ordinary(['2026-07']);
        $this->travelTo('2026-08-02 03:00:00');
        $school->send(['2026-07']);
        $first = PeriodReport::withoutBodyScope()->where('institution_id', $school->school->id)->sole();
        $question = Finding::withoutBodyScope()->where(['institution_id' => $school->school->id, 'rule' => 'collection_gap'])->sole();
        $title = $question->title;

        $this->travelTo('2026-08-05 03:00:00');
        $school->pay('2026-07-28', 500000);
        $school->send(['2026-07']);
        $right = $question->fresh();
        $this->assertNotSame($title, $right->title);

        // As the older console left it: the figures of the new version under the title, and the link, of the first.
        $question->fresh()->forceFill(['title' => $title, 'period_report_id' => $first->id])->saveQuietly();
        app(FindingEngine::class)->tellAgain();
        $this->assertSame([$right->title, $right->explanation, $right->figures], [$question->fresh()->title, $question->fresh()->explanation, $question->fresh()->figures]);
    }

    // -------------------------------------------------------------- helpers

    private function books(bool $ledger, bool $daybook = false): SchoolBooks
    {
        static $n = 0;

        return new SchoolBooks($this->makeSchool($this->body, 'School '.++$n), $ledger, $daybook);
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function summary(Finding $question): array
    {
        return [$question->rule, $question->period, $question->severity];
    }
}
