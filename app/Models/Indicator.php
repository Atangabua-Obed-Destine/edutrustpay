<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Support\FormCalendar;
use App\Support\Sector;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * One indicator in a dataset: "New consultations, by sex and age". Its code is
 * stable once used; its rule tells a facility's system how to count it and is
 * stored and passed on as it is.
 */
class Indicator extends Model
{
    use Auditable;

    protected $fillable = [
        'indicator_dataset_id', 'code', 'dhis2_code', 'name_en', 'name_fr', 'section_en', 'section_fr',
        'value_type', 'scale', 'disaggregation', 'breakdown', 'options', 'frequency', 'over_months', 'rule', 'starter_fingerprint', 'sort_order', 'is_active',
    ];

    protected function casts(): array
    {
        return ['rule' => 'array', 'breakdown' => 'array', 'options' => 'array', 'is_active' => 'boolean', 'scale' => 'integer', 'sort_order' => 'integer'];
    }

    /** Every cell of its breakdown, in the contract's order; none when not broken down. */
    public function cells(): array
    {
        return \EdutrustPay\Contract\Indicators::cells($this->disaggregation, $this->breakdown);
    }

    /**
     * Its breakdown's dimensions, each value with a label: sex, age, pregnancy.
     *
     * @return array<string, array<string, string>>
     */
    public function dimensions(): array
    {
        $sexes = ['m' => __('Male'), 'f' => __('Female'), 'x' => __('Not recorded')];
        $bands = ['lt1' => __('under 1'), '1_4' => '1–4', '5_14' => '5–14', '15_24' => '15–24', '25_59' => '25–59', '60p' => '60+', 'unknown' => __('age not recorded')];

        return match ($this->disaggregation) {
            'sex' => ['sex' => $sexes],
            'age' => ['age' => $bands],
            'sex_age' => ['sex' => $sexes, 'age' => $bands],
            'custom' => collect(\EdutrustPay\Contract\Indicators::dimensions($this->breakdown ?? []))->map(fn ($values, $dimension) => collect($values)->mapWithKeys(fn ($v) => [$v => match ($dimension) {
                'sex' => $sexes[$v],
                'pregnancy' => ['p' => __('Pregnant'), 'np' => __('Not pregnant'), 'x' => __('Not recorded')][$v],
                default => $v === 'unknown' ? __('age not recorded') : self::ageLabel(collect($this->breakdown['age_groups'])->firstWhere('key', $v)),
            }])->all())->all(),
            default => [],
        };
    }

    /**
     * Its breakdown laid out as a table: ages across, or else the last
     * dimension; the other dimensions down. Each cell names its key.
     *
     * @return array{rows: array<string, string>, cols: array<string, string>, key: \Closure(string, string): string}
     */
    public function grid(): array
    {
        $dimensions = $this->dimensions();

        if ($dimensions === []) {
            return ['rows' => [], 'cols' => [], 'key' => fn () => ''];
        }

        $across = array_key_exists('age', $dimensions) ? 'age' : array_key_last($dimensions);
        $down = array_diff_key($dimensions, [$across => true]);
        $rows = [[]];

        foreach ($down as $dimension => $values) {
            $next = [];
            foreach ($rows as $row) {
                foreach ($values as $value => $label) {
                    $next[] = $row + [$dimension => [$value, $label]];
                }
            }
            $rows = $next;
        }

        $order = array_keys($dimensions);
        $rowList = [];

        foreach ($rows as $row) {
            $rowList[json_encode(array_map(fn ($p) => $p[0], $row))] = implode(', ', array_map(fn ($p) => $p[1], $row));
        }

        return [
            'rows' => $rowList,
            'cols' => $dimensions[$across],
            'key' => function (string $row, string $col) use ($order, $across) {
                $parts = (array) json_decode($row, true) + [$across => $col];

                return implode('.', array_map(fn ($d) => $parts[$d], $order));
            },
        ];
    }

    /** "0–59 months", "5–14 years", "15 years and over", "28 days – 11 months". */
    public static function ageLabel(?array $group): string
    {
        if (! $group) {
            return '';
        }

        $unit = fn (int $n, string $u) => trans_choice(['d' => '{1}day|[0,*]days', 'm' => '{1}month|[0,*]months', 'y' => '{1}year|[0,*]years'][$u], $n);
        [$a, $ua] = $group['from'];

        if ($group['to'] === null) {
            return __(':n :unit and over', ['n' => $a, 'unit' => $unit($a, $ua)]);
        }

        [$b, $ub] = $group['to'];
        $b--;

        if ($ua === $ub) {
            return $a === $b ? $a.' '.$unit($a, $ua) : $a.'–'.$b.' '.$unit($b, $ub);
        }

        return $a.' '.$unit($a, $ua).' – '.$b.' '.$unit($b, $ub);
    }

