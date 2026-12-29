<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * One product of an owner's warehouse list. Every branch calls its products as
 * it likes; ProductMatch says which of them this one is.
 *
 * Like every table of the warehouse it has no body scope: it is read through
 * App\Services\Warehouse\Owner, which looks at one owner and nothing else.
 */
class WarehouseProduct extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['price' => 'decimal:2', 'alert' => 'decimal:3', 'is_active' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::creating(fn (self $p) => $p->uuid ??= (string) Str::uuid());
        static::saving(fn (self $p) => $p->sku_key = strtolower((string) $p->sku));
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function matches()
    {
        return $this->hasMany(ProductMatch::class);
    }

    public function entries()
    {
        return $this->hasMany(WarehouseEntry::class);
    }

    public function stock()
    {
        return $this->hasMany(WarehouseStock::class);
    }
}
