<?php

namespace App\Findings\Rules;

use App\Findings\ChangedMonth;
use App\Findings\FindingDraft;
use App\Findings\MonthChanges;
use App\Findings\Rule;
use App\Findings\RuleContext;
use App\Models\Finding;
use App\Models\PeriodReport;
use App\Services\CarriedTotalsCheck;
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
 *
 * One thing does explain a closed month that changed: the school's system was
 * updated between the two versions (they carry different contract versions), and
 * works a figure out in a new way. The question is still asked, one step less
 * serious, and says so. A change with no update between is never excused by an
 * update before or after it.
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

        // Its own books are the same, and only totals carried through it differ:
        // a payment recorded late in an older month. Asked once, under the month
        // it starts in (CarriedTotalsCheck), not as a refiled month in each. Where
        // that check is switched off nobody else asks, so it is asked here.
        if (config('findings.rules.'.CarriedTotalsCheck::RULE.'.enabled') && ChangedMonth::onlyCarried($previous, $report)) {
            return null;
        }

        $context = $this->asItChanged($context, $previous);
        $report = $context->report;
        $updated = $this->updateExplains($previous, $report);
        $movement = $this->movement($previous, $report, $updated);

        return new FindingDraft(
            rule: $this->code(),
            severity: $updated ? $this->lower('critical') : 'critical',
            title: __('A closed month was refiled'),
            explanation: $this->paragraph([
                $this->isAfterAnAnswer($context)
                    ? __(':name had closed :period. After the last answer, which was about version :old, it sent the month again on :again, as version :new, and the two are not the same.', $this->words($context, $previous))
                    : ($previous->status === 'final'
                        ? __(':name closed :period and sent it on :originally. It sent the month again on :again, as version :new, and the two are not the same.', $this->words($context, $previous))
                        : __(':name sent :period on :originally, while it was still open, and closed it later. It sent the month again on :again, as version :new, and the two are not the same.', $this->words($context, $previous))),
                $movement['sentence'],
                $previous->ledger_hash === $report->ledger_hash && ChangedMonth::daybookChanged($previous, $report) ? __('The money in its daybook for the month changed as well.') : '',
                $report->status === 'final' ? '' : __('The month is open again in its system.'),
                $this->wholeChange($previous, $report),
                $this->updateSentence($previous, $report, $updated),
                $updated
                    ? __('Both versions are kept and can be compared. Ask the :one whether the books were changed as well.', institution_words_for($context->institution->type))
                    : __('Both versions are kept and can be compared. A closed month should not change, so ask who changed it and why.'),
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

        $context = $this->asItChanged($context, $previous);
        $report = $context->report;

        /*
         * Same totals with a different hash means entries were re-created or
         * renumbered without the month's figures moving. Worth asking about, but
         * not the same thing as money changing in an old month.
         */
        $updated = $this->updateExplains($previous, $report);
        $movement = $this->movement($previous, $report, $updated);
        $figuresMoved = (string) $previous->surplus_deficit !== (string) $report->surplus_deficit
            || (string) $previous->total_debits !== (string) $report->total_debits
            || $previous->journal_entry_count !== $report->journal_entry_count;

        return new FindingDraft(
            rule: $this->code(),
            severity: $updated ? $this->lower($figuresMoved ? 'high' : 'medium') : ($figuresMoved ? 'high' : 'medium'),
            title: $figuresMoved
                ? __('An old month was changed')
                : __('An old month\'s entries were re-created'),
            explanation: $this->paragraph([
                $updated ? ($figuresMoved
                    ? __('The books :name sent for :period are not the ones it sent before: they changed :days days after that month ended.', $this->words($context, $previous))
                    : __('The entries :name sent for :period are not the ones it sent before: they changed :days days after that month ended. The month\'s totals did not change.', $this->words($context, $previous)))
                : ($figuresMoved
                    ? __(':name changed its books for :period :days days after that month ended.', $this->words($context, $previous))
                    : __(':name re-created or renumbered its entries for :period :days days after that month ended. The month\'s totals did not change.', $this->words($context, $previous))),
                $figuresMoved ? $movement['sentence'] : '',
                $this->isAfterAnAnswer($context) ? __('The last answer was about version :old; this is about what changed after it.', ['old' => $previous->sequence]) : '',
                $this->wholeChange($previous, $report),
                $this->updateSentence($previous, $report, $updated),
                match (true) {
                    $updated => __('Both versions are kept. Ask the :one whether the books were changed as well.', institution_words_for($context->institution->type)),
                    $figuresMoved => __('Both versions are kept. Late entries can be honest catching up, so ask what was added and why; it can also mean that old books were rewritten.'),
                    default => __('Both versions are kept. This usually means that the books were rebuilt, so ask who did it and why.'),
                },
            ]),
            figures: $this->figures($previous, $report, $movement),
            period: $report->period,
        );
    }

    /**
     * Told of the version that brought the present figures, not of the last one
     * sent: the same figures are often sent once more, for another list of fees
     * or after an update, and the month did not change on that day.
     */
    private function asItChanged(RuleContext $context, PeriodReport $previous): RuleContext
    {
        $told = clone $context;
        $told->report = ChangedMonth::firstLike($previous, $context->report);

        return $told;
    }

    /**
     * Changed, and then changed back before anybody answered. The question stays,
     * because a month was reopened, but it must not go on telling of a movement
     * that is no longer there. An older console also asked when an updated system
     * sent the same month in another form: then nothing was changed at all.
     */
    private function asItWas(RuleContext $context, PeriodReport $previous, string $title): ?FindingDraft
    {
        if (! $context->asked?->isOpen()) {
            return null;
        }

        $changed = ChangedMonth::everChanged($previous, $context->report);
        // Left out when two versions are compared (Fingerprint), and yet shown beside each other on the versions page.
        $billed = [(float) $previous->expected_fees, (float) $previous->collection_rate] !== [(float) $context->report->expected_fees, (float) $context->report->collection_rate];

        return new FindingDraft(
            rule: $this->code(),
            severity: $changed ? 'medium' : 'low',
            title: $title,
            explanation: ! $changed ? $this->paragraph([
                $billed
                    ? __(':name sent :period again on :again, as version :new. Only what was billed is not the same as in version :old, for example because of a discount or a fine. What was received, spent and counted in the month is the same.', $this->words($context, $previous))
                    : __(':name sent :period again on :again, as version :new. The figures of the month are the same as in version :old, so nothing in it was changed.', $this->words($context, $previous)),
                __('This was asked before the console could tell. You can answer it as explained.'),
            ]) : $this->paragraph([
                __('The figures of :period changed after :name had sent it, and later came back to what they were.', $this->words($context, $previous)),
                __('Version :new, sent on :again, has the same figures as version :old. Every version is kept. Ask what happened in between.', $this->words($context, $previous)),
            ]),
            figures: $this->figures($previous, $context->report, $this->movement($previous, $context->report)),
            period: $context->report->period,
        );
    }

    /** Can an update of the school's system account for the whole change? */
    private function updateExplains(PeriodReport $previous, PeriodReport $report): bool
    {
        return ChangedMonth::wasUpdated($previous, $report) && ! ChangedMonth::alsoChangedWithoutUpdate($previous, $report);
    }

    private function updateSentence(PeriodReport $previous, PeriodReport $report, bool $explains): string
    {
        return match (true) {
            $explains => __('Its system was updated between the two versions, so the figures may be worked out in a new way without anybody having touched the books.'),
            ChangedMonth::wasUpdated($previous, $report) => __('Its system was updated between the two versions, but the month also changed without an update, so the update does not explain everything.'),
            default => '',
        };
    }

    private function lower(string $severity): string
    {
        return Finding::SEVERITIES[array_search($severity, Finding::SEVERITIES, true) + 1] ?? $severity;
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
        return $context->asked !== null
            && ((! $context->asked->isOpen() && ! isset($context->asked->figures['asked_under'])) || ! empty($context->asked->earlier_answers));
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
            'previous_format' => ChangedMonth::wasUpdated($previous, $report) ? $previous->contract_version : null,
            'new_format' => ChangedMonth::wasUpdated($previous, $report) ? $report->contract_version : null,
            'previous_surplus' => $previous->surplus_deficit,
            'new_surplus' => $report->surplus_deficit,
            'surplus_movement' => $movement['delta'],
            'previous_ledger_hash' => $previous->ledger_hash,
            'new_ledger_hash' => $report->ledger_hash,
        ];

        foreach (MonthChanges::between($previous, $report) as $column => $change) {
            $figures[$column.'_before'] = $change->before;
            $figures[$column.'_after'] = $change->after;
        }

        return array_filter($figures, fn ($v) => $v !== null);
    }

    /**
     * How far the surplus moved, in words a bursary head can act on.
     *
     * @param  bool  $updated  a new way of working it out may be all there is: then nothing is said of what somebody did
     * @return array{sentence: string, delta: string|null}
     */
    private function movement(PeriodReport $previous, PeriodReport $report, bool $updated = false): array
    {
        $others = implode(' ', array_column(MonthChanges::between($previous, $report), 'text'));
        // Opened again, and nothing else: that is said by itself.
        $unnamed = $others === '' && $previous->status === $report->status;

        if ($previous->surplus_deficit === null && $report->surplus_deficit === null) {
            return ['sentence' => $unnamed ? __('Another figure of the month changed.') : $others, 'delta' => null];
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
                'sentence' => trim(($unnamed
                    ? __('Its income, spending and cash entries are the same; another figure of the month changed.')
                    : __('Its income, spending and cash entries are the same.')).' '.$others),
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
                'sentence' => trim(($updated ? __('The surplus is unchanged.') : __('The surplus is unchanged, so something was reclassified rather than re-valued.')).' '.$others),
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
