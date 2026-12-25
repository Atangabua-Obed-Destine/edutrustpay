<?php

namespace App\Findings\Rules;

use App\Findings\FindingDraft;
use App\Findings\RuleContext;
use EdutrustPay\Contract\Money;

/**
 * A high share of deliveries by caesarean. Sometimes the right care for a
 * referral hospital; sometimes surgery that was not needed, which costs
 * mothers and the facility. A question for the medical director.
 */
class CaesareanRateRule extends HealthRule
{
    public function code(): string
    {
        return 'caesarean_rate';
    }

    public function evaluate(RuleContext $context): ?FindingDraft
    {
        $month = $this->month($context);
        $deliveries = $month?->deliveries();

        if (! $deliveries || $deliveries < (int) $context->setting('min_deliveries', 20)) {
            return null;
        }

        $share = $month->count('deliveries_caesarean') / $deliveries;
        $limit = (float) $context->setting('share', '0.30');

        if ($share < $limit) {
            return null;
        }

        return new FindingDraft(
            rule: $this->code(),
            severity: 'low',
            title: __(':share% of deliveries by caesarean', ['share' => share_number($share)]),
            explanation: __(':name delivered :caesarean of :deliveries babies by caesarean in :period. A referral hospital sees more difficult births, but this is a question worth asking its medical director.', [
                'name' => $context->institution->name, 'caesarean' => $month->count('deliveries_caesarean'), 'deliveries' => $deliveries, 'period' => period_text($context->report->period),
            ]),
            figures: ['deliveries' => $deliveries, 'caesareans' => $month->count('deliveries_caesarean'), 'threshold' => $limit],
            period: $context->report->period,
        );
    }
}
