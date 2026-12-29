<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What one person found of one product, with what the books said at that moment. */
class WarehouseCountLine extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['qty' => 'decimal:3', 'balance' => 'decimal:3', 'counted_at' => 'datetime'];
    }

    public function product()
    {
        return $this->belongsTo(WarehouseProduct::class, 'warehouse_product_id');
    }
}