    /** What it is broken down by, in words. */
    public function breakdownText(): string
    {
        if ($this->value_type === 'option') {
            return __('one of :n options', ['n' => count($this->options ?? [])]);
        }

        $words = ['sex' => __('sex'), 'age' => __('age'), 'pregnancy' => __('pregnancy')];

        return $this->disaggregation === 'none' ? '—' : implode(__(' and '), array_map(fn ($d) => $words[$d], array_keys($this->dimensions())));
    }

    public function optionName(?string $code): string
    {
        $option = collect($this->options ?? [])->firstWhere('code', $code);

        return $option ? (app()->getLocale() === 'fr' ? $option['name_fr'] : $option['name_en']) : (string) $code;
    }

    /** Whether it is due for a month: a quarterly line only in a quarter's last month, a termly one in a term's. */
    public function isDue(string $period): bool
    {
        return FormCalendar::isDue($this->frequency ?? 'monthly', $period);
    }

    /** Whether it counts something out of a health record: patients, tests, medicines, beds. */
    public function countsHealth(): bool
    {
        $health = fn (array $rule): bool => ! in_array($rule['kind'] ?? 'none', ['none', 'staff', 'finance', 'sum'], true)
            || collect((array) ($rule['of'] ?? []))->contains(fn ($part) => is_array($part) && ! in_array($part['kind'] ?? 'none', ['none', 'staff', 'finance'], true));

        return filled($this->dhis2_code) || $health((array) ($this->rule ?? []));
    }

    /** What a person may choose for "Over several months". Only a count is offered it: see overTime(). */
    public const OVER_MONTHS = ['sum', 'last'];

    /** Whether "Over several months" is a choice for this line, or follows from what it is. */
    public function choosesOverMonths(): bool
    {
        return $this->value_type === 'integer' && ! in_array($this->rule['kind'] ?? 'none', ['stock'], true);
    }

    /** Words that name what is there, and is there again next month, in the names a person gives a line. */
    public const HEAD_COUNTS = '\b(pupils?|students?|learners?|teachers?|lecturers?|staff|employees?|boarders?|orphans?|enrol\w*|on roll|classrooms?|desks?|beds?|élèves?|eleves?|étudiants?|etudiants?|enseignants?|professeurs?|personnel|effectifs?|inscrits?|internes?|salles?|tables?-bancs?|lits?)\b';

    /** Words that make it something that happened in the month after all: "pupils absent", "teachers trained". */
    public const EVENTS = '\b(absen\w*|dismiss\w*|suspen\w*|expel\w*|admitted|registered for|sat|pass\w*|fail\w*|train\w*|vaccinat\w*|treated|tested|seen|visit\w*|died|deaths?|left|joined|new|days?|hours?|jours?|heures?|renvoy\w*|exclu\w*|admis\w*|nouveaux?|nouvelles?|form[ée]\w*|partis?|reçus?|échec\w*)\b';

    /**
     * More of a school's own head counts, written without accents (see
     * nameWords). A hospital keeps its reading: "Children with malaria" there
     * is so many cases, new ones each month.
     */
    private const SCHOOL_HEAD_COUNTS = '\b(boys?|girls?|child|children|candidates?|scholars?|sisters?|brothers?|priests?|toilets?|latrines?|computers?|laptops?|benches|chairs?|repeaters?|textbooks?|books?|classes|streams?|catholics?|refugees?|water points?|buildings?|nurses?|posts?|garcons?|filles?|enfants?|candidats?|externes?|soeurs?|freres?|pretres?|toilettes?|ordinateurs?|bancs?|chaises?|redoublante?s?|manuels?|livres?|catholiques?|refugiee?s?|points? d.eau|batiments?|infirmieres?|infirmiers?|postes?)\b';

    /** What was done to them or for them after all: "computers bought", "meals given to girls". Without accents too. */
    private const SCHOOL_EVENTS = '\b(given|bought|purchased|received|donated|sold|lost|stolen|repaired|built|held(?! back)|taught|missed|lent|borrowed|issued|punish\w*|transfer\w*|bapti[sz]\w*|bapteme\w*|confirmed|communions?|meals?|mass|masses|lessons?|meetings?|cases?|sick|accidents?|achete\w*|recue?s?|vendue?s?|perdue?s?|voles?|repare\w*|manquee?s?|tenue?s?|pretee?s?|empruntee?s?|construit\w*|distribu\w*|puni\w*|donnee?s?|repas|messes?|reunions?|cas|malades?)\b';

    /** "Day pupils" are pupils, not days, and candidates registered for an examination stay registered. */
    private const SCHOOL_STANDING = '\bday[ -](?=(pupils?|students?|scholars?|boys?|girls?|child|children|care|nursery|schools?)\b)|\bcandidates? registered for\b';

