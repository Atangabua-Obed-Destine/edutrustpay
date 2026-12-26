<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Finding;
use App\Models\PeriodReport;
use App\Models\User;
use App\Services\DaybookCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
            .'Its report for the month has no accounting entries, so only the daybook shows this. Money paid out went from 80 000 to 2 080 000. '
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
        $this->assertSame(['2026-05', '2026-06'], $school->daybookQuestions()->pluck('period')->all());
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
            $school->spent[0]->heading = 'Upkeep of buildings';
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

    public function test_it_can_be_switched_off(): void
    {
        config(['findings.rules.daybook_changed.enabled' => false]);
        $school = $this->school();
        $school->spend('2026-06-21', 5000);
        $this->travelTo('2026-12-10 03:00:00');
        $school->sendDaybook('2026-06');
        $this->assertNull(app(DaybookCheck::class)->look($school->school, '2026-06'));
        $this->assertCount(0, $school->daybookQuestions());
    }

    private function school(string $name = 'School A', bool $ledger = false): SchoolBooks
    {
        $school = new SchoolBooks($this->makeSchool($this->body, $ledger ? $name.' with a ledger' : $name), $ledger, daybook: true);
        $this->travelTo('2026-12-02 03:00:00');
        $school->ordinary(['2026-05', '2026-06'])->send(['2026-05', '2026-06']);

        return $school;
    }
}
