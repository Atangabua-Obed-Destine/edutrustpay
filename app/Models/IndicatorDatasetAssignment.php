<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

/** A dataset given to a body (all its institutions) or to one institution. */
class IndicatorDatasetAssignment extends Model
{
    use Auditable;

    protected $fillable = ['indicator_dataset_id', 'body_id', 'institution_id'];

    public function dataset()
    {
        return $this->belongsTo(IndicatorDataset::class, 'indicator_dataset_id');
    }

    public function body()
    {
        return $this->belongsTo(Body::class);
    }

    public function institution()
    {
        return $this->belongsTo(Institution::class);
    }
}
