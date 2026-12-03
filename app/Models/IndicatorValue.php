<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One indicator's value in a submission. NULL is missing, with a reason; never zero. */
class IndicatorValue extends Model
{
    public $timestamps = false;

    protected $fillable = ['indicator_submission_id', 'indicator_id', 'value', 'by', 'reason', 'source'];

    protected function casts(): array
    {
        return ['by' => 'array', 'value' => 'decimal:6'];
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
