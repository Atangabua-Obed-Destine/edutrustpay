<?php

namespace App\Findings\Rules;

use App\Findings\FindingDraft;
use App\Findings\RuleContext;
use EdutrustPay\Contract\Money;

/**
 * A notifiable disease was seen. The most urgent thing a health director can
 * learn from a month's figures: one case of cholera or measles can be the start
 * of an outbreak, and the district must have been told.
 */
class NotifiableDiseaseRule extends HealthRule
{
    public function code(): string
    {
        return 'notifiable_disease';
    }

    public function evaluate(RuleContext $context): ?FindingDraft
    {
        $month = $this->month($context);

        if (! $month || $month->notifiable() === []) {
            return null;
        }

        $list = collect($month->notifiable())->map(fn ($d) => trans_choice('{1}:disease (1 case)|[2,*]:disease (:count cases)', $d['cases'], ['disease' => $d['disease'], 'count' => $d['cases']]))->implode(', ');

        return new FindingDraft(
            rule: $this->code(),
            severity: 'critical',
            title: __('Notifiable disease: :list', ['list' => collect($month->notifiable())->pluck('disease')->implode(', ')]),
            explanation: __(':name reported :list in :period. Check that the district health service has been notified and that the facility has what it needs to respond.', [
                'name' => $context->institution->name, 'list' => $list, 'period' => period_text($context->report->period),
            ]),
            figures: ['notifiable_cases' => array_sum(array_column($month->notifiable(), 'cases')), 'diseases' => array_values(array_unique(array_column($month->notifiable(), 'disease')))],
            period: $context->report->period,
        );
    }
}
