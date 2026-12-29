<?php

namespace App\Models;

use App\Models\Scopes\BodyScope;
use Illuminate\Database\Eloquent\Model;

/** What a warehouse holds of one product. Changed by App\Services\Warehouse\Ledger and by nothing else. */
class WarehouseStock extends Model
{
    protected $table = 'warehouse_stock';

    protected $guarded = ['id'];

    protected $attributes = ['qty' => '0', 'value' => '0'];

    protected function casts(): array
    {
        return ['qty' => 'decimal:3', 'value' => 'decimal:2', 'last_cost' => 'decimal:2'];
    }

    public function product()
    {
        return $this->belongsTo(WarehouseProduct::class, 'warehouse_product_id');
    }

    public function institution()
    {
        return $this->belongsTo(Institution::class)->withoutGlobalScope(BodyScope::class);
    }
}
