<?php

namespace App\Services;

use App\Models\IndicatorDataset;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Support\HealthPosition;
use App\Support\ReportingState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What a diocesan health director reads first: who has reported this month,
 * the service's patients, births and deaths over a year, the diseases the
 * authorities must be told about, and the essential drugs that ran out. Each
 * figure says how many facilities it comes from; none is a total of whoever
 * happened to send.
 */
class HealthOverviewService
{
    /** The figures a year's trend is drawn for, as HealthPosition reads them. */
    public const TRENDS = ['outpatients', 'admissions', 'deliveries', 'deaths', 'maternal_deaths'];

    /**
     * @return list<string>  the twelve months up to and including $period, oldest first
     */
    public function months(string $period, int $count = 12): array
    {
        $end = Carbon::createFromFormat('Y-m-d', $period.'-01');

        return collect(range($count - 1, 0))->map(fn ($i) => $end->copy()->subMonthsNoOverflow($i)->format('Y-m'))->all();
    }

    /**
     * Each facility's month, for several months.
     *
     * @param  Collection<int, Institution>  $institutions
     * @param  list<string>  $months
     * @return array<string, array<int, HealthPosition>>  by period, then institution id
     */
    public function positions(Collection $institutions, array $months): array
    {
        $out = array_fill_keys($months, []);

        PeriodReport::query()
            ->whereIn('institution_id', $institutions->pluck('id'))
            ->whereIn('period', $months)
            ->where('is_current', true)
            ->get()
            ->each(function (PeriodReport $report) use (&$out) {
                if ($position = HealthPosition::fromReport($report)) {
                    $out[$report->period][$report->institution_id] = $position;
                }
            });

        return $out;
    }

    /** @param  Collection<int, Institution>  $institutions */
    public function build(Collection $institutions, string $period): object
    {
        $facilities = $institutions->where('type', \EdutrustPay\Contract\Capability::HEALTH_TYPE)->values();
        $months = $this->months($period);
        $positions = $this->positions($facilities, $months);
        $now = $positions[$period] ?? [];
        $withActivity = array_filter($now, fn (HealthPosition $h) => $h->activity !== null);

        $figure = fn (HealthPosition $h, string $key) => match ($key) {
            'outpatients' => $h->outpatients(),
            'deliveries' => $h->deliveries(),
            default => $h->count($key),
        };

        // A year, month by month: the total and how many facilities it comes from.
        $trends = [];
        foreach (self::TRENDS as $key) {
            $trends[$key] = array_map(function (string $month) use ($positions, $key, $figure) {
                $sent = array_filter($positions[$month], fn (HealthPosition $h) => $h->activity !== null);

                return ['period' => $month, 'value' => $sent ? (float) array_sum(array_map(fn ($h) => (int) $figure($h, $key), $sent)) : null, 'from' => count($sent)];
            }, $months);
        }

        // Beds used across the service: all nights spent over all nights available.
        $beds = array_sum(array_map(fn ($h) => (int) $h->count('beds'), $withActivity));
        $days = (int) date('t', (int) strtotime($period.'-01'));
        $occupancy = $beds > 0 ? (int) round(array_sum(array_map(fn ($h) => (int) $h->count('bed_days'), $withActivity)) / ($beds * $days) * 100) : null;

        $previous = $positions[$months[count($months) - 2] ?? ''] ?? [];

        $alerts = [];
        foreach ($now as $id => $h) {
            foreach ($h->notifiable() as $disease) {
                $before = collect(($previous[$id] ?? null)?->notifiable() ?? [])->firstWhere('disease', $disease['disease']);
                $alerts[] = (object) ['institution' => $facilities->firstWhere('id', $id), 'disease' => $disease['disease'], 'cases' => (int) $disease['cases'], 'last_month' => $before ? (int) $before['cases'] : (($previous[$id] ?? null)?->activity === null ? null : 0)];
            }
        }

        $stockouts = [];
        foreach ($now as $id => $h) {
            foreach ($h->pharmacy ? $h->outOfStock() : [] as $drug) {
                // How many months running, counting back from this one.
                $running = 0;
                foreach (array_reverse($months) as $month) {
                    if (! in_array($drug, ($positions[$month][$id] ?? null)?->outOfStock() ?? [], true)) {
                        break;
                    }
                    $running++;
                }
                $stockouts[] = (object) ['institution' => $facilities->firstWhere('id', $id), 'drug' => $drug, 'months' => $running];
            }
        }

        // Who is late is ReportingState's answer, as on the list of facilities and
        // in the bubble. The counts below it say something else: from how many
        // facilities the figures come, a month sent only in part included.
        $states = ReportingState::forMany($facilities);
        // One still being set up is waited for by nobody, until it sends something.
        $expected = $facilities->filter(fn (Institution $i) => $i->counts(isset($now[$i->id])))->count();

        return (object) [
            'facilities' => $facilities,
            'states' => $states,
            'reporting' => $this->reporting($facilities, $period, $states),
            'months' => $months,
            'positions' => $positions,
            'rows' => $facilities->map(fn (Institution $i) => (object) ['institution' => $i, 'month' => $now[$i->id] ?? null]),
            'reported' => count($withActivity),
            'stock_reported' => count(array_filter($now, fn (HealthPosition $h) => $h->pharmacy !== null)), // the pharmacy part is sent on its own
            'expected' => $expected,
            'totals' => collect(self::TRENDS)->mapWithKeys(fn ($k) => [$k => $withActivity ? array_sum(array_map(fn ($h) => (int) $figure($h, $k), $withActivity)) : null])->all(),
            'occupancy' => $occupancy,
            'trends' => $trends,
            'alerts' => collect($alerts)->sortByDesc('cases')->values(),
            'stockouts' => collect($stockouts)->sortByDesc('months')->values(),
            // Health forms and health facilities only: a school given the same form is counted in its own panel.
            'statistics' => IndicatorDataset::query()->where('is_active', true)->orderBy('code')->get()
                ->filter(fn (IndicatorDataset $d) => $d->madeFor() !== \App\Support\Sector::SCHOOLS)
                ->map(fn (IndicatorDataset $d) => (object) ['dataset' => $d, 'completeness' => app(IndicatorService::class)->completeness($d, $d->periodOf($period), $d->assignedInstitutions()->whereIn('id', $institutions->pluck('id'))->values())])
                ->filter(fn ($row) => $row->completeness['institutions']->isNotEmpty())->values(),
        ];
    }

    /**
     * Who sent the month, whom to call, and the short line under the figure.
     *
     * @param  Collection<int, Institution>  $facilities
     * @param  Collection<int, ReportingState>  $states
     */
    private function reporting(Collection $facilities, string $period, Collection $states): object
    {
        $reporting = app(OverviewService::class)->reporting($facilities, $period, __('health facility'), __('health facilities'), $states);
        $calls = $reporting->toCall->count();

        [$reporting->tone, $reporting->line] = match (true) {
            $calls > 0 => ['warn', trans_choice('{1}1 still to call|[2,*]:count still to call', $calls, ['count' => $calls])],
            // A month still running, or before their first one: nobody owes it.
            $reporting->expected === 0 => ['muted', $reporting->headline?->text],
            $reporting->received === $reporting->expected => ['good', __('Every facility has reported.')],
            $reporting->received === 0 => ['muted', __('Due by :date.', ['date' => ReportingState::dueBy()])],
            default => ['muted', __('The others have until :date.', ['date' => ReportingState::dueBy()])],
        };

        return $reporting;
    }
}
