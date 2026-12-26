<?php

namespace App\Http\Controllers\Body;

use App\Http\Controllers\Controller;
use App\Models\Institution;
use App\Services\DailyService;
use App\Services\DrillThroughService;
use App\Services\HealthOverviewService;
use App\Support\BodyContext;
use App\Support\DayRange;
use App\Support\MonthRange;
use App\Support\Sector;
use EdutrustPay\Contract\Capability;
use Illuminate\Http\Request;

/**
 * The health console's own pages: the diseases the authorities must be told
 * about, over the months picked, and the pharmacies' stock. Only in a health panel.
 */
class HealthController extends Controller
{
    public function __construct(private HealthOverviewService $health) {}

    private function period(Request $request): string
    {
        $period = (string) $request->query('period', '');

        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) ? $period : \App\Support\ReportingState::lastFinishedMonth();
    }

    private function facilities()
    {
        abort_unless(Sector::isHealth(), 404);

        return Institution::query()->active()->where('type', Capability::HEALTH_TYPE)->orderBy('name')->get();
    }

    /**
     * How many facilities the disease tables are out of: one still being set up
     * is waited for by nobody, until it has sent one of the months shown.
     */
    private function waitedFor($facilities, array $positions): int
    {
        return $facilities->filter(fn (Institution $f) => $f->counts(array_filter($positions, fn ($byFacility) => isset($byFacility[$f->id])) !== []))->count();
    }

    public function diseases(Request $request)
    {
        $facilities = $this->facilities();
        $yearStart = BodyContext::currentBody()?->fiscal_year_start_month;
        $range = MonthRange::fromRequest($request, 'last_12', $yearStart);
        $months = $range->months();
        $period = $range->to;
        $positions = $this->health->positions($facilities, $months);

        // Disease by month: the cases and how many facilities reported them.
        $grid = [];
        foreach ($positions as $month => $byFacility) {
            foreach ($byFacility as $id => $h) {
                foreach ($h->notifiable() as $row) {
                    $grid[$row['disease']][$month]['cases'] = ($grid[$row['disease']][$month]['cases'] ?? 0) + (int) $row['cases'];
                    $grid[$row['disease']][$month]['at'][] = $facilities->firstWhere('id', $id)?->name;
                }
            }
        }
        ksort($grid);

        return view('body.health.diseases', [
            'period' => $period,
            'range' => $range,
            'yearStart' => $yearStart,
            'months' => $months,
            'grid' => $grid,
            'reportedBy' => array_map(fn ($byFacility) => count(array_filter($byFacility, fn ($h) => $h->activity !== null)), $positions),
            'facilityCount' => $this->waitedFor($facilities, $positions),
        ]);
    }

    /**
     * Day by day: what facilities send for each day once it has ended (contract
     * 1.10). Money only for those who may see the books.
     */
    public function days(Request $request, DailyService $daily, DrillThroughService $drill)
    {
        $facilities = $this->facilities();
        $range = DayRange::fromRequest($request);
        $by = in_array($request->query('by'), DayRange::GROUPS, true) ? $request->query('by') : $range->defaultGroup();
        $loaded = $daily->load($facilities, $range);

        // The diseases table keeps to a readable width: days become weeks, weeks months.
        $diseaseBy = $by;
        while ($diseaseBy !== 'month' && count($range->groups($diseaseBy)) > 16) {
            $diseaseBy = $diseaseBy === 'day' ? 'week' : 'month';
        }

        return view('body.health.days', [
            'range' => $range,
            'by' => $by,
            'groups' => ($loaded->grouped)($by),
            'diseaseGroups' => ($loaded->grouped)($diseaseBy),
            'facilities' => $facilities,
            'daily' => $loaded,
            'money' => $request->user()->can('finance.view'),
            // Each hospital's own pages for the same days, where its system has them.
            'ownLinks' => $facilities->mapWithKeys(fn ($f) => [$f->id => $drill->between($f, $range->from, $range->to, null, ['activity', 'stock', 'money'])])->all(),
        ]);
    }

    /**
     * The director's dashboard: the service in a few large charts, made to be
     * read at a glance and shown in a meeting (each section is a slide in
     * presentation mode). No money: activity, mothers, diseases, medicines.
     * Every chart leads on to the page behind it.
     */
    public function dashboard(Request $request)
    {
        $period = $this->period($request);
        $facilities = $this->facilities();
        $overview = $this->health->build($facilities, $period);
        $positions = $overview->positions;
        $months = $overview->months;
        $now = array_filter($positions[$period] ?? [], fn ($h) => $h->activity !== null);
        $monthly = fn ($f) => route('body.institutions.monthly', ['institution' => $f, 'period' => $period]);

        // Who sent each month: a row per facility, a cell per month: sent, only in part, or not sent.
        $sentGrid = $facilities->map(fn (Institution $f) => (object) [
            'institution' => $f,
            'months' => array_map(fn ($m) => ($positions[$m][$f->id] ?? null)?->activity === null ? null : ($overview->states[$f->id]->isWhole($m) ? 'sent' : 'part'), $months),
        ]);
        // A month sent only in part is not counted as sent, as on the tile above the chart.
        $reportedBy = array_map(fn ($i) => $sentGrid->filter(fn ($row) => $row->months[$i] === 'sent')->count(), array_keys($months));

        // The facilities side by side for the month, largest first; one that
        // did not report stays in the list with a dash, never as a zero.
        $compare = function (callable $figure) use ($facilities, $now, $monthly) {
            $rows = $facilities->map(fn (Institution $f) => ['name' => $f->name, 'value' => isset($now[$f->id]) ? $figure($now[$f->id]) : null, 'link' => $monthly($f)])
                ->sortByDesc(fn ($r) => $r['value'] ?? -INF)->values();

            return (object) ['categories' => $rows->pluck('name')->all(), 'values' => $rows->pluck('value')->all(), 'links' => $rows->pluck('link')->all()];
        };
        $sideBySide = [
            'outpatients' => $compare(fn ($h) => $h->outpatients()),
            'deliveries' => $compare(fn ($h) => $h->deliveries()),
            'occupancy' => $compare(fn ($h) => $h->occupancy()),
            'caesarean' => $compare(fn ($h) => $h->caesareanShare()),
        ];

        // The most common diagnoses across the service, from each facility's ten
        // most common; a diagnosis seen fewer than 5 times is counted as a place, not a number.
        $diagnoses = [];
        foreach ($now as $h) {
            foreach ($h->diagnoses() as $d) {
                $key = (string) ($d['code'] ?? $d['name'] ?? '');
                $diagnoses[$key] ??= ['code' => (string) ($d['code'] ?? ''), 'name' => (string) ($d['name'] ?? ''), 'cases' => 0, 'small' => 0, 'at' => 0];
                $diagnoses[$key]['at']++;
                if (! empty($d['fewer_than_5']) || ($d['cases'] ?? null) === null) {
                    $diagnoses[$key]['small']++;
                } else {
                    $diagnoses[$key]['cases'] += (int) $d['cases'];
                }
            }
        }
        $diagnoses = collect($diagnoses)->sortByDesc('cases')->take(10)->values();

        // Notifiable diseases, month by month.
        $diseases = [];
        foreach ($positions as $month => $byFacility) {
            foreach ($byFacility as $h) {
                foreach ($h->notifiable() as $row) {
                    $diseases[$row['disease']][$month] = ($diseases[$row['disease']][$month] ?? 0) + (int) $row['cases'];
                }
            }
        }
        ksort($diseases);
        // Whose cases are in that table: a month sent only in part is in it, so it is counted here, as on Disease alerts.
        $diseasesFrom = array_map(fn ($m) => count(array_filter($positions[$m] ?? [], fn ($h) => $h->activity !== null)), $months);

        // Essential drugs out: how many at each facility, each month; null where
        // the pharmacy part did not arrive.
        $stockGrid = $facilities->map(fn (Institution $f) => (object) [
            'institution' => $f,
            'months' => array_map(fn ($m) => ($p = $positions[$m][$f->id] ?? null) && $p->pharmacy !== null ? count($p->outOfStock()) : null, $months),
        ]);

        return view('body.health.dashboard', [
            'period' => $period,
            'health' => $overview,
            'months' => $months,
            'sentGrid' => $sentGrid,
            'reportedBy' => $reportedBy,
            'sideBySide' => $sideBySide,
            'diagnoses' => $diagnoses,
            'diseases' => $diseases,
            'diseasesFrom' => $diseasesFrom,
            'diseasesOf' => $this->waitedFor($facilities, $positions),
            'stockGrid' => $stockGrid,
        ]);
    }

    public function pharmacy(Request $request)
    {
        $period = $this->period($request);
        $facilities = $this->facilities();
        $overview = $this->health->build($facilities, $period);

        return view('body.health.pharmacy', [
            'period' => $period,
            'rows' => $overview->rows,
            'stockouts' => $overview->stockouts->groupBy(fn ($s) => $s->institution->id),
        ]);
    }
}
