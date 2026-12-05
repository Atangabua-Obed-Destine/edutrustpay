<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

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
        'value_type', 'scale', 'disaggregation', 'breakdown', 'options', 'frequency', 'rule', 'starter_fingerprint', 'sort_order', 'is_active',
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

    /** Whether it is due for a month: a quarterly line only in a quarter's last month. */
    public function isDue(string $period): bool
    {
        return \EdutrustPay\Contract\Indicators::isDue($this->frequency ?? 'monthly', $period);
    }

    /**
     * How the line reads over several months, from what it counts:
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
