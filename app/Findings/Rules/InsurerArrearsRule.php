<?php

namespace App\Findings\Rules;

use App\Findings\FindingDraft;
use App\Findings\RuleContext;
use EdutrustPay\Contract\Money;

/**
 * Insurers owe a lot, for a long time. Money earned and not collected; often
 * claims sent late or with papers missing.
 */
class InsurerArrearsRule extends HealthRule
{
    public function code(): string
    {
        return 'insurer_arrears';
    }

    public function evaluate(RuleContext $context): ?FindingDraft
    {
        $totals = $this->month($context)?->insuranceTotals();

        if (! $totals || $totals['outstanding']->isZero()) {
            return null;
        }

        $old = $totals['over_90'];
        $share = (float) $old->value() / (float) $totals['outstanding']->value();

        if ($share < (float) $context->setting('share', '0.25') || (float) $old->value() < (float) $context->setting('min_amount', '100000')) {
            return null;
        }

        return new FindingDraft(
            rule: $this->code(),
            severity: 'medium',
            title: __('Insurers owe :amount for over 90 days', ['amount' => money_text($old->value())]),
            explanation: __('Insurers owe :name :owed at the end of :period, and :old of it is over 90 days old. Ask which claims are stuck and why: claims sent late or with papers missing are the usual cause.', [
                'name' => $context->institution->name, 'owed' => money_text($totals['outstanding']->value()), 'old' => money_text($old->value()), 'period' => period_text($context->report->period),
            ]),
            figures: ['insurers_owe' => $totals['outstanding']->value(), 'over_90_days' => $old->value()],
            period: $context->report->period,
        );
    }
}
