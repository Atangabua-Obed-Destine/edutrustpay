<?php

use App\Models\PeriodReport;
use App\Services\HeadcountService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Fills the two people tables from the reports already here, so the new pages
 * open with every month the schools have sent rather than starting empty.
 *
 * Reads the current reports a few at a time and writes only to the two new
 * tables. Safe to run again: each report replaces its own rows. A report that
 * cannot be read is passed over and noted in the log; it must not stop an
 * update of the console.
 */
return new class extends Migration
{
    public function up(): void
    {
        $service = app(HeadcountService::class);

        PeriodReport::withoutBodyScope()
            ->where('is_current', true)
            ->select(['id', 'institution_id', 'body_id', 'period', 'is_current', 'capabilities', 'enrolment', 'payload'])
            ->chunkById(50, function ($reports) use ($service) {
                foreach ($reports as $report) {
                    try {
                        $service->record($report);
                    } catch (\Throwable $e) {
                        Log::warning('Headcount not filled for report '.$report->id.': '.$e->getMessage());
                    }
                }
            });
    }

    public function down(): void
    {
        DB::table('staff_members')->delete();
        DB::table('headcounts')->delete();
    }
};
