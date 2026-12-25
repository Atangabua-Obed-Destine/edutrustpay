<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One indicator's value in a submission: a number in value, or the chosen
 * option's code in option (1.7). Both NULL is missing, with a reason; never zero.
 */
class IndicatorValue extends Model
{
    public $timestamps = false;

    protected $fillable = ['indicator_submission_id', 'indicator_id', 'value', 'option', 'by', 'reason', 'source'];

    protected function casts(): array
    {
        return ['by' => 'array', 'value' => 'decimal:6'];
    }

    /** Whether anything was reported: a number or an option. */
    public function isPresent(): bool
    {
        return $this->value !== null || $this->option !== null;
    }

    public function indicator()
    {
        return $this->belongsTo(Indicator::class);
    }

    public function submission()
    {
        return $this->belongsTo(IndicatorSubmission::class, 'indicator_submission_id');
    }
}
