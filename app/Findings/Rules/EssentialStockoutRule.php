<?php

namespace App\Findings\Rules;

use App\Findings\FindingDraft;
use App\Findings\RuleContext;
use EdutrustPay\Contract\Money;

/**
 * Essential drugs ran out. Patients go without, or are sent to buy outside, and
 * a stock-out of something like oxytocin is a danger in itself.
 */
class EssentialStockoutRule extends HealthRule
{
    public function code(): string
    {
        return 'essential_stockout';
    }

    public function evaluate(RuleContext $context): ?FindingDraft
    {
        $month = $this->month($context);

        if (! $month?->pharmacy || count($month->outOfStock()) < (int) $context->setting('min_items', 1)) {
            return null;
        }

        $drugs = $month->outOfStock();

        return new FindingDraft(
            rule: $this->code(),
            severity: 'high',
            title: trans_choice('{1}An essential drug is out of stock|[2,*]:count essential drugs are out of stock', count($drugs), ['count' => count($drugs)]),
            explanation: __(':name had none of these left at the end of :period: :drugs. Ask when they will be restocked and how patients are being served meanwhile.', [
                'name' => $context->institution->name, 'period' => period_text($context->report->period), 'drugs' => implode(', ', $drugs),
            ]),
            figures: ['drugs_out' => count($drugs), 'drugs' => array_values($drugs)],
            period: $context->report->period,
        );
    }
}
