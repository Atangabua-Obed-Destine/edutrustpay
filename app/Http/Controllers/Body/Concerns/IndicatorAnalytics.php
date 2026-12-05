<?php

namespace App\Http\Controllers\Body\Concerns;

use App\Models\AuditLog;
use App\Models\Body;
use App\Models\ComputedIndicator;
use App\Models\IndicatorDataset;
use App\Models\IndicatorSubmission;
use App\Services\AnalyticsService;
use App\Support\BodyContext;
use App\Support\MonthRange;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Analyse: what a DHIS2 user does in the data visualiser. Pick a line or a
 * computed indicator, for any part of the service, over the months picked: a
 * chart over time, a chart comparing facilities or districts, the reporting
 * rates, and always the table behind it, to read, print or download.
 */
trait IndicatorAnalytics
{
    /** @return array<string, mixed> */
    private function analysis(Request $request, IndicatorDataset $dataset): array
    {
        $this->visibleOrAbort($dataset);
        $analytics = app(AnalyticsService::class);
        $yearStart = BodyContext::currentBody()?->fiscal_year_start_month;
        $range = MonthRange::fromRequest($request, 'last_12', $yearStart);
        $months = $range->months();
        $period = $range->to;
        [$unitName, $institutions] = $this->orgUnit($request, $dataset);
        $ids = $institutions->pluck('id')->all();

        $items = $analytics->items($dataset);
        $view = in_array($request->query('view'), ['time', 'units', 'reporting'], true) ? $request->query('view') : 'time';
        $split = in_array($request->query('split'), ['none', 'level', 'facility'], true) ? $request->query('split') : 'none';
        $item = $items->firstWhere('key', (string) $request->query('item')) ?? $items->first();
        $matrix = $analytics->matrix($dataset, $months, $ids);
        $codeToId = $dataset->indicators()->pluck('id', 'code')->all();
        $decimals = $item ? ($item->kind === 'computed' ? $item->model->decimals : ($item->isRate ? 1 : 0)) : 0;
        $label = fn (string $m) => Carbon::createFromFormat('Y-m-d', $m.'-01')->translatedFormat('M y');

        // The levels under the chosen part of the service, for subtotals and splits.
        $unit = (string) $request->query('unit', '');
        $under = str_starts_with($unit, 'b') ? Body::withoutGlobalScopes()->find((int) substr($unit, 1)) : BodyContext::currentBody();
        $levels = $under && ! str_starts_with($unit, 'i') ? $analytics->levels($under, $institutions) : collect();

        $value = fn (array $who, array $periods) => $item ? $analytics->value($item, $matrix, $codeToId, $who, $periods) : ['value' => null, 'from' => 0];

        // The table: every facility, month by month, under its level, with subtotals.
        $groups = ($levels->count() > 1 ? $levels : collect([(object) ['key' => 'all', 'name' => null, 'ids' => $ids]]))
            ->map(fn ($level) => (object) [
                'name' => $level->name,
                'rows' => $institutions->whereIn('id', $level->ids)->sortBy('name')->map(fn ($i) => (object) [
                    'institution' => $i,
                    'months' => array_map(fn ($m) => $value([$i->id], [$m])['value'], $months),
                    'total' => $value([$i->id], $months)['value'],
                ])->values(),
                'months' => array_map(fn ($m) => $value($level->ids, [$m])['value'], $months),
                'total' => $value($level->ids, $months)['value'],
            ]);
        $total = ['months' => array_map(fn ($m) => $value($ids, [$m]), $months), 'range' => $value($ids, $months)];

        // The chart.
        $series = [];
        $categories = array_map($label, $months);
        $tooMany = false;
        $chartType = 'column';

        if ($view === 'time') {
            if ($split === 'none') {
                $series = [['name' => $unitName, 'values' => array_map(fn ($t) => $t['value'], $total['months'])]];
            } else {
                $parts = $split === 'level' ? $levels->map(fn ($l) => ['name' => $l->name, 'ids' => $l->ids]) : $institutions->sortBy('name')->map(fn ($i) => ['name' => $i->name, 'ids' => [$i->id]]);
                // The chart draws those with figures, the most reported first: four
                // facilities that sent nothing would leave it empty above a full table.
                $parts = $parts->map(fn ($p) => $p + ['values' => array_map(fn ($m) => $value($p['ids'], [$m])['value'], $months)])
                    ->filter(fn ($p) => collect($p['values'])->contains(fn ($v) => $v !== null))
                    ->sortByDesc(fn ($p) => collect($p['values'])->filter(fn ($v) => $v !== null)->count())->values();
                $tooMany = $parts->count() > 4;
                $series = $parts->take(4)->map(fn ($p) => ['name' => $p['name'], 'values' => $p['values']])->values()->all();
                $chartType = 'line';
            }
            if ($item?->isRate && $split === 'none') {
                $chartType = 'line';
            }
        } elseif ($view === 'units') {
            $parts = $split === 'level' && $levels->count() > 1
                ? $levels->map(fn ($l) => ['name' => $l->name, 'value' => $value($l->ids, $months)['value']])
                : $institutions->map(fn ($i) => ['name' => $i->name, 'value' => $value([$i->id], $months)['value']]);
            $parts = $parts->sortByDesc(fn ($p) => $p['value'] ?? -INF)->values();
            $categories = $parts->pluck('name')->all();
            $series = [['name' => $item?->name, 'values' => $parts->pluck('value')->all()]];
            $chartType = 'bar';
        }

        // Reporting: rates by month, and who sent what, when.
        $reporting = $analytics->reporting($dataset, $months, $ids);
        $sent = IndicatorSubmission::withoutGlobalScopes()->where('indicator_dataset_id', $dataset->id)->whereIn('period', $months)->whereIn('institution_id', $ids ?: [0])
            ->groupBy('institution_id', 'period')->selectRaw('institution_id, period, MIN(submitted_at) as first_at')->get()
            ->groupBy('institution_id')->map(fn ($rows) => $rows->keyBy('period'));
        if ($view === 'reporting') {
            $chartType = 'line';
            $series = [
                ['name' => __('Reported'), 'values' => array_map(fn ($r) => $r['expected'] ? round($r['reported'] / $r['expected'] * 100, 1) : null, array_values($reporting))],
            ];
            if ($dataset->due_day) {
                $series[] = ['name' => __('On time'), 'values' => array_map(fn ($r) => $r['expected'] ? round($r['on_time'] / $r['expected'] * 100, 1) : null, array_values($reporting))];
            }
            $decimals = 0;
        }

        return compact('dataset', 'period', 'range', 'yearStart', 'months', 'unitName', 'unit', 'institutions', 'items', 'item', 'view', 'split', 'groups', 'total', 'series', 'categories', 'chartType', 'tooMany', 'decimals', 'reporting', 'sent', 'label', 'levels')
            + ['units' => $this->unitChoices($dataset)];
    }

