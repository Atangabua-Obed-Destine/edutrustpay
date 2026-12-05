<?php

namespace App\Findings\Rules;

use App\Findings\FindingDraft;
use App\Findings\RuleContext;
use EdutrustPay\Contract\Money;

use App\Support\HealthPosition;

/**
 * Patient files opened outside working hours rose sharply. Night and weekend
 * work is normal in a hospital, so only a sudden rise against the facility's
 * own earlier months is raised.
 */
class AfterHoursFilesRule extends HealthRule
{
    public function code(): string
    {
        return 'after_hours_files';
    }

    public function evaluate(RuleContext $context): ?FindingDraft
    {
        $now = $this->month($context)?->afterHoursFiles();

        if ($now === null || $now < (int) $context->setting('min_files', 10)) {
            return null;
        }

        $earlier = $context->history
            ->map(fn ($report) => HealthPosition::fromReport($report)?->afterHoursFiles())
            ->filter(fn ($v) => $v !== null);

        if ($earlier->isEmpty()) {
            return null;
        }

        $usual = $earlier->avg();
        $factor = (float) $context->setting('rise_factor', '2');

        if ($now < max(1, $usual) * $factor) {
            return null;
        }

        return new FindingDraft(
            rule: $this->code(),
            severity: 'low',
            title: __(':count patient files opened after hours', ['count' => $now]),
            explanation: __(':name opened :count patient files outside working hours in :period, against about :usual in earlier months. Ask what changed: a new night service, or files opened without patients.', [
                'name' => $context->institution->name, 'count' => $now, 'period' => period_text($context->report->period), 'usual' => (int) round($usual),
            ]),
            figures: ['after_hours_files' => $now, 'usual_before' => (int) round($usual)],
            period: $context->report->period,
        );
    }
}
