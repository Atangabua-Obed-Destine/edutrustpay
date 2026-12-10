<?php

namespace App\Findings\Rules;

use App\Findings\FindingDraft;
use App\Findings\RuleContext;
use EdutrustPay\Contract\Money;

/**
 * A mother died. Every maternal death calls for a maternal death review, and a
 * diocesan health director must know of each one.
 */
class MaternalDeathRule extends HealthRule
{
    public function code(): string
    {
        return 'maternal_death';
    }

    public function evaluate(RuleContext $context): ?FindingDraft
    {
        $month = $this->month($context);
        $deaths = $month?->count('maternal_deaths');

        if (! $deaths) {
            return null;
        }

        return new FindingDraft(
            rule: $this->code(),
            severity: 'critical',
            title: trans_choice('{1}A maternal death|[2,*]:count maternal deaths', $deaths, ['count' => $deaths]),
            explanation: __(':name reported :count maternal death(s) in :period, among :deliveries deliveries. Each one calls for a maternal death review: ask for it, and for what the facility found.', [
                'name' => $context->institution->name, 'count' => $deaths, 'period' => period_text($context->report->period), 'deliveries' => $month->deliveries(),
            ]),
            figures: ['maternal_deaths' => $deaths, 'deliveries' => $month->deliveries()],
            period: $context->report->period,
        );
    }
}
