<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Finding;
use App\Models\PeriodReport;
use App\Models\User;
use App\Services\CarriedTotalsCheck;
use EdutrustPay\Contract\Fingerprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Concerns\BuildsSchools;
use Tests\Concerns\SchoolBooks;
use Tests\TestCase;

/**
 * As the console is installed, a late payment is not put together into one
 * question: every closed month that is not what it was when it was closed, or
 * last answered for, has a question of its own. Nothing is worked out, so
 * nothing can be left out.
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
        $this->startSchoolsConsole();
        $this->body = $this->makeBody('Archdiocese of Bamenda', null, ['sector' => 'schools']);
        $this->bursar = $this->person('Fr Bursar', 'bursary_head', $this->body);
    }

    public function test_asking_once_is_off_unless_it_is_switched_on(): void
    {
        $this->assertFalse(config('findings.rules.carried_totals.enabled'));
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
            app(CarriedTotalsCheck::class)->all();
            $this->assertCount(5, $this->asked($school), $what);
            $this->assertSame(0, $school->questions()->where('rule', 'carried_totals')->count(), $what);
        }
    }

    public function test_what_asking_once_can_still_leave_out_is_asked_about(): void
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
        $first = (int) (getenv('HISTORY') ?: 1);
        $changes = 0;

        foreach (range($first, $first + (int) (getenv('HISTORIES') ?: 12) - 1) as $seed) {
            $chance = new Randomizer(new Mt19937($seed));
            $one = fn (array $of) => $of[$chance->getInt(0, count($of) - 1)];
            $school = new SchoolBooks($this->makeSchool($this->body, 'School '.$seed), (bool) $chance->getInt(0, 1), (bool) $chance->getInt(0, 1));
            $school->ordinary(self::MONTHS);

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

                // Not all of them get through every night, and in any order.
                $months = $chance->shuffleArray(self::MONTHS);
                $school->send($night === 5 ? $months : array_slice($months, 0, $chance->getInt(2, 6)));
                $changes += $this->assertEachChangeIsAsked($school, "History $seed, night $night");

                foreach ($school->open()->all() as $question) {
                    if ($chance->getInt(0, 2) === 0) {
                        $question->refresh()->resolve(Finding::EXPLAINED, $this->bursar, 'Explained.');
                    }
                }
            }
        }

        $this->assertGreaterThan(50, $changes);
    }

    /** @return int  how many months were not as they had been closed, or last answered for */
    private function assertEachChangeIsAsked(SchoolBooks $school, string $when): int
    {
        $questions = $school->questions()->keyBy('period');
        $this->assertSame(0, $questions->where('rule', '!=', 'final_restated')->count());
        $changed = 0;

        foreach (PeriodReport::withoutBodyScope()->where('institution_id', $school->school->id)->orderBy('sequence')->get()->groupBy('period') as $month => $versions) {
            $question = $questions->get($month);
            $answered = $question?->isOpen() ? (collect($question->earlier_answers)->last()['figures'] ?? null) : $question?->figures;
            $from = $versions->firstWhere('sequence', $answered['new_sequence'] ?? $versions->first()->sequence);

            if (Fingerprint::ofJson($from->payload) !== Fingerprint::ofJson($versions->last()->payload)) {
                $this->assertSame([true, 'critical'], [$question?->isOpen(), $question?->severity], "$when: $month changed since version $from->sequence and nobody is asked.");
                $changed++;
            }
        }

        return $changed;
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
