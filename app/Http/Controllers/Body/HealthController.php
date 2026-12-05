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
use Illuminate\Support\Carbon;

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

        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) ? $period : Carbon::now()->subMonth()->format('Y-m');
    }

    private function facilities()
    {
        abort_unless(Sector::isHealth(), 404);

        return Institution::query()->active()->where('type', Capability::HEALTH_TYPE)->orderBy('name')->get();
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
            'facilityCount' => $facilities->count(),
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
