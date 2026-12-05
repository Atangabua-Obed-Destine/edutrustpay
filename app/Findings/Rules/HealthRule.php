<?php

namespace App\Findings\Rules;

use App\Findings\Rule;
use App\Findings\RuleContext;
use App\Support\HealthPosition;
use EdutrustPay\Contract\Capability;

/**
 * Shared by the rules about health facilities: they read the facility's month
 * from the four health parts of contract 1.5, and say nothing about anything
 * that is not a health facility or a part it does not send.
 */
abstract class HealthRule implements Rule
{
    public function stage(): string
    {
        return self::STAGE_REPORT;
    }

    protected function month(RuleContext $context): ?HealthPosition
    {
        if ($context->institution->type !== Capability::HEALTH_TYPE) {
            return null;
        }

        return HealthPosition::fromReport($context->report);
    }
}
