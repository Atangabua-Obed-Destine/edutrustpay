<?php

declare(strict_types=1);

namespace EdutrustPay\Contract;

/**
 * Indicators a body defines and its institutions report, since contract 1.6.
 *
 * A body (a diocesan health service, say) defines DATASETS of INDICATORS on the
 * console: "CHS-MONTHLY" with "New consultations by sex and age", a project set
 * such as "GF-MALARIA" for the facilities running it. An institution pulls the
 * datasets assigned to it from GET /api/v1/indicators, works out each value from
 * its own records (or a person types it in), and reports them in its monthly
 * report under operational.indicators.
 *
 * Everything both sides must agree on lives here: the sex and age bands, the
 * cells each disaggregation has, the shape of a catalogue, its version stamp,
 * and the exact bytes a signed catalogue request signs.
 *
 * Values are exact. They are the facility's official statistics, seen by the
 * authorised coordinator and needed exactly for diocesan totals and the
 * Ministry's DHIS2 reports; small cells are hidden only where figures are shown
 * publicly or to partners.
 */
final class Indicators
{
    /** m, f, and x for "not recorded". */
    public const SEXES = ['m', 'f', 'x'];

    /** The age bands, fixed by the contract (the MINSANTE bands); "unknown" when no age was recorded. */
    public const AGE_BANDS = ['lt1', '1_4', '5_14', '15_24', '25_59', '60p', 'unknown'];

    public const DISAGGREGATIONS = ['none', 'sex', 'age', 'sex_age'];

    public const VALUE_TYPES = ['integer', 'number'];

    /** Why a value is missing. Missing is never zero. */
    public const REASONS = ['not_recorded', 'not_applicable'];

    /** Worked out by the facility's system, or typed in by a person. */
    public const SOURCES = ['auto', 'manual'];

    public const PERIOD_TYPES = ['monthly'];

    /** The most decimal places a "number" indicator may carry. */
    public const MAX_SCALE = 6;

    /** Dataset and indicator codes: stable, upper case, letters, digits, dot, dash, underscore. */
    public const CODE = '/^[A-Z0-9][A-Z0-9._-]{0,63}$/';

    /** The path an institution pulls its catalogue from. */
    public const CATALOGUE_PATH = '/api/v1/indicators';

    /**
     * Every cell a disaggregation has, in a fixed order. "none" has no cells.
     *
     * @return list<string>
     */
    public static function cells(string $disaggregation): array
    {
        return match ($disaggregation) {
            'sex' => self::SEXES,
            'age' => self::AGE_BANDS,
            'sex_age' => array_merge(...array_map(fn (string $s) => array_map(fn (string $a) => $s.'.'.$a, self::AGE_BANDS), self::SEXES)),
            default => [],
        };
    }

    /**
     * Which disaggregation a set of cell keys is, or null when the keys are not
     * exactly one complete set.
     *
     * @param  list<string>  $keys
     */
    public static function disaggregationOf(array $keys): ?string
    {
        sort($keys);

        foreach (['sex', 'age', 'sex_age'] as $disaggregation) {
            $cells = self::cells($disaggregation);
            sort($cells);

            if ($keys === $cells) {
                return $disaggregation;
            }
        }

        return null;
    }

    /**
     * What a signed GET signs in place of a body: "GET /api/v1/indicators".
     * Signing the method and path means a captured request cannot be replayed
     * against another path. The timestamp and headers are as for any report.
     */
    public static function signedTarget(string $method, string $path): string
    {
        return strtoupper($method).' '.$path;
    }

    /**
     * The version stamp of a catalogue: a hash of exactly what was served, so a
     * report says which definitions its figures were filled against.
     *
     * @param  list<array<string, mixed>>  $datasets
     */
    public static function catalogueVersion(array $datasets): string
    {
        return 'sha256:'.hash('sha256', Canonical::encode(['datasets' => $datasets]));
    }

