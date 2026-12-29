<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBody;
use Illuminate\Database\Eloquent\Model;

/** A shop's last stock list (contract 1.11 "stock"): one per shop, replaced whole. */
class ShopStock extends Model
{
    use BelongsToBody;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['item_count' => 'integer', 'skipped' => 'integer', 'value' => 'decimal:2', 'received_at' => 'datetime', 'places' => 'array', 'taken' => 'array'];
    }

    public function institution()
    {
        return $this->belongsTo(Institution::class);
    }

    public function items()
    {
        return $this->hasMany(ShopStockItem::class);
    }
}
