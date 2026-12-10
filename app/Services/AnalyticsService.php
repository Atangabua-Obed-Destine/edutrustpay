<?php

namespace App\Services;

use App\Models\Body;
use App\Models\ComputedIndicator;
use App\Models\Indicator;
use App\Models\IndicatorDataset;
use App\Models\IndicatorSubmission;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * DHIS2-style analytics over a data set's months: any line or computed
 * indicator, for any facilities, month by month or over a range.
 *
 * Two rules keep it honest. A total is of the facilities that reported it,
 * and says so; a month nobody reported is empty, never zero. And a rate for
 * several facilities or months is worked out from their added-up numerator
 * and denominator, never by averaging rates, which would give a health
 * centre with ten births the weight of a hospital with three hundred.
 */
class AnalyticsService
{
    /**
     * Every numeric value of a data set for some months and facilities.
     *
     * @param  list<string>  $months
     * @param  list<int>  $institutionIds
     * @return array<int, array<string, array<int, string>>>  indicator id → period → institution id → value
     */
    public function matrix(IndicatorDataset $dataset, array $months, array $institutionIds): array
    {
        $rows = DB::table('indicator_values as v')
            ->join('indicator_submissions as s', 's.id', '=', 'v.indicator_submission_id')
            ->where('s.indicator_dataset_id', $dataset->id)
            ->where('s.is_current', true)
            ->whereIn('s.period', $months ?: ['-'])
            ->whereIn('s.institution_id', $institutionIds ?: [0])
            ->whereNotNull('v.value')
            ->get(['v.indicator_id', 's.period', 's.institution_id', 'v.value']);

        $matrix = [];
        foreach ($rows as $row) {
            $matrix[$row->indicator_id][$row->period][$row->institution_id] = (string) $row->value;
        }

        return $matrix;
    }

    /** What can be charted for a data set: its counts and numbers, then its computed indicators. */
    public function items(IndicatorDataset $dataset): Collection
    {
        $lines = $dataset->indicators()->where('is_active', true)->where('value_type', '!=', 'option')->get()
            ->map(fn (Indicator $i) => (object) ['key' => 'i'.$i->id, 'kind' => 'line', 'model' => $i, 'name' => $i->code.' · '.$i->name(), 'section' => $i->section(), 'unit' => null, 'isRate' => $i->overTime() === 'rate', 'over' => $i->overTime()]);
        $computed = ComputedIndicator::where('indicator_dataset_id', $dataset->id)->orderBy('sort_order')->get()
            ->map(fn (ComputedIndicator $c) => (object) ['key' => 'c'.$c->id, 'kind' => 'computed', 'model' => $c, 'name' => $c->name(), 'section' => __('Computed indicators'), 'unit' => $c->unit(), 'isRate' => true]);

        return $computed->concat($lines)->values();
    }

