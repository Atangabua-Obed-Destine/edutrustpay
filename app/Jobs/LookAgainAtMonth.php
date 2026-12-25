<?php

namespace App\Jobs;

use App\Findings\Rules\FinalRestatedRule;
use App\Models\PeriodReport;
use App\Services\CarriedTotalsCheck;
use App\Services\FindingEngine;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The daybook of a month came again with other entries.
 *
 * It arrives after the report of the same night, and can show that a closed
 * month whose report looked untouched, but for totals carried through it, was
 * changed itself. Safe to retry: the same figures ask nothing twice.
 */
class LookAgainAtMonth implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public int $institutionId, public string $period) {}

    public function handle(FindingEngine $findings, CarriedTotalsCheck $carried): void
    {
        $report = PeriodReport::withoutBodyScope()->with('institution')
            ->where('institution_id', $this->institutionId)->where('period', $this->period)->where('is_current', true)->first();

        if ($report?->status === 'final') {
            $findings->evaluateReport($report, [FinalRestatedRule::class]);
            $carried->around($report);
        }
    }
}
