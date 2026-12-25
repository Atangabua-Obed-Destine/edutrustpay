<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBody;
use Illuminate\Database\Eloquent\Model;

/**
 * How many pupils and staff one school had at the end of one month, copied out
 * of its current report by HeadcountService. One row for a school and a month.
 *
 * A null count was not sent. It is never read as nought.
 */
class Headcount extends Model
{
    use BelongsToBody;

    protected $fillable = [
        'body_id', 'institution_id', 'period_report_id', 'period',
        'pupils', 'session', 'classes', 'never_charged', 'staff', 'departments',
    ];

    protected function casts(): array
    {
        return [
            'pupils' => 'integer',
            'classes' => 'array',
            'never_charged' => 'integer',
            'staff' => 'integer',
            'departments' => 'array',
        ];
    }

    public function institution()
    {
        return $this->belongsTo(Institution::class);
    }
}
