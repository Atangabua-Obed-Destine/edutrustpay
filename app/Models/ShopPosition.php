<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBody;
use Illuminate\Database\Eloquent\Model;

/**
 * Where a shop stands at its last word ("now" in contract 1.11 trade): cash
 * in the tills, what customers owe, suppliers owed, deposits, orders,
 * deliveries, tills open. One row per shop, replaced by the newer one.
 */
class ShopPosition extends Model
{
    use BelongsToBody;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['figures' => 'array', 'as_of' => 'datetime', 'received_at' => 'datetime'];
    }

    public function institution()
    {
        return $this->belongsTo(Institution::class);
    }
}
