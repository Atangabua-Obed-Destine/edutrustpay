<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

/**
 * A rate worked out from a data set's own lines, as DHIS2 indicators are:
 * the numerator lines added up, over the denominator lines added up, times a
 * factor. Malaria positivity is positive tests over tests done, times 100.
 */
class ComputedIndicator extends Model
{
    use Auditable;

    protected $fillable = ['indicator_dataset_id', 'code', 'name_en', 'name_fr', 'numerator', 'denominator', 'factor', 'decimals', 'unit_en', 'unit_fr', 'sort_order'];

    protected function casts(): array
    {
        return ['numerator' => 'array', 'denominator' => 'array', 'factor' => 'integer', 'decimals' => 'integer', 'sort_order' => 'integer'];
    }

    /**
     * The indicators a health service usually reads, by data set, from lines
     * the starter sets carry. Only those whose lines all exist are added.
     *
     * @var array<string, list<array{0: string, 1: string, 2: string, 3: list<string>, 4: list<string>, 5: int, 6: string, 7: string}>>
     */
    public const USUAL = [
        // The schools' example form (database/data/schools-example-form.json): an example too, nobody's official figure.
        'EXAMPLE-SCHOOLS' => [
            ['PUPILS_PER_TEACHER', 'Pupils per teacher', 'Élèves par enseignant', ['PUPILS.NURSERY', 'PUPILS.C1-3', 'PUPILS.C4-6', 'PUPILS.F1-3', 'PUPILS.F4-5', 'PUPILS.SIXTH'], ['TEACHERS'], 1, 'pupils per teacher', 'élèves par enseignant'],
        ],
        'RMA2-2026' => [
            ['RDT_POS_RATE', 'Malaria RDT positivity', 'Positivité des TDR du paludisme', ['V3.15', 'V3.16', 'V3.17'], ['V3.14'], 100, '%', '%'],
            ['MICRO_POS_RATE', 'Malaria microscopy positivity', 'Positivité de la microscopie du paludisme', ['V3.19', 'V3.20', 'V3.21', 'V3.22', 'V3.23'], ['V3.18'], 100, '%', '%'],
            ['CS_RATE', 'Caesarean rate', 'Taux de césariennes', ['III.16'], ['III.12'], 100, '% of deliveries', '% des accouchements'],
            ['MMR_FACILITY', 'Facility maternal deaths per 100 000 live births', 'Décès maternels pour 100 000 naissances vivantes', ['V8.11'], ['III.N01'], 100000, 'per 100 000 live births', 'pour 100 000 naissances vivantes'],
            ['SBR', 'Stillbirths per 1 000 births', 'Mortinaissances pour 1 000 naissances', ['V8.15'], ['III.N01', 'V8.15'], 1000, 'per 1 000 births', 'pour 1 000 naissances'],
            ['NMR_FACILITY', 'Newborn deaths per 1 000 live births', 'Décès néonatals pour 1 000 naissances vivantes', ['V8.17'], ['III.N01'], 1000, 'per 1 000 live births', 'pour 1 000 naissances vivantes'],
            ['LBW_RATE', 'Low birth weight', 'Faible poids de naissance', ['III.N07'], ['III.N01'], 100, '% of live births', '% des naissances vivantes'],
            ['ANC4_COMPLETION', 'ANC4 against ANC1', 'CPN4 par rapport à CPN1', ['III.01.4'], ['III.01.1'], 100, '%', '%'],
            ['ANC1_EARLY', 'ANC1 before 12 weeks', 'CPN1 avant 12 semaines', ['III.02'], ['III.01.1'], 100, '% of ANC1', '% des CPN1'],
            ['IPTP3_COVERAGE', 'IPTp3 or more against ANC1', 'TPIp3 et plus par rapport à CPN1', ['III.07.3', 'III.07.4'], ['III.01.1'], 100, '%', '%'],
            ['DEATHS_PER_ADM', 'Deaths per 100 admissions', 'Décès pour 100 admissions', ['V8.01'], ['II.02'], 100, 'per 100 admissions', 'pour 100 admissions'],
        ],
        'CHS-MONTHLY' => [
            ['MAL_POS_RATE', 'Malaria test positivity', 'Positivité des tests du paludisme', ['MAL.POS'], ['MAL.TESTED'], 100, '%', '%'],
            ['HIV_POS_RATE', 'HIV test positivity', 'Positivité des tests VIH', ['HIV.POS'], ['HIV.TESTED'], 100, '%', '%'],
            ['CS_RATE', 'Caesarean rate', 'Taux de césariennes', ['MAT.CS'], ['MAT.DELIV'], 100, '% of deliveries', '% des accouchements'],
            ['MMR_FACILITY', 'Facility maternal deaths per 100 000 live births', 'Décès maternels pour 100 000 naissances vivantes', ['DTH.MATERNAL'], ['MAT.LIVEBIRTH'], 100000, 'per 100 000 live births', 'pour 100 000 naissances vivantes'],
            ['LBW_RATE', 'Low birth weight', 'Faible poids de naissance', ['MAT.LBW'], ['MAT.LIVEBIRTH'], 100, '% of live births', '% des naissances vivantes'],
            ['ANC4_COMPLETION', 'ANC4 against ANC1', 'CPN4 par rapport à CPN1', ['MAT.ANC4'], ['MAT.ANC1'], 100, '%', '%'],
            ['DEATHS_PER_ADM', 'Deaths per 100 admissions', 'Décès pour 100 admissions', ['DTH.ALL'], ['HOSP.ADM'], 100, 'per 100 admissions', 'pour 100 admissions'],
        ],
    ];

