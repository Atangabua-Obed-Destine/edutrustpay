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
 * Since 1.7 an indicator may also be broken down its own way ("custom": any of
 * sex, its own age groups and pregnancy, as each section of the Ministry's RMA
 * does), be one of a list of options ("functional", "not functional"), be
 * reported quarterly, and carry a rule from a registry both sides check.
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

    public const DISAGGREGATIONS = ['none', 'sex', 'age', 'sex_age', 'custom'];

    public const VALUE_TYPES = ['integer', 'number', 'option'];

    /** Since 1.7: whether pregnant, not pregnant, or not recorded. */
    public const PREGNANCY = ['p', 'np', 'x'];

    /** Since 1.7: the units an age group's bounds are counted in. */
    public const AGE_UNITS = ['d', 'm', 'y'];

    /** Since 1.7: an age group's key; "unknown" is the cell always added. */
    public const AGE_GROUP_KEY = '/^[a-z0-9][a-z0-9_]{0,15}$/';

    public const MAX_AGE_GROUPS = 20;

    public const MAX_CELLS = 400;

    /** Since 1.7: an option's code. It starts with a letter, so it is never taken for a number. */
    public const OPTION_CODE = '/^[a-z][a-z0-9_]{0,31}$/';

    public const MIN_OPTIONS = 2;

    public const MAX_OPTIONS = 20;

    /** Since 1.7: "quarterly" lines are sent only in a quarter's last month and cover the quarter. */
    public const FREQUENCIES = ['monthly', 'quarterly'];

    /** Since 1.7: a free code the catalogue declares and each facility matches to its own lab tests, products, accounts or roles. */
    public const TAG = '/^[a-z][a-z0-9_.-]{0,47}$/';

    /** Since 1.7: an ICD-10 code or prefix: a chapter letter, a category, or a subcategory (O, B50, B50.0). */
    public const ICD10_PREFIX = '/^[A-Z]([0-9]{1,2}|[0-9]{2}\.[0-9A-Z]{1,2})?$/';

    /**
     * Since 1.7, with rule_version 2: what a facility's system can count, and
     * the parameters each kind takes. Both sides check a rule against this,
     * so the console offers only what a facility can compute. A parameter is
     * a list of allowed values, "tag", "icd10[]", "int", "bool", "number" (a
     * whole number or a decimal string, never a float), "who" or "rules"
     * (the parts of a sum); a "?" after
     * its name makes it optional. "none" means typed in by hand.
     *
     * "who" narrows the people counted: {"sex": "m"|"f", "age_from": [n, u],
     * "age_to": [n, u], "pregnant": true|false}, any of them; ages half-open
     * and in completed units, as for age groups; pregnant is the visit's
     * answer or an antenatal record open on the day.
     *
     * Since 1.8 (RULE_PARAMS_FROM): who, the lab test's value_below,
     * value_at_least and species, the antenatal visit's from_weeks (at least
     * n completed weeks) and bp_high (140/90 or above), and dispensing's free
     * and dose (the nth time in the current pregnancy).
     *
     * Since 1.9 (SUMS_FROM): a diagnosis counted only for patients who did
     * (tested "yes") or did not (tested "no") have a test with test_tag in
     * the same episode: on the same visit or, for a lab request with no
     * visit, for the same patient within 3 days of the diagnosis. The two
     * come together. And "sum": {"kind": "sum", "of": [rule, rule, ...]},
     * 2 to MAX_SUM_PARTS full rule_version 2 rules of kinds that count
     * people or events, added up cell by cell; each part fits the line's
     * own value type and breakdown, and the parts must not overlap (count
     * each person or event once). If any part cannot be worked out, the
     * line is typed in by hand, like any other.
     *
     * @var array<string, array{params: array<string, string|list<string>>, value_types: list<string>, breakdown: bool}>
     */
    public const RULE_KINDS = [
        'consultations' => ['params' => ['case' => ['all', 'new'], 'who?' => 'who'], 'value_types' => ['integer'], 'breakdown' => true],
        'diagnosis' => ['params' => ['icd10_prefixes' => 'icd10[]', 'setting?' => ['consultation', 'admission', 'any'], 'case' => ['all', 'new'], 'certainty?' => ['any', 'confirmed', 'suspected'], 'who?' => 'who', 'test_tag?' => 'tag', 'tested?' => ['yes', 'no']], 'value_types' => ['integer'], 'breakdown' => true],
        'lab_tests' => ['params' => ['test_tag' => 'tag', 'result' => ['any', 'positive', 'negative'], 'measure?' => ['tests', 'patients'], 'value_below?' => 'number', 'value_at_least?' => 'number', 'species?' => ['pf', 'pf_mixed', 'non_pf', 'vivax', 'malariae', 'ovale', 'mixed'], 'who?' => 'who'], 'value_types' => ['integer'], 'breakdown' => true],
        'lab_activity' => ['params' => ['discipline_tag?' => 'tag', 'measure' => ['samples', 'exams', 'results']], 'value_types' => ['integer'], 'breakdown' => false],
        'dispensing' => ['params' => ['product_tag' => 'tag', 'measure' => ['patients', 'quantity'], 'icd10_prefixes?' => 'icd10[]', 'free?' => 'bool', 'dose?' => ['1', '2', '3', '4p'], 'who?' => 'who'], 'value_types' => ['integer'], 'breakdown' => true],
        'stock' => ['params' => ['product_tag' => 'tag', 'measure' => ['opening', 'received', 'consumed', 'losses', 'expiring_3m', 'cmm', 'closing', 'stockout_days']], 'value_types' => ['integer', 'number'], 'breakdown' => false],
        'admissions' => ['params' => ['icd10_prefixes?' => 'icd10[]', 'who?' => 'who'], 'value_types' => ['integer'], 'breakdown' => true],
        'avg_stay' => ['params' => [], 'value_types' => ['number'], 'breakdown' => false],
        'bed_days' => ['params' => [], 'value_types' => ['integer'], 'breakdown' => false],
        'beds_available' => ['params' => [], 'value_types' => ['integer'], 'breakdown' => false],
        'bed_occupancy' => ['params' => [], 'value_types' => ['number'], 'breakdown' => false],
        'surgeries' => ['params' => ['size' => ['major', 'minor', 'all'], 'who?' => 'who'], 'value_types' => ['integer'], 'breakdown' => true],
        'referrals_out' => ['params' => ['who?' => 'who'], 'value_types' => ['integer'], 'breakdown' => true],
        'emergencies' => ['params' => ['who?' => 'who'], 'value_types' => ['integer'], 'breakdown' => true],
        'antenatal_visits' => ['params' => ['visit' => ['1', '2', '3', '4', '5p', 'all'], 'before_weeks?' => 'int', 'from_weeks?' => 'int', 'bp_high?' => 'bool'], 'value_types' => ['integer'], 'breakdown' => true],
        'deliveries' => ['params' => ['type' => ['all', 'caesarean', 'vaginal']], 'value_types' => ['integer'], 'breakdown' => true],
        'live_births' => ['params' => [], 'value_types' => ['integer'], 'breakdown' => true],
        'stillbirths' => ['params' => ['type' => ['all', 'fresh', 'macerated']], 'value_types' => ['integer'], 'breakdown' => true],
        'low_birth_weight' => ['params' => [], 'value_types' => ['integer'], 'breakdown' => true],
        'deaths' => ['params' => ['group' => ['all', 'under5', 'neonatal', 'maternal'], 'place?' => ['any', 'in_facility', 'arrived_dead'], 'neonatal_window?' => ['0_24h', '1_6d', '7_27d'], 'who?' => 'who'], 'value_types' => ['integer'], 'breakdown' => true],
        'staff' => ['params' => ['category' => 'tag', 'measure' => ['in_post', 'joined', 'left', 'paid_state', 'paid_local']], 'value_types' => ['integer'], 'breakdown' => true],
        'finance' => ['params' => ['heading' => 'tag', 'flow' => ['receipts', 'expenses']], 'value_types' => ['integer', 'number'], 'breakdown' => false],
        'sum' => ['params' => ['of' => 'rules'], 'value_types' => ['integer'], 'breakdown' => true],
        'none' => ['params' => [], 'value_types' => ['integer', 'number', 'option'], 'breakdown' => true],
    ];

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
    public static function cells(string $disaggregation, ?array $breakdown = null): array
    {
        return match ($disaggregation) {
            'sex' => self::SEXES,
            'age' => self::AGE_BANDS,
            'sex_age' => array_merge(...array_map(fn (string $s) => array_map(fn (string $a) => $s.'.'.$a, self::AGE_BANDS), self::SEXES)),
            'custom' => $breakdown === null ? [] : self::customCells($breakdown),
            default => [],
        };
    }

    /**
     * The dimensions a "custom" breakdown has, in cell-key order, each with
     * its values in order: sex, then age (groups, then "unknown"), then
     * pregnancy. Only those it uses.
     *
     * @param  array<string, mixed>  $breakdown
     * @return array<string, list<string>>
     */
    public static function dimensions(array $breakdown): array
    {
        $dimensions = [];

        if (($breakdown['sex'] ?? false) === true) {
            $dimensions['sex'] = self::SEXES;
        }

        if (is_array($breakdown['age_groups'] ?? null) && $breakdown['age_groups'] !== []) {
            $dimensions['age'] = array_merge(array_map(fn ($g) => (string) ($g['key'] ?? ''), $breakdown['age_groups']), ['unknown']);
        }

        if (($breakdown['pregnancy'] ?? false) === true) {
            $dimensions['pregnancy'] = self::PREGNANCY;
        }

        return $dimensions;
    }

    /**
     * Every cell of a "custom" breakdown, in order: "f.15_24y.p" for sex, age
     * group and pregnancy, fewer parts when it uses fewer.
     *
     * @param  array<string, mixed>  $breakdown
     * @return list<string>
     */
    public static function customCells(array $breakdown): array
    {
        $cells = [''];

        foreach (self::dimensions($breakdown) as $values) {
            $next = [];

            foreach ($cells as $prefix) {
                foreach ($values as $value) {
                    $next[] = $prefix === '' ? $value : $prefix.'.'.$value;
                }
            }

            $cells = $next;
        }

        return $cells === [''] ? [] : $cells;
    }

    /**
     * Whether a cell key has the form of a "custom" cell. Which cells an
     * indicator has comes from the catalogue it was filled against.
     */
    public static function isCustomCell(string $key): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9_]{0,15}(\.[a-z0-9][a-z0-9_]{0,15}){0,2}$/', $key) === 1;
    }

    /**
     * Whether keys can be a whole "custom" breakdown without its catalogue:
     * each cell well formed, all with the same parts, every combination of
     * those parts present, and each part complete: m, f and x; p, np and x;
     * or age groups with "unknown". Which groups, the catalogue says.
     *
     * @param  list<string>  $keys
     */
    public static function isCustomSet(array $keys): bool
    {
        if ($keys === [] || array_filter($keys, fn (string $k) => ! self::isCustomCell($k)) !== []) {
            return false;
        }

        $parts = array_map(fn (string $k) => explode('.', $k), $keys);
        $width = count($parts[0]);

        if (array_filter($parts, fn (array $p) => count($p) !== $width) !== []) {
            return false;
        }

        $combinations = 1;

        for ($i = 0; $i < $width; $i++) {
            $values = array_values(array_unique(array_column($parts, $i)));
            $sorted = $values;
            sort($sorted);
            $sexes = self::SEXES;
            sort($sexes);
            $pregnancy = self::PREGNANCY;
            sort($pregnancy);

            if ($sorted !== $sexes && $sorted !== $pregnancy && ! in_array('unknown', $values, true)) {
                return false;
            }

            $combinations *= count($values);
        }

        return $combinations === count(array_unique($keys));
    }

    /**
     * An age bound in comparable form: years become months, days stay days.
     *
     * @param  mixed  $bound
     * @return array{0: int, 1: string}|null
     */
    private static function bound($bound): ?array
    {
        if (! is_array($bound) || count($bound) !== 2 || ! is_int($bound[0] ?? null) || $bound[0] < 0 || ! in_array($bound[1] ?? null, self::AGE_UNITS, true)) {
            return null;
        }

        return $bound[1] === 'y' ? [$bound[0] * 12, 'm'] : [$bound[0], $bound[1]];
    }

    /**
     * Problems with a "custom" breakdown: at least one dimension; age groups
     * half-open [from, to), starting at 0, each "to" the next "from", only the
     * last open; at most 20 groups and 400 cells.
     *
     * @param  mixed  $breakdown
     * @return list<string>
     */
    public static function breakdownErrors($breakdown): array
    {
        if (! is_array($breakdown) || array_is_list($breakdown) && $breakdown !== []) {
            return ['needs a breakdown: {"sex": true|false, "age_groups": [...], "pregnancy": true|false}.'];
        }

        $errors = [];

        foreach (['sex', 'pregnancy'] as $flag) {
            if (array_key_exists($flag, $breakdown) && ! is_bool($breakdown[$flag])) {
                $errors[] = sprintf('breakdown.%s must be true or false.', $flag);
            }
        }

        $groups = $breakdown['age_groups'] ?? [];

        if (! is_array($groups) || ! array_is_list($groups)) {
            return array_merge($errors, ['breakdown.age_groups must be a list.']);
        }

        if (count($groups) > self::MAX_AGE_GROUPS) {
            $errors[] = sprintf('breakdown.age_groups has more than %d groups.', self::MAX_AGE_GROUPS);
        }

        $keys = [];
        $previousTo = [0, 'm'];

        foreach ($groups as $i => $group) {
            $key = is_array($group) ? ($group['key'] ?? null) : null;

            if (! is_string($key) || preg_match(self::AGE_GROUP_KEY, $key) !== 1 || $key === 'unknown') {
                $errors[] = sprintf('breakdown.age_groups[%d] needs a key such as 5_14y (lower case, digits, underscore; not "unknown").', $i);

                continue;
            }

            if (isset($keys[$key])) {
                $errors[] = sprintf('The age group %s appears twice.', $key);
            }

            $keys[$key] = true;
            $from = self::bound($group['from'] ?? null);
            $to = ($group['to'] ?? null) === null ? null : self::bound($group['to']);

            if ($from === null || (($group['to'] ?? null) !== null && $to === null)) {
                $errors[] = sprintf('The age group %s needs from and to as [number, "d"|"m"|"y"], to null only when open.', $key);

                continue;
            }

            $first = $i === 0;

            if ($first ? $from[0] !== 0 : $from !== $previousTo) {
                $errors[] = $first
                    ? sprintf('The age group %s must start at 0.', $key)
                    : sprintf('The age group %s must start where the one before it ends.', $key);
            }

            if ($to === null && $i !== count($groups) - 1) {
                $errors[] = sprintf('Only the last age group may be open; %s is not last.', $key);
            }

            if ($to !== null && $from[1] === $to[1] && $to[0] <= $from[0]) {
                $errors[] = sprintf('The age group %s must end after it starts.', $key);
            }

            if ($to !== null && $from[1] === 'm' && $to[1] === 'd') {
                $errors[] = sprintf('The age group %s cannot start in months and end in days.', $key);
            }

            $previousTo = $to ?? [PHP_INT_MAX, 'm'];
        }

        if ($errors === [] && self::dimensions($breakdown) === []) {
            $errors[] = 'A custom breakdown needs at least one of sex, age groups or pregnancy.';
        }

        if ($errors === [] && count(self::customCells($breakdown)) > self::MAX_CELLS) {
            $errors[] = sprintf('The breakdown has more than %d cells.', self::MAX_CELLS);
        }

        return $errors;
    }

    /**
     * Problems with a rule. rule_version 1 is free-form (1.6); rule_version 2
     * must be a kind from RULE_KINDS with exactly its parameters, fitting the
     * indicator's value type and breakdown.
     *
     * @param  mixed  $rule
     * @return list<string>
     */
    public static function ruleErrors($rule, string $valueType = 'integer', bool $brokenDown = false): array
    {
        if ($rule === null) {
            return [];
        }

        if (! is_array($rule) || ! is_int($rule['rule_version'] ?? null)) {
            return ['has a rule without a rule_version.'];
        }

        if ($rule['rule_version'] !== 2) {
            return $rule['rule_version'] === 1 ? [] : ['has a rule_version other than 1 or 2.'];
        }

        $kind = $rule['kind'] ?? null;
        $spec = is_string($kind) ? (self::RULE_KINDS[$kind] ?? null) : null;

        if ($spec === null) {
            return [sprintf('has an unknown rule kind %s.', is_string($kind) ? '"'.$kind.'"' : '')];
        }

        $errors = [];

        if (! in_array($valueType, $spec['value_types'], true)) {
            $errors[] = sprintf('is %s, but the rule kind %s counts %s.', $valueType, $kind, implode(' or ', $spec['value_types']));
        }

        if ($brokenDown && ! $spec['breakdown']) {
            $errors[] = sprintf('is broken down, but the rule kind %s cannot be.', $kind);
        }

        $known = ['rule_version' => true, 'kind' => true];

        foreach ($spec['params'] as $name => $type) {
            $optional = str_ends_with($name, '?');
            $name = rtrim($name, '?');
            $known[$name] = true;

            if (! array_key_exists($name, $rule)) {
                if (! $optional) {
                    $errors[] = sprintf('needs the rule parameter %s.', $name);
                }

                continue;
            }

            $value = $rule[$name];
            $ok = match (true) {
                is_array($type) => is_string($value) && in_array($value, $type, true),
                $type === 'tag' => is_string($value) && preg_match(self::TAG, $value) === 1,
                $type === 'int' => is_int($value) && $value >= 0,
                $type === 'bool' => is_bool($value),
                $type === 'number' => self::isValue($value),
                $type === 'who' => self::whoErrors($value) === [],
                $type === 'rules' => self::partsErrors($value, $valueType, $brokenDown) === [],
                $type === 'icd10[]' => is_array($value) && array_is_list($value) && $value !== []
                    && array_filter($value, fn ($p) => ! is_string($p) || preg_match(self::ICD10_PREFIX, $p) !== 1) === [],
                default => false,
            };

            if (! $ok) {
                $errors[] = sprintf('has a bad rule parameter %s: %s.', $name, match (true) {
                    is_array($type) => 'one of '.implode(', ', $type),
                    $type === 'tag' => 'a tag such as "malaria" (lower case)',
                    $type === 'int' => 'a whole number',
                    $type === 'bool' => 'true or false',
                    $type === 'number' => 'a whole number or a decimal string such as "9.5"',
                    $type === 'who' => implode(' ', self::whoErrors($value)),
                    $type === 'rules' => implode(' ', self::partsErrors($value, $valueType, $brokenDown)),
                    default => 'a list of ICD-10 codes or prefixes such as ["B50", "B54"]',
                });
            }
        }

        foreach (array_keys($rule) as $name) {
            if (! isset($known[$name])) {
                $errors[] = sprintf('has a rule parameter %s the kind %s does not take.', $name, $kind);
            }
        }

        if ($kind === 'diagnosis' && array_key_exists('test_tag', $rule) !== array_key_exists('tested', $rule)) {
            $errors[] = 'has test_tag without tested, or tested without test_tag: they come together.';
        }

        return $errors;
    }

    /**
     * Problems with a "who" filter (1.8).
     *
     * @param  mixed  $who
     * @return list<string>
     */
    public static function whoErrors($who): array
    {
        if (! is_array($who) || $who === [] || array_is_list($who)) {
            return ['who is an object with any of sex, age_from, age_to and pregnant'];
        }

        $errors = [];

        foreach (array_keys($who) as $key) {
            if (! in_array($key, ['sex', 'age_from', 'age_to', 'pregnant'], true)) {
                $errors[] = sprintf('who does not take %s', $key);
            }
        }

        if (array_key_exists('sex', $who) && ! in_array($who['sex'], ['m', 'f'], true)) {
            $errors[] = 'who.sex is m or f';
        }

        if (array_key_exists('pregnant', $who) && ! is_bool($who['pregnant'])) {
            $errors[] = 'who.pregnant is true or false';
        }

        $from = array_key_exists('age_from', $who) ? self::bound($who['age_from']) : [0, 'm'];
        $to = array_key_exists('age_to', $who) ? self::bound($who['age_to']) : null;

        if ($from === null || (array_key_exists('age_to', $who) && $to === null)) {
            $errors[] = 'who.age_from and who.age_to are [number, "d"|"m"|"y"]';
        } elseif ($to !== null && $from[1] === $to[1] && $to[0] <= $from[0]) {
            $errors[] = 'who.age_to comes after who.age_from';
        }

        return $errors;
    }

    /** Since 1.9: the most rules one "sum" adds up. */
    public const MAX_SUM_PARTS = 10;

    /** Kinds a "sum" may not add: another sum, a line typed by hand, or one that is not a count. */
    private const NOT_SUMMED = ['sum', 'none', 'avg_stay', 'bed_occupancy', 'finance'];

    /**
     * Problems with the parts of a "sum" (1.9): each a full rule_version 2
     * rule fitting the line's own value type and breakdown.
     *
     * @param  mixed  $parts
     * @return list<string>
     */
    public static function partsErrors($parts, string $valueType = 'integer', bool $brokenDown = false): array
    {
        if (! is_array($parts) || ! array_is_list($parts) || count($parts) < 2 || count($parts) > self::MAX_SUM_PARTS) {
            return [sprintf('of is a list of 2 to %d rules', self::MAX_SUM_PARTS)];
        }

        $errors = [];

        foreach ($parts as $n => $part) {
            if (! is_array($part) || ($part['rule_version'] ?? null) !== 2) {
                $errors[] = sprintf('of[%d] is a rule with rule_version 2', $n);

                continue;
            }

            if (in_array($part['kind'] ?? null, self::NOT_SUMMED, true)) {
                $errors[] = sprintf('of[%d] cannot be of kind %s', $n, $part['kind']);

                continue;
            }

            foreach (self::ruleErrors($part, $valueType, $brokenDown) as $error) {
                $errors[] = sprintf('of[%d] %s', $n, rtrim($error, '.'));
            }
        }

        return $errors;
    }

    /**
     * Whether a catalogue indicator uses anything that arrived in 1.7, and so
     * may only be served to an institution at 1.7 or later.
     *
     * @param  array<string, mixed>  $indicator
     */
    public static function needsBreakdownsVersion(array $indicator): bool
    {
        return ($indicator['disaggregation'] ?? null) === 'custom'
            || ($indicator['value_type'] ?? null) === 'option'
            || ($indicator['frequency'] ?? 'monthly') !== 'monthly'
            || (($indicator['rule']['rule_version'] ?? 1) === 2);
    }

    /**
     * The rule parameters that arrived in 1.8, by kind: a catalogue using one
     * goes only to an institution at 1.8 or later.
     *
     * @var array<string, list<string>>
     */
    public const PARAMS_FROM_1_8 = [
        'consultations' => ['who'], 'diagnosis' => ['who'], 'admissions' => ['who'], 'surgeries' => ['who'],
        'referrals_out' => ['who'], 'emergencies' => ['who'], 'deaths' => ['who'],
        'lab_tests' => ['who', 'value_below', 'value_at_least', 'species'],
        'dispensing' => ['who', 'free', 'dose'],
        'antenatal_visits' => ['from_weeks', 'bp_high'],
    ];

    /**
     * The rule parameters that arrived in 1.9, by kind; the kind "sum" too.
     *
     * @var array<string, list<string>>
     */
    public const PARAMS_FROM_1_9 = [
        'diagnosis' => ['test_tag', 'tested'],
    ];

    /**
     * The lowest contract version that can read a catalogue indicator:
     * 1.6, 1.7 for breakdowns, options, quarterly lines and registered
     * rules, 1.8 for the rule parameters that came then, 1.9 for a sum or a
     * diagnosis with or without a test.
     *
     * @param  array<string, mixed>  $indicator
     */
    public static function minimumVersion(array $indicator): string
    {
        $rule = is_array($indicator['rule'] ?? null) ? $indicator['rule'] : [];

        if (($rule['rule_version'] ?? 1) === 2 && (($rule['kind'] ?? null) === 'sum' || array_intersect(array_keys($rule), self::PARAMS_FROM_1_9[$rule['kind'] ?? ''] ?? []) !== [])) {
            return ContractVersion::SUMS_FROM;
        }

        if (($rule['rule_version'] ?? 1) === 2 && array_intersect(array_keys($rule), self::PARAMS_FROM_1_8[$rule['kind'] ?? ''] ?? []) !== []) {
            return ContractVersion::RULE_PARAMS_FROM;
        }

        return self::needsBreakdownsVersion($indicator) ? ContractVersion::BREAKDOWNS_FROM : ContractVersion::INDICATORS_FROM;
    }

    /** Whether a quarterly line is due in a period (YYYY-MM): only in a quarter's last month. */
    public static function isDue(string $frequency, string $period): bool
    {
        return $frequency !== 'quarterly' || in_array(substr($period, 5, 2), ['03', '06', '09', '12'], true);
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

                $valueType = $indicator['value_type'] ?? null;
                $disaggregation = $indicator['disaggregation'] ?? null;

                if (! in_array($valueType, self::VALUE_TYPES, true)) {
                    $errors[] = sprintf('%s/%s needs value_type integer, number or option.', $code, $icode);
                } elseif ($valueType === 'number' && (! is_int($indicator['scale'] ?? null) || $indicator['scale'] < 0 || $indicator['scale'] > self::MAX_SCALE)) {
                    $errors[] = sprintf('%s/%s is a number and needs a scale of 0 to %d.', $code, $icode, self::MAX_SCALE);
                }

                if (! in_array($disaggregation, self::DISAGGREGATIONS, true)) {
                    $errors[] = sprintf('%s/%s has an unknown disaggregation.', $code, $icode);
                }

                if ($disaggregation === 'custom') {
                    foreach (self::breakdownErrors($indicator['breakdown'] ?? null) as $error) {
                        $errors[] = sprintf('%s/%s %s', $code, $icode, $error);
                    }

                    if ($valueType !== 'integer') {
                        $errors[] = sprintf('%s/%s is broken down its own way, so it is a whole number.', $code, $icode);
                    }
                } elseif (array_key_exists('breakdown', $indicator)) {
                    $errors[] = sprintf('%s/%s has a breakdown but is not "custom".', $code, $icode);
                }

                if ($valueType === 'option') {
                    $options = $indicator['options'] ?? null;
                    $optionCodes = is_array($options) && array_is_list($options) ? array_map(fn ($o) => is_array($o) ? ($o['code'] ?? null) : null, $options) : [];

                    if (count($optionCodes) < self::MIN_OPTIONS || count($optionCodes) > self::MAX_OPTIONS
                        || array_filter($optionCodes, fn ($c) => ! is_string($c) || preg_match(self::OPTION_CODE, $c) !== 1) !== []
                        || count(array_unique($optionCodes)) !== count($optionCodes)
                        || array_filter($options, fn ($o) => ! is_string($o['name_en'] ?? null) || trim($o['name_en']) === '' || ! is_string($o['name_fr'] ?? null) || trim($o['name_fr']) === '') !== []) {
                        $errors[] = sprintf('%s/%s needs %d to %d options, each with a distinct code such as "functional", name_en and name_fr.', $code, $icode, self::MIN_OPTIONS, self::MAX_OPTIONS);
                    }

                    if ($disaggregation !== 'none') {
                        $errors[] = sprintf('%s/%s is a choice of options, so it is not broken down.', $code, $icode);
                    }
                } elseif (array_key_exists('options', $indicator)) {
                    $errors[] = sprintf('%s/%s has options but is not an option.', $code, $icode);
                }

                if (array_key_exists('frequency', $indicator) && ! in_array($indicator['frequency'], self::FREQUENCIES, true)) {
                    $errors[] = sprintf('%s/%s has an unknown frequency.', $code, $icode);
                }

                foreach (self::ruleErrors($indicator['rule'] ?? null, is_string($valueType) ? $valueType : 'integer', $disaggregation !== 'none') as $error) {
                    $errors[] = sprintf('%s/%s %s', $code, $icode, $error);
                }
            }
        }

        return $errors;
    }

    /** Since 1.7: whether a value has the form of an option code. */
    public static function isOption($value): bool
    {
        return is_string($value) && preg_match(self::OPTION_CODE, $value) === 1;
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
