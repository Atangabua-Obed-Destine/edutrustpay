<?php

namespace App\Console\Commands;

use App\Models\Finding;
use App\Models\Institution;
use App\Models\InstitutionCredential;
use App\Services\FindingEngine;
use App\Services\LeftBehind;
use App\Services\OpeningCashCheck;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * The staleness sweep.
 *
 * Everything else in the platform is triggered by something arriving. This is
 * the only thing triggered by something NOT arriving, which makes it the one
 * scheduled job that must never quietly stop running: if it does, the console
 * keeps showing the last known position and every institution looks fine.
 *
 * Run daily. Idempotent — a finding that is still true has its occurrence count
 * advanced rather than being raised again.
 */
class Sweep extends Command
{
    public const LAST_RUN_KEY = 'edutrustpay.sweep.last_run';

    protected $signature = 'edutrustpay:sweep {--dry-run : Report what would fire without writing findings}';

    protected $description = 'Check for institutions that have gone silent and raise findings.';

    public function handle(FindingEngine $engine): int
    {
        $active = Institution::withoutBodyScope()->reporting()->where('is_active', true)->count();

        if ($this->option('dry-run')) {
            return $this->dryRun($active);
        }

        $before = Finding::withoutBodyScope()->where('rule', 'not_reporting')->count();
        $started = now()->startOfSecond();

        $behind = app(LeftBehind::class)->pickUp();
        if ($behind > 0) {
            $this->line(sprintf('%d report(s) had arrived and were not read: they are read once more.', $behind));
        }

        $raised = $engine->sweep();

        $cash = app(OpeningCashCheck::class)->all();
        if ($cash->raised > 0 || $cash->closed > 0) {
            $this->line(sprintf('Cash from one month to the next: %d question(s) raised, %d closed because the months now agree.', $cash->raised, $cash->closed));
        }

        $retired = InstitutionCredential::expireRotated();

        if ($retired > 0) {
            $this->line(sprintf('%d replaced key(s) reached the end of their grace period and were retired.', $retired));
        }

        // Read by the operator's system health panel. A sweep that has stopped
        // running looks exactly like every institution being fine.
        Cache::forever(self::LAST_RUN_KEY, now()->toIso8601String());

        $new = Finding::withoutBodyScope()->where('rule', 'not_reporting')->count() - $before;

        $this->info(sprintf(
            'Swept %d active institution(s): %d silent, %d newly raised.',
            $active,
            $raised->count(),
            max(0, $new)
        ));

        if ($raised->isNotEmpty()) {
            $this->newLine();
            $this->table(
                ['Institution', 'Severity', 'Finding', 'Seen'],
                $raised->map(fn (Finding $f) => [
                    $f->institution->name,
                    $f->severity,
                    $f->title,
                    $f->occurrences,
                ])->all()
            );
        }

        $closed = Finding::withoutBodyScope()
            ->where('rule', 'not_reporting')
            ->where('status', Finding::EXPLAINED)
            ->whereNull('resolved_by')
            ->where('resolved_at', '>=', $started)
            ->count();

        if ($closed > 0) {
            // A report came, or it is not expected to send any more: the question itself says which.
            $this->line(sprintf('%d question(s) about silence were closed automatically.', $closed));
        }

        return self::SUCCESS;
    }

    /**
     * Show what would fire without writing anything.
     *
     * Worth having because the thresholds are a governance decision: somebody
     * will want to see what "35 days" actually catches before agreeing to it.
     */
    private function dryRun(int $active): int
    {
        $silent = Institution::withoutBodyScope()
            ->where('is_active', true)
            ->get()
            ->filter(fn (Institution $i) => $i->isSilent());

        $this->info(sprintf('%d of %d active institution(s) are past their threshold.', $silent->count(), $active));

        if ($silent->isNotEmpty()) {
            $this->table(
                ['Institution', 'Days silent', 'Threshold', 'Last period'],
                $silent->map(fn (Institution $i) => [
                    $i->name,
                    $i->daysSilent() ?? 'never reported',
                    $i->notReportingDays(),
                    $i->last_period_received ?? '—',
                ])->all()
            );
        }

        $this->comment('Nothing was written.');

        return self::SUCCESS;
    }
}
