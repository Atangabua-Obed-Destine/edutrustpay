<?php

namespace App\Findings\Rules;

use App\Findings\FindingDraft;
use App\Findings\RuleContext;
use EdutrustPay\Contract\Money;

/**
 * A blind cash count at the till found less money than the receipts say.
 * The most direct sign of cash going missing.
 */
class CashShortfallRule extends HealthRule
{
    public function code(): string
    {
        return 'cash_shortfall';
    }

    public function evaluate(RuleContext $context): ?FindingDraft
    {
        $short = $this->month($context)?->control('cash_shortfalls');

        if (! $short || $short['count'] === 0 || (float) $short['value']->value() < (float) $context->setting('min_amount', '0')) {
            return null;
        }

        return new FindingDraft(
            rule: $this->code(),
            severity: 'high',
            title: __('Cash short at the till: :amount', ['amount' => money_text($short['value']->value())]),
            explanation: trans_choice('{1}:name found the cash short once in :period, by :amount in all. Ask who held the till and how the shortfall was settled.|[2,*]:name found the cash short :count times in :period, by :amount in all. Ask who held the till each time and how the shortfalls were settled.', $short['count'], [
                'name' => $context->institution->name, 'count' => $short['count'], 'period' => period_text($context->report->period), 'amount' => money_text($short['value']->value()),
            ]),
            figures: ['shortfall_count' => $short['count'], 'shortfall_value' => $short['value']->value()],
            period: $context->report->period,
        );
    }
}