    /**
     * Problems with a catalogue's shape, as GET /api/v1/indicators serves it.
     *
     * @param  mixed  $datasets
     * @return list<string>
     */
    public static function catalogueErrors($datasets): array
    {
        if (! is_array($datasets) || ! array_is_list($datasets)) {
            return ['datasets must be a list.'];
        }

        $errors = [];
        $seen = [];

        foreach ($datasets as $i => $dataset) {
            $code = is_array($dataset) ? ($dataset['code'] ?? null) : null;

            if (! is_string($code) || preg_match(self::CODE, $code) !== 1) {
                $errors[] = sprintf('datasets[%d] needs a code such as CHS-MONTHLY.', $i);

                continue;
            }

            if (isset($seen[$code])) {
                $errors[] = sprintf('The dataset %s appears twice.', $code);
            }

            $seen[$code] = true;

            foreach (['name_en', 'name_fr'] as $key) {
                if (! is_string($dataset[$key] ?? null) || trim($dataset[$key]) === '') {
                    $errors[] = sprintf('The dataset %s needs %s.', $code, $key);
                }
            }

            if (! in_array($dataset['period_type'] ?? null, self::PERIOD_TYPES, true)) {
                $errors[] = sprintf('The dataset %s has an unknown period type.', $code);
            }

            $indicators = $dataset['indicators'] ?? null;

            if (! is_array($indicators) || ! array_is_list($indicators)) {
                $errors[] = sprintf('The dataset %s needs a list of indicators.', $code);

                continue;
            }

            $codes = [];

            foreach ($indicators as $j => $indicator) {
                $icode = is_array($indicator) ? ($indicator['code'] ?? null) : null;

                if (! is_string($icode) || preg_match(self::CODE, $icode) !== 1) {
                    $errors[] = sprintf('%s indicators[%d] needs a code such as OPD.NEW.', $code, $j);

                    continue;
                }

                if (isset($codes[$icode])) {
                    $errors[] = sprintf('%s lists the indicator %s twice.', $code, $icode);
                }

                $codes[$icode] = true;

                foreach (['name_en', 'name_fr'] as $key) {
                    if (! is_string($indicator[$key] ?? null) || trim($indicator[$key]) === '') {
                        $errors[] = sprintf('%s/%s needs %s.', $code, $icode, $key);
                    }
                }

                if (! in_array($indicator['value_type'] ?? null, self::VALUE_TYPES, true)) {
                    $errors[] = sprintf('%s/%s needs value_type integer or number.', $code, $icode);
                } elseif ($indicator['value_type'] === 'number' && (! is_int($indicator['scale'] ?? null) || $indicator['scale'] < 0 || $indicator['scale'] > self::MAX_SCALE)) {
                    $errors[] = sprintf('%s/%s is a number and needs a scale of 0 to %d.', $code, $icode, self::MAX_SCALE);
                }

                if (! in_array($indicator['disaggregation'] ?? null, self::DISAGGREGATIONS, true)) {
                    $errors[] = sprintf('%s/%s has an unknown disaggregation.', $code, $icode);
                }

                $rule = $indicator['rule'] ?? null;

                if ($rule !== null && (! is_array($rule) || ! is_int($rule['rule_version'] ?? null))) {
                    $errors[] = sprintf('%s/%s has a rule without a rule_version.', $code, $icode);
                }
            }
        }

        return $errors;
    }

    /**
     * Whether a value has the right form for its type: an int for "integer", a
     * decimal string for "number" (never a JSON float: it would break the
     * signature). Counts and rates are never negative.
     *
     * @param  mixed  $value
     */
    public static function isValue($value): bool
    {
        return (is_int($value) && $value >= 0)
            || (is_string($value) && preg_match('/^(0|[1-9][0-9]*)(\.[0-9]{1,'.self::MAX_SCALE.'})?$/', $value) === 1);
    }

    /**
     * Add values of one kind exactly: ints as ints, decimal strings as decimal strings.
     *
     * @param  list<int|string>  $values
     */
    public static function sum(array $values): int|string
    {
        if ($values === [] || is_int($values[0])) {
            return array_sum(array_map('intval', $values));
        }

        $scale = max(array_map(fn (string $v) => str_contains($v, '.') ? strlen(substr($v, strpos($v, '.') + 1)) : 0, $values));
        $total = '0';

        foreach ($values as $value) {
            $total = bcadd($total, (string) $value, $scale);
        }

        return $total;
    }

    /** Whether two values of the same kind are equal: 12.50 and 12.5 are. */
    public static function same(int|string $a, int|string $b): bool
    {
        if (is_int($a) && is_int($b)) {
            return $a === $b;
        }

        return bccomp((string) $a, (string) $b, self::MAX_SCALE) === 0;
    }
}