    public function dataset()
    {
        return $this->belongsTo(IndicatorDataset::class, 'indicator_dataset_id');
    }

    public function name(): string
    {
        return app()->getLocale() === 'fr' ? $this->name_fr : $this->name_en;
    }

    public function unit(): ?string
    {
        return app()->getLocale() === 'fr' ? ($this->unit_fr ?: $this->unit_en) : $this->unit_en;
    }

    /** "(A + B) / (C + D) × 100": a side of several lines in brackets, so the sum is never misread. */
    public function formula(): string
    {
        $side = fn (array $codes) => count($codes) > 1 ? '('.implode(' + ', $codes).')' : implode('', $codes);

        return $side($this->numerator).' / '.$side($this->denominator).' × '.number_format($this->factor, 0, '.', ' ');
    }

    /** The rate, or null when there is nothing to divide by. Exact until the last step. */
    public function rate(?string $numerator, ?string $denominator): ?float
    {
        if ($numerator === null || $denominator === null || bccomp($denominator, '0', 6) <= 0) {
            return null;
        }

        return round((float) bcdiv(bcmul($numerator, (string) $this->factor, 6), $denominator, 6), $this->decimals);
    }

    /** Add the usual indicators a data set's lines allow; returns how many were added. */
    public static function addUsual(IndicatorDataset $dataset): int
    {
        $codes = $dataset->indicators()->pluck('code')->all();
        $added = 0;

        foreach (self::USUAL[$dataset->code] ?? [] as $order => [$code, $en, $fr, $numerator, $denominator, $factor, $unitEn, $unitFr]) {
            if (array_diff(array_merge($numerator, $denominator), $codes)) {
                continue;
            }

            $made = self::firstOrCreate(['indicator_dataset_id' => $dataset->id, 'code' => $code], [
                'name_en' => $en, 'name_fr' => $fr, 'numerator' => $numerator, 'denominator' => $denominator,
                'factor' => $factor, 'decimals' => $factor >= 1000 ? 0 : 1, 'unit_en' => $unitEn, 'unit_fr' => $unitFr, 'sort_order' => ($order + 1) * 10,
            ]);
            $added += $made->wasRecentlyCreated ? 1 : 0;
        }

        return $added;
    }
}
