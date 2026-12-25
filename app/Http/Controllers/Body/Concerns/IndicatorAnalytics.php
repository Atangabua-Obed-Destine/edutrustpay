<?php

namespace App\Http\Controllers\Body\Concerns;

use App\Models\AuditLog;
use App\Models\Body;
use App\Models\ComputedIndicator;
use App\Models\IndicatorDataset;
use App\Models\IndicatorSubmission;
use App\Services\AnalyticsService;
use App\Support\BodyContext;
use App\Support\Excel\Workbook;
use App\Support\FormCalendar;
use App\Support\FormPeriods;
use Illuminate\Http\Request;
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
        $range = FormPeriods::fromRequest($request, $dataset, 'last_12', $yearStart);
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
        $label = fn (string $m) => FormCalendar::shortName($range->frequency, $m);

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

        // The chart, and where each month or facility in it leads: a month opens
        // the form's figures for that month, a facility or district its own months.
        $series = [];
        $categories = array_map($label, $months);
        $here = ['dataset' => $dataset, 'item' => $item?->key] + $range->query();
        $links = array_map(fn ($m) => route('body.indicators.show', ['dataset' => $dataset, 'period' => $m]), $months);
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
                ? $levels->map(fn ($l) => ['name' => $l->name, 'value' => $value($l->ids, $months)['value'], 'unit' => str_ends_with($l->key, '-own') ? null : $l->key])
                : $institutions->map(fn ($i) => ['name' => $i->name, 'value' => $value([$i->id], $months)['value'], 'unit' => 'i'.$i->id]);
            $parts = $parts->sortByDesc(fn ($p) => $p['value'] ?? -INF)->values();
            $categories = $parts->pluck('name')->all();
            $links = $parts->map(fn ($p) => $p['unit'] ? route('body.indicators.analyse', $here + ['unit' => $p['unit'], 'view' => 'time']) : null)->all();
            $series = [['name' => $item?->name, 'values' => $parts->pluck('value')->all()]];
            $chartType = 'bar';
        }

        // Reporting: rates by month, and who sent what, when.
        $sent = IndicatorSubmission::withoutGlobalScopes()->where('indicator_dataset_id', $dataset->id)->whereIn('period', $months)->whereIn('institution_id', $ids ?: [0])
            ->groupBy('institution_id', 'period')->selectRaw('institution_id, period, MIN(submitted_at) as first_at')->get()
            ->groupBy('institution_id')->map(fn ($rows) => $rows->keyBy('period'));
        // One still being set up is not waited for, until it has given one of these months.
        $counted = $institutions->filter(fn ($i) => $i->counts($sent->has($i->id)));
        $settingUp = $institutions->count() - $counted->count();
        $reporting = $analytics->reporting($dataset, $months, $counted->pluck('id')->all());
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

        return compact('dataset', 'period', 'range', 'yearStart', 'months', 'unitName', 'unit', 'institutions', 'items', 'item', 'view', 'split', 'groups', 'total', 'series', 'categories', 'links', 'chartType', 'tooMany', 'decimals', 'reporting', 'sent', 'counted', 'settingUp', 'label', 'levels')
            + ['units' => $this->unitChoices($dataset)];
    }

    public function analyse(Request $request, IndicatorDataset $dataset)
    {
        return view('body.indicators.analyse', $this->analysis($request, $dataset) + [
            'computed' => ComputedIndicator::where('indicator_dataset_id', $dataset->id)->orderBy('sort_order')->get(),
            'owned' => in_array($dataset->body_id, BodyContext::scopeIds(), true),
        ]);
    }

    /** The table behind the chart as an Excel workbook, with the reporting rates beside it. */
    public function analyseCsv(Request $request, IndicatorDataset $dataset)
    {
        $a = $this->analysis($request, $dataset);
        AuditLog::log('indicator.analysis_exported', IndicatorDataset::class, $dataset->id, null, ['item' => $a['item']?->key, 'from' => $a['range']->from, 'period' => $a['period']]);

        $item = $a['item'];
        $name = $item ? $item->name.($item->unit ? ' ('.$item->unit.')' : '') : __('Analysis');
        $fmt = $a['decimals'] > 0 ? '#,##0.'.str_repeat('0', (int) $a['decimals']) : '#,##0';
        $num = fn ($v) => $v === null ? null : ['v' => (float) $v, 'fmt' => $fmt];
        $monthNames = array_map(fn ($m) => $a['dataset']->periodName($m), $a['months']);
        $w = statistics_words();
        $often = $a['range']->frequency === FormCalendar::MONTHLY;

        $book = new Workbook($name.' · '.$a['unitName'].' · '.$a['range']->span(), __('Analyse'));
        $book->about(
            $name,
            __(':dataset, for :unit over :months.', ['dataset' => $a['dataset']->name(), 'unit' => $a['unitName'], 'months' => $a['range']->span()]),
            [
                __('Figure') => $name,
                __('Form') => $a['dataset']->name().' ('.$a['dataset']->code.')',
                __('For') => $a['unitName'].' · '.$a['counted']->count().' '.($a['counted']->count() === 1 ? $w['one'] : $w['many']).($a['settingUp'] ? '. '.\App\Support\FigureAggregate::settingUpText($a['settingUp']) : ''),
                ($often ? __('Months') : __('When')) => $a['range']->span(),
                ($often ? __('Over all the months') : __('Over all of it')) => $a['total']['range']['value'] === null ? __('nothing sent') : \App\Http\Controllers\Body\IndicatorController::plain((string) $a['total']['range']['value']),
            ],
            array_values(array_filter([
                __('One row for each :one, one column for each :period, and all of them together in the last column.', $w + ['period' => FormCalendar::one($a['range']->frequency)]),
                $item?->isRate
                    ? __('This figure is a rate: each total is worked out again from the :many\' own figures added up, never by adding or averaging the :many\' rates.', $w)
                    : __('Totals add up the :many that sent the figure. :A_one that sent nothing is left empty, never counted as zero.', $w),
                $a['groups']->count() > 1 ? __(':Many are grouped by the level above them, each group with its own total in bold.', $w) : null,
                __('"Reporting" shows, :period by :period, how many of the :many expected sent their figures, and how many on time: read it before comparing two of them.', $w + ['period' => FormCalendar::one($a['range']->frequency)]),
            ])),
            [__('Table') => __('The figure :one by :one.', $w), __('Reporting') => __('How many :many sent their figures, and when.', $w)],
        );

        $s = $book->sheet(__('Table'));
        $s->heading($name.' — '.$a['unitName'], $a['range']->span(), count($a['months']) + 3);
        $s->header(array_merge([__(':One', $w), __('Level')], $monthNames, [$often ? __('All the months') : $a['range']->length()]));
        foreach ($a['groups'] as $group) {
            foreach ($group->rows as $row) {
                $s->row(array_merge([$row->institution->name, (string) $group->name], array_map($num, $row->months), [$num($row->total)]));
            }
            if ($group->name) {
                $s->row(array_merge([__('Total').' · '.$group->name, (string) $group->name], array_map($num, $group->months), [$num($group->total)]), 'total');
            }
        }
        $s->row(array_merge([__('Total').' · '.$a['unitName'], ''], array_map(fn ($t) => $num($t['value']), $a['total']['months']), [$num($a['total']['range']['value'])]), 'total');
        $s->widths(array_merge([34, 20], array_fill(0, count($a['months']), 12), [14]));
        $s->finish(1, filter: false);

        $r = $book->sheet(__('Reporting'));
        $r->heading(__('Reporting'), $a['unitName'].' · '.$a['range']->span(), 5);
        $r->header([$often ? __('Month') : __('When'), __('Expected'), __('Sent'), __('Sent (%)'), __('On time')]);
        foreach ($a['reporting'] as $month => $rep) {
            $r->row([
                $a['dataset']->periodName((string) $month), $rep['expected'], $rep['reported'],
                $rep['expected'] ? ['v' => $rep['reported'] / $rep['expected'], 'fmt' => '0%'] : null,
                $a['dataset']->due_day ? $rep['on_time'] : ['v' => __('no deadline set'), 'muted' => true],
            ]);
        }
        $r->widths([16, 12, 12, 12, 16]);
        $r->finish(1, filter: false, portrait: true);

        $file = Workbook::filename($a['dataset']->code, $item ? $item->key : 'analysis', $a['range']->from === $a['period'] ? $a['period'] : $a['range']->from.'-to-'.$a['period']);

        return $book->download($file);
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
