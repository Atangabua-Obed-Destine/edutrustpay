<?php

namespace App\Findings;

use App\Models\DaybookFiling;
use App\Models\DaybookLine;
use App\Models\Finding;
use App\Models\PeriodReport;
use Carbon\Carbon;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Fingerprint;
use Illuminate\Support\Collection;

/**
 * Which version of a month a question about its change starts from.
 *
 * A closed month sent again twice in a week used to tell the last step only: a
 * result that fell by 5 million and then by another thousand was asked about as
 * "a change of 1 000". And an answer was compared with a surplus the school may
 * not send at all. So the change is always told from the version last known to
 * be in order to the version that stands:
 *
 *   answered before      the version that answer was about
 *   not answered yet     the first version sent as closed; for a month never
 *                        closed, the last one before changes to it count as late
 */
final class ChangedMonth
{
    /** The version the change is told from, or null when there is none before this one. */
    public static function since(?Finding $question, PeriodReport $report): ?PeriodReport
    {
        // Without the payloads: a month still running may have been sent every night.
        $versions = PeriodReport::withoutBodyScope()
            ->where('institution_id', $report->institution_id)
            ->where('period', $report->period)
            ->where('sequence', '<=', $report->sequence)
            ->orderBy('sequence')
            ->get(['id', 'sequence', 'status', 'generated_at', 'received_at']);

        $start = ($question ? self::answered($question, $versions) : null) ?? self::first($question, $versions, $report);

        return $start === null ? null : PeriodReport::withoutBodyScope()->find($versions->firstWhere('sequence', $start)?->id);
    }

    /**
     * Is the month itself the same in both? Judged from the two reports with the
     * console's own copy of Fingerprint, for schools with and without a ledger alike.
     */
    public static function same(PeriodReport $before, PeriodReport $after): bool
    {
        return $before->is($after)
            || ($before->payload !== '{}' && Fingerprint::ofJson($before->payload) === Fingerprint::ofJson($after->payload));
    }

    /**
     * Do the two differ only in totals that are carried through the month?
     *
     * What was collected, the share of it in cash and the cash a month opens and
     * ends with count everything from the beginning. One payment recorded today
     * with a date in January changes them in January and in every month since,
     * with nothing in those months touched. The books of the month itself must be
     * known to be the same, in every version between the two:
     *
     *   with a ledger      its entries, by their hash
     *   without one        what was received in the month: its total less that of
     *                      the month before
     *   where one is sent  the money in its daybook, day by day
     */
    public static function onlyCarried(PeriodReport $before, PeriodReport $after): bool
    {
        if ($before->payload === '{}' || self::same($before, $after) || ($before->ledger_hash === null) !== ($after->ledger_hash === null)) {
            return false;
        }

        $after = self::firstLike($before, $after);
        $itself = self::withoutCarried($before);

        foreach (self::between($before, $after) as $version) {
            if (self::withoutCarried($version) !== $itself) {
                return false;
            }
        }

        return ($before->ledger_hash !== null || self::receivedTheSame($before, $after)) && ! self::daybookChanged($before, $after);
    }

    /**
     * The version that brought the figures that stand now. The same figures are
     * often sent again, for a changed list of fees or after an update, and the
     * month did not change on that day.
     */
    public static function firstLike(PeriodReport $since, PeriodReport $report): PeriodReport
    {
        $closed = self::wasClosed($since, $report);
        $first = null;

        foreach (self::between($since, $report) as $version) {
            $first = ($closed ? self::same($version, $report) : $version->ledger_hash === $report->ledger_hash) ? ($first ?? $version) : null;
        }

        return $first ?? $report;
    }

