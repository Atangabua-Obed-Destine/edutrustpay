<?php

namespace App\Findings\Rules;

use App\Findings\FindingDraft;
use App\Findings\RuleContext;
use EdutrustPay\Contract\Money;

/**
 * Too much stock expired. Over-ordering, poor rotation, or stock written off
 * as "expired" that went somewhere else.
 */
class ExpiredStockRule extends HealthRule
{
    public function code(): string
    {
        return 'expired_stock';
    }

    public function evaluate(RuleContext $context): ?FindingDraft
    {
        $month = $this->month($context);
        $stock = $month?->pharmacyMoney('stock_value');
        $expired = $month?->pharmacyMoney('expired');

        if (! $stock || ! $expired || $expired->isZero() || (float) $stock->value() <= 0) {
            return null;
        }

        $share = (float) $expired->value() / (float) $stock->value();
        $limit = (float) $context->setting('share', '0.02');

        if ($share < $limit) {
            return null;
        }

        return new FindingDraft(
            rule: $this->code(),
            severity: 'medium',
            title: __('Expired stock: :amount written off', ['amount' => money_text($expired->value())]),
            explanation: __(':name wrote off :amount of expired stock in :period, :share% of what it holds. Ask whether orders match what is used, and who checked the stock before it was destroyed.', [
                'name' => $context->institution->name, 'amount' => money_text($expired->value()), 'period' => period_text($context->report->period), 'share' => share_number($share, 1),
            ]),
            figures: ['expired_value' => $expired->value(), 'stock_value' => $stock->value(), 'threshold' => $limit],
            period: $context->report->period,
        );
    }
}
