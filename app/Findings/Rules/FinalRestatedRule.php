<?php

namespace App\Findings\Rules;

use App\Findings\ChangedMonth;
use App\Findings\FindingDraft;
use App\Findings\Rule;
use App\Findings\RuleContext;
use App\Models\PeriodReport;
use Carbon\Carbon;
use EdutrustPay\Contract\Money;

/**
 * A period that was already closed has been refiled.
 *
 * This is fraud model B seen from the outside: the bursar does not edit the
 * report, they edit the BOOKS, and a truthful report is then generated from
 * cooked books. Automatic reporting cannot catch that — the report is honest
 * about a ledger that is not. What catches it is noticing that a month which was
 * declared final subsequently changed.
 *
 * Critical severity, because unlike almost every other control here it cannot be
 * explained away by connectivity, a mid-build system, or a bursar being behind.
 * Someone reopened a closed month and the figures moved.
 *
 * Restating a PROVISIONAL month is not this. A month reported while still open
 * and refiled when it closes is ordinary bookkeeping, and treating it as an
 * incident would bury the real signal.
 */
class FinalRestatedRule implements Rule
{
    public function code(): string
    {
        return 'final_restated';
    }

    public function stage(): string
    {
        return self::STAGE_REPORT;
    }

    public function evaluate(RuleContext $context): ?FindingDraft
    {
        $report = $context->report;
        // Not simply the version before: see ChangedMonth.
        $previous = $context->since;

        if (! $report || ! $previous || $previous->is($report)) {
            return null;
        }

        if (! ChangedMonth::wasClosed($previous, $report)) {
            return $this->lateChange($context, $previous);
        }

        // Refiled with only snapshots, what was billed or the contract version
        // different: the month itself did not change, so there is nothing to
        // explain. Judged here from the two reports, with the console's own copy
        // of Fingerprint. A school's copy only decides whether it sends the month
        // again; an older copy sends one for every discount or fine, and that
        // must not read as an accusation.
        if (ChangedMonth::same($previous, $report)) {
            return $this->asItWas($context, $previous, __('A closed month was refiled'));
        }

        $movement = $this->movement($previous, $report);

        return new FindingDraft(
            rule: $this->code(),
            severity: 'critical',
            title: __('A closed month was refiled'),
            explanation: $this->paragraph([
                $this->isAfterAnAnswer($context)
                    ? __(':name had closed :period. After the last answer, which was about version :old, it sent the month again on :again, as version :new, and the two are not the same.', $this->words($context, $previous))
                    : __(':name closed :period and sent it on :originally. It sent the month again on :again, as version :new, and the two are not the same.', $this->words($context, $previous)),
                $movement['sentence'],
                $report->status === 'final' ? '' : __('The month is open again in its system.'),
                $this->wholeChange($previous, $report),
                __('Both versions are kept and can be compared. A closed month should not change, so ask who changed it and why.'),
            ]),
            figures: $this->figures($previous, $report, $movement) + ['days_between' => $this->days($previous, $report)],
            period: $report->period,
        );
    }

