<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\DaybookFiling;
use App\Models\Finding;
use App\Models\PeriodReport;
use App\Models\User;
use App\Services\FindingEngine;
use App\Services\LeftBehind;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Concerns\BuildsSchools;
use Tests\Concerns\SchoolBooks;
use Tests\TestCase;

/**
 * Every closed month that is not what it was when it was closed, or last
 * answered for, has a question of its own. A late payment changes the totals of
 * every month since, and is not put together into one question: whatever is
 * worked out about the other months can be wrong, and then nobody is asked.
 * The list shows one line for a school, and one answer can be given to all.
 */
class EveryChangedMonthIsAskedTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    private const MONTHS = ['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'];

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

    public function test_a_late_payment_is_asked_about_in_every_month_it_changes_with_and_without_a_ledger(): void
    {
        foreach ([[true, false], [true, true], [false, false], [false, true]] as [$ledger, $daybook]) {
            $what = ($ledger ? 'with' : 'without').' a ledger, '.($daybook ? 'with' : 'without').' a daybook';
            $school = $this->school($what, $ledger, $daybook);

            // Not in the books of any closed month: only the totals of each of them move.
            $this->travelTo('2026-12-20 03:00:00');
            $school->pay('2026-01-20', 60000, booked: '2026-12-19');
            $this->assertSame(self::MONTHS, $school->send(self::MONTHS), $what);
            $this->assertSame(array_map(fn ($month) => [$month, 'final_restated', 'critical'], self::MONTHS), $this->asked($school), $what);

            // One answered, the others wait for theirs, also when everything is looked at again.
            $school->answer('2026-01', 'final_restated', $this->bursar);
            app(FindingEngine::class)->tellAgain();
            $this->assertCount(5, $this->asked($school), $what);
        }
    }

    public function test_a_change_that_hides_behind_a_late_payment_is_asked_about(): void
    {
        foreach ([true, false] as $ledger) {
            // As much taken out of May as came late for February, on another night and after an answer.
            $school = $this->school('A'.(int) $ledger, $ledger);
            $this->travelTo('2026-12-04 03:00:00');
            $school->pay('2026-02-20', 60000, booked: '2026-12-03');
            $school->send(self::MONTHS);
            $this->answerAll($school);
            $this->travelTo('2026-12-06 03:00:00');
            collect($school->receipts)->firstWhere('date', '2026-05-05')->amount -= 60000;
            $school->send(self::MONTHS);
            $this->assertSame([['2026-05', 'final_restated', 'critical'], ['2026-06', 'final_restated', 'critical']], $this->asked($school));

            // Two sends within the hour, and a payment moved from June to May between them.
            $school = $this->school('B'.(int) $ledger, $ledger);
            $this->travelTo('2026-12-02 03:20:00');
            collect($school->receipts)->firstWhere('date', '2026-06-05')->date = '2026-05-06';
            $school->send(self::MONTHS);
            $this->assertContains(['2026-05', 'final_restated', 'critical'], $this->asked($school));

            // The way it was paid, beside a large late payment.
            $school = $this->school('F'.(int) $ledger, $ledger);
            $this->travelTo('2026-12-04 03:00:00');
            collect($school->receipts)->firstWhere('date', '2026-05-12')->how = 'cash';
            $school->pay('2026-01-20', 1000000, booked: '2026-12-03');
            $school->send(self::MONTHS);
            $this->assertContains(['2026-05', 'final_restated', 'critical'], $this->asked($school));
        }
    }

    /** Whatever happens, in whatever order it arrives and is answered. */
    public function test_no_random_history_leaves_a_changed_month_without_its_question(): void
    {
        $this->randomHistories(waiting: false);
    }

    /**
     * As the console is installed: a report is put by as it comes and read up to
     * a minute later. A whole night waits together, people answer meanwhile, and
     * now and then one cannot be read at all.
     */
    public function test_nor_does_one_whose_reports_wait_to_be_read(): void
    {
        config(['queue.default' => 'database']);
        $this->randomHistories(waiting: true);
    }

    /** Its figures are in the report itself: the change is told from them, and to them. */
    public function test_a_report_that_could_not_be_read_hides_no_change_and_is_not_told_as_missing_figures(): void
    {
        config(['queue.default' => 'database']);
        $read = fn () => Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);

        // The version the change is told from, and the version that brought it.
        foreach ([1, 2] as $lost) {
            $school = new SchoolBooks($this->makeSchool($this->body, 'School '.$lost), ledger: false);
            $school->ordinary(self::MONTHS);

            foreach ([1 => '2026-12-02', '2026-12-04', '2026-12-05'] as $version => $day) {
                $this->travelTo("$day 03:00:00");
                $version === 2 && $school->pay('2026-06-20', 60000);
                $school->send(['2026-06'], all: true);
                $version === $lost ? DB::table('jobs')->delete() : $read();
            }

            $question = $school->open()->sole();
            $this->assertSame([1, 2, 'critical'], [$question->figures['previous_sequence'], $question->figures['new_sequence'], $question->severity]);
            $this->assertStringContainsString('Fees collected so far went from 900 000 to 960 000.', $question->explanation);
        }
    }

    /** The outbox of a school tries each report again by itself, so a later one can overtake it. */
    public function test_the_order_in_which_versions_come_and_are_read_makes_no_difference(): void
    {
        config(['queue.default' => 'database']);
        $read = fn () => Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);

        foreach (['second before first, read together', 'second read before the first came', 'the third cannot be read'] as $n => $case) {
            $this->travelTo('2026-12-02 03:00:00');
            $school = new SchoolBooks($this->makeSchool($this->body, 'School '.$case), ledger: (bool) ($n % 2));
            $first = $school->ordinary(self::MONTHS)->report('2026-06');
            $school->filed['2026-06'] = $first;
            $this->travelTo('2026-12-04 03:00:00');
            collect($school->receipts)->firstWhere('date', '2026-06-05')->amount -= 60000;
            $second = $school->report('2026-06');

            if ($n < 2) {
                $school->deliver($second);
                $n === 1 && $read();
                $school->deliver($first);
                $read();
            } else {
                $school->deliver($first);
                $school->deliver($second);
                $school->deliver($school->report('2026-06'));
                DB::table('jobs')->where('id', DB::table('jobs')->max('id'))->delete();
                $read();
            }

            $question = $school->open()->sole();
            $this->assertSame([1, 2, 'critical'], [$question->figures['previous_sequence'], $question->figures['new_sequence'], $question->severity], $case);
            $this->assertStringContainsString('Fees collected so far went from 900 000 to 840 000.', $question->explanation, $case);
        }
    }

    private function randomHistories(bool $waiting): void
    {
        $first = (int) (getenv('HISTORY') ?: 1);
        $changes = 0;

        foreach (range($first, $first + (int) (getenv('HISTORIES') ?: 12) - 1) as $seed) {
            $chance = new Randomizer(new Mt19937($seed));
            $one = fn (array $of) => $of[$chance->getInt(0, count($of) - 1)];
            $school = new SchoolBooks($this->makeSchool($this->body, 'School '.$seed), (bool) $chance->getInt(0, 1), (bool) $chance->getInt(0, 1));
            $school->ordinary(self::MONTHS);
            $keepsDaybook = $school->daybook;
            $lost = false;

            foreach (range(0, 5) as $night) {
                $this->travelTo(sprintf('2026-12-%02d %02d:00:00', 2 + intdiv($night, 2), $night % 2 ? 4 : 3));

                if ($night > 0) {
                    $receipt = $one($school->receipts);
                    $month = $one(self::MONTHS);

                    match ($chance->getInt(0, 5)) {
                        0 => $school->pay("$month-20", 60000, $one(['cash', 'bank']), $one([null, '2026-12-01'])),
                        1 => $receipt->amount = $one([0, 40000, $receipt->amount + 60000]),
                        2 => $receipt->how = $receipt->how === 'cash' ? 'bank' : 'cash',
                        3 => $receipt->date = "$month-21",
                        4 => $school->spend("$month-26", 60000),
                        5 => $school->bank[$month] = [900000, $one([700000, 800000])],
                    };
                }

                // Not all of them get through every night, and in any order. Some nights no daybook does.
                $months = $chance->shuffleArray(self::MONTHS);
                $school->daybook = $keepsDaybook && ($night === 5 || $chance->getInt(0, 4) > 0);
                $school->send($night === 5 ? $months : array_slice($months, 0, $chance->getInt(2, 6)));
                $answerSome = fn () => $school->open()->concat($school->daybookQuestions()->filter->isOpen())->each(fn (Finding $question) => $chance->getInt(0, 2) === 0
                    ? $question->refresh()->resolve(Finding::EXPLAINED, $this->bursar, 'Explained.') : null);

                if ($waiting) {
                    $this->assertGreaterThan(0, $night === 0 ? DB::table('jobs')->count() : 1);
                    $answerSome();

                    // Some nights the next one comes before this one was read, and one report is never read.
                    if ($night < 5 && $chance->getInt(0, 3) === 0) {
                        continue;
                    }

                    if ($chance->getInt(0, 2) === 0 && DB::table('jobs')->exists()) {
                        DB::table('jobs')->delete($one(DB::table('jobs')->orderBy('id')->pluck('id')->all()));
                        $lost = true;
                    }

                    Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);

                    // The next morning, some days later at the latest, what was left behind is looked at.
                    if ($lost && ($night === 5 || $chance->getInt(0, 1) === 0)) {
                        $this->travel(90)->minutes();
                        app(LeftBehind::class)->pickUp();
                        Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);
                        $this->assertSame(0, PeriodReport::withoutBodyScope()->whereNull('processed_at')->count());
                        $lost = false;
                    }

                    $this->assertSame([0, 0], [DB::table('jobs')->count(), DB::table('failed_jobs')->count()]);
                }

                // A daybook is looked at as it comes, and again in the morning beside what the reports told.
                $lost || app(LeftBehind::class)->pickUp();
                $changes += $this->assertEachChangeIsAsked($school, "History $seed, night $night") + ($lost ? 0 : $this->assertEachDaybookIsAsked($school, "History $seed, night $night"));
                $answerSome();
            }
        }

        $this->assertGreaterThan(50, $changes);
    }

    /** @return int  how many months were not as they had been closed, or last answered for */
    private function assertEachChangeIsAsked(SchoolBooks $school, string $when): int
    {
        $questions = $school->questions()->keyBy('period');
        $changed = 0;

        foreach (PeriodReport::withoutBodyScope()->where('institution_id', $school->school->id)->orderBy('sequence')->get()->groupBy('period') as $month => $versions) {
            $question = $questions->get($month);
            $answered = $question?->isOpen() ? (collect($question->earlier_answers)->last()['figures'] ?? null) : $question?->figures;
            $from = $versions->firstWhere('sequence', $answered['new_sequence'] ?? $versions->first()->sequence);

            // The last one could not be read: nothing is known of the month until the next comes.
            if ($versions->last()->processed_at === null) {
                continue;
            }

            // Every report of these schools gives the same figures: none ever stops coming.
            $this->assertStringNotContainsString('is not sent any more', (string) $question?->explanation, "$when: $month");
            $this->assertStringNotContainsString('did not give its income', (string) $question?->explanation, "$when: $month");

            // By the school's own books, not by the way the console compares two reports.
            if ($school->truth[$month][$from->sequence] !== $school->truth[$month][$versions->last()->sequence]) {
                $this->assertSame([true, 'critical'], [$question?->isOpen(), $question?->severity], "$when: $month changed since version $from->sequence and nobody is asked.");
                $changed++;
            }
        }

        return $changed;
    }

    /** What the report does not say: what was spent without a ledger, and what was put in behind something taken out. */
    private function assertEachDaybookIsAsked(SchoolBooks $school, string $when): int
    {
        $questions = $school->daybookQuestions()->keyBy('period');
        $changed = 0;

        foreach (DaybookFiling::withoutBodyScope()->where('institution_id', $school->school->id)->orderBy('sequence')->get()->groupBy('period') as $month => $filings) {
            $question = $questions->get($month);
            $answered = $question?->isOpen() ? (collect($question->earlier_answers)->last()['figures'] ?? null) : $question?->figures;
            $reports = PeriodReport::withoutBodyScope()->where('institution_id', $school->school->id)->where('period', $month)->orderBy('sequence')->get();
            $thatNight = fn (PeriodReport $report) => ($filings->first(fn ($filing) => $filing->received_at->betweenIncluded($report->received_at, $report->received_at->copy()->addHours(3)))
                ?? $filings->last(fn ($filing) => $filing->received_at->lessThan($report->received_at)))?->sequence;
            $from = $answered['new_daybook'] ?? $thatNight($reports->first()) ?? $filings->first()->sequence;
            $truth = fn (PeriodReport $report) => $school->truth[$month][$report->sequence];

            // Other entries in its ledger: that night was asked about by the report.
            if ($school->ledger) {
                $from = max($from, $thatNight($reports->reverse()->takeUntil(fn ($report) => $truth($report)[3] !== $truth($reports->last())[3])->last()) ?? 0);
            }

            $last = $filings->last()->sequence;
            $by = fn (int $before, int $after) => $this->moneyBetween($school->money[$month][$before], $school->money[$month][$after]);

            if ($by($from, $last) === []) {
                continue;
            }

            $changed++;

            if ($question?->isOpen()) {
                // Nobody is accused where the daybook of the closing never came, and only there.
                $this->assertTrue($question->severity === 'critical' || ($question->severity === 'high' && str_contains($question->explanation, 'No daybook came on the night the month was closed')
                    && $filings->firstWhere('sequence', $question->figures['previous_daybook'])->received_at->lessThan($reports->first()->received_at)), "$when: $month is asked about as $question->severity.");

                continue;
            }

            // Not asked: then every step was told by a question about the report, open or answered. Each tells receipts
            // alone or payments alone, all more or all less, and no more than the fees or the result changed the same way.
            $about = $school->questions()->firstWhere('period', $month);
            $reached = [$from];

            foreach ([[], ...array_column((array) $about?->earlier_answers, 'figures'), (array) $about?->figures] as $told) {
                $changes = $told === [] ? [] : [
                    $school->truth[$month][$told['new_sequence']][0] - $school->truth[$month][$told['previous_sequence']][0],
                    $this->resultOf($school->truth[$month][$told['new_sequence']]) - $this->resultOf($school->truth[$month][$told['previous_sequence']]),
                ];

                foreach ($filings->pluck('sequence') as $to) {
                    foreach ($reached as $at) {
                        $step = $to > $at ? $by($at, $to) : null;
                        $sum = array_sum($step ?? []);
                        $tells = $step === [] || ($step !== null && (min($step) > 0 || max($step) < 0) && count(array_unique(array_map(fn (string $line) => $line[0], array_keys($step)))) === 1
                            && array_filter($changes, fn (int $change) => $change * $sum * ($step !== [] && array_key_first($step)[0] === '-' ? -1 : 1) > 0 && abs($sum) <= abs($change)) !== []);
                        $reached = $tells ? array_values(array_unique([...$reached, $to])) : $reached;
                    }
                }
            }

            $this->assertContains($last, $reached, "$when: the daybook of $month changed since version $from and nobody is asked.");
        }

        return $changed;
    }

    /** @return array<string, int>  the day, with - for what was spent => by how much it is another amount */
    private function moneyBetween(array $was, array $is): array
    {
        $sums = [];

        // Two receipts of one day are one amount: which of them was larger is no change of money.
        foreach ([-1 => $was, 1 => $is] as $sign => $money) {
            foreach ($money as $one) {
                $line = (isset($one['heading']) ? '-' : '+').$one['date'].($one['heading'] ?? $one['how']);
                $sums[$line] = ($sums[$line] ?? 0) + $sign * $one['amount'];
            }
        }

        return array_filter($sums);
    }

    private function resultOf(array $truth): int
    {
        return array_sum(array_column($truth[3], 'amount'));
    }

    public function test_an_older_question_about_fees_collected_gets_the_title_of_its_own_figures(): void
    {
        $school = new SchoolBooks($this->makeSchool($this->body, 'School'), ledger: false);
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

    private function school(string $name, bool $ledger, bool $daybook = false): SchoolBooks
    {
        $school = new SchoolBooks($this->makeSchool($this->body, 'School '.$name), $ledger, $daybook);
        $this->travelTo('2026-12-02 03:00:00');
        $school->ordinary(self::MONTHS)->send(self::MONTHS);
        $this->assertCount(0, $school->open());

        return $school;
    }

    private function answerAll(SchoolBooks $school): void
    {
        $school->open()->each(fn (Finding $question) => $question->resolve(Finding::EXPLAINED, $this->bursar, 'A parent paid late.'));
    }

    /** @return list<array{0: string, 1: string, 2: string}> */
    private function asked(SchoolBooks $school): array
    {
        return $school->open()->map(fn (Finding $q) => [$q->period, $q->rule, $q->severity])->all();
    }
}
