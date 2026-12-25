<?php

namespace App\Services;

use App\Models\Body;
use App\Models\IndicatorCatalogue;
use App\Models\IndicatorDataset;
use App\Models\IndicatorSubmission;
use App\Models\IndicatorValue;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Models\User;
use EdutrustPay\Contract\Canonical;
use App\Support\BodyContext;
use App\Support\FormCalendar;
use App\Support\Sector;
use EdutrustPay\Contract\Indicators;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Indicators a body defines and its institutions report (contract 1.6).
 *
 * Serves each institution the catalogue of datasets assigned to it, stamped
 * with a version and kept as served; checks the values a report carries against
 * the catalogue they were filled with; and records each month's values as a
 * submission, whether they came in a signed report or were typed in here.
 */
class IndicatorService
{
    /**
     * The bodies whose datasets can reach an institution: its own and every one
     * above it.
     *
     * @return list<int>
     */
    public function lineage(Institution $institution): array
    {
        $body = Body::withoutGlobalScopes()->find($institution->body_id);

        return $body ? array_map('intval', array_filter(explode('/', (string) $body->path))) : [];
    }

    /**
     * The institutions this person may see a form's figures for, in the panel
     * he is in: what the form was given to, narrowed by the body scope.
     *
     * @return Collection<int, Institution>
     */
    public function institutionsSeen(IndicatorDataset $dataset): Collection
    {
        return $dataset->assignedInstitutions()->whereIn('id', Institution::query()->pluck('id')->all())->values();
    }

    /**
     * The forms this person's panel lists: those his body defined, those below
     * it, and those handed down from above.
     *
     * One panel never lists the other's forms. A form made for health is left
     * out of the schools panel whoever it was given to, and the other way
     * round. One that says neither (made before forms were marked, in a body
     * over both) is listed where it is given to institutions of the panel, or
     * while it is given to nobody at all.
     *
     * @return Collection<int, IndicatorDataset>
     */
    public function formsSeen(): Collection
    {
        $body = BodyContext::currentBody();
        $above = $body ? array_map('intval', array_filter(explode('/', (string) $body->path))) : [];

        return IndicatorDataset::withoutGlobalScopes()
            ->where(fn ($q) => $q->whereIn('body_id', BodyContext::scopeIds() ?: [0])->orWhereIn('body_id', $above ?: [0]))
            ->withCount('indicators')
            ->orderBy('code')
            ->get()
            ->filter(fn (IndicatorDataset $d) => $this->belongsInPanel($d))
            ->values();
    }

    private function belongsInPanel(IndicatorDataset $dataset): bool
    {
        $panel = Sector::panel();
        $for = $dataset->madeFor();

        if ($for !== null && in_array($panel, [Sector::SCHOOLS, Sector::HEALTH], true) && $for !== $panel) {
            return false;
        }

        $given = $dataset->assignedInstitutions();

        // A form waiting to be given is the business of whoever gives it, not of one school's own person.
        return $given->isEmpty() ? ! auth()->user()?->institution_id : Institution::query()->whereIn('id', $given->pluck('id'))->exists();
    }

    /**
     * Active datasets assigned to an institution, directly or through a body
     * above it, and made for its kind.
     *
     * @return Collection<int, IndicatorDataset>
     */
    public function datasetsFor(Institution $institution): Collection
    {
        $lineage = $this->lineage($institution);

        return IndicatorDataset::withoutGlobalScopes()
            ->where('is_active', true)
            ->whereIn('body_id', $lineage ?: [0])
            ->whereHas('assignments', fn ($q) => $q->whereIn('body_id', $lineage ?: [0])->orWhere('institution_id', $institution->id))
            ->with(['indicators' => fn ($q) => $q->where('is_active', true)])
            ->orderBy('code')
            ->get()
            ->filter(fn (IndicatorDataset $d) => $d->suits($institution))
            ->values();
    }

