<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One product of a purchase. A correction changes it and leaves in `corrections` what it was. */
class PurchaseLine extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['qty' => 'decimal:3', 'unit_cost' => 'decimal:2', 'total' => 'decimal:2', 'corrections' => 'array'];
    }

    public function purchase()
    {
        return $this->belongsTo(Purchase::class);
    }

    public function product()
    {
        return $this->belongsTo(WarehouseProduct::class, 'warehouse_product_id');
    }
}
