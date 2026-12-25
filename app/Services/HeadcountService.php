<?php

namespace App\Services;

use App\Models\Headcount;
use App\Models\PeriodReport;
use App\Models\StaffMember;
use EdutrustPay\Contract\Capability;
use Illuminate\Support\Facades\DB;

/**
 * Copies the people part of a school's current report into the two tables the
 * pages over all the schools read: its pupils and staff counted (headcounts)
 * and its staff list (staff_members).
 *
 * Only the report that stands for the month is copied, and copying it again
 * replaces its rows, so the tables never hold two versions of one month.
 */
class HeadcountService
{
    /** @param  array<string, mixed>|null  $payload  the report's payload, when the caller has it decoded */
    public function record(PeriodReport $report, ?array $payload = null): void
    {
        // An older version arriving late changes nothing: a newer one stands.
        if (! $report->is_current) {
            return;
        }

        $operational = ($payload ?? $report->decodedPayload())['operational'] ?? [];
        $students = $report->declares(Capability::STUDENTS) ? ($operational['students'] ?? null) : null;
        $staff = $report->declares(Capability::STAFF) ? ($operational['staff'] ?? null) : null;
        $fees = $report->declares(Capability::FEES) ? ($operational['fees'] ?? null) : null;

        $keep = ['body_id' => $report->body_id, 'institution_id' => $report->institution_id, 'period_report_id' => $report->id, 'period' => $report->period];

        $counts = [
            // The number sent beside the fees is the same count, from before
            // the report carried its classes.
            'pupils' => $students['total'] ?? ($report->declares(Capability::ENROLMENT) ? ($operational['enrolment'] ?? null) : null),
            // Reports from before the classes name the school year beside the fees.
            'session' => ($session = $students['session'] ?? $fees['session'] ?? null) === null ? null : mb_substr((string) $session, 0, 120),
            'classes' => $students === null ? null : array_map(fn ($c) => ['name' => (string) $c['level'], 'pupils' => (int) $c['students']], $students['by_class'] ?? []),
            'never_charged' => $fees['students']['not_charged'] ?? null,
            'staff' => $staff['total'] ?? null,
            'departments' => $staff === null ? null : array_map(fn ($d) => ['name' => $d['name'] === null ? null : (string) $d['name'], 'staff' => (int) $d['staff']], $staff['by_department'] ?? []),
        ];

        DB::transaction(function () use ($report, $keep, $counts, $staff) {
            $of = fn (string $model) => $model::withoutBodyScope()->where('institution_id', $report->institution_id)->where('period', $report->period);
            $of(StaffMember::class)->delete();
            $of(Headcount::class)->delete();

            if ($counts['pupils'] === null && $counts['staff'] === null) {
                return;
            }

            Headcount::create($keep + $counts);

            $now = now();
            $people = array_map(fn ($p) => $keep + [
                'number' => $p['number'] ?? null,
                'name' => (string) $p['name'],
                'department' => $p['department'] ?? null,
                'designation' => $p['designation'] ?? null,
                'name_key' => StaffMember::nameKey((string) $p['name']),
                'number_key' => StaffMember::numberKey($p['number'] ?? null),
                'created_at' => $now,
                'updated_at' => $now,
            ], $staff['people'] ?? []);

            foreach (array_chunk($people, 60) as $rows) {
                StaffMember::insert($rows);
            }
        });
    }
}
