<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBody;
use Illuminate\Database\Eloquent\Model;

/**
 * One institution's values for one dataset and month: from its signed report
 * (channel "report") or typed in on the console (channel "console", with who
 * entered it). Only the latest is current.
 */
class IndicatorSubmission extends Model
{
    use BelongsToBody;

    protected $fillable = [
        'body_id', 'institution_id', 'indicator_dataset_id', 'period', 'status', 'channel',
        'period_report_id', 'entered_by', 'catalogue_version', 'is_current', 'submitted_at',
    ];

    protected function casts(): array
    {
        return ['is_current' => 'boolean', 'submitted_at' => 'datetime'];
    }

    public function institution()
    {
        return $this->belongsTo(Institution::class);
    }

    public function dataset()
    {
        return $this->belongsTo(IndicatorDataset::class, 'indicator_dataset_id');
    }

    public function values()
    {
        return $this->hasMany(IndicatorValue::class);
    }

    public function enteredBy()
    {
        return $this->belongsTo(User::class, 'entered_by');
    }

    public function report()
    {
        return $this->belongsTo(PeriodReport::class, 'period_report_id');
    }
}