    /**
     * The catalogue an institution pulls, kept by its version.
     *
     * What is filled once a term or once a year is not in it: the contract
     * knows months and quarters only, and a system given a word it does not
     * know would refuse the whole catalogue. Those figures are typed in here.
     *
     * @return array{catalogue_version: string, datasets: list<array<string, mixed>>}
     */
    public function catalogueFor(Institution $institution): array
    {
        // A dataset goes only to an institution recorded at a version that
        // can read all of it: 1.7 for own breakdowns, options, quarterly
        // lines and registered rules, 1.8 for the later rule parameters.
        // Whoever calls this speaks 1.6 at least: the catalogue arrived then.
        $speaks = (string) ($institution->contract_version ?: '1.0');
        $speaks = version_compare($speaks, '1.6', '<') ? '1.6' : $speaks;

        $datasets = $this->datasetsFor($institution)
            ->reject(fn (IndicatorDataset $d) => in_array($d->period_type, FormCalendar::CONSOLE_ONLY, true) || ($d->indicators->isNotEmpty() && $this->linesServed($d)->isEmpty()))
            ->filter(fn (IndicatorDataset $d) => ! $this->linesServed($d)->contains(fn ($i) => version_compare(Indicators::minimumVersion($i), $speaks, '>')))
            ->map(fn (IndicatorDataset $d) => [
            'code' => $d->code,
            'indicators' => $this->linesServed($d)->values()->all(),
            'name_en' => $d->name_en,
            'name_fr' => $d->name_fr,
            // A quarterly form is served as a monthly one whose every line is quarterly, as the contract writes it.
            'period_type' => 'monthly',
        ])->values()->all();

        $version = Indicators::catalogueVersion($datasets);

        IndicatorCatalogue::firstOrCreate(['version' => $version], ['content' => Canonical::encode(['datasets' => $datasets])]);

        return ['catalogue_version' => $version, 'datasets' => $datasets];
    }

