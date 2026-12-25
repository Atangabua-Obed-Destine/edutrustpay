<?php

namespace App\Http\Controllers\Body;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Services\VersionComparison;
use App\Support\InstitutionType;
use Illuminate\Http\Request;

/**
 * What changed in a month a school sent more than once: two of its versions,
 * figure by figure. Money, so it needs "See the money" as well.
 */
class MonthVersionsController extends Controller
{
    public function __invoke(Request $request, Institution $institution, string $period, VersionComparison $comparison)
    {
        abort_unless(preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) === 1 && InstitutionType::isSchool($institution->type), 404);

        $versions = $institution->periodReports()->with('lines')->where('period', $period)->orderByDesc('sequence')->get()
            ->each(fn (PeriodReport $report) => $report->setRelation('institution', $institution));
        abort_if($versions->isEmpty(), 404);

        $chosen = fn (string $key) => is_numeric($request->query($key)) ? $versions->firstWhere('sequence', (int) $request->query($key)) : null;

        $after = $chosen('to') ?? $versions->firstWhere('is_current', true) ?? $versions->first();
        $before = $chosen('from') ?? $comparison->nearestDifferent($versions, $after);

        // Older first, whichever way round they were picked.
        if ($before && $before->sequence > $after->sequence) {
            [$before, $after] = [$after, $before];
        }

        $sections = $before && ! $before->is($after) ? $comparison->compare($before, $after) : [];

        AuditLog::viewed(Institution::class, $institution->id, array_filter([
            'period' => $period, 'view' => 'versions', 'from' => $before?->sequence, 'to' => $after->sequence,
        ]), $institution->body_id);

        return view('body.institutions.versions', [
            'institution' => $institution,
            'period' => $period,
            'versions' => $versions,
            'before' => $before,
            'after' => $after,
            'sections' => $sections,
            'changes' => $comparison->changes($sections),
        ]);
    }
}