    /** Is other money in the daybook of the month now than when the earlier version was sent? False when that is not known. */
    public static function daybookChanged(PeriodReport $before, PeriodReport $after): bool
    {
        $filings = DaybookFiling::withoutBodyScope()
            ->where('institution_id', $after->institution_id)
            ->where('period', $after->period)
            // It is made after the report, the same night. One made later belongs to no change of the report.
            ->where('generated_at', '<=', $after->generated_at->copy()->addDay())
            ->orderBy('sequence')
            ->get(['id', 'sequence', 'generated_at']);

        $next = self::between($before, $after)->first(fn (PeriodReport $version) => ! self::same($before, $version)) ?? $after;
        $until = $before->generated_at->copy()->addDay()->min($next->generated_at);
        $held = $filings->filter(fn (DaybookFiling $filing) => $filing->generated_at->lessThan($until))->last();

        if ($held === null) {
            return false;
        }

        $money = fn (DaybookFiling $filing) => DaybookLine::withoutBodyScope()->where('daybook_filing_id', $filing->id)->toBase()
            ->selectRaw('line_date, direction, SUM(amount) AS amount')->groupBy('line_date', 'direction')->orderBy('line_date')->orderBy('direction')->get()
            ->map(fn ($day) => $day->line_date.$day->direction.number_format((float) $day->amount, 2, '.', ''))->all();

        return $filings->where('sequence', '>', $held->sequence)->contains(fn (DaybookFiling $filing) => $money($filing) !== $money($held));
    }

    private static function withoutCarried(PeriodReport $report): string
    {
        $payload = Canonical::decode($report->payload);

        unset(
            $payload['operational']['collected'], $payload['operational']['cash_share'],
            $payload['financial']['cash']['opening'], $payload['financial']['cash']['closing'],
            $payload['financial']['bank_recon']['ledger_closing'], $payload['financial']['bank_recon']['divergence'],
        );

        return Fingerprint::of($payload);
    }

    /** Was as much received in the month itself: its total less that of the month before, as the two stood each time? */
    private static function receivedTheSame(PeriodReport $before, PeriodReport $after): bool
    {
        if ($before->collected === null || $after->collected === null) {
            return false;
        }

        if ((float) $before->collected === (float) $after->collected) {
            return true;
        }

        $earlier = PeriodReport::withoutBodyScope()
            ->where('institution_id', $after->institution_id)
            ->where('period', Carbon::createFromFormat('!Y-m', $after->period)->subMonthNoOverflow()->format('Y-m'))
            ->orderBy('sequence')
            ->get(['id', 'sequence', 'generated_at', 'collected']);
        $was = (self::standing($earlier, $before->generated_at) ?? $earlier->first())?->collected;
        $is = $earlier->last()?->collected;

        return $was !== null && $is !== null
            && round((float) $before->collected - (float) $was, 2) === round((float) $after->collected - (float) $is, 2);
    }

    /**
     * The version that stood at a moment: the last one made, or received, by then.
     *
     * @param  Collection<int, PeriodReport>  $versions
     */
    public static function standing(Collection $versions, \DateTimeInterface $at): ?PeriodReport
    {
        return $versions->filter(fn (PeriodReport $v) => $v->generated_at->lessThanOrEqualTo($at) || $v->received_at?->lessThanOrEqualTo($at))->last();
    }

    /** Did a month that had been declared closed change between these two? */
    public static function wasClosed(PeriodReport $since, PeriodReport $report): bool
    {
        // Also when the changed figures were sent more than once since.
        if ($since->status === 'final') {
            return true;
        }

        $closed = PeriodReport::withoutBodyScope()
            ->where('institution_id', $report->institution_id)
            ->where('period', $report->period)
            ->where('sequence', '<', $report->sequence)
            ->where('status', 'final')
            ->orderByDesc('sequence')
            ->first();

        // Closed after the first change, and as it was closed ever since: only the first change is news.
        return $closed !== null && ($closed->sequence <= $since->sequence || ! self::same($closed, $report));
    }

    /** Were the two written by different versions of the school's system? */
    public static function wasUpdated(PeriodReport $since, PeriodReport $report): bool
    {
        return (string) $since->contract_version !== (string) $report->contract_version;
    }

    /**
     * Between these two, did the month also change from one version to the next
     * with no update of the school's system between them? An update explains the
     * step it falls on and no other: without this, an update that came after a
     * closed month was changed would make that change look harmless.
     */
    public static function alsoChangedWithoutUpdate(PeriodReport $since, PeriodReport $report): bool
    {
        $closed = self::wasClosed($since, $report);
        $before = null;

        foreach (self::between($since, $report) as $version) {
            if ($before && ! self::wasUpdated($before, $version)
                && ! ($closed ? self::same($before, $version) : $before->ledger_hash === $version->ledger_hash)) {
                return true;
            }

            $before = $version;
        }

        return false;
    }