    /**
     * A form's lines as the catalogue carries them: those an institution's own
     * system can be asked for.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function linesServed(IndicatorDataset $dataset): Collection
    {
        return $dataset->indicators
            ->reject(fn ($line) => in_array($line->frequency, FormCalendar::CONSOLE_ONLY, true))
            ->map(fn ($line) => ($dataset->period_type === FormCalendar::QUARTERLY ? ['frequency' => FormCalendar::QUARTERLY] : []) + $line->toCatalogue());
    }

    /**
     * What is wrong with a report's indicators against the catalogue they name.
     * The contract's Validator has already checked their shape.
     *
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    public function errorsIn(array $payload): array
    {
        $block = $payload['operational']['indicators'] ?? null;

        if (! is_array($block)) {
            return [];
        }

        $catalogue = IndicatorCatalogue::where('version', $block['catalogue_version'] ?? '')->first();

        if (! $catalogue) {
            return ['The catalogue_version was never served by this console. Pull GET /api/v1/indicators again and refill.'];
        }

        $defined = collect($catalogue->datasets())->keyBy('code');
        $errors = [];

        foreach ((array) ($block['datasets'] ?? []) as $datasetCode => $dataset) {
            $definition = $defined->get($datasetCode);

            if (! $definition) {
                $errors[] = sprintf('The dataset %s is not in that catalogue.', $datasetCode);

                continue;
            }

            $indicators = collect($definition['indicators'])->keyBy('code');

            foreach ((array) ($dataset['values'] ?? []) as $code => $entry) {
                $indicator = $indicators->get($code);
                $where = $datasetCode.'/'.$code;

                if (! $indicator) {
                    $errors[] = sprintf('%s is not in that catalogue.', $where);

                    continue;
                }

                if (! Indicators::isDue($indicator['frequency'] ?? 'monthly', (string) ($payload['period'] ?? ''))) {
                    $errors[] = sprintf('%s is quarterly: it is sent only in March, June, September and December.', $where);

                    continue;
                }

                $value = $entry['value'] ?? null;

                if ($value === null) {
                    continue;
                }

                if ($indicator['value_type'] === 'option') {
                    if (! in_array($value, array_column($indicator['options'] ?? [], 'code'), true)) {
                        $errors[] = sprintf('%s is one of %s.', $where, implode(', ', array_column($indicator['options'] ?? [], 'code')));
                    }

                    continue;
                }

                if (Indicators::isOption($value)) {
                    $errors[] = sprintf('%s is a figure, not an option.', $where);

                    continue;
                }

                if ($indicator['value_type'] === 'integer' && ! is_int($value)) {
                    $errors[] = sprintf('%s is a whole number.', $where);
                }

                if ($indicator['value_type'] === 'number') {
                    $decimals = is_string($value) && str_contains($value, '.') ? strlen(substr($value, strpos($value, '.') + 1)) : 0;

                    if (! is_string($value) || $decimals > (int) ($indicator['scale'] ?? 0)) {
                        $errors[] = sprintf('%s is a decimal string with at most %d places.', $where, (int) ($indicator['scale'] ?? 0));
                    }
                }

                $by = $entry['by'] ?? null;
                $expected = $indicator['disaggregation'];
                $cells = Indicators::cells($expected, $indicator['breakdown'] ?? null);
                $sent = array_map('strval', array_keys((array) $by));
                sort($sent);
                $want = $cells;
                sort($want);
                $words = $expected === 'custom' ? 'its own cells ('.implode(', ', $cells).')' : str_replace('_', ' and ', $expected);

                if ($expected === 'none' && $by !== null) {
                    $errors[] = sprintf('%s has no breakdown.', $where);
                } elseif ($expected !== 'none' && $by === null) {
                    $errors[] = sprintf('%s needs its breakdown by %s.', $where, $words);
                } elseif ($by !== null && $sent !== $want) {
                    $errors[] = sprintf('%s is broken down by %s, not as sent.', $where, $words);
                }
            }
        }

        return $errors;
    }

    /**
     * Record the indicators of a processed report, when it is the current one.
     */
    public function recordFromReport(PeriodReport $report): void
    {
        $block = $report->decodedPayload()['operational']['indicators'] ?? null;

        if (! is_array($block) || ! $report->is_current) {
            return;
        }

        $institution = Institution::withoutBodyScope()->find($report->institution_id);

        foreach ((array) ($block['datasets'] ?? []) as $datasetCode => $dataset) {
            $definition = $this->datasetByCode($institution, (string) $datasetCode);

            if (! $definition) {
                continue;
            }

            $values = [];

            foreach ((array) ($dataset['values'] ?? []) as $code => $entry) {
                $values[$code] = [
                    'value' => $entry['value'] ?? null,
                    'by' => $entry['by'] ?? null,
                    'reason' => $entry['reason'] ?? null,
                    'source' => $entry['source'] ?? 'auto',
                ];
            }

            $values += $this->typedHere($institution, $definition, $report->period);

            $this->record($institution, $definition, $report->period, $values, 'report', $report->id, null, $block['catalogue_version'] ?? null);
        }
    }

    /**
     * The lines of a form no system is asked for (once a term, once a year), as
     * they stand for a month: a report replaces the month's figures, and must
     * not wipe out what a person typed beside them. One not typed in yet is
     * "not recorded", so the month shows its gap.
     *
     * @return array<string, array{value: int|string|null, by: ?array, reason: ?string, source: string}>
     */
    private function typedHere(Institution $institution, IndicatorDataset $dataset, string $period): array
    {
        $lines = $dataset->indicators()->where('is_active', true)->whereIn('frequency', FormCalendar::CONSOLE_ONLY)->get()
            ->filter(fn ($line) => $line->isDue($period));

        if ($lines->isEmpty()) {
            return [];
        }

        $typed = IndicatorSubmission::withoutGlobalScopes()->with('values')
            ->where('institution_id', $institution->id)->where('indicator_dataset_id', $dataset->id)
            ->where('period', $period)->where('is_current', true)->first()?->values->keyBy('indicator_id');

        return $lines->mapWithKeys(function ($line) use ($typed) {
            $was = $typed?->get($line->id);

            return [$line->code => [
                'value' => $was?->option ?? $was?->value,
                'by' => $was?->by,
                'reason' => $was ? $was->reason : 'not_recorded',
                'source' => $was?->source ?? 'manual',
            ]];
        })->all();
    }

