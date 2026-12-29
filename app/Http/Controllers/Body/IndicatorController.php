<?php

namespace App\Http\Controllers\Body;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Body;
use App\Models\Indicator;
use App\Models\IndicatorDataset;
use App\Models\IndicatorDatasetAssignment;
use App\Models\IndicatorSubmission;
use App\Models\Institution;
use App\Services\IndicatorService;
use App\Support\BodyContext;
use App\Support\FormCalendar;
use App\Support\FormPeriods;
use App\Support\Sector;
use EdutrustPay\Contract\Indicators;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Statistics: the indicators a body defines and its institutions report.
 *
 * A health director defines datasets of indicators, assigns them to the
 * facilities beneath him or to the few running a project, sees who has
 * reported for the month and who to call, reads the totals with their trends,
 * downloads them, and types in the figures of a facility with no computer.
 * An education secretary does the same for her schools, with forms of her own.
 *
 * Each panel is about its own institutions (IndicatorService::formsSeen and
 * institutionsSeen): the schools panel never lists a health form, and the
 * Ministry's sets and the DHIS2 codes are only in the health panel.
 */
class IndicatorController extends Controller
{
    use Concerns\IndicatorAnalytics;

    public function __construct(private IndicatorService $indicators) {}

    /**
     * The months a report covers: a range picked as on Analyse, or the one
     * month an older link (or the month button) names; for a form filled less
     * often, one quarter, term or school year, or the last few.
     */
    private function months(Request $request, IndicatorDataset $dataset): FormPeriods
    {
        return FormPeriods::fromRequest($request, $dataset, 'last_month', BodyContext::currentBody()?->fiscal_year_start_month);
    }

    /**
     * The month most recently finished, unless one is chosen. For a form
     * filled once a quarter, a term or a year, the one holding that month.
     */
    private function period(Request $request, ?IndicatorDataset $dataset = null): string
    {
        $period = (string) $request->query('period', '');
        $period = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) ? $period : \App\Support\ReportingState::lastFinishedMonth();