    /**
     * A month still marked provisional whose LEDGER changed well after it ended.
     *
     * Status alone cannot carry this control. A school that never closes its
     * accounting periods (PAX HIGHER INSTITUTE has closed 0 of 27) reports every
     * month as provisional forever, so the final-month check above never fires
     * and old months can be edited unnoticed. Measured on the ledger hash, so a
     * receivable changing because a student paid does not count.
     */
    private function lateChange(RuleContext $context, PeriodReport $previous): ?FindingDraft
    {
        $report = $context->report;
        $days = (int) config('findings.rules.final_restated.late_after_days', 30);
        $monthEnd = Carbon::createFromFormat('!Y-m', $report->period)->endOfMonth();

        /*
         * The earlier version was filed before the month had finished, so of
         * course the finished month differs from it: the rest of the month had not
         * happened yet. Saying the books were changed afterwards would be false.
         */
        if ($previous->generated_at->lessThanOrEqualTo($monthEnd)) {
            return null;
        }

        $ledgerMoved = $previous->ledger_hash && $report->ledger_hash
            && $previous->ledger_hash !== $report->ledger_hash;

        if (! $ledgerMoved && $previous->ledger_hash && $previous->ledger_hash === $report->ledger_hash) {
            return $this->asItWas($context, $previous, __('An old month was changed'));
        }

        if (! $ledgerMoved || $report->generated_at->lessThan($monthEnd->copy()->addDays($days))) {
            return null;
        }

        /*
         * Same totals with a different hash means entries were re-created or
         * renumbered without the month's figures moving. Worth asking about, but
         * not the same thing as money changing in an old month.
         */
        $movement = $this->movement($previous, $report);
        $figuresMoved = (string) $previous->surplus_deficit !== (string) $report->surplus_deficit
            || (string) $previous->total_debits !== (string) $report->total_debits
            || $previous->journal_entry_count !== $report->journal_entry_count;

        return new FindingDraft(
            rule: $this->code(),
            severity: $figuresMoved ? 'high' : 'medium',
            title: $figuresMoved
                ? __('An old month was changed')
                : __('An old month\'s entries were re-created'),
            explanation: $this->paragraph([
                $figuresMoved
                    ? __(':name changed its books for :period :days days after that month ended.', $this->words($context, $previous))
                    : __(':name re-created or renumbered its entries for :period :days days after that month ended. The month\'s totals did not change.', $this->words($context, $previous)),
                $figuresMoved ? $movement['sentence'] : '',
                $this->isAfterAnAnswer($context) ? __('The last answer was about version :old; this is about what changed after it.', ['old' => $previous->sequence]) : '',
                $this->wholeChange($previous, $report),
                $figuresMoved
                    ? __('Both versions are kept. Late entries can be honest catching up, so ask what was added and why; it can also mean that old books were rewritten.')
                    : __('Both versions are kept. This usually means that the books were rebuilt, so ask who did it and why.'),
            ]),
            figures: $this->figures($previous, $report, $movement),
            period: $report->period,
        );
    }

    /**
     * Changed, and then changed back before anybody answered. The question stays,
     * because a month was reopened, but it must not go on telling of a movement
     * that is no longer there.
     */
    private function asItWas(RuleContext $context, PeriodReport $previous, string $title): ?FindingDraft
    {
        if (! $context->asked?->isOpen()) {
            return null;
        }

        return new FindingDraft(
            rule: $this->code(),
            severity: 'medium',
            title: $title,
            explanation: $this->paragraph([
                __(':name changed :period after it had sent it, and has since changed it back.', $this->words($context, $previous)),
                __('Version :new, sent on :again, has the same figures as version :old. Every version is kept. Ask what happened in between.', $this->words($context, $previous)),
            ]),
            figures: $this->figures($previous, $context->report, $this->movement($previous, $context->report)),
            period: $context->report->period,
        );
    }

    /** @return array<string, string|int> */
    private function words(RuleContext $context, PeriodReport $previous): array
    {
        return [
            'name' => $context->institution->name,
            'period' => period_text($context->report->period),
            'originally' => local_time($previous->generated_at, 'j F Y'),
            'again' => local_time($context->report->generated_at, 'j F Y'),
            'old' => $previous->sequence,
            'new' => $context->report->sequence,
            'days' => (int) Carbon::createFromFormat('!Y-m', $context->report->period)->endOfMonth()->diffInDays($context->report->generated_at),
        ];
    }

    /** @param  list<string>  $sentences */
    private function paragraph(array $sentences): string
    {
        return implode(' ', array_filter($sentences));
    }

    private function isAfterAnAnswer(RuleContext $context): bool
    {
        return $context->asked !== null && (! $context->asked->isOpen() || ! empty($context->asked->earlier_answers));
    }

    /** Sent more than once since: the reader must know that this is not the last step alone. */
    private function wholeChange(PeriodReport $previous, PeriodReport $report): string
    {
        return $report->sequence - $previous->sequence > 1
            ? __('This is the whole change from version :old to version :new.', ['old' => $previous->sequence, 'new' => $report->sequence])
            : '';
    }