    public function analyse(Request $request, IndicatorDataset $dataset)
    {
        return view('body.indicators.analyse', $this->analysis($request, $dataset) + [
            'computed' => ComputedIndicator::where('indicator_dataset_id', $dataset->id)->orderBy('sort_order')->get(),
            'owned' => in_array($dataset->body_id, BodyContext::scopeIds(), true),
        ]);
    }

    /** The table behind the chart, for Excel. */
    public function analyseCsv(Request $request, IndicatorDataset $dataset)
    {
        $a = $this->analysis($request, $dataset);
        AuditLog::log('indicator.analysis_exported', IndicatorDataset::class, $dataset->id, null, ['item' => $a['item']?->key, 'from' => $a['range']->from, 'period' => $a['period']]);
        $plain = fn ($v) => $v === null ? '' : (string) $v;

        return response()->streamDownload(function () use ($a, $plain) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [$a['item']?->name.($a['item']?->unit ? ' ('.$a['item']->unit.')' : ''), $a['unitName']]);
            fputcsv($out, array_merge([__('Facility'), __('Level')], $a['months'], [$a['range']->length()]));
            foreach ($a['groups'] as $group) {
                foreach ($group->rows as $row) {
                    fputcsv($out, array_merge([$row->institution->name, $group->name], array_map($plain, $row->months), [$plain($row->total)]));
                }
                if ($group->name) {
                    fputcsv($out, array_merge([__('Total'), $group->name], array_map($plain, $group->months), [$plain($group->total)]));
                }
            }
            fputcsv($out, array_merge([__('Total'), ''], array_map(fn ($t) => $plain($t['value']), $a['total']['months']), [$plain($a['total']['range']['value'])]));
            fclose($out);
        }, $a['dataset']->code.'-'.($a['item'] ? preg_replace('/[^A-Za-z0-9._-]/', '', $a['item']->key) : 'analysis').'-'.($a['range']->from === $a['period'] ? '' : $a['range']->from.'_').$a['period'].'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function usualComputed(IndicatorDataset $dataset)
    {
        $this->ownedOrAbort($dataset);
        $added = ComputedIndicator::addUsual($dataset);

        return back()->with('success', trans_choice('{0}The usual indicators are already here.|{1}1 indicator added.|[2,*]:count indicators added.', $added, ['count' => $added]));
    }

    public function storeComputed(Request $request, IndicatorDataset $dataset)
    {
        $this->ownedOrAbort($dataset);
        $codes = $dataset->indicators()->pluck('code')->all();
        $data = $request->validate([
            'code' => ['required', 'string', 'max:64', 'regex:/^[A-Z0-9][A-Z0-9._-]{0,63}$/', Rule::unique('computed_indicators', 'code')->where('indicator_dataset_id', $dataset->id)],
            'name_en' => ['required', 'string', 'max:200'],
            'name_fr' => ['required', 'string', 'max:200'],
            'numerator' => ['required', 'string', 'max:1000'],
            'denominator' => ['required', 'string', 'max:1000'],
            'factor' => ['required', Rule::in([1, 100, 1000, 10000, 100000])],
            'unit_en' => ['nullable', 'string', 'max:60'],
        ]);
        $split = fn (string $text) => array_values(array_filter(array_map('trim', preg_split('/[\s,+]+/', strtoupper($text)))));

        foreach (['numerator', 'denominator'] as $side) {
            if ($unknown = array_diff($split($data[$side]), $codes)) {
                throw \Illuminate\Validation\ValidationException::withMessages([$side => __('Not lines of this data set: :codes', ['codes' => implode(', ', $unknown)])]);
            }
        }

        ComputedIndicator::create([
            'indicator_dataset_id' => $dataset->id, 'code' => $data['code'], 'name_en' => $data['name_en'], 'name_fr' => $data['name_fr'],
            'numerator' => $split($data['numerator']), 'denominator' => $split($data['denominator']), 'factor' => (int) $data['factor'],
            'decimals' => (int) $data['factor'] >= 1000 ? 0 : 1, 'unit_en' => $data['unit_en'] ?? null,
            'sort_order' => (int) ComputedIndicator::where('indicator_dataset_id', $dataset->id)->max('sort_order') + 10,
        ]);

        return back()->with('success', __('Indicator added.'));
    }

    public function deleteComputed(IndicatorDataset $dataset, ComputedIndicator $computed)
    {
        $this->ownedOrAbort($dataset);
        abort_unless($computed->indicator_dataset_id === $dataset->id, 404);
        $computed->delete();

        return redirect()->route('body.indicators.analyse', $dataset)->with('success', __('Indicator removed.'));
    }
}
