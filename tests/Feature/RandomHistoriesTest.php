<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Finding;
use App\Models\User;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Fingerprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Concerns\BuildsSchools;
use Tests\Concerns\SchoolBooks;
use Tests\TestCase;

/**
 * Schools that change what they like in months they had closed, by chance, while
 * a bursar answers some of the questions; and beside each an oracle that knows
 * which months were really touched. What it knows and the console does not ask is
 * a hidden change.
 *
 * With a fixed seed, so a failure comes back, and short ones, so that the suite
 * stays quick. Longer ones, more of them, or one alone:
 *
 *   LONG=1 HISTORIES=200 php artisan test --filter=RandomHistories
 *   LONG=1 HISTORY=37 HISTORIES=1 php artisan test --filter=RandomHistories
 */
class RandomHistoriesTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    private const MONTHS = ['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'];

    /** How many nights after the first one, in a long history and in a short one. */
    private const NIGHTS = [true => 6, false => 4];

    private Body $body;

    private User $bursar;

    private SchoolBooks $school;

    private Randomizer $chance;

    private bool $long;

    /** @var list<string>  what happened, to be read when something is hidden */
    private array $log;

    /** @var array<string, object{own: string, fees: int, inCash: int, print: string}>  month => what its last report that arrived was made from */
    private array $arrived;

    /** @var array<string, object>  the same, as it was when last answered, or closed for the first time */
    private array $settled;

    /** @var array<string, list<object>>  month => how it stood since then where no report could tell it from that */
    private array $alike;

    /** @var array<string, bool>  month => its own books were other than settled in a report since */
    private array $touched;

    /** @var array<string, string>  month => the money in its daybook that arrived, for a school without a ledger */
    private array $money;

    /** @var array<string, string> */
    private array $settledMoney;

    /** @var array<string, array<string, bool>>  month => the reports that stood when nothing of its own was open */
    private array $covered;

    protected function setUp(): void
    {
        parent::setUp();
        config(['findings.rules.carried_totals.enabled' => true]);
        $this->startSchoolsConsole();
        $this->body = $this->makeBody('Archdiocese of Bamenda', null, ['sector' => 'schools']);
        $this->bursar = $this->person('Fr Bursar', 'bursary_head', $this->body);
        $this->long = (bool) getenv('LONG');
    }

    public function test_no_history_hides_a_change_of_a_closed_month(): void
    {
        $first = (int) (getenv('HISTORY') ?: 1);
        $last = $first + (int) (getenv('HISTORIES') ?: 10) - 1;
        $hidden = [];

        foreach (range($first, $last) as $seed) {
            if ($found = $this->history($seed)) {
                $hidden[] = "History $seed\n  ".implode("\n  ", [...$this->log, ...$found]);
            }
        }

        $this->assertSame([], $hidden, count($hidden).' of '.($last - $first + 1)." histories:\n".implode("\n\n", array_slice($hidden, 0, 5)));
    }

    /** @return list<string>  what stayed hidden in it, at the first night that hides something */
    private function history(int $seed): array
    {
        $this->chance = new Randomizer(new Mt19937($seed));
        $this->log = $this->arrived = $this->settled = $this->alike = $this->touched = $this->money = $this->settledMoney = $this->covered = [];

        $ledger = $this->sometimes(2);
        $daybook = $this->pick(['none', 'first', 'later']);
        $this->school = new SchoolBooks($this->makeSchool($this->body, 'School '.$seed), $ledger, $daybook === 'first');
        $this->log[] = ($ledger ? 'A ledger' : 'No ledger').', daybook: '.$daybook;
        $all = array_slice(self::MONTHS, 0, $this->long ? 6 : 4);
        $this->school->ordinary($all);
        $this->school->bank['2026-03'] = [900000, 950000];

        // Now and then one month never comes, and the last ones come later than the others.
        $months = $this->sometimes(6) ? array_values(array_diff($all, ['2026-03'])) : $all;
        $here = $this->sometimes(5) ? array_slice($months, 0, -2) : $months;
        $waiting = [];

        foreach (range(0, self::NIGHTS[$this->long]) as $night) {
            $this->travelTo(sprintf('2026-12-%02d 03:00:00', 2 + $night * 2));

            // What was made another night and did not get through comes first, as it was made.
            foreach ($waiting as [$report, $made]) {
                $this->arrives($report, $made);
            }

            if ($night > 0) {
                foreach (range(1, $this->chance->getInt(1, 2)) as $one) {
                    $this->log[] = "Night $night: ".$this->somethingHappens($months);
                }
            }

            if ($night === intdiv(self::NIGHTS[$this->long], 2)) {
                $here = $months;
            }

            if ($night === 2 && $daybook === 'later') {
                $this->school->daybook = true;
            }

            [$waiting, $complete] = $this->sends($here, $night);
            $hidden = $complete ? $this->hidden() : [];

            if ($hidden) {
                return $hidden;
            }

            $this->travelTo(sprintf('2026-12-%02d 10:00:00', 2 + $night * 2));
            $this->answersSome($night);
        }

        return [];
    }

    private function somethingHappens(array $months): string
    {
        $school = $this->school;
        $month = $this->pick($months);
        $amount = $this->pick([60000, 60000, 40000, 150000]);
        $way = $this->pick(['cash', 'bank']);
        $receipt = $this->pick($school->receipts);

        switch ($this->chance->getInt(0, 9)) {
            case 0: case 1:
                $booked = $this->sometimes(2) ? null : '2026-12-01';
                $school->pay("$month-20", $amount, $way, $booked);

                return "$amount received by $way, dated $month".($booked && $school->ledger ? ', not in the books of that month' : '');
            case 2:
                [$receipt->amount, $was] = [$this->pick([0, 10000]), $receipt->amount];

                return "the receipt of $was of $receipt->date is $receipt->amount now";
            case 3:
                $receipt->how = $receipt->how === 'cash' ? 'bank' : 'cash';

                return "the $receipt->amount of $receipt->date counts as paid by $receipt->how now";
            case 4:
                [$receipt->date, $was] = ["$month-21", $receipt->date];

                return "the receipt of $receipt->amount of $was is dated $month now";
            case 5: case 6:
                $school->spend("$month-26", $amount * 3);

                return ($amount * 3)." more spent in $month";
            case 7:
                $school->bank[$month] = [900000, $this->pick([700000, 800000, 950000])];

                return "the bank balance in the books of $month is {$school->bank[$month][1]}";
            case 8:
                // Bought with money that came in on another day: the totals stay.
                $expense = $this->pick($school->ledger ? $school->entries : $school->spent);
                $expense->amount += $expense->amount < 0 ? -20000 : 20000;

                return "20000 more in an entry of $expense->date";
            default:
                return 'nothing';
        }
    }

    /**
     * Builds what must go, and sends it in any order. Sometimes the line drops:
     * then the rest waits as it was made, or is made anew the next night.
     *
     * @return array{0: list<array>, 1: bool}  what waits, and whether everything is here
     */
    private function sends(array $months, int $night): array
    {
        $school = $this->school;
        $all = $this->sometimes(8);
        $made = [];

        foreach ($months as $month) {
            $report = $school->report($month);

            $now = $this->snapshot($month, $report);

            if ($all || ! isset($school->filed[$month]) || Fingerprint::needsRefiling(Canonical::encode($school->filed[$month]), $report)) {
                $made[] = [$report, $now];
            } elseif ($this->arrived[$month]->print === $now->print && isset($this->covered[$month][$now->print])) {
                // A payment moved from this month to an earlier one leaves its total as it was: it is not
                // sent again, and the console is told of the earlier month alone. No later report says it either.
                $this->arrived[$month] = $this->alike[$month][] = $now;
            }
        }

        $made = $this->sometimes(2) ? $this->chance->shuffleArray($made) : $made;
        $drops = $night > 0 && $night < self::NIGHTS[$this->long] && count($made) > 1 && $this->sometimes(4);
        $through = $drops ? $this->chance->getInt(1, count($made) - 1) : count($made);

        foreach (array_slice($made, 0, $through) as [$report, $snapshot]) {
            $this->arrives($report, $snapshot);
        }

        $this->log[] = "Night $night: sent ".(implode(', ', array_map(fn ($one) => substr($one[0]['period'], 5), array_slice($made, 0, $through))) ?: 'nothing').($drops ? ', then the line dropped' : '');

        if ($drops) {
            return [$this->sometimes(2) ? array_slice($made, $through) : [], false];
        }

        foreach ($school->daybook ? $months : [] as $month) {
            $school->sendDaybook($month);
            $this->money[$month] = $this->moneyOf($month);
            $this->settledMoney[$month] ??= $this->money[$month];
        }

        return [[], true];
    }

    private function arrives(array $report, object $made): void
    {
        $this->school->deliver($report);
        $month = $report['period'];
        $this->arrived[$month] = $made;
        $this->settled[$month] ??= $made;
        $this->covered[$month] ??= [$made->print => true];
        $this->touched[$month] = ($this->touched[$month] ?? false) || (! in_array($made->own, array_column($this->bases($month), 'own'), true) && ! isset($this->covered[$month][$made->print]));
    }

    private function answersSome(int $night): void
    {
        foreach ($this->school->open()->all() as $question) {
            if (! $this->sometimes(3)) {
                continue;
            }

            $question->refresh()->resolve(Finding::EXPLAINED, $this->bursar, 'Explained.');
            $this->log[] = "Night $night: answered $question->rule of $question->period";

            if ($question->rule === 'final_restated') {
                $this->settle($question->period);
                $this->covered[$question->period] = [$this->arrived[$question->period]->print => true];
            }

            // What came through a month from an older one can be answered with this. Its own changes cannot.
            foreach (array_keys($this->arrived) as $month) {
                if (! $this->touched[$month] && ($this->money[$month] ?? '') === ($this->settledMoney[$month] ?? '')) {
                    $this->covered[$month][$this->arrived[$month]->print] = true;
                    $question->rule === 'carried_totals' && $this->settle($month);
                }
            }
        }
    }

    /** @return list<object>  what a month as it stands may be told from */
    private function bases(string $month): array
    {
        return [$this->settled[$month], ...($this->alike[$month] ?? [])];
    }

    private function settle(string $month): void
    {
        $this->settled[$month] = $this->arrived[$month];
        $this->alike[$month] = [];
        $this->touched[$month] = false;

        if (isset($this->money[$month])) {
            $this->settledMoney[$month] = $this->money[$month];
        }
    }

    /** @return list<string>  months touched since they were last answered for, that nobody is asked about */
    private function hidden(): array
    {
        $open = $this->school->open();
        $hidden = [];

        foreach ($this->arrived as $month => $now) {
            // Told from any of the ways it stood that is enough.
            $was = collect($this->bases($month))->first(fn ($base) => $base->own === $now->own && $base->fees === $now->fees && $base->inCash === $now->inCash) ?? $this->settled[$month];
            $refiled = $open->first(fn (Finding $q) => $q->rule === 'final_restated' && $q->period === $month);

            // Its report is one that stood when nothing of its own was open, so it tells nobody
            // anything new: a payment moved from one month to another leaves the total of the later one.
            $told = isset($this->covered[$month][$now->print]);
            $own = ! $told && ($now->own !== $was->own || ($this->money[$month] ?? '') !== ($this->settledMoney[$month] ?? ''));

            if ($own ? ! in_array($refiled?->severity, ['critical', 'high'], true) : ($this->touched[$month] && ! $refiled)) {
                $hidden[] = "HIDDEN: the books of $month".($own ? '' : ', changed and changed back');
            }

            // Fees that are in no entry of its ledger: told in the question about carried totals, by the month they are of.
            $carried = $open->first(fn (Finding $q) => $q->rule === 'carried_totals');
            $at = fn (string $what) => $carried && (($carried->figures['period'] ?? null) === $month || isset($carried->figures[$what][$month]));

            if (! $told && ! $refiled && $now->fees !== $was->fees && ! $at('further_changes')) {
                $hidden[] = 'HIDDEN: '.($now->fees - $was->fees)." in fees of $month";
            }

            if (! $told && ! $refiled && $now->fees === $was->fees && abs($now->inCash - $was->inCash) > 60000 && ! $at('further_paid_in_cash')) {
                $hidden[] = 'HIDDEN: '.($now->inCash - $was->inCash)." in fees of $month turned from or into cash";
            }
        }

        return $hidden === [] ? [] : [...$hidden, ...$this->school->questions()->map(fn (Finding $q) => "$q->period $q->rule $q->status $q->severity ".($q->isOpen() ? $q->explanation : $q->resolution_note))->all()];
    }

    /** What the oracle knows of a month at the moment its report is made. */
    private function snapshot(string $month, array $report): object
    {
        $school = $this->school;
        $receipts = array_filter($school->receipts, fn ($r) => substr($r->date, 0, 7) === $month);
        $fees = array_sum(array_column($receipts, 'amount'));
        $inCash = array_sum(array_map(fn ($r) => $r->how === 'cash' ? $r->amount : 0, $receipts));
        $entries = array_values(array_filter($school->entries, fn ($e) => substr($e->date, 0, 7) === $month));

        return (object) [
            'own' => json_encode([$school->bank[$month] ?? null, $school->ledger ? $entries : [$fees, $inCash]]),
            'fees' => $fees, 'inCash' => $inCash,
            'print' => Fingerprint::ofJson(Canonical::encode($report)),
        ];
    }

    private function moneyOf(string $month): string
    {
        return $this->school->ledger ? '' : json_encode(array_map(fn (array $line) => [$line['date'], $line['heading'], $line['direction'], $line['method'], $line['amount']], $this->school->daybookOf($month)['lines']));
    }

    private function sometimes(int $oneIn): bool
    {
        return $this->chance->getInt(1, $oneIn) === 1;
    }

    private function pick(array $among): mixed
    {
        return $among[$this->chance->getInt(0, count($among) - 1)];
    }
}
