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
        'value_type', 'scale', 'disaggregation', 'rule', 'sort_order', 'is_active',
    ];

    protected function casts(): array
    {
        return ['rule' => 'array', 'is_active' => 'boolean', 'scale' => 'integer', 'sort_order' => 'integer'];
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

        return $entry;
    }
}