    /**
     * An item's value for some facilities over some months, or null when none
     * of them reported what it needs.
     *
     * @param  array<int, array<string, array<int, string>>>  $matrix
     * @param  array<string, int>  $codeToId
     * @param  list<int>  $institutionIds
     * @param  list<string>  $periods
     * @return array{value: ?float, from: int}  the value, and how many facilities it comes from
     */
    public function value(object $item, array $matrix, array $codeToId, array $institutionIds, array $periods): array
    {
        $sum = function (array $lineIds, int $institution, string $period) use ($matrix): ?string {
            $total = null;
            foreach ($lineIds as $id) {
                if (isset($matrix[$id][$period][$institution])) {
                    $total = bcadd($total ?? '0', $matrix[$id][$period][$institution], 6);
                }
            }

            return $total;
        };

        $from = [];

        if ($item->kind === 'line') {
            if ($item->isRate) {
                // A rate a facility sends (say bed occupancy) is not added up: show the range of it.
                $values = [];
                foreach ($institutionIds as $i) {
                    foreach ($periods as $p) {
                        if (isset($matrix[$item->model->id][$p][$i])) {
                            $values[] = (float) $matrix[$item->model->id][$p][$i];
                            $from[$i] = true;
                        }
                    }
                }

                return ['value' => $values ? round(array_sum($values) / count($values), 1) : null, 'from' => count($from), 'average' => true];
            }

            // Each facility's months read as the line reads over time (closing
            // stock is the last month's, opening the first's), then added up.
            $over = $item->over ?? 'sum';
            $total = null;
            foreach ($institutionIds as $i) {
                $mine = [];
                foreach ($periods as $p) {
                    if (($v = $sum([$item->model->id], $i, $p)) !== null) {
                        $mine[$p] = $v;
                    }
                }
                if ($mine === []) {
                    continue;
                }
                ksort($mine);
                $v = match ($over) {
                    'first' => reset($mine),
                    'last' => end($mine),
                    'average' => bcdiv(array_reduce($mine, fn ($c, $x) => bcadd($c, $x, 6), '0'), (string) count($mine), 6),
                    default => array_reduce($mine, fn ($c, $x) => bcadd($c, $x, 6), '0'),
                };
                $total = bcadd($total ?? '0', $v, 6);
                $from[$i] = true;
            }

            return ['value' => $total === null ? null : (float) $total, 'from' => count($from)];
        }

        // Computed: only facility-months that reported the denominator count, on both sides.
        $ids = fn (array $codes) => array_values(array_filter(array_map(fn ($c) => $codeToId[$c] ?? null, $codes)));
        $numeratorIds = $ids($item->model->numerator);
        $denominatorIds = $ids($item->model->denominator);
        $numerator = null;
        $denominator = null;

        foreach ($institutionIds as $i) {
            foreach ($periods as $p) {
                $d = $sum($denominatorIds, $i, $p);
                if ($d === null) {
                    continue;
                }
                $denominator = bcadd($denominator ?? '0', $d, 6);
                $numerator = bcadd($numerator ?? '0', $sum($numeratorIds, $i, $p) ?? '0', 6);
                $from[$i] = true;
            }
        }

        return ['value' => $item->model->rate($numerator, $denominator), 'from' => count($from)];
    }

    /**
     * Reporting, month by month: how many facilities were expected, how many
     * sent the data set, and how many by its due day.
     *
     * @param  list<string>  $months
     * @param  list<int>  $institutionIds
     * @return array<string, array{expected: int, reported: int, on_time: ?int}>
     */
    public function reporting(IndicatorDataset $dataset, array $months, array $institutionIds): array
    {
        $first = IndicatorSubmission::withoutGlobalScopes()
            ->where('indicator_dataset_id', $dataset->id)
            ->whereIn('period', $months)
            ->whereIn('institution_id', $institutionIds ?: [0])
            ->groupBy('institution_id', 'period')
            ->selectRaw('institution_id, period, MIN(submitted_at) as first_at')
            ->get()
            ->groupBy('period');

        return collect($months)->mapWithKeys(function (string $month) use ($first, $dataset, $institutionIds) {
            $sent = $first->get($month, collect());
            $deadline = $dataset->deadline($month);

            return [$month => [
                'expected' => count($institutionIds),
                'reported' => $sent->count(),
                'on_time' => $deadline ? $sent->filter(fn ($row) => \Illuminate\Support\Carbon::parse($row->first_at)->lte($deadline))->count() : null,
            ]];
        })->all();
    }

    /**
     * The levels beneath a body: its child bodies, each with the facilities in
     * its subtree, and those directly under it.
     *
     * @return Collection<int, object{key: string, name: string, ids: list<int>}>
     */
    public function levels(Body $under, Collection $institutions): Collection
    {
        $children = Body::withoutGlobalScopes()->where('parent_body_id', $under->id)->orderBy('name')->get();
        $paths = Body::withoutGlobalScopes()->whereIn('id', $institutions->pluck('body_id')->unique())->pluck('path', 'id');

        return $children->map(fn (Body $child) => (object) [
            'key' => 'b'.$child->id,
            'name' => $child->name,
            'ids' => $institutions->filter(fn ($i) => str_starts_with((string) ($paths[$i->body_id] ?? ''), $child->path))->pluck('id')->values()->all(),
        ])->push((object) [
            'key' => 'b'.$under->id.'-own',
            'name' => __('Directly under :name', ['name' => $under->name]),
            'ids' => $institutions->where('body_id', $under->id)->pluck('id')->values()->all(),
        ])->filter(fn ($level) => $level->ids !== [])->values();
    }
}