    /** Did any version between these two, the later one with them, say anything else than the first? */
    public static function everChanged(PeriodReport $since, PeriodReport $report): bool
    {
        foreach (self::between($since, $report) as $version) {
            if (! self::same($since, $version)) {
                return true;
            }
        }

        return false;
    }

    /** @return \Illuminate\Support\LazyCollection<int, PeriodReport>  one at a time: each carries its whole report */
    private static function between(PeriodReport $since, PeriodReport $report): \Illuminate\Support\LazyCollection
    {
        return PeriodReport::withoutBodyScope()
            ->where('institution_id', $report->institution_id)
            ->where('period', $report->period)
            ->whereBetween('sequence', [$since->sequence, $report->sequence])
            ->orderBy('sequence')
            ->cursor();
    }

    /** Does the open question say this already? The same figures sent once more are not news. */
    public static function isTold(?Finding $question, PeriodReport $since, PeriodReport $report): bool
    {
        if (! $question?->isOpen() || (int) ($question->figures['previous_sequence'] ?? 0) !== (int) $since->sequence) {
            return false;
        }

        $told = PeriodReport::withoutBodyScope()
            ->where('institution_id', $report->institution_id)
            ->where('period', $report->period)
            ->where('sequence', $question->figures['new_sequence'] ?? 0)
            ->first();

        // Asked before the console told of updates: the same figures, and not the same question.
        if ($told !== null && self::wasUpdated($since, $told) && ! isset($question->figures['new_format'])) {
            return false;
        }

        return $told !== null && ($told->is($report) || (self::wasClosed($since, $report)
            ? self::same($told, $report)
            : $told->ledger_hash === $report->ledger_hash));
    }

    /** Is the question about the same two sets of figures as the draft, whatever words it uses? */
    public static function tellsTheSame(Finding $question, FindingDraft $draft): bool
    {
        $told = (array) $question->figures;

        if ((int) ($told['previous_sequence'] ?? 0) !== (int) $draft->figures['previous_sequence']) {
            return false;
        }

        $versions = PeriodReport::withoutBodyScope()
            ->where('institution_id', $question->institution_id)
            ->where('period', $question->period)
            ->whereIn('sequence', [$told['new_sequence'] ?? 0, $draft->figures['new_sequence']])
            ->get()->keyBy('sequence');
        $was = $versions->get($told['new_sequence'] ?? 0);
        $is = $versions->get($draft->figures['new_sequence']);

        return $was !== null && $is !== null && self::same($was, $is);
    }

    /**
     * The version the last answer was about, if there is one.
     *
     * @param  Collection<int, PeriodReport>  $versions
     */
    private static function answered(Finding $question, Collection $versions): ?int
    {
        // Closed by the console because the change is asked about under another month: nobody answered it.
        $figures = $question->isOpen() || isset($question->figures['asked_under'])
            ? (collect($question->earlier_answers)->last()['figures'] ?? null)
            : $question->figures;

        if ($figures === null) {
            return null;
        }

        return $figures['new_sequence']
            // An answer from before versions were noted: the one that stood when it was given.
            ?? $versions->filter(fn (PeriodReport $v) => $question->resolved_at && $v->received_at?->lessThanOrEqualTo($question->resolved_at))->last()?->sequence;
    }

    /** @param  Collection<int, PeriodReport>  $versions */
    private static function first(?Finding $question, Collection $versions, PeriodReport $report): ?int
    {
        $first = $versions->where('sequence', '<', $report->sequence)->firstWhere('status', 'final');

        if ($first === null) {
            $ended = Carbon::createFromFormat('!Y-m', $report->period)->endOfMonth();
            $late = $ended->copy()->addDays((int) config('findings.rules.final_restated.late_after_days', 30));
            // One sent while the month still ran says nothing: the rest of it had not happened yet.
            $whole = $versions->filter(fn (PeriodReport $v) => $v->generated_at->greaterThan($ended));
            $first = $whole->filter(fn (PeriodReport $v) => $v->generated_at->lessThan($late))->last() ?? $whole->first();
        }

        // Asked about before the month was closed: that change is part of it.
        $asked = $question?->figures['previous_sequence'] ?? null;

        return $first !== null && $asked !== null ? min($first->sequence, $asked) : ($first?->sequence ?? $asked);
    }
}
