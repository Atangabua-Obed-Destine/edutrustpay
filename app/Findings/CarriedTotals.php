<?php

namespace App\Findings;

use App\Models\PeriodReport;
use Illuminate\Support\Collection;

/**
 * The totals of a month that count everything from the beginning, or how far
 * they moved: the fees collected, how much of them came in cash, and the cash
 * the month ends with. In cents.
 *
 * What a month itself received is its total less that of the month before. That
 * is what tells a change of the month from one that only runs through it, for a
 * school with and without a ledger alike.
 */
final class CarriedTotals
{
    /** Every month is built in one run, in whatever order. Two made this close together say how things stood at one moment. */
    private const ONE_RUN = 3600;

    private function __construct(
        public readonly int $fees,
        public readonly int $cash,
        /** Worked out from the share, which is sent with four decimals: right to within $unsure. */
        public readonly int $inCash,
        private readonly int $unsure,
    ) {}

    public static function of(PeriodReport $version): self
    {
        $fees = (int) round((float) $version->collected * 100);

        return new self(
            $fees,
            (int) round((float) $version->cash_closing * 100),
            (int) round($fees * (float) $version->cash_share),
            (int) ceil(abs($fees) * 0.00005) + 1,
        );
    }

    public static function between(PeriodReport $before, PeriodReport $after): self
    {
        return self::of($after)->less(self::of($before));
    }

    public function less(self $other): self
    {
        return new self($this->fees - $other->fees, $this->cash - $other->cash, $this->inCash - $other->inCash, $this->unsure + $other->unsure);
    }

    /**
     * Did nothing move, as far as the figures can tell?
     *
     * @param  int  $allow  cents counted as paid in cash that are no news: see waysNotKnown()
     */
    public function isNothing(int $allow = 0): bool
    {
        return $this->fees === 0 && $this->cash === 0 && $this->paidOtherwise($allow) === 0;
    }

    /**
     * How much more, or less, counts as paid in cash than the fees that came or
     * went can explain: the way a payment was made was changed as well. Nothing
     * when they can explain it.
     */
    public function paidOtherwise(int $allow = 0): int
    {
        $over = $this->inCash - max(0, $this->fees);
        $under = min(0, $this->fees) - $this->inCash;

        return match (true) {
            $over > $this->unsure + $allow => $over,
            $under > $this->unsure + $allow => -$under,
            default => 0,
        };
    }

    /** An amount worked out from the share is right to about three figures: 3 000 003 is told as about 3 000 000. */
    public static function about(int $cents): int
    {
        return $cents === 0 ? 0 : (int) round($cents, 2 - (int) floor(log10(abs($cents))));
    }

    /**
     * Where a school does not know how every payment was made, the share is that
     * of the others, and one late payment moves the cash worked out from it by a
     * little more or less in each month. With up to a fifth of the ways not
     * known, by a quarter of the payment at most.
     */
    public function waysNotKnown(): int
    {
        return (int) ceil(abs($this->fees) / 4);
    }

    /**
     * What the month itself received, and the cash it added, while this version
     * stood. Null when the figures cannot tell: the month before was never sent,
     * or changed at a time that does not say which of its versions belongs here.
     *
     * @param  Collection<int, PeriodReport>  $versions  of this month, the first first
     * @param  Collection<int, PeriodReport>  $earlier  of the month before
     */
    public static function ofItsOwn(PeriodReport $version, Collection $versions, Collection $earlier): ?self
    {
        $own = null;

        foreach (self::standingWith($version, $versions, $earlier) as $before) {
            if (($version->collected === null) !== ($before->collected === null) || ($version->cash_closing === null) !== ($before->cash_closing === null)) {
                return null;
            }

            $its = self::of($version)->less(self::of($before));

            if ($own !== null && ! $its->less($own)->isNothing()) {
                return null;
            }

            $own = $its;
        }

        return $own;
    }

    /**
     * The versions of an earlier month that this one can be set against: the one
     * made in the same run; without one, the last made before it, and those made
     * after it for as long as this month was not sent again.
     *
     * @return list<PeriodReport>
     */
    public static function standingWith(PeriodReport $version, Collection $versions, Collection $earlier): array
    {
        $at = fn (PeriodReport $v) => $v->generated_at->getTimestamp();

        if ($sameRun = $earlier->filter(fn (PeriodReport $v) => abs($at($v) - $at($version)) <= self::ONE_RUN)->last()) {
            return [$sameRun];
        }

        $before = $earlier->filter(fn (PeriodReport $v) => $at($v) < $at($version))->last();
        $next = $versions->first(fn (PeriodReport $v) => $v->sequence > $version->sequence);
        $after = $earlier->filter(fn (PeriodReport $v) => $at($v) > $at($version) && (! $next || $at($v) + self::ONE_RUN < $at($next)));

        return array_values(array_filter([$before, ...$after]));
    }
}