    /**
     * A dataset by its code, among those that can reach an institution.
     */
    public function datasetByCode(Institution $institution, string $code): ?IndicatorDataset
    {
        return IndicatorDataset::withoutGlobalScopes()
            ->whereIn('body_id', $this->lineage($institution) ?: [0])
            ->where('code', $code)
            ->first();
    }

    /**
     * Store one month's values for an institution and dataset as the current
     * submission, standing the earlier one down.
     *
     * @param  array<string, array{value: int|string|null, by: ?array, reason: ?string, source: string}>  $values  by indicator code
     */
    public function record(Institution $institution, IndicatorDataset $dataset, string $period, array $values, string $channel, ?int $reportId = null, ?User $by = null, ?string $catalogueVersion = null): IndicatorSubmission
    {
        return DB::transaction(function () use ($institution, $dataset, $period, $values, $channel, $reportId, $by, $catalogueVersion) {
            IndicatorSubmission::withoutGlobalScopes()
                ->where('institution_id', $institution->id)
                ->where('indicator_dataset_id', $dataset->id)
                ->where('period', $period)
                ->where('is_current', true)
                ->update(['is_current' => false]);

            // A gap is a figure not recorded. A line marked not applicable (a
            // health post's bed occupancy) is answered, so it leaves the month
            // complete; the value itself stays missing, never zero.
            $partial = collect($values)->contains(fn ($v) => $v['value'] === null && ($v['reason'] ?? 'not_recorded') !== 'not_applicable');

            $submission = IndicatorSubmission::withoutGlobalScopes()->create([
                'body_id' => $institution->body_id,
                'institution_id' => $institution->id,
                'indicator_dataset_id' => $dataset->id,
                'period' => $period,
                'status' => $partial ? 'partial' : 'complete',
                'channel' => $channel,
                'period_report_id' => $reportId,
                'entered_by' => $by?->id,
                'catalogue_version' => $catalogueVersion,
                'is_current' => true,
                'submitted_at' => now(),
            ]);

            $indicators = $dataset->indicators()->get()->keyBy('code');

            foreach ($values as $code => $entry) {
                $indicator = $indicators->get($code);

                if (! $indicator) {
                    continue;
                }

                $isOption = $indicator->value_type === 'option';

                IndicatorValue::create([
                    'indicator_submission_id' => $submission->id,
                    'indicator_id' => $indicator->id,
                    'value' => $entry['value'] === null || $isOption ? null : (string) $entry['value'],
                    'option' => $isOption && $entry['value'] !== null ? (string) $entry['value'] : null,
                    'by' => $entry['by'],
                    'reason' => $entry['value'] === null ? ($entry['reason'] ?? 'not_recorded') : null,
                    'source' => $entry['source'] ?? 'manual',
                ]);
            }

            return $submission;
        });
    }

    /**
     * Who has reported a dataset for a month: complete, partial, or nothing.
     *
     * @param  Collection<int, Institution>|null  $institutions  whom to count; all it is given to when left out.
     *                                                           A page gives those its reader may see (institutionsSeen)
     * @return array{institutions: Collection<int, Institution>, expected: int, setting_up: Collection<int, Institution>, submissions: Collection<int, IndicatorSubmission>, complete: int, partial: int, missing: int}
     */
    public function completeness(IndicatorDataset $dataset, string $period, ?Collection $institutions = null): array
    {
        $institutions ??= $dataset->assignedInstitutions();

        $submissions = IndicatorSubmission::withoutGlobalScopes()
            ->where('indicator_dataset_id', $dataset->id)
            ->where('period', $period)
            ->where('is_current', true)
            ->whereIn('institution_id', $institutions->pluck('id'))
            ->get()
            ->keyBy('institution_id');

        // On time is judged on when the month was FIRST sent, as DHIS2 does: a
        // correction made later does not turn an on-time report into a late one.
        $first = IndicatorSubmission::withoutGlobalScopes()
            ->where('indicator_dataset_id', $dataset->id)
            ->where('period', $period)
            ->whereIn('institution_id', $institutions->pluck('id'))
            ->groupBy('institution_id')
            ->selectRaw('institution_id, MIN(submitted_at) as first_at')
            ->pluck('first_at', 'institution_id')
            ->map(fn ($at) => \Illuminate\Support\Carbon::parse($at));

        $deadline = $dataset->deadline($period);
        // One still being set up is not waited for, until it has given these figures.
        $settingUp = $institutions->reject(fn (Institution $i) => $i->counts($submissions->has($i->id)))->values();
        $expected = $institutions->count() - $settingUp->count();

        return [
            'institutions' => $institutions,
            'expected' => $expected,
            'setting_up' => $settingUp,
            'submissions' => $submissions,
            'complete' => $submissions->where('status', 'complete')->count(),
            'partial' => $submissions->where('status', 'partial')->count(),
            'missing' => $expected - $submissions->count(),
            'first' => $first,
            'deadline' => $deadline,
            'on_time' => $deadline ? $first->filter(fn ($at) => $at->lte($deadline))->count() : null,
        ];
    }

