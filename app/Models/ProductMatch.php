<?php

namespace App\Models;

use App\Models\Scopes\BodyScope;
use Illuminate\Database\Eloquent\Model;

/**
 * Which product of a branch a product of the warehouse is, as a person said.
 * `doubt` is set when the branch's list later says something else (`seen` keeps
 * what); until a person looks again, a match in doubt is not used.
 */
class ProductMatch extends Model
{
    /** The branch's list has another name under the code, and no number to tell whether it is the same product. */
    public const RENAMED = 'renamed';

    /** The code now belongs to another product of the branch. */
    public const OTHER = 'other';

    /** The branch's list and the codes it uses no longer have it. */
    public const GONE = 'gone';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['seen' => 'array', 'confirmed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::saving(fn (self $m) => $m->sku_key = strtolower((string) $m->sku));
    }

    /**
     * A branch that is another owner's now keeps nothing of what it was called
     * in the first one's list.
     */
    public static function leaveBehind(Institution $branch): void
    {
        // An older console being updated runs this from a migration dated before the table was made.
        if (! \Illuminate\Support\Facades\Schema::hasTable('product_matches')) {
            return;
        }
        $matches = static::query()->where('institution_id', $branch->id);
        if (! (clone $matches)->exists()) {
            return;
        }
        $owner = \App\Support\ShopGroup::root($branch);
        $matches->whereNotIn('warehouse_product_id', WarehouseProduct::query()->where('body_id', $owner?->id)->select('id'))->delete();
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