    /**
     * The words "Over several months" is suggested from, for this panel: what
     * is there, what happened, and what only looks as if it happened. The form
     * reads the name as it is typed with the same ones.
     *
     * @return array{there: string, happened: string, standing: ?string}  "standing" only for a school, whose names are read without accents
     */
    public static function nameWords(): array
    {
        return Sector::isSchools() ? [
            'there' => Str::ascii(self::HEAD_COUNTS).'|'.self::SCHOOL_HEAD_COUNTS,
            'happened' => Str::ascii(self::EVENTS).'|'.self::SCHOOL_EVENTS,
            'standing' => self::SCHOOL_STANDING,
        ] : ['there' => self::HEAD_COUNTS, 'happened' => self::EVENTS, 'standing' => null];
    }

    /** Whether the name says it counts what is there, and is there again next month. */
    private static function namesHeadCount(string $name): bool
    {
        $words = self::nameWords();
        if ($words['standing'] !== null) {
            $name = preg_replace('/'.$words['standing'].'/iu', 'pupils ', Str::ascii($name));
        }

        return preg_match('/'.$words['there'].'/iu', $name) && ! preg_match('/'.$words['happened'].'/iu', $name);
    }

    /**
     * What "Over several months" is suggested as, from what the line counts: a
     * head count (pupils, teachers, desks) is the same people again each month,
     * so the last month is taken; what happens in a month is added up.
     */
    public static function suggestOverMonths(?string $name, ?array $rule = null): string
    {
        $kind = $rule['kind'] ?? 'none';

        return match (true) {
            $kind === 'beds_available' => 'last',
            $kind === 'staff' => in_array($rule['measure'] ?? null, ['in_post', 'paid_state', 'paid_local'], true) ? 'last' : 'sum',
            $kind !== 'none' => 'sum',
            default => self::namesHeadCount((string) $name) ? 'last' : 'sum',
        };
    }

    /**
     * How the line reads over several months: as a person chose, or else from
     * what it counts:
     *   sum      what happened in each month, added up (cases, stock used);
     *   first    where the months started (opening stock);
     *   last     where they ended (closing stock, beds, staff in post, an answer);
     *   average  a monthly level (average monthly consumption);
     *   rate     a figure each facility works out itself, not added up.
     */
    public function overTime(): string
    {
        if ($this->value_type === 'option') {
            return 'last';
        }
        if ($this->over_months !== null && $this->choosesOverMonths()) {
            return $this->over_months;
        }
        $rule = (array) ($this->rule ?? []);
        $kind = $rule['kind'] ?? 'none';
        $measure = $rule['measure'] ?? null;

        return match (true) {
            $kind === 'stock' && $measure === 'opening' => 'first',
            $kind === 'stock' && in_array($measure, ['closing', 'expiring_3m'], true) => 'last',
            $kind === 'stock' && $measure === 'cmm' => 'average',
            $kind === 'beds_available' => 'last',
            $kind === 'staff' && in_array($measure, ['in_post', 'paid_state', 'paid_local'], true) => 'last',
            in_array($kind, ['finance', 'stock'], true) => 'sum',
            $this->value_type === 'number' => 'rate',
            default => 'sum',
        };
    }

    public function dataset()
    {
        return $this->belongsTo(IndicatorDataset::class, 'indicator_dataset_id');
    }

    public function name(): string
    {
        return app()->getLocale() === 'fr' ? $this->name_fr : $this->name_en;
    }

    public function section(): ?string
    {
        return app()->getLocale() === 'fr' ? ($this->section_fr ?: $this->section_en) : $this->section_en;
    }

    /** What the line is, as a facility would see it: changes when anything it carries changes. */
    public function fingerprint(): string
    {
        return 'sha256:'.hash('sha256', \EdutrustPay\Contract\Canonical::encode($this->toCatalogue()));
    }

    /** The indicator as the contract's catalogue carries it. */
    public function toCatalogue(): array
    {
        $entry = [
            'code' => $this->code,
            'disaggregation' => $this->disaggregation,
            'name_en' => $this->name_en,
            'name_fr' => $this->name_fr,
            'rule' => $this->rule,
            'section_en' => $this->section_en,
            'section_fr' => $this->section_fr,
            'value_type' => $this->value_type,
        ];

        if ($this->value_type === 'number') {
            $entry['scale'] = (int) $this->scale;
        }

        // Since 1.7, and only when used, so a 1.6 catalogue hashes as before.
        if ($this->disaggregation === 'custom') {
            $entry['breakdown'] = $this->breakdown;
        }

        if ($this->value_type === 'option') {
            $entry['options'] = array_map(fn ($o) => ['code' => $o['code'], 'name_en' => $o['name_en'], 'name_fr' => $o['name_fr']], $this->options ?? []);
        }

        if (($this->frequency ?? 'monthly') !== 'monthly') {
            $entry['frequency'] = $this->frequency;
        }

        return $entry;
    }
}
