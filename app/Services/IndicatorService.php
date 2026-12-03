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
     * Active datasets assigned to an institution, directly or through a body
     * above it.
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
            ->get();
    }

    /**
     * The catalogue an institution pulls, kept by its version.
     *
     * @return array{catalogue_version: string, datasets: list<array<string, mixed>>}
     */
    public function catalogueFor(Institution $institution): array
    {
        $datasets = $this->datasetsFor($institution)->map(fn (IndicatorDataset $d) => [
            'code' => $d->code,
            'indicators' => $d->indicators->map->toCatalogue()->values()->all(),
            'name_en' => $d->name_en,
            'name_fr' => $d->name_fr,
            'period_type' => $d->period_type,
        ])->values()->all();

        $version = Indicators::catalogueVersion($datasets);

        IndicatorCatalogue::firstOrCreate(['version' => $version], ['content' => Canonical::encode(['datasets' => $datasets])]);

        return ['catalogue_version' => $version, 'datasets' => $datasets];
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

                $value = $entry['value'] ?? null;

                if ($value === null) {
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

                if ($expected === 'none' && $by !== null) {
                    $errors[] = sprintf('%s has no breakdown.', $where);
                } elseif ($expected !== 'none' && $by === null) {
                    $errors[] = sprintf('%s needs its breakdown by %s.', $where, str_replace('_', ' and ', $expected));
                } elseif ($by !== null && Indicators::disaggregationOf(array_map('strval', array_keys((array) $by))) !== $expected) {
                    $errors[] = sprintf('%s is broken down by %s, not as sent.', $where, str_replace('_', ' and ', $expected));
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

            $this->record($institution, $definition, $report->period, $values, 'report', $report->id, null, $block['catalogue_version'] ?? null);
        }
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

            $partial = collect($values)->contains(fn ($v) => $v['value'] === null);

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

                IndicatorValue::create([
                    'indicator_submission_id' => $submission->id,
                    'indicator_id' => $indicator->id,
                    'value' => $entry['value'] === null ? null : (string) $entry['value'],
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
     * @return array{institutions: Collection<int, Institution>, submissions: Collection<int, IndicatorSubmission>, complete: int, partial: int, missing: int}
     */
    public function completeness(IndicatorDataset $dataset, string $period): array
    {
        $institutions = $dataset->assignedInstitutions();

        $submissions = IndicatorSubmission::withoutGlobalScopes()
            ->where('indicator_dataset_id', $dataset->id)
            ->where('period', $period)
            ->where('is_current', true)
            ->whereIn('institution_id', $institutions->pluck('id'))
            ->get()
            ->keyBy('institution_id');

        return [
            'institutions' => $institutions,
            'submissions' => $submissions,
            'complete' => $submissions->where('status', 'complete')->count(),
            'partial' => $submissions->where('status', 'partial')->count(),
            'missing' => $institutions->count() - $submissions->count(),
        ];
    }

    /**
     * Each indicator added up across the institutions that reported it for a
     * month, with its breakdown added cell by cell and how many sent it.
     *
     * @param  Collection<int, int>  $institutionIds
     * @return array<int, array{total: ?string, by: ?array<string, string>, reported: int, missing: int}>  by indicator id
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
            $present = $rows->whereNotNull('value');
            $total = $present->isEmpty() ? null : $present->reduce(fn ($carry, $r) => bcadd($carry, (string) $r->value, 6), '0');

            $by = null;
            foreach ($present as $row) {
                foreach ((array) $row->by as $cell => $v) {
                    $by[$cell] = bcadd($by[$cell] ?? '0', (string) $v, 6);
                }
            }

            $totals[$indicatorId] = ['total' => $total, 'by' => $by, 'reported' => $present->count(), 'missing' => $rows->count() - $present->count()];
        }

        return $totals;
    }
}
