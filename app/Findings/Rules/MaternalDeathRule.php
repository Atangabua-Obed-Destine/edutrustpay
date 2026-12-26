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
            explanation: trans_choice('{1}:name reported 1 maternal death in :period:deliveries. It calls for a maternal death review: ask for it, and for what the facility found.|[2,*]:name reported :count maternal deaths in :period:deliveries. Each one calls for a maternal death review: ask for it, and for what the facility found.', $deaths, [
                'name' => $context->institution->name, 'count' => $deaths, 'period' => period_text($context->report->period),
                'deliveries' => trans_choice('{0}, and no deliveries|{1}, and 1 delivery|[2,*], among :count deliveries', $month->deliveries(), ['count' => $month->deliveries()]),
            ]),
            figures: ['maternal_deaths' => $deaths, 'deliveries' => $month->deliveries()],
            period: $context->report->period,
        );
    }
}