    /** Between the two dates as they are read, by the clock of Cameroon. */
    private function days(PeriodReport $previous, PeriodReport $report): int
    {
        return (int) Carbon::parse(local_time($previous->generated_at, 'Y-m-d'))->diffInDays(Carbon::parse(local_time($report->generated_at, 'Y-m-d')));
    }

    /**
     * @param  array{sentence: string, delta: ?string}  $movement
     * @return array<string, mixed>
     */
    private function figures(PeriodReport $previous, PeriodReport $report, array $movement): array
    {
        $figures = [
            'period' => $report->period,
            'previous_sequence' => $previous->sequence,
            'new_sequence' => $report->sequence,
            'previous_surplus' => $previous->surplus_deficit,
            'new_surplus' => $report->surplus_deficit,
            'surplus_movement' => $movement['delta'],
            'previous_ledger_hash' => $previous->ledger_hash,
            'new_ledger_hash' => $report->ledger_hash,
        ];

        foreach (array_keys($this->otherChanges($previous, $report)) as $column) {
            $figures[$column.'_before'] = $previous->{$column};
            $figures[$column.'_after'] = $report->{$column};
        }

        return array_filter($figures, fn ($v) => $v !== null);
    }

    /**
     * Figures of the month itself besides its result, when both versions sent
     * them and they differ. Most schools send no ledger: without these their
     * question would say that a month changed and not what.
     *
     * @return array<string, string>  column => sentence
     */
    private function otherChanges(PeriodReport $previous, PeriodReport $report): array
    {
        $changes = [];

        foreach (['collected' => __('Fees collected so far'), 'enrolment' => __('The number of students'), 'staff_cost' => __('Staff pay'), 'budget_actual' => __('Spending against the budget')] as $column => $what) {
            $before = $previous->{$column};
            $after = $report->{$column};

            if ($before !== null && $after !== null && round((float) $before, 2) !== round((float) $after, 2)) {
                $text = fn ($value) => $column === 'enrolment' ? count_text((int) $value) : money_text($value);
                $changes[$column] = __(':what went from :before to :after.', ['what' => $what, 'before' => $text($before), 'after' => $text($after)]);
            }
        }

        return $changes;
    }

    /**
     * How far the surplus moved, in words a bursary head can act on.
     *
     * @return array{sentence: string, delta: string|null}
     */
    private function movement(PeriodReport $previous, PeriodReport $report): array
    {
        $others = implode(' ', $this->otherChanges($previous, $report));

        if ($previous->surplus_deficit === null && $report->surplus_deficit === null) {
            return ['sentence' => $others ?: __('Another figure of the month changed.'), 'delta' => null];
        }

        if ($previous->surplus_deficit === null || $report->surplus_deficit === null) {
            return [
                'sentence' => trim(($report->surplus_deficit === null
                    ? __('The earlier version gave its income and spending; this one does not.')
                    : __('The earlier version did not give its income and spending; this one does.')).' '.$others),
                'delta' => null,
            ];
        }

        $before = Money::of($previous->surplus_deficit);
        $after = Money::of($report->surplus_deficit);
        $delta = $after->subtract($before);

        if ($delta->isZero() && $previous->ledger_hash && $previous->ledger_hash === $report->ledger_hash) {
            // The same books: saying entries were reclassified would be false.
            return [
                'sentence' => trim(__('Its income, spending and cash entries are the same; another figure of the month changed.').' '.$others),
                'delta' => $delta->value(),
            ];
        }

        if ($delta->isZero()) {
            /*
             * The totals are identical but the period was refiled anyway. That
             * is arguably MORE interesting than a changed number: something was
             * reclassified without changing the bottom line, which is what
             * moving money between accounts looks like from up here.
             */
            return [
                'sentence' => trim(__('The surplus is unchanged, so something was reclassified rather than re-valued.').' '.$others),
                'delta' => $delta->value(),
            ];
        }

        return [
            'sentence' => trim(__('The surplus moved from :before to :after, a change of :delta.', [
                'before' => money_text($before->value()),
                'after' => money_text($after->value()),
                'delta' => money_text($delta->value()),
            ]).' '.$others),
            'delta' => $delta->value(),
        ];
    }
}