    /**
     * The dataset's validation rules a submission breaks.
     *
     * @return list<array{rule: \App\Models\IndicatorValidationRule, left: string, right: string}>
     */
    public function violations(IndicatorSubmission $submission, ?IndicatorDataset $dataset = null): array
    {
        $dataset ??= $submission->dataset;
        $values = $submission->values()->get()->keyBy('indicator_id');
        $broken = [];

        foreach ($dataset->validationRules()->where('is_active', true)->with(['left', 'right'])->get() as $rule) {
            $left = $values->get($rule->left_indicator_id)?->value;
            $right = $values->get($rule->right_indicator_id)?->value;

            if ($rule->holds($left, $right) === false) {
                $broken[] = ['rule' => $rule, 'left' => (string) $left, 'right' => (string) $right];
            }
        }

        return $broken;
    }

    /**
     * Totals grouped by the bodies directly beneath one body, as DHIS2 rolls
     * figures up its org-unit levels: a province sees each diocese, a diocese
     * each deanery. Facilities directly under the body make a group of their own.
     *
     * @param  Collection<int, Institution>  $institutions
     * @return Collection<int, object{name: string, institutions: Collection, totals: array}>
     */
    public function byLevel(IndicatorDataset $dataset, string $period, Collection $institutions, Body $under): Collection
    {
        $children = Body::withoutGlobalScopes()->where('parent_body_id', $under->id)->orderBy('name')->get();

        $groups = $children->map(fn (Body $child) => (object) [
            'name' => $child->name,
            'institutions' => $institutions->filter(fn (Institution $i) => Body::withoutGlobalScopes()->where('id', $i->body_id)->where('path', 'like', $child->path.'%')->exists()),
        ])->push((object) [
            'name' => __('Directly under :name', ['name' => $under->name]),
            'institutions' => $institutions->where('body_id', $under->id),
        ])->filter(fn ($g) => $g->institutions->isNotEmpty())->values();

        return $groups->map(fn ($g) => (object) [
            'name' => $g->name,
            'institutions' => $g->institutions,
            'totals' => $this->totals($dataset, $period, $g->institutions->pluck('id')),
        ]);
    }

