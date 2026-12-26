<?php

namespace App\Findings\Rules;

use App\Findings\CarriedTotals;
use App\Findings\ChangedMonth;
use App\Findings\FindingDraft;
use App\Findings\MonthChanges;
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
     * @param  array<string, object{fees: int, cash: int, paidOtherwise: int}>  $steps  month => what moved there and not in the month before it, in cents; the month told of comes first
     * @param  int  $later  how many closed months after it changed with it
     * @param  bool  $before  nothing moved in the month itself, so it did in one before it
     * @param  int  $rest  how much more its fees moved than that, in cents: it comes from earlier months
     * @param  string|null  $restUnder  the month under which that is asked about
     * @param  string|null  $settled  the month it was first asked about, when that one is as it was again
     * @param  list<string>  $changedBack  months that were asked about here or by themselves, and are as they were again
     * @param  bool  $explained  whether an update of the system can account for the later months, if it can for this one
     */
    public function __construct(
        private array $steps = [],
        private int $later = 0,
        private bool $before = false,
        private int $rest = 0,
        private ?string $restUnder = null,
        private ?string $settled = null,
        private array $changedBack = [],
        private bool $explained = true,
    ) {}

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

        $changes = MonthChanges::between($since, $report, ['collected', 'cash_share', 'cash_opening', 'cash_closing']);

        if (isset($changes['cash_opening'])) {
            unset($changes['cash_closing']); // By as much: only the one it starts with is carried into it.
        }

        $words = [
            'name' => $context->institution->name,
            'period' => period_text($report->period),
            'dated' => $this->before ? __('a month before :period', ['period' => period_text($report->period)]) : __(':period or before it', ['period' => period_text($report->period)]),
            'again' => local_time($report->generated_at, 'j F Y'),
            'old' => $since->sequence,
            'new' => $report->sequence,
        ] + institution_words_for($context->institution->type);
        $back = $this->changedBack ? __('What had changed in :months was changed back before anybody answered.', ['months' => implode(', ', array_map(period_text(...), $this->changedBack))]) : '';

        if ($changes === []) {
            return $this->draft($context, 'low', __('Totals carried through closed months changed'), [
                __(':name changed totals that are carried through :period after it had closed it, and has since changed them back.', $words),
                __('They are the same again as in version :old. Every version is kept.', $words),
                $back,
                __('Ask what happened in between.'),
            ], []);
        }

        $steps = $this->steps ?: [$report->period => $this->whole($since, $report)];
        $step = $steps[$report->period] ?? $this->whole($since, $report);
        $fees = array_filter(array_map(fn ($one) => $one->fees, $steps));
        $otherwise = array_filter(array_map(fn ($one) => $one->paidOtherwise, $steps));
        $updated = ChangedMonth::wasUpdated($since, $report);
        $explained = $updated && $this->explained && ! ChangedMonth::alsoChangedWithoutUpdate($since, $report);
        // The month told of has only this to tell, and tells it first.
        $onlyOtherwise = $step->fees === 0 && $step->cash === 0;

        [$title, $first, $cause] = match (true) {
            $explained => [
                __('Totals carried through closed months changed'),
                '',
                __('Its system was updated between the two versions, so the figures may be worked out in a new way without anybody having touched the books.'),
            ],
            $step->fees > 0 => [
                __('A payment was recorded later, with an older date'),
                __(':amount more was recorded as received after :period was closed, with a date in :dated.', ['amount' => $this->money($step->fees)] + $words),
                __('This happens when a payment is recorded later with an older date, here one in :dated.', $words),
            ],
            $step->fees < 0 => [
                __('A payment with an older date was cancelled or corrected later'),
                __(':amount of what was received in :dated was taken out after :period was closed.', ['amount' => $this->money($step->fees)] + $words),
                __('This happens when a payment dated in :dated is cancelled or corrected later.', $words),
            ],
            $step->cash !== 0 => [
                __('Totals carried through closed months changed'),
                $step->cash > 0
                    ? __('The cash that :period starts with is :amount more than when it was closed.', ['amount' => $this->money($step->cash)] + $words)
                    : __('The cash that :period starts with is :amount less than when it was closed.', ['amount' => $this->money($step->cash)] + $words),
                __('This happens when an entry in a month before it is added or corrected later.'),
            ],
            default => [
                __('Totals carried through closed months changed'),
                $step->paidOtherwise > 0
                    ? __('Of what was received in :dated, about :amount more counts as paid in cash than when :period was closed.', ['amount' => $this->money($step->paidOtherwise)] + $words)
                    : __('Of what was received in :dated, about :amount less counts as paid in cash than when :period was closed.', ['amount' => $this->money($step->paidOtherwise)] + $words),
                __('This happens when the way a payment was made is corrected later.'),
            ],
        };

        if (! $explained && count($fees) > 1) {
            $title = match (true) {
                min($fees) > 0 => __('Payments were recorded later, with older dates'),
                max($fees) < 0 => __('Payments with older dates were cancelled or corrected later'),
                default => __('Payments with older dates were recorded or taken out later'),
            };
        }

        return $this->draft($context, $explained ? 'low' : 'medium', $title, [
            $this->settled ? __(':first is as it was again, but later months are not.', ['first' => period_text($this->settled)]) : '',
            $first,
            __(':name sent :period again on :again, as version :new, after it had closed it.', $words),
            $since->ledger_hash !== null ? __('The entries in its books for the month are the same.') : __('What it received in the month itself is the same.'),
            implode(' ', array_column($changes, 'text')),
            __('Such a total counts everything from the beginning.'),
            $this->rest !== 0 && ! $explained ? ($this->restUnder
                ? __('The rest of that change, :amount, comes from earlier months and is asked about under :month.', ['amount' => $this->signed($this->rest), 'month' => period_text($this->restUnder)])
                : __('The rest of that change, :amount, comes from earlier months.', ['amount' => $this->signed($this->rest)])) : '',
            $cause,
            $updated && ! $explained ? __('Its system was updated between the two versions as well, but that does not explain everything.') : '',
            $this->later > 0 ? trans_choice('{1}The closed month after it changed with it, and is not asked about again.|[2,*]The :count closed months after it changed with it, and are not asked about one by one.', $this->later, ['count' => $this->later]) : '',
            ...$this->further($report->period, $steps, $otherwise, $onlyOtherwise, $explained),
            $back,
            $this->settled === null && (! empty($context->asked?->earlier_answers) || ($context->asked && ! $context->asked->isOpen() && ! isset($context->asked->figures['asked_under'])))
                ? __('The last answer was about version :old; this is about what changed after it.', $words) : '',
            ...$this->ask($explained, $step, count($fees), $otherwise !== [] && ! $onlyOtherwise, $words),
        ], array_keys($changes));
    }

    /** @return object{fees: int, cash: int, paidOtherwise: int} */
    private function whole(PeriodReport $since, PeriodReport $report): object
    {
        $shift = CarriedTotals::between($since, $report);

        return (object) ['fees' => $shift->fees, 'cash' => $shift->cash, 'paidOtherwise' => CarriedTotals::about($shift->paidOtherwise())];
    }

    /**
     * What moved in later months besides, each by its own amount and not by the sum so far.
     * Where an update can account for it, without saying what somebody did.
     *
     * @param  array<string, object{fees: int, cash: int, paidOtherwise: int}>  $steps
     * @param  array<string, int>  $otherwise
     * @return list<string>
     */
    private function further(string $period, array $steps, array $otherwise, bool $onlyOtherwise, bool $explained): array
    {
        $after = array_diff_key($steps, [$period => true]);
        $fees = array_filter(array_map(fn ($one) => $one->fees, $after));
        $cash = array_filter(array_map(fn ($one) => $one->cash, $after));
        $otherwise = $onlyOtherwise ? array_diff_key($otherwise, [$period => true]) : $otherwise;

        if ($explained) {
            return [
                $fees ? __('The change is not the same in all of them: :list.', ['list' => $this->list($fees)]) : '',
                $cash ? __('The cash carried into later months changed by another amount as well: :list.', ['list' => $this->list($cash)]) : '',
                $otherwise ? __('The part that counts as paid in cash changed by more than what came or went: about :list.', ['list' => $this->list($otherwise)]) : '',
            ];
        }

        return [
            $fees ? __('The change is not the same in all of them: :list. So more than one payment was recorded late or corrected.', ['list' => $this->list($fees)]) : '',
            $cash ? __('The cash carried into later months changed by another amount as well: :list. So more than one entry was added or corrected.', ['list' => $this->list($cash)]) : '',
            $otherwise ? __('The part that counts as paid in cash changed by more than what came or went: about :list. So the way a payment was made was probably changed as well.', ['list' => $this->list($otherwise)]) : '',
        ];
    }

    /** @return list<string> */
    private function ask(bool $explained, object $step, int $payments, bool $way, array $words): array
    {
        return [
            match (true) {
                $explained => __('Both versions are kept. Ask the :one whether a payment was recorded late as well.', $words),
                $payments > 1 => __('Every version is kept. Ask which payments they were, and why each was recorded late or changed.'),
                $step->fees > 0 => __('Both versions are kept. Ask which payment it was, and why it was recorded late.'),
                $step->fees === 0 && $step->cash !== 0 => __('Both versions are kept. Ask which entry it was, and why it was changed.'),
                default => __('Both versions are kept. Ask which payment it was, and why it was changed.'),
            },
            $way && ! $explained ? __('Ask as well which payment was moved to cash or away from it.') : '',
        ];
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
        $after = array_diff_key($this->steps, [$report->period => true]);
        $amounts = fn (string $what) => array_map(fn (int $cents) => number_format($cents / 100, 2, '.', ''), array_filter(array_map(fn ($one) => $one->{$what}, $what === 'paidOtherwise' ? $this->steps : $after))) ?: null;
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
            figures: array_filter($figures + [
                // Always given: it says that the question is about more than one month (CarriedTotalsCheck::answers()).
                'later_months' => $this->later,
                'further_changes' => $amounts('fees'),
                'further_cash' => $amounts('cash'),
                'further_paid_in_cash' => $amounts('paidOtherwise'),
                'changed_back' => $this->changedBack ?: null,
            ], fn ($v) => $v !== null),
            period: $this->settled ?? $report->period,
        );
    }

    /**
     * "40 000 more from March 2026, 5 000 000 less from June 2026", three at most.
     *
     * @param  array<string, int>  $amounts  month => cents
     */
    private function list(array $amounts): string
    {
        $all = collect($amounts)->map(fn ($cents, $month) => __(':amount from :month', ['amount' => $this->signed($cents), 'month' => period_text((string) $month)]));

        return $all->take(3)->implode(', ').($all->count() > 3 ? ' '.__('and others after it') : '');
    }

    private function signed(int $cents): string
    {
        return $cents < 0 ? __(':amount less', ['amount' => $this->money($cents)]) : __(':amount more', ['amount' => $this->money($cents)]);
    }

    private function money(int $cents): string
    {
        return money_text(abs($cents) / 100);
    }
}
