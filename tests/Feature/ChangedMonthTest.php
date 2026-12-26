<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Finding;
use App\Models\Institution;
use App\Models\InstitutionCredential;
use App\Models\PeriodReport;
use App\Models\Role;
use App\Models\SyncEvent;
use App\Models\User;
use App\Services\FindingEngine;
use App\Simulator\PushClient;
use App\Support\BodyContext;
use EdutrustPay\Contract\Money;
use EdutrustPay\Contract\PayloadBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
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
        $this->assertStringContainsString('The figures of October 2026 changed after St Jerome had sent it, and later came back to what they were.', $question->explanation);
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

    /** The school's own system may work a figure out in a new way: that is not somebody changing closed books, and it may be both. */
    public function test_a_closed_month_sent_by_an_updated_system_is_asked_about_less_strongly_and_says_so(): void
    {
        $this->sendFees(1, '1000000.00', format: '1.10');
        $this->travel(3)->days();
        $this->sendFees(2, '700000.00');

        $question = $this->question();
        $this->assertSame(['A closed month was refiled', 'high'], [$question->title, $question->severity]);
        $this->assertStringContainsString('Fees collected so far went from 1 000 000 to 700 000.', $question->explanation);
        $this->assertStringContainsString('Its system was updated between the two versions, so the figures may be worked out in a new way without anybody having touched the books.', $question->explanation);
        $this->assertStringContainsString('Ask the school whether the books were changed as well.', $question->explanation);
        $this->assertStringNotContainsString('ask who changed it', $question->explanation);
        $this->assertSame(['1.10', '1.11'], [$question->figureLines()['Report format, before'], $question->figureLines()['Report format, after']]);

        // Answered, and changed once more with no update between: as serious as ever.
        $question->resolve(Finding::EXPLAINED, $this->bursar, 'Money paid ahead is counted now.');
        $this->travel(1)->days();
        $this->sendFees(3, '600000.00');
        $question = $this->question();
        $this->assertSame('critical', $question->severity);
        $this->assertStringNotContainsString('was updated', $question->explanation);
        $this->assertStringContainsString('A closed month should not change, so ask who changed it and why.', $question->explanation);
        $this->assertArrayNotHasKey('Report format, before', $question->figureLines());
    }

    /** An update must not make a change to closed books look harmless, whichever of the two came first. */
    public function test_an_update_does_not_excuse_a_change_made_before_or_after_it(): void
    {
        $this->sendBooks(1, '2092978.00', format: '1.10');
        $this->travel(1)->days();
        $this->sendBooks(2, '-2907022.00', format: '1.10');
        $this->assertSame('critical', $this->question()->severity);
        $this->travel(1)->days();
        $this->sendBooks(3, '-2908022.00');

        $question = $this->question();
        $this->assertSame([1, 3, 'critical'], [$question->figures['previous_sequence'], $question->figures['new_sequence'], $question->severity]);
        $this->assertStringContainsString('Its system was updated between the two versions, but the month also changed at another time, so the update does not explain everything.', $question->explanation);
        $this->assertStringContainsString('ask who changed it and why.', $question->explanation);

        // The other way round: the update first, a change after it.
        $question->delete();
        PeriodReport::withoutBodyScope()->delete();
        $this->sendBooks(1, '2092978.00', format: '1.10');
        $this->travel(1)->days();
        $this->sendBooks(2, '2100000.00');
        $this->assertSame('high', $this->question()->severity);
        $this->travel(1)->days();
        $this->sendBooks(3, '-2908022.00');
        $this->assertSame('critical', $this->question()->severity);
        $this->assertStringContainsString('also changed at another time', $this->question()->explanation);
    }

    /** The school sends all it works out in a new way in the days of the update. What comes weeks later is somebody's doing. */
    public function test_an_update_excuses_nothing_that_changes_weeks_after_it(): void
    {
        foreach ([[2, 'high', 'so the figures may be worked out in a new way'], [12, 'high', 'so the figures may be worked out in a new way'], [20, 'critical', 'but the month did not change with it, so the update may not be the reason.']] as [$days, $severity, $words]) {
            Finding::withoutBodyScope()->delete();
            PeriodReport::withoutBodyScope()->delete();
            $this->travelTo('2026-12-01 09:00:00');
            $this->sendFees(1, '1000000.00', format: '1.10');

            // Updated on 3 December: another month comes in the new format, and this one is as it was.
            $this->travelTo('2026-12-03 09:00:00');
            $this->client->pushReport(PayloadBuilder::for($this->school->uuid, '2026-11')->status('final')->sequence(1)->generatedAt(now()->toIso8601ZuluString())->currency('XAF')
                ->enrolment(120, Money::of('2000000.00'), Money::of('1100000.00'), '0.5500', '0.10')->build());

            $this->travel($days)->days();
            $this->sendFees(2, '700000.00');
            $this->assertSame($severity, $this->question()->severity, "$days days after the update");
            $this->assertStringContainsString($words, $this->question()->explanation);
        }
    }

    /** Two programs at one school, or an old one put back: that is no update, and it excuses nothing. */
    public function test_a_report_format_that_goes_back_is_no_update(): void
    {
        $this->sendFees(1, '1000000.00', format: '1.10');
        $this->travel(1)->days();
        $this->sendFees(2, '1000000.00');
        $this->travel(1)->days();
        $this->sendFees(3, '940000.00', format: '1.10');
        $this->assertSame('critical', $this->question()->severity);
        $this->assertStringNotContainsString('was updated', $this->question()->explanation);

        // The step that changed it went back, although the last one is newer than the first.
        $question = $this->question();
        $question->delete();
        PeriodReport::withoutBodyScope()->delete();
        $this->sendFees(1, '1000000.00', format: '1.9');
        $this->sendFees(2, '1000000.00');
        $this->sendFees(3, '940000.00', format: '1.10');
        $this->assertSame('critical', $this->question()->severity);
    }

    /** A line that was gone for a month, with everything built on the first evening: the reports come together. */
    public function test_the_days_of_an_update_are_counted_from_when_its_first_report_got_through(): void
    {
        $this->travelTo('2026-11-05 09:00:00');
        $this->sendFees(1, '1000000.00', format: '1.10');
        $this->travelTo('2026-11-07 03:00:00');
        $november = PayloadBuilder::for($this->school->uuid, '2026-09')->status('final')->sequence(1)->generatedAt(now()->toIso8601ZuluString())->currency('XAF')->enrolment(120, Money::of('2000000.00'), Money::of('900000.00'), '0.4500', '0.10')->build();
        $this->travelTo('2026-12-20 09:00:00');
        $this->client->pushReport($november);
        $this->sendFees(2, '1040000.00');
        $this->assertSame('high', $this->question()->severity);
    }

    /** What moves with the result is not said twice, and what does not is never left out. */
    public function test_a_change_beside_the_surplus_is_named_and_nobody_was_asked_about_it_yet(): void
    {
        $send = fn (int $n, string $surplus, string $opening, int $reversed) => $this->send($this->october($n)
            ->ledger(['70' => Money::of('5000000.00')], ['60' => Money::of('5000000.00')->subtract(Money::of($surplus))], Money::of($surplus), ['opening' => Money::of($opening), 'movement' => Money::of($surplus), 'closing' => Money::of($opening)->add(Money::of($surplus))],
                ['total_debits' => Money::of('9000000.00'), 'total_credits' => Money::of('9000000.00'), 'journal_entry_count' => 50, 'unposted_count' => 0])
            ->integrity('sha256:'.hash('sha256', $surplus), 1, $reversed, 0), $n);

        $send(1, '471700.00', '690000.00', 0);
        $this->travel(1)->days();
        $send(2, '464700.00', '690000.00', 0);
        $this->question()->ask($this->bursar, 'The bursar', now()->addDays(5));

        $this->travel(1)->days();
        $send(3, '464700.00', '640000.00', 2);
        $question = $this->question();
        $this->assertStringContainsString('The surplus moved from 471 700 to 464 700, a change of -7 000. The cash the month starts with went from 690 000 to 640 000. The number of entries reversed went from 0 to 2.', $question->explanation);
        $this->assertStringNotContainsString('The cash the month ends with', $question->explanation);
        $this->assertFalse($question->isWaiting(), 'The bursar was asked about the 7 000 alone.');

        // The same once more is what was asked.
        $question->ask($this->bursar, 'The bursar', now()->addDays(5));
        $this->travel(1)->days();
        $send(4, '464700.00', '640000.00', 2);
        $this->assertTrue($this->question()->isWaiting());
    }

    public function test_cash_carried_into_a_month_is_named_and_a_health_facility_reads_nothing_of_schools(): void
    {
        $this->school->forceFill(['type' => 'health', 'system' => 'other', 'name' => 'Mbingo Clinic'])->save();
        $send = fn (int $n, string $opening) => $this->send($this->october($n)
            ->ledger(['70' => Money::of('500000.00')], ['60' => Money::of('400000.00')], Money::of('100000.00'), ['opening' => Money::of($opening), 'movement' => Money::of('100000.00'), 'closing' => Money::of($opening)->add(Money::of('100000.00'))],
                ['total_debits' => Money::of('900000.00'), 'total_credits' => Money::of('900000.00'), 'journal_entry_count' => 50, 'unposted_count' => 0])
            ->integrity('sha256:'.hash('sha256', 'the same'), 1, 0, 0), $n);
        $send(1, '300000.00');
        $send(2, '360000.00');

        $this->assertStringContainsString('Its income, spending and cash entries are the same. The cash the month starts with went from 300 000 to 360 000. The cash the month ends with went from 400 000 to 460 000.', $this->question()->explanation);
        $this->assertDoesNotMatchRegularExpression('/school|pupil|student|fees/i', $this->question()->title.$this->question()->explanation.implode(array_keys($this->question()->figureLines())));
        $this->assertSame(['Month', 'Earlier version', 'New version'], array_slice(array_keys($this->question()->figureLines()), 0, 3));
        // As MySQL gives them back: the shortest name first.
        $figures = $this->question()->figures;
        uksort($figures, fn ($a, $b) => [strlen($a), $a] <=> [strlen($b), $b]);
        $this->assertSame(array_keys($this->question()->figureLines()), array_keys($this->question()->forceFill(['figures' => $figures])->figureLines()));
    }

    public function test_an_old_month_never_closed_sent_by_an_updated_system_is_asked_about_less_strongly_too(): void
    {
        $this->travelTo('2026-11-06 09:00:00');
        $this->sendBooks(1, '500000.00', status: 'provisional', format: '1.4');
        $this->travelTo('2026-12-08 09:00:00');
        $this->sendBooks(2, '900000.00', status: 'provisional');

        $question = $this->question();
        $this->assertSame(['An old month was changed', 'medium'], [$question->title, $question->severity]);
        $this->assertStringContainsString('The books St Jerome sent for October 2026 are not the ones it sent before: they changed 37 days after that month ended.', $question->explanation);
        $this->assertStringContainsString('Its system was updated between the two versions', $question->explanation);
        $this->assertStringContainsString('Ask the school whether the books were changed as well.', $question->explanation);
        $this->assertStringNotContainsString('changed its books', $question->explanation);

        // And with no update between: as before.
        $this->travelTo('2026-12-12 09:00:00');
        $this->sendBooks(3, '100000.00', status: 'provisional');
        $this->assertSame('high', $this->question()->severity);
    }

    /** The same figures sent once more, weeks later, did not change the month on that day. */
    public function test_the_days_are_counted_to_the_version_that_brought_the_change(): void
    {
        $this->travelTo('2026-11-06 09:00:00');
        $this->sendBooks(1, '500000.00', status: 'provisional', format: '1.10');
        $this->travelTo('2026-12-08 09:00:00');
        $this->sendBooks(2, '900000.00', status: 'provisional', format: '1.10');
        $this->assertStringContainsString('37 days after that month ended', $this->question()->explanation);
        // As an older console left it, which counted to the last sending.
        $this->question()->forceFill(['explanation' => 'They changed 85 days after that month ended.'])->saveQuietly();
        $asked = $this->question()->only(['id', 'occurrences', 'last_seen_at']);
        $this->travelTo('2026-12-25 09:00:00');
        $this->sendBooks(3, '900000.00', status: 'provisional');

        $this->assertSame(1, app(FindingEngine::class)->tellAgain());
        $question = $this->question();
        $this->assertStringContainsString('St Jerome changed its books for October 2026 37 days after that month ended. The surplus moved from 500 000 to 900 000', $question->explanation);
        $this->assertSame([2, 'high'], [$question->figures['new_sequence'], $question->severity]);
        $this->assertStringNotContainsString('was updated', $question->explanation, 'The update came after, and changed nothing.');
        $this->assertEquals($asked, $question->only(['id', 'occurrences', 'last_seen_at']));
        $this->assertSame(0, app(FindingEngine::class)->tellAgain(), 'Doing it twice changes nothing.');

        // A closed month: the date and the days are those of the change as well.
        Finding::withoutBodyScope()->delete();
        PeriodReport::withoutBodyScope()->delete();
        $this->travelTo('2026-12-05 09:00:00');
        $this->sendFees(1, '1000000.00');
        $this->travelTo('2026-12-08 09:00:00');
        $this->sendFees(2, '700000.00');
        Finding::withoutBodyScope()->delete();
        $this->travelTo('2026-12-28 09:00:00');
        $this->sendFees(3, '700000.00', '1500000.00');
        $this->assertStringContainsString('It sent the month again on 8 December 2026, as version 2, and the two are not the same.', $this->question()->explanation);
        $this->assertSame([3, 2], [$this->question()->figures['days_between'], $this->question()->figures['new_sequence']]);
    }

    public function test_the_same_result_from_an_updated_system_is_not_called_reclassified(): void
    {
        $this->sendBooks(1, '500000.00', format: '1.10');
        $this->sendBooks(2, '500000.00', entries: 'written another way');

        $question = $this->question();
        $this->assertSame('high', $question->severity);
        $this->assertStringContainsString('The surplus is unchanged.', $question->explanation);
        $this->assertStringNotContainsString('reclassified', $question->explanation);

        $question->resolve(Finding::EXPLAINED, $this->bursar, 'The update of the system.');
        $this->sendBooks(3, '500000.00', entries: 'moved between two accounts');
        $this->assertStringContainsString('something was reclassified rather than re-valued', $this->question()->explanation);
        $this->assertSame('critical', $this->question()->severity);
    }

    /** "Another figure of the month changed" cannot be answered. */
    public function test_every_figure_that_changed_is_named(): void
    {
        $m = fn (string $v) => Money::of($v);
        $was = [
            'staff' => fn (PayloadBuilder $r) => $r->payroll($m('800000.00'), $m('90000.00')),
            'budget' => fn (PayloadBuilder $r) => $r->budget($m('5000000.00'), $m('1000000.00')),
            'bank' => fn (PayloadBuilder $r) => $r->bankRecon($m('700000.00'), $m('650000.00'), 'S-1'),
            'fees' => fn (PayloadBuilder $r) => $r->enrolment(120, $m('2000000.00'), $m('1000000.00'), '0.5000', '0.9302'),
        ];
        $changed = [
            'Tax and social insurance on staff pay went from 90 000 to 95 000.' => ['staff' => fn (PayloadBuilder $r) => $r->payroll($m('800000.00'), $m('95000.00'))],
            'The budget went from 5 000 000 to 6 000 000.' => ['budget' => fn (PayloadBuilder $r) => $r->budget($m('6000000.00'), $m('1000000.00'))],
            'The balance on the bank statement went from 700 000 to 710 000. The bank balance in the books went from 650 000 to 660 000.' => ['bank' => fn (PayloadBuilder $r) => $r->bankRecon($m('710000.00'), $m('660000.00'), 'S-1')],
            'The share of fees paid in cash went from 93% to 99.6%. The number of students went from 120 to 121.' => ['fees' => fn (PayloadBuilder $r) => $r->enrolment(121, $m('2000000.00'), $m('1000000.00'), '0.5000', '0.9960')],
            'Staff pay was not in the earlier version; it is 800 000 now.' => [],
        ];

        foreach ($changed as $sentence => $parts) {
            Finding::withoutBodyScope()->delete();
            PeriodReport::withoutBodyScope()->delete();
            $write = function (int $sequence, array $parts) {
                $report = $this->october($sequence);
                array_map(fn ($part) => $part($report), $parts);
                $this->send($report, $sequence);
            };
            $write(1, $parts === [] ? array_diff_key($was, ['staff' => 1]) : $was);
            $write(2, $parts + $was);

            $question = $this->question();
            $this->assertSame('final_restated', $question->rule);
            $this->assertStringContainsString($sentence, $question->explanation);
            $this->assertStringNotContainsStringIgnoringCase('another figure of the month', $question->explanation);
            foreach (array_keys($question->figureLines()) as $label) {
                $this->assertDoesNotMatchRegularExpression('/_| before$| after$/', str_replace([', before', ', after'], '', $label));
            }
        }
    }

    public function test_the_entries_are_the_same_and_what_changed_is_named(): void
    {
        $this->sendBooks(1, '500000.00', unposted: 3);
        $this->sendBooks(2, '500000.00', unposted: 9);
        $this->assertStringContainsString('Its income, spending and cash entries are the same. The number of entries not posted yet went from 3 to 9.', $this->question()->explanation);
        $this->assertStringNotContainsString('another figure', $this->question()->explanation);

        // The result moved: its entries and cash moved with it, and are not told one by one.
        $this->sendBooks(3, '400000.00', unposted: 9);
        $this->assertStringContainsString('The surplus moved from 500 000 to 400 000, a change of -100 000.', $this->question()->explanation);
        $this->assertStringNotContainsString('The change in cash', $this->question()->explanation);
    }

    public function test_a_health_facility_is_told_which_patient_figures_changed(): void
    {
        $this->school->forceFill(['type' => 'health', 'system' => 'other', 'name' => 'Mbingo Clinic'])->save();
        $counts = array_fill_keys(PayloadBuilder::HEALTH_COUNTS, 10) + [];
        $counts['maternal_deaths'] = 0;
        $this->send($this->october(1)->healthActivity($counts), 1);
        $this->send($this->october(2)->healthActivity(['admissions' => 14, 'lab_tests' => 30] + $counts), 2);

        $question = $this->question();
        $this->assertStringContainsString('The number of admissions went from 10 to 14. The number of laboratory tests went from 10 to 30.', $question->explanation);
        $this->assertStringNotContainsString('Another figure', $question->explanation);
        $this->assertDoesNotMatchRegularExpression('/school|pupil|student|fees/i', $question->explanation);
        $this->assertSame('14', $question->figureLines()['The number of admissions, after']);

        $this->send($this->october(3)->healthActivity(array_map(fn ($n) => $n + 1, $counts)), 3);
        $this->assertStringContainsString('Other figures of its patients or its till changed as well.', $this->question()->explanation);
    }

    /** An advance taken from the cash box is in no result. Beside a small change of the result it would go unnamed. */
    public function test_cash_that_moved_by_another_amount_than_the_result_is_named(): void
    {
        $m = fn (string $v) => Money::of($v);
        $books = fn (int $sequence, string $spent, string $moved, string $result) => $this->send($this->october($sequence)
            ->ledger(['70' => $m('900000.00')], ['60' => $m($spent)], $m($result), ['opening' => $m('0.00'), 'movement' => $m($moved), 'closing' => $m($moved)],
                ['total_debits' => $m('980000.00'), 'total_credits' => $m('980000.00'), 'journal_entry_count' => 50, 'unposted_count' => 0])
            ->integrity('sha256:'.hash('sha256', $spent.$moved), 1, 0, 0), $sequence);
        $books(1, '80000.00', '820000.00', '820000.00');
        $this->travel(3)->days();
        $books(2, '81000.00', '319000.00', '819000.00');
        $this->assertStringContainsString('a change of -1 000. The change in cash went from 820 000 to 319 000.', $this->question()->explanation);
        $this->travel(1)->days();
        $books(3, '90000.00', '810000.00', '810000.00');
        $this->assertStringNotContainsString('The change in cash', $this->question()->explanation);
    }

    /** Its figures were stored, and then the database was away: nobody would have been asked. */
    public function test_a_report_whose_questions_could_not_be_looked_at_is_taken_up_again_in_the_morning(): void
    {
        $this->sendFees(1, '700000.00');
        config(['queue.default' => 'database']);
        $this->travel(3)->days();
        $this->client->pushReport($this->october(2)->enrolment(120, Money::of('2000000.00'), Money::of('640000.00'), '0.3200', '0.10')->build());
        $working = app(FindingEngine::class);
        $this->mock(FindingEngine::class)->shouldReceive('evaluateReport')->times(3)->andThrow(new \RuntimeException('The server has gone away.'));
        $read = fn () => Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--backoff' => 0]);
        foreach (range(1, 3) as $try) {
            $read();
            $this->travel(2)->minutes();
        }
        $this->assertSame([1, null, 640000.0], [DB::table('failed_jobs')->count(), $this->question(), (float) PeriodReport::withoutBodyScope()->where('sequence', 2)->sole()->collected]);
        $this->app->instance(FindingEngine::class, $working);

        $this->travel(5)->hours();
        $this->artisan('edutrustpay:sweep')->assertSuccessful();
        $read();
        $this->assertSame('critical', $this->question()->severity);
        $this->assertSame(1, SyncEvent::where('type', SyncEvent::RESTATED)->count(), 'Said once that the month was sent again.');
        $this->assertSame(0, PeriodReport::withoutBodyScope()->whereNull('processed_at')->count());
    }

    public function test_a_long_bank_reference_is_cut_and_not_refused(): void
    {
        $this->send($this->october(1)->enrolment(120, Money::of('2000000.00'), Money::of('700000.00'), '0.3500', '0.10')->bankRecon(Money::of('5000.00'), Money::of('5000.00'), str_repeat('STATEMENT ', 40)), 1);
        $this->assertSame(255, mb_strlen(PeriodReport::withoutBodyScope()->sole()->bank_statement_ref));
    }

    /** Version 2 was changed by hand and got through after version 3 of an updated system: the update explains only its own step. */
    public function test_a_version_that_comes_late_puts_the_question_right(): void
    {
        $this->sendFees(1, '700000.00', format: '1.10');
        $this->travel(3)->days();
        $late = ['contract_version' => '1.10'] + $this->october(2)->enrolment(120, Money::of('2000000.00'), Money::of('640000.00'), '0.3200', '0.10')->build();
        $this->travel(1)->days();
        $this->sendFees(3, '650000.00');
        $this->assertSame('high', $this->question()->severity);
        $this->assertSame(202, $this->client->pushReport($late)['status']);
        $this->assertSame('critical', $this->question()->severity);
        $this->assertStringContainsString('the month also changed at another time', $this->question()->explanation);
    }

    /** Closed, open again when it was answered for, and closed anew with other figures. */
    public function test_a_month_closed_before_and_after_the_answer_is_a_closed_month(): void
    {
        $this->sendFees(1, '700000.00');
        $send = fn (int $sequence, string $status, string $fees) => $this->client->pushReport($this->october($sequence, $status)->enrolment(120, Money::of('2000000.00'), Money::of($fees), number_format((float) $fees / 2000000, 4, '.', ''), '0.10')->build());
        $this->travel(3)->days();
        $send(2, 'provisional', '710000.00');
        $this->question()->resolve(Finding::EXPLAINED, $this->bursar, 'Opened to add a receipt.');
        config(['queue.default' => 'database']);
        $this->travel(2)->days();
        $send(3, 'final', '650000.00');
        DB::table('jobs')->delete();
        $send(4, 'final', '650000.00');
        Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);
        $this->assertSame([true, 'critical'], [$this->question()->isOpen(), $this->question()->severity]);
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

    /** Asked before the console knew of updates: told anew when it is installed, once. */
    public function test_an_open_question_about_an_update_is_told_anew_when_the_console_is_installed(): void
    {
        $this->sendFees(1, '1000000.00', format: '1.10');
        $this->travel(2)->days();
        $this->sendFees(2, '700000.00');
        $this->question()->forceFill([
            'severity' => 'critical', 'explanation' => 'A month that changes after it was closed is the shape a retro-edited ledger takes.',
            'figures' => ['period' => '2026-10', 'previous_sequence' => 1, 'new_sequence' => 2, 'days_between' => 2.0486111111111],
        ])->saveQuietly();

        $migration = require database_path('migrations/2026_12_25_000023_ask_again_about_months_changed_since_the_answer.php');
        $migration->up();

        $question = $this->question();
        $this->assertSame('high', $question->severity);
        $this->assertStringContainsString('Its system was updated between the two versions', $question->explanation);
        $seen = $question->occurrences;
        $migration->up();
        $this->assertSame($seen, $this->question()->occurrences, 'Doing it twice changes nothing.');
    }

    /** The updated system sent the same month in another form, and the console of then asked: nothing was changed, so nothing was changed back. */
    public function test_an_open_question_about_a_month_that_did_not_change_says_that_nothing_changed(): void
    {
        foreach ([
            '2000000.00' => 'The figures of the month are the same as in version 1, so nothing in it was changed.',
            // Told by the page of versions as well, one click away.
            '1900000.00' => 'Only what was billed is not the same as in version 1, for example because of a discount or a fine. What was received, spent and counted in the month is the same.',
        ] as $billed => $told) {
            $this->travelTo('2026-12-05 03:00:00');
            Finding::withoutBodyScope()->delete();
            PeriodReport::withoutBodyScope()->delete();
            $this->sendFees(1, '1000000.00', format: '1.10');
            $this->travel(2)->days();
            $this->sendFees(2, '1000000.00', (string) $billed);
            $this->assertNull($this->question());
            Finding::withoutBodyScope()->create([
                'body_id' => $this->school->body_id, 'institution_id' => $this->school->id, 'period' => '2026-10', 'rule' => 'final_restated', 'severity' => 'critical', 'title' => 'A closed month was refiled',
                'explanation' => 'x', 'figures' => ['previous_sequence' => 1, 'new_sequence' => 2], 'status' => 'open', 'first_detected_at' => now(), 'last_seen_at' => now(),
            ]);

            app(FindingEngine::class)->askAgainWhereChangedSinceTheAnswer();

            $question = $this->question();
            $this->assertSame(['open', 'low'], [$question->status, $question->severity]);
            $this->assertStringContainsString('St Jerome sent October 2026 again on 7 December 2026, as version 2. '.$told, $question->explanation);
            $this->assertStringNotContainsString('came back', $question->explanation);
        }
    }

    public function test_a_month_is_not_said_to_have_been_closed_on_a_day_when_it_was_open(): void
    {
        $this->travelTo('2026-11-10 03:00:00');
        $this->sendBooks(1, '100000.00', 'provisional');
        $this->travelTo('2026-12-20 03:00:00');
        $this->sendBooks(2, '200000.00', 'provisional');
        $this->assertNotNull($this->question(), 'Changed long after it ended.');
        $this->travelTo('2026-12-22 03:00:00');
        $this->sendBooks(3, '200000.00');
        $this->travelTo('2026-12-28 03:00:00');
        $this->sendBooks(4, '300000.00');

        $question = $this->question();
        $this->assertSame(['critical', 1], [$question->severity, $question->figures['previous_sequence']]);
        $this->assertStringStartsWith('St Jerome sent October 2026 on 10 November 2026, while it was still open, and closed it later. It sent the month again on 28 December 2026, as version 4, and the two are not the same.', $question->explanation);
    }

    public function test_the_help_beside_a_question_tells_how_a_late_payment_is_asked_about(): void
    {
        $help = fn () => implode(' ', (require app_path('Support/PageHelp/oversight.php'))['body.findings.show']['read']);

        $this->assertStringContainsString('Each of these months then has a question of its own', $help());
        $this->assertStringNotContainsString('asked about once', $help());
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

    private function sendFees(int $sequence, string $collected, string $billed = '2000000.00', ?string $format = null): void
    {
        $this->send($this->october($sequence)->enrolment(120, Money::of($billed), Money::of($collected), number_format((float) $collected / (float) $billed, 4, '.', ''), '0.10'), $sequence, format: $format);
    }

    private function sendBooks(int $sequence, string $surplus, string $status = 'final', int $unposted = 0, bool $stands = true, ?string $format = null, ?string $entries = null): void
    {
        $m = fn (string $v) => Money::of($v);
        $income = Money::of('5000000.00');
        $spent = $income->subtract($m($surplus));

        $this->send($this->october($sequence, $status)
            ->ledger(['70' => $income], ['60' => $spent], $m($surplus), ['opening' => $m('0.00'), 'movement' => $m($surplus), 'closing' => $m($surplus)],
                ['total_debits' => $m('9000000.00'), 'total_credits' => $m('9000000.00'), 'journal_entry_count' => 50, 'unposted_count' => $unposted])
            ->integrity('sha256:'.hash('sha256', $entries ?? $surplus), 1, 0, 0), $sequence, $stands, $format);
    }

    /** @param  string|null  $format  the contract version of the system that wrote it, or today's */
    private function send(PayloadBuilder $report, int $sequence, bool $stands = true, ?string $format = null): void
    {
        $answer = $this->client->pushReport(array_filter(['contract_version' => $format]) + $report->build());
        $this->assertSame(202, $answer['status'], json_encode($answer['body']));
        $current = PeriodReport::withoutBodyScope()->where('is_current', true)->where('period', '2026-10')->sole()->sequence;
        $stands ? $this->assertSame($sequence, $current) : $this->assertGreaterThan($sequence, $current);
    }
}
