<?php

namespace App\Findings\Rules;

use App\Findings\FindingDraft;
use App\Findings\RuleContext;
use EdutrustPay\Contract\Money;

/**
 * Many receipts voided. Taking a payment, then voiding its receipt, is the
 * classic way cash leaves a till with the books still balancing.
 */
class VoidedReceiptsRule extends HealthRule
{
    public function code(): string
    {
        return 'voided_receipts';
    }

    public function evaluate(RuleContext $context): ?FindingDraft
    {
        $voided = $this->month($context)?->control('voided_receipts');

        if (! $voided || $voided['count'] === 0) {
            return null;
        }

        // Against income when the facility sends its ledger; otherwise on the count alone.
        $income = $context->report->declares(\EdutrustPay\Contract\Capability::LEDGER)
            ? (float) Money::sum(array_values($context->report->groupTotals('income')))->value()
            : 0.0;
        $share = $income > 0 ? (float) $voided['value']->value() / $income : null;

        $fires = $share !== null
            ? $share >= (float) $context->setting('share_of_income', '0.02') && $voided['count'] >= (int) $context->setting('min_count', 5)
            : $voided['count'] >= (int) $context->setting('count_without_ledger', 20);

        if (! $fires) {
            return null;
        }

        return new FindingDraft(
            rule: $this->code(),
            severity: 'medium',
            title: __(':count receipts voided, :amount', ['count' => $voided['count'], 'amount' => money_text($voided['value']->value())]),
            explanation: __(':name voided or cancelled :count receipts in :period, worth :amount:share. Ask who voided them and why: taking a payment and then voiding its receipt is how cash can leave a till with the books still balancing.', [
                'name' => $context->institution->name, 'count' => $voided['count'], 'period' => period_text($context->report->period), 'amount' => money_text($voided['value']->value()),
                'share' => $share !== null ? __(', :share% of the month\'s income', ['share' => share_number($share, 1)]) : '',
            ]),
            figures: array_filter(['voided_count' => $voided['count'], 'voided_value' => $voided['value']->value(), 'share_of_income' => $share !== null ? round($share, 4) : null], fn ($v) => $v !== null),
            period: $context->report->period,
        );
    }
}
