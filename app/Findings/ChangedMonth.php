<?php

namespace App\Findings;

use App\Models\Finding;
use App\Models\PeriodReport;
use Carbon\Carbon;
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

    /** Did a month that had been declared closed change between these two? */
    public static function wasClosed(PeriodReport $since, PeriodReport $report): bool
    {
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

        return $told !== null && ($told->is($report) || (self::wasClosed($since, $report)
            ? self::same($told, $report)
            : $told->ledger_hash === $report->ledger_hash));
    }

    /**
     * The version the last answer was about, if there is one.
     *
     * @param  Collection<int, PeriodReport>  $versions
     */
    private static function answered(Finding $question, Collection $versions): ?int
    {
        $figures = $question->isOpen() ? (collect($question->earlier_answers)->last()['figures'] ?? null) : $question->figures;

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
