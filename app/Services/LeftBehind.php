<?php

namespace App\Services;

use App\Jobs\ProcessPeriodReport;
use App\Models\DaybookFiling;
use App\Models\PeriodReport;

/**
 * What arrived and was not looked at to the end: a job that failed three times
 * while the database was away, or was lost with the queue. The school was told that it
 * was received and does not send it again, so nobody would notice. Looked for
 * once a day. Doing it twice changes nothing.
 */
class LeftBehind
{
    /** Older ones have been tried every morning since, and need a person. */
    private const DAYS = 31;

    public function __construct(private DaybookCheck $daybooks) {}

    /** @return int  how many reports are read once more */
    public function pickUp(): int
    {
        $reports = PeriodReport::withoutBodyScope()
            ->whereNull('processed_at')
            ->whereBetween('received_at', [now()->subDays(self::DAYS), now()->subHour()])
            ->orderBy('received_at')->orderBy('id')->pluck('id');

        $reports->each(fn (int $id) => ProcessPeriodReport::dispatch($id));

        DaybookFiling::withoutBodyScope()->with(['institution' => fn ($q) => $q->withoutGlobalScopes()])
            ->where('is_current', true)->where('sequence', '>', 1)
            // Also when only the report came: what its question tells of the daybook can be another amount now.
            ->where(fn ($q) => $q->where('received_at', '>=', now()->subDays(self::DAYS))
                ->orWhereExists(fn ($report) => $report->selectRaw('1')->from('period_reports')
                    ->whereColumn('period_reports.institution_id', 'daybook_filings.institution_id')->whereColumn('period_reports.period', 'daybook_filings.period')
                    ->where('period_reports.received_at', '>=', now()->subDays(self::DAYS))))
            ->orderBy('id')->get()
            // One that cannot be looked at must not keep the others, or the rest of the morning, from it.
            ->each(function (DaybookFiling $filing): void {
                if ($filing->institution) {
                    rescue(fn () => $this->daybooks->look($filing->institution, $filing->period));
                }
            });

        return $reports->count();
    }
}