    /**
     * The month's values as DHIS2 data values: one per data element, org unit
     * and category option combo, using only DHIS2 codes someone has entered.
     * Anything without one is left out and listed, never guessed; a missing
     * value is left out too, as DHIS2 stores no blanks.
     *
     * @param  Collection<int, Institution>  $institutions
     * @return array{rows: list<array{dataElement: string, period: string, orgUnit: string, categoryOptionCombo: string, value: string}>, unmapped: array{orgUnits: list<string>, dataElements: list<string>, cells: list<string>}}
     */
    public function dhis2Values(IndicatorDataset $dataset, string $period, Collection $institutions): array
    {
        $indicators = $dataset->indicators()->get()->keyBy('id');
        $dhisPeriod = str_replace('-', '', $period);
        $rows = [];
        // What was left out because nobody has entered its DHIS2 code: never guessed.
        $unmapped = ['orgUnits' => [], 'dataElements' => [], 'cells' => []];

        $submissions = IndicatorSubmission::withoutGlobalScopes()->with('values')
            ->where('indicator_dataset_id', $dataset->id)->where('period', $period)->where('is_current', true)
            ->whereIn('institution_id', $institutions->pluck('id'))->get();

        $plain = fn ($v) => str_contains((string) $v, '.') ? rtrim(rtrim((string) $v, '0'), '.') : (string) $v;

        foreach ($submissions as $submission) {
            $institution = $institutions->firstWhere('id', $submission->institution_id);

            if (blank($institution->dhis2_code)) {
                $unmapped['orgUnits'][$institution->id] = $institution->name;

                continue;
            }

            foreach ($submission->values as $value) {
                $indicator = $indicators->get($value->indicator_id);

                if (! $indicator || ! $value->isPresent()) {
                    continue;
                }

                // Once a term or a year is a school's calendar, which DHIS2 has no period for.
                if (blank($indicator->dhis2_code) || in_array($indicator->frequency, FormCalendar::CONSOLE_ONLY, true)) {
                    $unmapped['dataElements'][$indicator->id] = $indicator->code;

                    continue;
                }

                // A quarterly line covers the quarter: DHIS2 names it 2026Q4.
                $row = ['dataElement' => $indicator->dhis2_code, 'period' => ($indicator->frequency ?? 'monthly') === 'quarterly' ? substr($period, 0, 4).'Q'.intdiv((int) substr($period, 5, 2) + 2, 3) : $dhisPeriod, 'orgUnit' => $institution->dhis2_code];

                if ($value->by) {
                    foreach ($value->by as $cell => $cellValue) {
                        $coc = $dataset->dhis2Coc((string) $cell);

                        if ($coc === null) {
                            $unmapped['cells'][$cell] = $cell;

                            continue;
                        }

                        $rows[] = $row + ['categoryOptionCombo' => $coc, 'value' => $plain($cellValue)];
                    }
                } else {
                    $rows[] = $row + ['categoryOptionCombo' => $dataset->dhis2Coc(null), 'value' => $value->option ?? $plain($value->value)];
                }
            }
        }

        return ['rows' => $rows, 'unmapped' => array_map(fn ($list) => array_values($list), $unmapped)];
    }

    /**
     * Each indicator over several months, across the institutions that
     * reported it: each institution's months are first read the way the line
     * reads over time (Indicator::overTime: added up, the first or the last
     * month, or the monthly average), then the institutions are added up.
     * A rate each facility works out itself is not added up at all.
     *
     * @param  list<string>  $months
     * @param  Collection<int, int>  $institutionIds
     * @return array<int, array{total: ?string, by: ?array<string, string>, options: ?array<string, int>, reported: int, missing: int, not_applicable: int, over: string}>  by indicator id
     */
    public function totalsOver(IndicatorDataset $dataset, array $months, Collection $institutionIds): array
    {
        $indicators = $dataset->indicators()->get()->keyBy('id');
        $values = IndicatorValue::query()
            ->with(['submission' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'institution_id', 'period')])
            ->whereHas('submission', fn ($q) => $q->withoutGlobalScopes()
                ->where('indicator_dataset_id', $dataset->id)
                ->whereIn('period', $months)
                ->where('is_current', true)
                ->whereIn('institution_id', $institutionIds))
            ->get()
            ->groupBy('indicator_id');

        $add = fn (?array $by, $row) => collect((array) $row->by)->reduce(fn ($carry, $v, $cell) => array_merge($carry ?? [], [$cell => bcadd($carry[$cell] ?? '0', (string) $v, 6)]), $by);
        $totals = [];

