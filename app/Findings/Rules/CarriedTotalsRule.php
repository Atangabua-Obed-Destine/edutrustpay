<?php

namespace App\Findings\Rules;

use App\Findings\ChangedMonth;
use App\Findings\FindingDraft;
use App\Findings\Rule;
use App\Findings\RuleContext;
use App\Models\PeriodReport;
use App\Services\CarriedTotalsCheck;

/**
 * Totals carried through closed months changed, and the months themselves did not.
 *
 * What a school has collected is counted from the beginning. One receipt dated
 * in January and recorded in December changes that total in January and in every
 * month since, and all of them are sent again. That is one thing to ask about,
 * not eleven refiled months. CarriedTotalsCheck finds the month it starts in and
 * the months that follow from it; here are the words.
 */
class CarriedTotalsRule implements Rule
{
    /**
     * @param  int  $later  how many closed months after it changed with it
     * @param  array<string, string>  $further  month => the change from there on, where it is another one
     * @param  string|null  $settled  the month it was first asked about, when that one is as it was again
     */
    public function __construct(private int $later = 0, private array $further = [], private ?string $settled = null) {}

    public function code(): string
    {
        return CarriedTotalsCheck::RULE;
    }

    public function stage(): string
    {
        return self::STAGE_REPORT;
    }

    public function evaluate(RuleContext $context): ?FindingDraft
    {
        $since = $context->since;
        $report = $context->report;

        if (! $since || ! $report) {
            return null;
        }

        $updated = ChangedMonth::wasUpdated($since, $report) && ! ChangedMonth::alsoChangedWithoutUpdate($since, $report);
        $changes = $this->changes($since, $report);
        $words = [
            'name' => $context->institution->name,
            'period' => period_text($report->period),
            'again' => local_time($report->generated_at, 'j F Y'),
            'old' => $since->sequence,
            'new' => $report->sequence,
        ] + institution_words_for($context->institution->type);

        if ($changes === []) {
            return $this->draft($context, 'low', __('Totals carried through closed months changed'), [
                __(':name changed totals that are carried through :period after it had closed it, and has since changed them back.', $words),
                __('They are the same again as in version :old. Every version is kept. Ask what happened in between.', $words),
            ], []);
        }

        $moved = round((float) $report->collected - (float) $since->collected, 2);
        [$title, $cause, $ask] = match (true) {
            $updated => [
                __('Totals carried through closed months changed'),
                __('Its system was updated between the two versions, so the figures may be worked out in a new way without anybody having touched the books.'),
                __('Both versions are kept. Ask the :one whether a payment was recorded late as well.', $words),
            ],
            isset($changes['collected']) && $moved > 0 => [
                __('A payment was recorded later, with an older date'),
                __('This happens when a payment is recorded later with an older date, here one in :period or before it.', $words),
                __('Both versions are kept. Ask which payment it was, and why it was recorded late.'),
            ],
            isset($changes['collected']) => [
                __('A payment with an older date was cancelled or corrected later'),
                __('This happens when a payment dated in :period or before it is cancelled or corrected later.', $words),
                __('Both versions are kept. Ask which payment it was, and why it was changed.'),
            ],
            isset($changes['cash_opening']) => [
                __('Totals carried through closed months changed'),
                __('This happens when an entry in a month before it is added or corrected later.'),
                __('Both versions are kept. Ask which entry it was, and why it was changed.'),
            ],
            default => [
                __('Totals carried through closed months changed'),
                __('This happens when the way a payment was made is corrected later.'),
                __('Both versions are kept. Ask which payment it was, and why it was changed.'),
            ],
        };

        return $this->draft($context, $updated ? 'low' : 'medium', $title, [
            $this->settled ? __(':first is as it was again, but later months still differ.', ['first' => period_text($this->settled)]) : '',
            __(':name sent :period again on :again, as version :new, after it had closed it.', $words),
            $since->ledger_hash !== null ? __('The entries in its books for the month are the same.') : __('What it received in the month itself is the same.'),
            implode(' ', $changes),
            __('Such a total counts everything from the beginning.'),
            $cause,
            $this->later > 0 ? trans_choice('{1}The closed month after it changed with it, and is not asked about again.|[2,*]The :count closed months after it changed with it, and are not asked about one by one.', $this->later, ['count' => $this->later]) : '',
            $this->further ? __('The change is not the same in all of them: :list. So more than one payment was recorded late or corrected.', ['list' => $this->list()]) : '',
            ! empty($context->asked?->earlier_answers) || ($context->asked && ! $context->asked->isOpen() && ! isset($context->asked->figures['asked_under']))
                ? __('The last answer was about version :old; this is about what changed after it.', $words) : '',
            $ask,
        ], array_keys($changes));
    }

    /**
     * @param  list<string>  $sentences
     * @param  list<string>  $columns
     */
    private function draft(RuleContext $context, string $severity, string $title, array $sentences, array $columns): FindingDraft
    {
        $since = $context->since;
        $report = $context->report;
        $updated = ChangedMonth::wasUpdated($since, $report);
        $figures = [
            'period' => $report->period,
            'previous_sequence' => $since->sequence,
            'new_sequence' => $report->sequence,
            'previous_format' => $updated ? $since->contract_version : null,
            'new_format' => $updated ? $report->contract_version : null,
        ];

        foreach ($columns as $column) {
            $figures[$column.'_before'] = $since->{$column};
            $figures[$column.'_after'] = $report->{$column};
        }

        return new FindingDraft(
            rule: $this->code(),
            severity: $severity,
            title: $title,
            explanation: implode(' ', array_filter($sentences)),
            figures: array_filter($figures + ['later_months' => $this->later, 'further_changes' => $this->further ?: null], fn ($v) => $v !== null),
            period: $this->settled ?? $report->period,
        );
    }

    /** @return array<string, string>  column => sentence */
    private function changes(PeriodReport $since, PeriodReport $report): array
    {
        $changes = [];

        foreach (['collected' => __('Fees collected so far'), 'cash_share' => __('The share of fees paid in cash'), 'cash_opening' => __('The cash the month starts with')] as $column => $what) {
            $before = $since->{$column};
            $after = $report->{$column};

            if ($before !== null && $after !== null && (float) $before !== (float) $after) {
                $text = fn ($value) => $column === 'cash_share' ? round((float) $value * 100, 1).'%' : money_text($value);
                $changes[$column] = __(':what went from :before to :after.', ['what' => $what, 'before' => $text($before), 'after' => $text($after)]);
            }
        }

        return $changes;
    }

    /** "100 000 from March 2026, 340 000 from May 2026", three at most. */
    private function list(): string
    {
        $all = collect($this->further)->map(fn ($amount, $month) => __(':amount from :month', ['amount' => money_text($amount), 'month' => period_text((string) $month)]));

        return $all->take(3)->implode(', ').($all->count() > 3 ? ' '.__('and others after it') : '');
    }
}
