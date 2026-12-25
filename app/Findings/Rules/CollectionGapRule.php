<?php

namespace App\Findings\Rules;

use App\Findings\FindingDraft;
use App\Findings\Rule;
use App\Findings\RuleContext;
use App\Models\PeriodReport;
use EdutrustPay\Contract\Money;

/**
 * Too little of what was billed is paid.
 *
 * This is the arithmetic that turns "do we trust the report" into a question
 * with an answer, and it reaches the two fraud models nothing else does:
 *
 *   C — cash received and never entered at all. The books balance perfectly,
 *       because the money never touched them.
 *   D — students attending who were never enrolled, paying the bursar directly.
 *
 * A STRUCTURAL CAVEAT, and it is stated inside the finding rather than only
 * here: the share paid is what is no longer owed of what was billed. It is not
 * the money received divided by the fees: that money holds what was paid ahead.
 *
 * And: expected_fees is trustworthy only once the BODY pushes fee-structure
 * templates down and the institution reports enrolment against them. Until then
 * it is a figure the institution chose, and comparing it against what the same
 * institution says it collected proves very little. The finding says so, so that
 * nobody treats it as arithmetic before it is.
 */
class CollectionGapRule implements Rule
{
    public function code(): string
    {
        return 'collection_gap';
    }

    public function stage(): string
    {
        return self::STAGE_REPORT;
    }

    public function evaluate(RuleContext $context): ?FindingDraft
    {
        $report = $context->report;

        if (! $report || $report->collection_rate === null || $report->expected_fees === null) {
            return null;
        }

        $minimum = (float) $context->setting('min_collection_rate', '0.70');
        $rate = (float) $report->collection_rate;

        if ($rate >= $minimum) {
            return null;
        }

        $expected = Money::of($report->expected_fees);
        $collected = Money::of($report->collected ?? '0.00');
        [$owed, $about] = $this->owed($report, $expected, $collected, $rate);

        /*
         * A gap standing next to a high physical-cash share is the combination
         * that matters most. Money collected in a form nobody can trace and
         * money never collected at all look identical from up here — which is
         * exactly why the pair is worth a person's attention.
         */
        $cashShare = $report->cash_share !== null ? (float) $report->cash_share : null;

        return new FindingDraft(
            rule: $this->code(),
            // A prompt to ask, so it never claims to be the most serious kind.
            severity: $rate < $minimum / 2 ? 'high' : 'medium',
            title: __(':rate% of the fees billed so far is paid', ['rate' => share_number($rate)]),
            explanation: __(
                ':name reported :enrolment students for :period and has billed :expected in fees so far. '
                .':rate% of that is paid and :owed is still owed. It received :collected in fees in all, which '
                .'also counts money paid ahead or held as a credit.:cash The fees billed are the school\'s own figure, '
                .'so this is a prompt to ask rather than evidence.',
                [
                    'name' => $context->institution->name,
                    'enrolment' => $report->enrolment ?? __('an unstated number of'),
                    'period' => period_text($report->period),
                    'expected' => money_text($expected->value()),
                    'collected' => money_text($collected->value()),
                    'rate' => share_number($rate),
                    'owed' => $about ? __('about :amount', ['amount' => money_text($owed)]) : money_text($owed),
                    'cash' => $cashShare !== null && $cashShare > 0.5
                        // A credit used and money from before its system have no way of paying: they are in the fees, not in this share.
                        ? __(' Of what was received in a known way of paying, :share% was physical cash.', ['share' => share_number($cashShare, 1)])
                        : '',
                ]
            ),
            figures: array_filter([
                'enrolment' => $report->enrolment,
                'expected_fees' => $expected->value(),
                'collected' => $collected->value(),
                'shortfall' => number_format($owed, 2, '.', ''),
                'collection_rate' => $report->collection_rate,
                'minimum_rate' => $minimum,
                'cash_share' => $report->cash_share,
            ], fn ($v) => $v !== null),
            period: $report->period,
        );
    }

    /**
     * What is still owed of the fees billed. To the franc where the report has
     * it: in its fees for the year when they are the same fees, or as billed less
     * collected when no money is ahead. Otherwise from the share, which has four
     * decimals, so it is said as "about".
     *
     * @return array{0: float, 1: bool}
     */
    private function owed(PeriodReport $report, Money $expected, Money $collected, float $rate): array
    {
        $billed = (float) $expected->value();

        if ($report->fees_owed !== null && (string) $report->fees_expected === $expected->value()) {
            return [(float) $report->fees_owed, false];
        }

        $left = (float) $expected->subtract($collected)->value();

        return abs($left - $billed * (1 - $rate)) <= $billed * 0.0001 ? [$left, false] : [round($billed * (1 - $rate), 2), true];
    }
}