        foreach ($values as $indicatorId => $rows) {
            $over = $indicators[$indicatorId]?->overTime() ?? 'sum';
            $byInstitution = $rows->groupBy(fn ($r) => $r->submission->institution_id)->map(fn ($r) => $r->sortBy(fn ($v) => $v->submission->period)->values());
            $answered = $byInstitution->map(fn ($r) => $r->filter(fn ($v) => $v->value !== null || $v->option !== null)->values())->filter(fn ($r) => $r->isNotEmpty());
            $row = ['total' => null, 'by' => null, 'options' => null, 'reported' => $answered->count()] + $this->withoutFigure($byInstitution->diffKeys($answered)) + ['over' => $over];

            if ($over === 'rate') {
                $totals[$indicatorId] = $row;

                continue;
            }

            // Each institution's months, read as the line reads over time.
            $picked = $answered->flatMap(fn ($r) => match ($over) {
                'first' => [$r->first()],
                'last' => [$r->last()],
                default => $r->all(),
            });

            if ($picked->contains(fn ($v) => $v->option !== null)) {
                $row['options'] = $picked->whereNotNull('option')->countBy('option')->all();
                $totals[$indicatorId] = $row;

                continue;
            }

            if ($over === 'average') {
                $row['total'] = $answered->reduce(fn ($carry, $r) => bcadd($carry, bcdiv($r->reduce(fn ($c, $v) => bcadd($c, (string) $v->value, 6), '0'), (string) $r->count(), 6), 6), '0');
            } else {
                $row['total'] = $picked->isEmpty() ? null : $picked->reduce(fn ($carry, $v) => bcadd($carry, (string) $v->value, 6), '0');
                $row['by'] = $picked->reduce($add, null);
            }

            $totals[$indicatorId] = $row;
        }

        return $totals;
    }

    /**
     * Each indicator added up across the institutions that reported it for a
     * month, with its breakdown added cell by cell and how many sent it.
     *
     * @param  Collection<int, int>  $institutionIds
     * @return array<int, array{total: ?string, by: ?array<string, string>, reported: int, missing: int, not_applicable: int}>  by indicator id
     */
    public function totals(IndicatorDataset $dataset, string $period, Collection $institutionIds): array
    {
        $values = IndicatorValue::query()
            ->whereHas('submission', fn ($q) => $q->withoutGlobalScopes()
                ->where('indicator_dataset_id', $dataset->id)
                ->where('period', $period)
                ->where('is_current', true)
                ->whereIn('institution_id', $institutionIds))
            ->get()
            ->groupBy('indicator_id');

        $totals = [];

        foreach ($values as $indicatorId => $rows) {
            // An option is counted, not added: how many said "functional".
            $chosen = $rows->whereNotNull('option');

            if ($chosen->isNotEmpty()) {
                $totals[$indicatorId] = ['total' => null, 'by' => null, 'options' => $chosen->countBy('option')->all(), 'reported' => $chosen->count()] + $this->withoutFigure($rows->diffKeys($chosen)->map(fn ($row) => collect([$row])));

                continue;
            }

            $present = $rows->whereNotNull('value');
            $total = $present->isEmpty() ? null : $present->reduce(fn ($carry, $r) => bcadd($carry, (string) $r->value, 6), '0');

            $by = null;
            foreach ($present as $row) {
                foreach ((array) $row->by as $cell => $v) {
                    $by[$cell] = bcadd($by[$cell] ?? '0', (string) $v, 6);
                }
            }

            $totals[$indicatorId] = ['total' => $total, 'by' => $by, 'options' => null, 'reported' => $present->count()] + $this->withoutFigure($rows->diffKeys($present)->map(fn ($row) => collect([$row])));
        }

        return $totals;
    }

    /**
     * Those that answered the form but gave no figure for a line, told apart:
     * the ones that left it empty, and the ones it does not apply to, who have
     * answered and need no call.
     *
     * @param  Collection<int, Collection<int, IndicatorValue>>  $entries  one institution's entries for the line, none with a figure
     * @return array{missing: int, not_applicable: int}
     */
    private function withoutFigure(Collection $entries): array
    {
        $applies = $entries->filter(fn ($own) => $own->contains(fn ($entry) => $entry->reason !== 'not_applicable'))->count();

        return ['missing' => $applies, 'not_applicable' => $entries->count() - $applies];
    }
}