        return $dataset ? $dataset->periodOf($period) : $period;
    }

    /** A dataset this body may change: its own or one below it, never one handed down, and one this panel lists. */
    private function ownedOrAbort(IndicatorDataset $dataset): void
    {
        abort_unless(in_array($dataset->body_id, BodyContext::scopeIds(), true) || BodyContext::isSuperAdmin(), 403);
        abort_if(! BodyContext::isSuperAdmin() && ! $this->isListed($dataset), 404);
    }

    private function visibleOrAbort(IndicatorDataset $dataset): void
    {
        abort_unless($this->isListed($dataset), 404);
    }

    private function isListed(IndicatorDataset $dataset): bool
    {
        return $this->indicators->formsSeen()->contains('id', $dataset->id);
    }

    /** The panel a form is made in, kept on it: a schools form is for schools. */
    private static function madeIn(): ?string
    {
        return in_array(Sector::panel(), [Sector::SCHOOLS, Sector::HEALTH], true) ? Sector::panel() : null;
    }

    public function index(Request $request)
    {
        $period = $this->period($request);

        $datasets = $this->indicators->formsSeen()->map(fn (IndicatorDataset $d) => (object) [
            'dataset' => $d,
            // A termly form is counted for the term holding the month shown.
            'period' => $d->periodOf($period),
            'completeness' => $this->indicators->completeness($d, $d->periodOf($period), $this->indicators->institutionsSeen($d)),
        ]);

        return view('body.indicators.index', [
            'period' => $period,
            'datasets' => $datasets,
            'canManage' => auth()->user()->can('indicator.manage'),
            'health' => Sector::isHealth(),
        ]);
    }

    public function create()
    {
        return view('body.indicators.dataset-form', ['dataset' => new IndicatorDataset(['period_type' => 'monthly', 'is_active' => true])]);
    }

    public function store(Request $request)
    {
        $data = $this->validatedDataset($request);
        $body = BodyContext::currentBody();
        abort_unless($body, 403);

        $dataset = IndicatorDataset::withoutGlobalScopes()->create($data + ['body_id' => $body->id, 'period_type' => FormCalendar::MONTHLY, 'sector' => self::madeIn()]);

        return redirect()->route('body.indicators.show', $dataset)->with('success', __(':Form created. Add its :lines, then choose who reports it.', statistics_words()));
    }

    public function edit(IndicatorDataset $dataset)
    {
        $this->ownedOrAbort($dataset);

        return view('body.indicators.dataset-form', ['dataset' => $dataset]);
    }

    public function update(Request $request, IndicatorDataset $dataset)
    {
        $this->ownedOrAbort($dataset);
        $data = $this->validatedDataset($request, $dataset);

        // A code that has been reported against stays as it is: reports name it.
        if ($dataset->submissions()->exists()) {
            unset($data['code']);
        }

        // A form from before forms were kept apart is given to the panel that claims it.
        if ($request->boolean('this_panel_only') && $dataset->madeFor() === null) {
            $data['sector'] = self::madeIn();
        }

        $dataset->update($data);

        return redirect()->route('body.indicators.show', $dataset)->with('success', __('Saved.'));
    }

    private function validatedDataset(Request $request, ?IndicatorDataset $dataset = null): array
    {
        $body = BodyContext::currentBody();

        $data = $request->validate([
            'code' => ['required', 'string', 'max:64', 'regex:'.Indicators::CODE,
                Rule::unique('indicator_datasets', 'code')->where('body_id', $dataset->body_id ?? $body?->id)->ignore($dataset?->id)],
            'name_en' => ['required', 'string', 'max:200'],
            'name_fr' => ['required', 'string', 'max:200'],
            'is_active' => ['boolean'],
            'dhis2_code' => ['nullable', 'string', 'max:64'],
            'due_day' => ['nullable', 'integer', 'min:1', 'max:28'],
            'dhis2_coc_map' => ['nullable', 'json'],
            'period_type' => ['nullable', Rule::in(FormCalendar::ALL)],
        ], ['code.regex' => __('Use capitals, digits, dots, dashes or underscores, such as :example.', ['example' => Sector::isHealth() ? 'CHS-MONTHLY' : 'PUPILS-MONTHLY'])]);

        $map = filled($data['dhis2_coc_map'] ?? null) ? json_decode($data['dhis2_coc_map'], true) : null;

        if ($map !== null && (! is_array($map) || array_filter($map, fn ($v, $k) => ! is_string($k) || ! is_string($v), ARRAY_FILTER_USE_BOTH))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['dhis2_coc_map' => __('A map of our cells to DHIS2 codes, such as {"m.lt1": "M_LT1", "default": "default"}.')]);
        }

        $data = ['dhis2_coc_map' => $map, 'due_day' => filled($data['due_day'] ?? null) ? (int) $data['due_day'] : null, 'is_active' => $request->boolean('is_active')] + $data;

        // The schools panel does not show the DHIS2 codes: what is not on the form is not wiped by it.
        foreach (['dhis2_code', 'dhis2_coc_map', 'period_type'] as $key) {
            if (! $request->has($key)) {
                unset($data[$key]);
            }
        }
        if (isset($data['period_type']) && $dataset?->exists && $data['period_type'] !== $dataset->period_type) {
            $this->mayChangeHowOften($dataset, $data['period_type']);
        }

        return array_filter($data, fn ($v, $k) => $k !== 'period_type' || $v !== null, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * How often a form is filled may change only while no figure is in. A
     * figure is kept under the last month of what it stands for, so a term's
     * absences would become August's, and August's a whole year's.
     */
    private function mayChangeHowOften(IndicatorDataset $dataset, string $to): void
    {
        $fail = fn (string $message) => throw \Illuminate\Validation\ValidationException::withMessages(['period_type' => $message]);

        $in = IndicatorSubmission::withoutGlobalScopes()->where('indicator_dataset_id', $dataset->id)->min('period');
        if ($in) {
            $fail(__('Figures are already in for :when, so this cannot change any more. Make a new :form for the other calendar.', ['when' => $dataset->periodName((string) $in)] + statistics_words()));
        }

        $line = $dataset->indicators()->get()->first(fn (Indicator $line) => ! array_key_exists($line->frequency ?? FormCalendar::MONTHLY, FormCalendar::lineOptions($to)));
        if ($line) {
            $fail(__('":line" has its own "How often" that does not fit. Change that :line_word first.', ['line' => $line->name(), 'line_word' => statistics_words()['line']]));
        }
    }

    /**
     * Load the CHS starter datasets: the monthly statistics most health
     * services collect, and an example project set.
     */
    /**
     * The starter sets a body can load. The Ministry's RMA 2026 (district
     * hospitals and CMAs, by the 5th) waits to be assigned to the facilities
     * piloting it, and leaves out its money part (VIII.4): the director wants
     * statistics, not finances, unless he decides otherwise.
     */
    private const STARTERS = [
        'chs' => ['file' => 'chs-indicators-starter.json', 'skip' => [], 'due_day' => null, 'assign_first' => true, 'sector' => Sector::HEALTH],
        'rma2-2026' => ['file' => 'rma2-2026-starter.json', 'skip' => ['RMA2-2026-FIN'], 'due_day' => 5, 'assign_first' => false, 'sector' => Sector::HEALTH],
        // An example a secretariat changes to suit it: nobody's official form, and given to no school until it says so.
        'schools-example' => ['file' => 'schools-example-form.json', 'skip' => [], 'due_day' => null, 'assign_first' => false, 'sector' => Sector::SCHOOLS],
    ];

    /** A set is offered, and loaded, only in the panel it is for. */
    private static function starterOrAbort(string $which): array
    {
        $starter = self::STARTERS[$which] ?? abort(404);
        abort_unless($starter['sector'] === Sector::panel(), 404);

        return $starter;
    }

    public function starter(Request $request)
    {
        $body = BodyContext::currentBody();
        abort_unless($body, 403);

        $which = (string) $request->input('set', 'chs');
        $starter = self::starterOrAbort($which);
        $seed = json_decode((string) file_get_contents(database_path('data/'.$starter['file'])), true);
        $made = 0;

        DB::transaction(function () use ($seed, $starter, $body, $which, &$made) {
        foreach (array_values(array_filter($seed['datasets'], fn ($set) => ! in_array($set['code'], $starter['skip'], true))) as $i => $set) {
            $dataset = IndicatorDataset::withoutGlobalScopes()->firstOrCreate(
                ['body_id' => $body->id, 'code' => $set['code']],
                ['starter' => $which, 'sector' => $starter['sector'], 'name_en' => $set['name_en'], 'name_fr' => $set['name_fr'], 'period_type' => $set['period_type'] ?? 'monthly', 'due_day' => $starter['due_day'], 'is_active' => true]
            );

            if (! $dataset->wasRecentlyCreated) {
                continue;
            }

            $made++;

            foreach ($set['indicators'] as $order => $row) {
                self::createStarterLine($dataset, $row, ($order + 1) * 10);
            }
            \App\Models\ComputedIndicator::addUsual($dataset);

            // The service-wide set goes to every health facility beneath the body (never to its
            // schools: IndicatorDataset::suits); a project set waits to be assigned.
            if ($i === 0 && $starter['assign_first']) {
                IndicatorDatasetAssignment::create(['indicator_dataset_id' => $dataset->id, 'body_id' => $body->id]);
            }

            $this->starterRules($dataset);
        }
        });

        if ($made) {
            AuditLog::log('indicator.starter_loaded', IndicatorDataset::class, null, null, ['set' => $which, 'datasets' => $made]);
        }

        if ($which === 'schools-example') {
            return ($form = IndicatorDataset::withoutGlobalScopes()->where('body_id', $body->id)->where('code', $seed['datasets'][0]['code'])->first())
                ? redirect()->route('body.indicators.show', $form)->with('success', $made
                    ? __('The example form is here. It is only an example, and no school has it yet. Change its name and its lines to what you want to ask, then choose below which schools fill it.')
                    : __('The example form is already here.'))
                : redirect()->route('body.indicators.index');
        }

        if ($which === 'rma2-2026') {
            return redirect()->route('body.indicators.index')->with('success', $made
                ? __('The Ministry\'s RMA 2026 is loaded: activities, mothers and newborns, causes, malaria, deaths, laboratory and staff, and the medicines and tracer products. Assign it to the facilities that will report it. Its money part is left out.')
                : __('The RMA 2026 sets are already here.'));
        }

        return redirect()->route('body.indicators.index')->with('success', $made
            ? __('The starter datasets are loaded. The monthly statistics go to every facility; assign the project set to the facilities running it.')
            : __('The starter datasets are already here.'));
    }

    /** A starter row as an indicator's attributes. */
    private static function starterAttributes(array $row): array
    {
        return [
            'code' => $row['code'],
            'name_en' => $row['name_en'],
            'name_fr' => $row['name_fr'],
            'section_en' => $row['section_en'] ?? null,
            'section_fr' => $row['section_fr'] ?? null,
            'value_type' => $row['value_type'],
            'scale' => $row['value_type'] === 'number' ? (int) ($row['scale'] ?? 0) : null,
            'disaggregation' => $row['disaggregation'],
            'breakdown' => $row['disaggregation'] === 'custom' ? self::normalBreakdown($row['breakdown'] ?? []) : null,
            'options' => $row['value_type'] === 'option' ? ($row['options'] ?? []) : null,
            'frequency' => $row['frequency'] ?? 'monthly',
            'rule' => $row['rule'] ?? null,
        ] + (isset($row['over_months']) ? ['over_months' => $row['over_months']] : []);
    }

    /** A starter line, remembering how it looked so a later revision knows whether it was edited. */
    private static function createStarterLine(IndicatorDataset $dataset, array $row, int $order): Indicator
    {
        $attributes = self::starterAttributes($row);

        return Indicator::create($attributes + [
            'indicator_dataset_id' => $dataset->id,
            'dhis2_code' => $row['dhis2_code'] ?? null,
            'starter_fingerprint' => (new Indicator($attributes))->fingerprint(),
            'sort_order' => $order,
            'is_active' => true,
        ]);
    }

    /** What changes a line's shape: figures already sent are read by it. */
    private const SHAPE = ['value_type', 'scale', 'disaggregation', 'breakdown', 'options', 'frequency'];

    /**
     * What a revised starter would change in this body: datasets and lines
     * to add, lines to update (only those the director has not edited), and
     * lines kept as they are. Nothing is ever deleted.
     *
     * @return array{new_datasets: list<array>, add: list<array>, update: list<array>, kept: list<array>, unchanged: int}
     */
    private function starterPlan(\App\Models\Body $body, string $which): array
    {
        $starter = self::STARTERS[$which];
        $seed = json_decode((string) file_get_contents(database_path('data/'.$starter['file'])), true);
        $plan = ['new_datasets' => [], 'add' => [], 'update' => [], 'kept' => [], 'unchanged' => 0];

        foreach ($seed['datasets'] as $set) {
            if (in_array($set['code'], $starter['skip'], true)) {
                continue;
            }

            $dataset = IndicatorDataset::withoutGlobalScopes()->where('body_id', $body->id)->where('code', $set['code'])->with('indicators')->first();

            if (! $dataset) {
                $plan['new_datasets'][] = ['set' => $set, 'count' => count($set['indicators'])];

                continue;
            }

            if ($dataset->starter !== $which) {
                $plan['kept'][] = ['dataset' => $dataset, 'line' => null, 'why' => __('built here, not loaded from this set')];

                continue;
            }

            $lines = $dataset->indicators->keyBy('code');

            foreach ($set['indicators'] as $row) {
                $wanted = new Indicator(self::starterAttributes($row));
                $line = $lines->get($row['code']);

                if (! $line) {
                    $plan['add'][] = ['dataset' => $dataset, 'row' => $row];
                } elseif ($line->fingerprint() === $wanted->fingerprint()) {
                    $plan['unchanged']++;
                } elseif ($line->starter_fingerprint !== $line->fingerprint()) {
                    $plan['kept'][] = ['dataset' => $dataset, 'line' => $line, 'why' => __('changed here')];
                } else {
                    $changed = array_values(array_filter(array_keys(self::starterAttributes($row)), fn ($f) => $line->{$f} != $wanted->{$f}));
                    $shape = array_intersect($changed, self::SHAPE);

                    if ($shape && \App\Models\IndicatorValue::where('indicator_id', $line->id)->exists()) {
                        $plan['kept'][] = ['dataset' => $dataset, 'line' => $line, 'why' => __('figures already sent, so its form stays')];
                    } else {
                        $plan['update'][] = ['dataset' => $dataset, 'line' => $line, 'row' => $row, 'changed' => $changed];
                    }
                }
            }
        }

        return $plan;
    }

    public function starterUpdate(string $set)
    {
        $body = BodyContext::currentBody();
        abort_unless($body, 404);
        self::starterOrAbort($set);

        return view('body.indicators.starter-update', ['set' => $set, 'plan' => $this->starterPlan($body, $set)]);
    }

    public function applyStarterUpdate(string $set)
    {
        $body = BodyContext::currentBody();
        abort_unless($body, 404);
        self::starterOrAbort($set);
        $plan = $this->starterPlan($body, $set);

        DB::transaction(function () use ($plan, $body, $set) {
            foreach ($plan['new_datasets'] as $new) {
                $dataset = IndicatorDataset::withoutGlobalScopes()->create(['body_id' => $body->id, 'code' => $new['set']['code'], 'starter' => $set, 'sector' => self::STARTERS[$set]['sector'], 'name_en' => $new['set']['name_en'], 'name_fr' => $new['set']['name_fr'], 'period_type' => $new['set']['period_type'] ?? 'monthly', 'due_day' => self::STARTERS[$set]['due_day'], 'is_active' => true]);
                foreach ($new['set']['indicators'] as $order => $row) {
                    self::createStarterLine($dataset, $row, ($order + 1) * 10);
                }
                \App\Models\ComputedIndicator::addUsual($dataset);
            }

            foreach ($plan['add'] as $add) {
                self::createStarterLine($add['dataset'], $add['row'], (int) $add['dataset']->indicators()->max('sort_order') + 10);
            }

            foreach ($plan['update'] as $update) {
                $attributes = self::starterAttributes($update['row']);
                $update['line']->update($attributes + ['starter_fingerprint' => (new Indicator($attributes))->fingerprint()]);
            }
        });

        AuditLog::log('indicator.starter_updated', IndicatorDataset::class, null, null, [
            'set' => $set, 'datasets_added' => count($plan['new_datasets']), 'lines_added' => count($plan['add']), 'lines_updated' => count($plan['update']), 'lines_kept' => count($plan['kept']),
        ]);

        return redirect()->route('body.indicators.index')->with('success', __('Updated from the Ministry\'s set: :added lines added, :updated updated, :kept left as they are here.', [
            'added' => count($plan['add']) + collect($plan['new_datasets'])->sum('count'), 'updated' => count($plan['update']), 'kept' => count($plan['kept']),
        ]));
    }

    /**
     * The checks a monthly health set usually carries, as DHIS2 validation
     * rules: a part never more than its whole.
     */
    private function starterRules(IndicatorDataset $dataset): void
    {
        $codes = $dataset->indicators()->get()->keyBy('code');

        foreach ([
            ['MAL.POS', '<=', 'MAL.TESTED'], ['HIV.POS', '<=', 'HIV.TESTED'], ['MAT.CS', '<=', 'MAT.DELIV'],
            ['OPD.NEW', '<=', 'OPD.ALL'], ['DTH.MATERNAL', '<=', 'DTH.ALL'], ['DTH.U5', '<=', 'DTH.ALL'],
            ['DTH.NEONATAL', '<=', 'DTH.U5'], ['MAL.SEVERE', '<=', 'MAL.CASES'],
            // Not live births against deliveries: twins break it. Not ANC4
            // against ANC1 either: "4th visit or more" counts every later visit,
            // by women whose first visit was months ago, so it is no part of
            // this month's first visits. Compare them over a year, as the
            // computed indicator "ANC4 against ANC1" does.
            ['MAT.LBW', '<=', 'MAT.LIVEBIRTH'],
        ] as [$left, $op, $right]) {
            if ($codes->has($left) && $codes->has($right)) {
                \App\Models\IndicatorValidationRule::create(['indicator_dataset_id' => $dataset->id, 'left_indicator_id' => $codes[$left]->id, 'operator' => $op, 'right_indicator_id' => $codes[$right]->id]);
            }
        }
    }

    public function storeRule(Request $request, IndicatorDataset $dataset)
    {
        $this->ownedOrAbort($dataset);
        // A check compares figures; an option is not a figure.
        $ids = $dataset->indicators()->where('value_type', '!=', 'option')->pluck('id')->all();

        $data = $request->validate([
            'left_indicator_id' => ['required', 'integer', Rule::in($ids)],
            'operator' => ['required', Rule::in(array_keys(\App\Models\IndicatorValidationRule::OPERATORS))],
            'right_indicator_id' => ['required', 'integer', Rule::in($ids), 'different:left_indicator_id'],
        ]);

        $rule = $dataset->validationRules()->create($data + ['is_active' => true]);
        AuditLog::log('indicator.rule_added', IndicatorDataset::class, $dataset->id, null, ['rule' => $rule->load(['left', 'right'])->sentence()]);

        return back()->with('success', __('Rule added. It is checked on every month sent from now on, and on the months already in.'));
    }

    public function deleteRule(IndicatorDataset $dataset, \App\Models\IndicatorValidationRule $rule)
    {
        $this->ownedOrAbort($dataset);
        abort_unless($rule->indicator_dataset_id === $dataset->id, 404);
        AuditLog::log('indicator.rule_removed', IndicatorDataset::class, $dataset->id, ['rule' => $rule->load(['left', 'right'])->sentence()], null);
        $rule->delete();

        return back()->with('success', __('Rule removed.'));
    }

    /**
     * Which org unit a report is for: a whole body (and everything beneath it)
     * or one facility, as chosen; the current body by default.
     *
     * @return array{0: string, 1: \Illuminate\Support\Collection}  label, institutions
     */
    private function orgUnit(Request $request, IndicatorDataset $dataset): array
    {
        $all = $this->indicators->institutionsSeen($dataset);
        // A person held to one school reads its report, under its own name and not the body's.
        if (auth()->user()?->institution_id !== null && $all->count() === 1) {
            return [$all->first()->name, $all];
        }
        $choice = (string) $request->query('unit', '');

        if (str_starts_with($choice, 'i') && ($one = $all->firstWhere('id', (int) substr($choice, 1)))) {
            return [$one->name, collect([$one])];
        }

        if (str_starts_with($choice, 'b') && in_array((int) substr($choice, 1), BodyContext::scopeIds(), true)) {
            $body = Body::withoutGlobalScopes()->find((int) substr($choice, 1));
            $ids = Body::withoutGlobalScopes()->where('path', 'like', $body->path.'%')->pluck('id')->all();

            return [$body->name, $all->filter(fn ($i) => in_array($i->body_id, $ids, true))->values()];
        }

        return [BodyContext::currentBody()?->name ?? __('All'), $all];
    }

    /**
     * DHIS2's Data Set Report: every indicator of the dataset, section by
     * section, with its sex and age columns, added up for one org unit and month.
     * Printable: "enter once, print for everybody".
     */
    public function report(Request $request, IndicatorDataset $dataset)
    {
        $this->visibleOrAbort($dataset);
        $range = $this->months($request, $dataset);
        $months = $range->months();
        $period = $range->to;
        [$unitName, $institutions] = $this->orgUnit($request, $dataset);
        $ids = $institutions->pluck('id');

        // Reporting: facilities for one month; facility-months for several.
        $completeness = $this->indicators->completeness($dataset, $period, $institutions);
        $sent = IndicatorSubmission::withoutGlobalScopes()->where('indicator_dataset_id', $dataset->id)->whereIn('period', $months)
            ->where('is_current', true)->whereIn('institution_id', $ids->all() ?: [0])->get(['institution_id', 'period'])
            ->unique(fn ($s) => $s->institution_id.'|'.$s->period);
        // One still being set up is not waited for, until it has given one of these months.
        $asked = $institutions->filter(fn (Institution $i) => $i->counts($sent->contains('institution_id', $i->id)))->count();

        return view('body.indicators.report', [
            'dataset' => $dataset,
            'period' => $period,
            'range' => $range,
            'months' => $months,
            'yearStart' => BodyContext::currentBody()?->fiscal_year_start_month,
            'unitName' => $unitName,
            'unit' => (string) $request->query('unit', ''),
            'indicators' => $dataset->indicators()->where('is_active', true)->get(),
            'totals' => $this->indicators->totalsOver($dataset, $months, $ids),
            'expected' => $asked * count($months),
            'reported' => $sent->count(),
            // How many different ones that is: 5 reports of 27 can come from two of nine.
            'gave' => $sent->unique('institution_id')->count(),
            'asked' => $asked,
            'settingUp' => $ids->count() - $asked,
            'onTime' => count($months) === 1 && $completeness['deadline'] ? $completeness['first']->only($ids->all())->filter(fn ($at) => $at->lte($completeness['deadline']))->count() : null,
            // DHIS2 is the health service's: the schools panel says nothing about it.
            'unmapped' => Sector::isSchools() ? [] : $this->indicators->dhis2Values($dataset, $period, $institutions)['unmapped'],
            'dhis2' => ! Sector::isSchools(),
            'units' => $this->unitChoices($dataset),
            // The same form for the same dates in each facility's own system, where it has it.
            'ownLinks' => $this->ownStatistics($dataset, $institutions, $range),
        ]);
    }

    /**
     * Links to each facility's own statistics page for this data set and these
     * months, where its system takes dates (PosInnova's oversight pages).
     *
     * @return list<object{institution: Institution, url: string}>
     */
    private function ownStatistics(IndicatorDataset $dataset, $institutions, FormPeriods $range): array
    {
        $from = $range->from.'-01';
        $to = min(Carbon::createFromFormat('!Y-m', $range->to)->endOfMonth()->format('Y-m-d'), local_time(now(), 'Y-m-d'));
        $drill = app(\App\Services\DrillThroughService::class);

        return $institutions->map(function (Institution $institution) use ($drill, $dataset, $from, $to) {
            $link = collect($drill->between($institution, $from, $to, null, ['statistics']))
                ->first(fn ($l) => str_contains($l->url, '/statistics/'.rawurlencode($dataset->code).'?'));

            return $link ? (object) ['institution' => $institution, 'url' => $link->url] : null;
        })->filter()->values()->all();
    }

    /** Bodies and facilities a report can be run for. */
    private function unitChoices(IndicatorDataset $dataset): array
    {
        $seen = $this->indicators->institutionsSeen($dataset);
        if (auth()->user()?->institution_id !== null && $seen->count() === 1) {
            return ['' => $seen->first()->name];
        }
        $choices = ['' => __('Everything I oversee')];

        foreach (Body::withoutGlobalScopes()->whereIn('id', BodyContext::scopeIds() ?: [0])->orderBy('path')->get() as $body) {
            $choices['b'.$body->id] = str_repeat('· ', (int) $body->depth).$body->name;
        }

        foreach ($seen as $institution) {
            $choices['i'.$institution->id] = '— '.$institution->name;
        }

        return $choices;
    }

    /**
     * The month as a DHIS2 data value set: JSON for the DHIS2 API, or DHIS2's
     * CSV import layout. Codes are DHIS2 codes where set (import with
     * idScheme=CODE), the console's own otherwise.
     */
    public function dhis2(Request $request, IndicatorDataset $dataset, string $format)
    {
        $this->visibleOrAbort($dataset);
        abort_unless(in_array($format, ['json', 'csv'], true) && ! Sector::isSchools(), 404);
        $range = $this->months($request, $dataset);
        $period = $range->to;
        [, $institutions] = $this->orgUnit($request, $dataset);

        // DHIS2 holds months: several months are exported as each month's values, never as a total.
        $rows = [];
        $unmapped = ['orgUnits' => [], 'dataElements' => [], 'cells' => []];
        foreach ($range->months() as $month) {
            $one = $this->indicators->dhis2Values($dataset, $month, $institutions);
            $rows = array_merge($rows, $one['rows']);
            foreach ($one['unmapped'] as $key => $list) {
                $unmapped[$key] = array_values(array_unique(array_merge($unmapped[$key] ?? [], $list)));
            }
        }

        AuditLog::log('indicator.dhis2_exported', IndicatorDataset::class, $dataset->id, null, ['from' => $range->from, 'period' => $period, 'format' => $format, 'values' => count($rows)]);

        $name = ($dataset->dhis2_code ?: $dataset->code).'-'.($range->from === $period ? '' : str_replace('-', '', $range->from).'_').str_replace('-', '', $period);

        if ($format === 'json') {
            // Import with idScheme=CODE, or UID where UIDs were entered as the codes.
            // A non-standard "unmapped" key lists what was left out; DHIS2 ignores it.
            return response()->json(array_filter([
                'dataSet' => $dataset->dhis2_code,
                'period' => $range->from === $period ? str_replace('-', '', $period) : null,
                'completeDate' => local_time(now(), 'Y-m-d'),
                'dataValues' => $rows,
            ], fn ($v) => $v !== null) + ['unmapped' => $unmapped], 200, ['Content-Disposition' => 'attachment; filename="'.$name.'.json"'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['dataelement', 'period', 'orgunit', 'categoryoptioncombo', 'attributeoptioncombo', 'value', 'storedby', 'lastupdated', 'comment', 'followup']);
            foreach ($rows as $row) {
                fputcsv($out, [$row['dataElement'], $row['period'], $row['orgUnit'], $row['categoryOptionCombo'], '', $row['value'], 'edutrustpay', local_time(now(), 'Y-m-d'), '', 'false']);
            }
            fclose($out);
        }, $name.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function show(Request $request, IndicatorDataset $dataset)
    {
        $this->visibleOrAbort($dataset);
        $period = $this->period($request, $dataset);
        $body = BodyContext::currentBody();
        $completeness = $this->indicators->completeness($dataset, $period, $this->indicators->institutionsSeen($dataset));

        return view('body.indicators.show', [
            'dataset' => $dataset->load(['indicators', 'assignments.body', 'assignments.institution']),
            'period' => $period,
            'completeness' => $completeness,
            'owned' => in_array($dataset->body_id, BodyContext::scopeIds(), true),
            'bodies' => Body::withoutGlobalScopes()->whereIn('id', BodyContext::scopeIds() ?: [0])->orderBy('path')->get(),
            'institutions' => Institution::query()->reporting()->where('is_active', true)->orderBy('name')->get(),
            'currentBody' => $body,
            'rules' => $dataset->validationRules()->with(['left', 'right'])->get(),
            'breaches' => $completeness['submissions']->map(fn ($s) => count($this->indicators->violations($s, $dataset))),
        ]);
    }

    /** Who reports this dataset: whole bodies, or named institutions for a project. */
    public function assign(Request $request, IndicatorDataset $dataset)
    {
        $this->ownedOrAbort($dataset);
        $scope = BodyContext::scopeIds();

        $data = $request->validate([
            'bodies' => ['array'], 'bodies.*' => ['integer', Rule::in($scope)],
            'institutions' => ['array'], 'institutions.*' => ['integer'],
        ]);

        $institutions = Institution::query()->reporting()->whereIn('id', $data['institutions'] ?? [])->pluck('id')->all();

        // Only what this page shows is replaced: a school given the form stays when
        // the health panel saves its facilities, and one in another deanery too.
        $shown = Institution::query()->pluck('id')->all();
        $dataset->assignments()->where(fn ($q) => $q->whereIn('body_id', $scope ?: [0])->orWhereIn('institution_id', $shown ?: [0]))->delete();

        foreach ($data['bodies'] ?? [] as $bodyId) {
            IndicatorDatasetAssignment::create(['indicator_dataset_id' => $dataset->id, 'body_id' => $bodyId]);
        }

        foreach ($institutions as $institutionId) {
            IndicatorDatasetAssignment::create(['indicator_dataset_id' => $dataset->id, 'institution_id' => $institutionId]);
        }

        AuditLog::log('indicator.assigned', IndicatorDataset::class, $dataset->id, null, ['bodies' => $data['bodies'] ?? [], 'institutions' => $institutions]);

        return back()->with('success', Sector::isSchools()
            ? __('Saved. The form can be filled in for these schools now.')
            : __('Saved. Facilities see the change the next time their system fetches its indicators.'));
    }

    public function createIndicator(IndicatorDataset $dataset)
    {
        $this->ownedOrAbort($dataset);

        return view('body.indicators.indicator-form', [
            'dataset' => $dataset,
            'indicator' => new Indicator(['value_type' => 'integer', 'disaggregation' => 'none', 'is_active' => true, 'sort_order' => ($dataset->indicators()->max('sort_order') ?? 0) + 10]),
        ]);
    }

    public function storeIndicator(Request $request, IndicatorDataset $dataset)
    {
        $this->ownedOrAbort($dataset);
        $dataset->indicators()->create($this->validatedIndicator($request, $dataset));

        return redirect()->route('body.indicators.show', $dataset)->with('success', __(':Line added.', statistics_words()));
    }

    public function editIndicator(IndicatorDataset $dataset, Indicator $indicator)
    {
        $this->ownedOrAbort($dataset);
        abort_unless($indicator->indicator_dataset_id === $dataset->id, 404);

        return view('body.indicators.indicator-form', ['dataset' => $dataset, 'indicator' => $indicator]);
    }

    public function updateIndicator(Request $request, IndicatorDataset $dataset, Indicator $indicator)
    {
        $this->ownedOrAbort($dataset);
        abort_unless($indicator->indicator_dataset_id === $dataset->id, 404);
        $data = $this->validatedIndicator($request, $dataset, $indicator);

        // Once reported, the code and the shape of a value stay: old figures are read by them.
        if ($indicator->exists && \App\Models\IndicatorValue::where('indicator_id', $indicator->id)->exists()) {
            unset($data['code'], $data['value_type'], $data['disaggregation'], $data['breakdown'], $data['frequency']);

            // Options may be renamed or added to, never taken away: old answers are read by them.
            $kept = array_column($data['options'] ?? [], 'code');
            if ($indicator->value_type === 'option' && array_diff(array_column($indicator->options ?? [], 'code'), $kept)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['options' => __(':Many have answered with these options, so each one stays. You may rename them or add more.', statistics_words())]);
            }
        }

        $indicator->update($data);

        return redirect()->route('body.indicators.show', $dataset)->with('success', __('Saved.'));
    }

    private function validatedIndicator(Request $request, IndicatorDataset $dataset, ?Indicator $indicator = null): array
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:64', 'regex:'.Indicators::CODE,
                Rule::unique('indicators', 'code')->where('indicator_dataset_id', $dataset->id)->ignore($indicator?->id)],
            'name_en' => ['required', 'string', 'max:200'],
            'name_fr' => ['required', 'string', 'max:200'],
            'section_en' => ['nullable', 'string', 'max:120'],
            'section_fr' => ['nullable', 'string', 'max:120'],
            'value_type' => ['required', Rule::in(Indicators::VALUE_TYPES)],
            'scale' => ['nullable', 'required_if:value_type,number', 'integer', 'min:0', 'max:'.Indicators::MAX_SCALE],
            'disaggregation' => ['required', Rule::in(Indicators::DISAGGREGATIONS)],
            'by_sex' => ['nullable', 'boolean'],
            'by_pregnancy' => ['nullable', 'boolean'],
            'age_groups' => ['nullable', 'string', 'max:2000'],
            'options' => ['nullable', 'required_if:value_type,option', 'string', 'max:4000'],
            'frequency' => ['nullable', Rule::in(array_keys(FormCalendar::lineOptions($dataset->period_type ?: FormCalendar::MONTHLY)))],
            'over_months' => ['nullable', Rule::in(Indicator::OVER_MONTHS)],
            'rule' => ['nullable', 'json'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'dhis2_code' => ['nullable', 'string', 'max:64'],
        ], ['code.regex' => __('Use capitals, digits, dots, dashes or underscores, such as :example.', ['example' => Sector::isHealth() ? 'OPD.NEW' : 'PUPILS.F1'])]);

        // What the schools panel does not show stays as it is: DHIS2 codes, how a
        // system counts the line, whether it is split by pregnancy.
        foreach (['dhis2_code' => $indicator?->dhis2_code, 'rule' => $indicator?->rule ? json_encode($indicator->rule) : null] as $key => $kept) {
            if (! $request->has($key)) {
                $data[$key] = $kept;
            }
        }

        $rule = $data['rule'] ?? null ? json_decode($data['rule'], true) : null;
        $fail = fn (string $field, string $message) => throw \Illuminate\Validation\ValidationException::withMessages([$field => $message]);

        if ($rule !== null && (! is_array($rule) || ! is_int($rule['rule_version'] ?? null))) {
            $fail('rule', __('A rule is a JSON object with a "rule_version", such as {"rule_version": 2, "kind": "none"}.'));
        }

        $breakdown = null;

        if ($data['disaggregation'] === 'custom') {
            try {
                $breakdown = self::normalBreakdown(['sex' => $request->boolean('by_sex'), 'pregnancy' => $request->has('by_pregnancy') ? $request->boolean('by_pregnancy') : (bool) ($indicator?->breakdown['pregnancy'] ?? false), 'age_groups' => self::parseAgeGroups((string) ($data['age_groups'] ?? ''))]);
            } catch (\InvalidArgumentException $e) {
                $fail('age_groups', $e->getMessage());
            }

            if ($errors = Indicators::breakdownErrors($breakdown)) {
                $fail('age_groups', implode(' ', $errors));
            }

            if ($data['value_type'] !== 'integer') {
                $fail('disaggregation', __('Only a count can be broken down its own way.'));
            }
        }

        $options = null;

        if ($data['value_type'] === 'option') {
            $options = [];
            foreach (preg_split('/\R/', trim((string) $data['options'])) as $line) {
                if (trim($line) === '') {
                    continue;
                }
                if (! preg_match('/^\s*([a-z][a-z0-9_]{0,31})\s*:\s*([^\/]+?)\s*\/\s*(.+?)\s*$/', $line, $m)) {
                    $fail('options', __('Write each option as code: English / French, such as functional: Functional / Fonctionnel.'));
                }
                $options[] = ['code' => $m[1], 'name_en' => $m[2], 'name_fr' => $m[3]];
            }
            $codes = array_column($options, 'code');
            if (count($codes) < Indicators::MIN_OPTIONS || count($codes) > Indicators::MAX_OPTIONS || count(array_unique($codes)) !== count($codes)) {
                $fail('options', __('Give :min to :max options, each with its own code.', ['min' => Indicators::MIN_OPTIONS, 'max' => Indicators::MAX_OPTIONS]));
            }
            if ($data['disaggregation'] !== 'none') {
                $fail('disaggregation', __('A choice of options is not broken down.'));
            }
        }

        if ($ruleErrors = Indicators::ruleErrors($rule, $data['value_type'], $data['disaggregation'] !== 'none')) {
            $fail('rule', __('The rule :errors', ['errors' => implode(' ', $ruleErrors)]));
        }

        return [
            'code' => $data['code'],
            'dhis2_code' => $data['dhis2_code'] ?? null,
            'name_en' => $data['name_en'],
            'name_fr' => $data['name_fr'],
            'section_en' => $data['section_en'] ?? null,
            'section_fr' => $data['section_fr'] ?? null,
            'value_type' => $data['value_type'],
            'scale' => $data['value_type'] === 'number' ? (int) $data['scale'] : null,
            'disaggregation' => $data['disaggregation'],
            'breakdown' => $breakdown,
            'options' => $options,
            'frequency' => $data['frequency'] ?? 'monthly',
            // Left out, a new line is read as its name suggests, and one already here as it was.
            'over_months' => $data['value_type'] !== 'integer' ? null
                : ($data['over_months'] ?? ($indicator ? $indicator->over_months : (($rule['kind'] ?? 'none') === 'none' ? Indicator::suggestOverMonths($data['name_en']) : null))),
            'rule' => $rule,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'is_active' => $request->boolean('is_active', true),
        ];
    }

    /** A custom breakdown with all three keys, so the same breakdown always hashes the same. */
    public static function normalBreakdown(array $breakdown): array
    {
        return [
            'age_groups' => array_values(array_map(fn ($g) => ['from' => $g['from'], 'key' => $g['key'], 'to' => $g['to'] ?? null], $breakdown['age_groups'] ?? [])),
            'pregnancy' => (bool) ($breakdown['pregnancy'] ?? false),
            'sex' => (bool) ($breakdown['sex'] ?? false),
        ];
    }

    /**
     * Age groups as forms print them, one per line: "0-59m", "5-14y",
     * "18m-4y", "<15y", "15y+". The upper figure is included, as on paper:
     * 5-14y is from 5 years to before 15.
     *
     * @return list<array{key: string, from: array{0: int, 1: string}, to: ?array{0: int, 1: string}}>
     */
    public static function parseAgeGroups(string $text): array
    {
        $groups = [];

        foreach (preg_split('/[\r\n,;]+/', $text) as $line) {
            $line = strtolower(str_replace([' ', '–', '—'], ['', '-', '-'], $line));

            if ($line === '') {
                continue;
            }

            // "≥50y" and ">=50y" as forms print them: 50 years and over.
            if (preg_match('/^(≥|>=)(.+)$/u', $line, $m)) {
                $line = $m[2].'+';
            }

            if (preg_match('/^(\d+)([dmy])\+$/', $line, $m)) {
                $groups[] = ['key' => $m[1].$m[2].'p', 'from' => [(int) $m[1], $m[2]], 'to' => null];
            } elseif (preg_match('/^<(\d+)([dmy])$/', $line, $m)) {
                $groups[] = ['key' => 'lt'.$m[1].$m[2], 'from' => [0, $m[2]], 'to' => [(int) $m[1], $m[2]]];
            } elseif (preg_match('/^(\d+)([dmy])?-(\d+)([dmy])$/', $line, $m)) {
                $ua = $m[2] !== '' ? $m[2] : $m[4];
                $key = $ua === $m[4] ? $m[1].'_'.$m[3].$m[4] : $m[1].$ua.'_'.$m[3].$m[4];
                $groups[] = ['key' => $key, 'from' => [(int) $m[1], $ua], 'to' => [(int) $m[3] + 1, $m[4]]];
            } else {
                throw new \InvalidArgumentException(__('":line" is not an age group. Write one per line, such as 0-59m, 5-14y, 18m-4y, <15y or 15y+ (d days, m months, y years).', ['line' => $line]));
            }
        }

        return $groups;
    }

    /** Age groups back as text for the form. */
    public static function ageGroupsText(?array $breakdown): string
    {
        return collect($breakdown['age_groups'] ?? [])->map(function ($g) {
            if ($g['to'] === null) {
                return $g['from'][0].$g['from'][1].'+';
            }

            return $g['from'][0].$g['from'][1].'-'.($g['to'][0] - 1).$g['to'][1];
        })->implode("\n");
    }

    /**
     * The figures for a month (or a term, or a year): each indicator added up
     * across the facilities that reported it, its breakdown, and its trend.
     */
    public function results(Request $request, IndicatorDataset $dataset)
    {
        $this->visibleOrAbort($dataset);
        $period = $this->period($request, $dataset);
        $institutions = $this->indicators->institutionsSeen($dataset);
        $ids = $institutions->pluck('id');
        $indicators = $dataset->indicators()->where('is_active', true)->get();

        $totals = $this->indicators->totals($dataset, $period, $ids);

        // A year of months, or as many terms or years as the list offers at once.
        $often = $dataset->frequency();
        $months = collect([$period]);
        while ($months->count() < ([FormCalendar::MONTHLY => 12, FormCalendar::YEARLY => 5][$often] ?? 6)) {
            $months->prepend(FormCalendar::before($often, $months->first()));
        }
        $history = $months->mapWithKeys(fn ($m) => [$m => $this->indicators->totals($dataset, $m, $ids)]);
        $trends = $indicators->mapWithKeys(fn ($ind) => [$ind->id => $months->map(fn ($m) => ['period' => $m, 'value' => isset($history[$m][$ind->id]['total']) ? (float) $history[$m][$ind->id]['total'] : null])->all()]);

        $focus = $indicators->firstWhere('id', (int) $request->query('indicator'));
        $byFacility = $focus ? \App\Models\IndicatorValue::where('indicator_id', $focus->id)
            ->whereHas('submission', fn ($q) => $q->withoutGlobalScopes()->where('period', $period)->where('is_current', true)->whereIn('institution_id', $ids))
            ->with('submission.institution')->get()->keyBy(fn ($v) => $v->submission->institution_id) : collect();

        return view('body.indicators.results', [
            'dataset' => $dataset,
            'period' => $period,
            'indicators' => $indicators,
            'totals' => $totals,
            'trends' => $trends,
            'institutions' => $institutions,
            'trendOver' => FormCalendar::count($often, $months->count()),
            'completeness' => $this->indicators->completeness($dataset, $period, $institutions),
            'focus' => $focus,
            'byFacility' => $byFacility,
            'levels' => BodyContext::currentBody() ? $this->indicators->byLevel($dataset, $period, $institutions, BodyContext::currentBody()) : collect(),
        ]);
    }

    /**
     * The figures as an Excel workbook: the Data set report for the months and
     * the unit chosen (one month and everything overseen by default), with the
     * sex and age tables, each facility's figures, and who reported when.
     */
    public function export(Request $request, IndicatorDataset $dataset)
    {
        $this->visibleOrAbort($dataset);
        $range = $this->months($request, $dataset);
        [$unitName, $institutions] = $this->orgUnit($request, $dataset);

        AuditLog::log('indicator.exported', IndicatorDataset::class, $dataset->id, null, ['from' => $range->from, 'period' => $range->to, 'unit' => $unitName]);

        return app(\App\Support\Excel\StatisticsWorkbook::class)
            ->build($dataset, $range, $unitName, $institutions)
            ->download(\App\Support\Excel\Workbook::filename($dataset->code, $unitName, $range->from === $range->to ? $range->to : $range->from.'-to-'.$range->to));
    }

    /** "12.000000" as "12", "72.400000" as "72.4". */
    public static function plain(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    /**
     * The monthly form for a facility with no system: every indicator of the
     * dataset, with a sex and age grid where it asks for one.
     */
    public function entry(Request $request, IndicatorDataset $dataset, Institution $institution)
    {
        $this->visibleOrAbort($dataset);
        $this->mayEnterOrAbort($dataset, $institution);
        $period = $this->period($request, $dataset);

        $current = IndicatorSubmission::withoutGlobalScopes()->with('values')
            ->where('institution_id', $institution->id)->where('indicator_dataset_id', $dataset->id)
            ->where('period', $period)->where('is_current', true)->first();

        return view('body.indicators.entry', [
            'dataset' => $dataset,
            'institution' => $institution,
            'period' => $period,
            'indicators' => $dataset->indicators()->where('is_active', true)->get(),
            'current' => $current,
            'values' => $current ? $current->values->keyBy('indicator_id') : collect(),
        ]);
    }

    public function saveEntry(Request $request, IndicatorDataset $dataset, Institution $institution)
    {
        $this->visibleOrAbort($dataset);
        $this->mayEnterOrAbort($dataset, $institution);
        $period = $this->period($request, $dataset);
        // A month once it has begun; a term or a year from its first day, so that the pupils of a year can be counted in it.
        abort_unless($dataset->hasStarted($period), 422);

        $values = [];
        $errors = [];

        foreach ($dataset->indicators()->where('is_active', true)->get() as $ind) {
            // A line filled less often than its form is asked only in the month that ends its quarter, term or year.
            if (! $ind->isDue($period)) {
                continue;
            }

            $cells = $ind->cells();
            $raw = $request->input('v.'.$ind->id);
            $missing = $request->input('missing.'.$ind->id);

            if ($missing === 'not_recorded' || $missing === 'not_applicable') {
                $values[$ind->code] = ['value' => null, 'by' => null, 'reason' => $missing, 'source' => 'manual'];

                continue;
            }

            if ($ind->value_type === 'option') {
                $chosen = is_string($raw) && in_array($raw, array_column($ind->options ?? [], 'code'), true) ? $raw : null;
                $values[$ind->code] = $chosen === null
                    ? ['value' => null, 'by' => null, 'reason' => 'not_recorded', 'source' => 'manual']
                    : ['value' => $chosen, 'by' => null, 'reason' => null, 'source' => 'manual'];

                continue;
            }

            $parse = function ($text) use ($ind) {
                $text = trim(str_replace([' ', ','], ['', '.'], (string) $text));

                if ($text === '') {
                    return null;
                }

                if ($ind->value_type === 'integer') {
                    return ctype_digit($text) ? (int) $text : false;
                }

                $scale = (int) $ind->scale;

                return preg_match('/^\d+(\.\d{1,'.max(1, $scale).'})?$/', $text) && ($scale > 0 || ! str_contains($text, '.')) ? $text : false;
            };

            if ($cells === []) {
                $value = $parse($raw);
            } else {
                $by = [];
                foreach ($cells as $cell) {
                    $cellValue = $parse(is_array($raw) ? ($raw[$cell] ?? '') : '');
                    $by[$cell] = $cellValue === null ? ($ind->value_type === 'integer' ? 0 : '0') : $cellValue;
                    if ($cellValue === false) {
                        $errors['v.'.$ind->id] = __(':name: whole numbers only.', ['name' => $ind->name()]);
                    }
                }
                $filled = is_array($raw) && collect($raw)->contains(fn ($x) => trim((string) $x) !== '');
                $value = $filled && ! isset($errors['v.'.$ind->id]) ? Indicators::sum(array_values($by)) : null;
            }

            if ($value === false) {
                $errors['v.'.$ind->id] = $ind->value_type === 'integer'
                    ? __(':name: a whole number.', ['name' => $ind->name()])
                    : __(':name: a number with up to :scale decimals.', ['name' => $ind->name(), 'scale' => (int) $ind->scale]);

                continue;
            }

            $values[$ind->code] = $value === null
                ? ['value' => null, 'by' => null, 'reason' => 'not_recorded', 'source' => 'manual']
                : ['value' => $value, 'by' => $cells === [] ? null : $by, 'reason' => null, 'source' => 'manual'];
        }

        if ($errors) {
            return back()->withErrors($errors)->withInput();
        }

        $submission = $this->indicators->record($institution, $dataset, $period, $values, 'console', null, $request->user());

        AuditLog::log('indicator.entered', IndicatorSubmission::class, $submission->id, null, [
            'institution_id' => $institution->id, 'institution' => $institution->name, 'dataset' => $dataset->code, 'period' => $period, 'status' => $submission->status,
        ]);

        $broken = collect($this->indicators->violations($submission, $dataset))
            ->map(fn ($v) => $v['rule']->sentence().' ('.IndicatorController::plain($v['left']).' / '.IndicatorController::plain($v['right']).')')->all();

        return redirect()->route('body.indicators.entry', ['dataset' => $dataset, 'institution' => $institution, 'period' => $period])
            ->with('broken', $broken)
            ->with('success', $submission->status === 'complete'
                ? __('Saved for :month. Every figure is filled in.', ['month' => $dataset->periodName($period)])
                : __('Saved for :month. Some figures are still empty and show as "not recorded"; come back to fill them in.', ['month' => $dataset->periodName($period)]));
    }

    /** A facility's own contact may enter only its own figures. */
    private function mayEnterOrAbort(IndicatorDataset $dataset, Institution $institution): void
    {
        $user = auth()->user();
        abort_unless($user->can('indicator.enter'), 403);
        abort_if($user->institution_id && $user->institution_id !== $institution->id, 403);
        abort_unless($dataset->assignedInstitutions()->contains('id', $institution->id), 404);
    }
}
