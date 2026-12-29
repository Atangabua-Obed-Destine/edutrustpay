<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBody;
use Illuminate\Database\Eloquent\Model;

/** One product in a shop's stock list. sku_key (lower case) matches the same product across shops. */
class ShopStockItem extends Model
{
    use BelongsToBody;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['last_sold' => 'date', 'in_stock_since' => 'date', 'cost' => 'decimal:2', 'price' => 'decimal:2', 'at' => 'array'];
    }

    public function institution()
    {
        return $this->belongsTo(Institution::class);
    }
}
