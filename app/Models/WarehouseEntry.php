<?php

namespace App\Models;

use App\Models\Scopes\BodyScope;
use Illuminate\Database\Eloquent\Model;

/**
 * One change of what a warehouse holds. Written once, by
 * App\Services\Warehouse\Ledger, and never changed or deleted: a mistake is put
 * right by another entry.
 */
class WarehouseEntry extends Model
{
    public const OPENING = 'opening';

    public const OPENING_CORRECTED = 'opening_corrected';

    public const PURCHASE = 'purchase';

    public const PURCHASE_CORRECTED = 'purchase_corrected';

    public const PURCHASE_CANCELLED = 'purchase_cancelled';

    public const SENT = 'sent';

    /** Taken back before the branch received it. */
    public const SENT_CANCELLED = 'sent_cancelled';

    /** Received by the branch although it had been taken back. */
    public const LATE_RECEIPT = 'late_receipt';

    /** Missing on arrival, and brought back by the van. */
    public const CAME_BACK = 'came_back';

    /** Sent back by a branch. */
    public const RETURNED = 'returned';

    public const COUNT = 'count';

    public const LOSS = 'loss';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return [
            'qty' => 'decimal:3', 'value' => 'decimal:2', 'qty_after' => 'decimal:3', 'value_after' => 'decimal:2',
            'happened_on' => 'date:Y-m-d',
        ];
    }

    protected static function booted(): void
    {
        $never = function (): never {
            throw new \LogicException('An entry of the warehouse is never changed or deleted: write another one.');
        };
        static::updating($never);
        static::deleting($never);
    }

    /** @return array<string, string> what each kind is called */
    public static function kinds(): array
    {
        return [
            self::OPENING => __('First stock'),
            self::OPENING_CORRECTED => __('First stock corrected'),
            self::PURCHASE => __('Bought'),
            self::PURCHASE_CORRECTED => __('Purchase corrected'),
            self::PURCHASE_CANCELLED => __('Purchase cancelled'),
            self::SENT => __('Sent'),
            self::SENT_CANCELLED => __('Taken back'),
            self::LATE_RECEIPT => __('Received after it was taken back'),
            self::CAME_BACK => __('Came back with the van'),
            self::RETURNED => __('Sent back by a branch'),
            self::COUNT => __('Count'),
            self::LOSS => __('Loss'),
        ];
    }

    /** @return array<string, string> why goods were lost */
    public static function reasons(): array
    {
        return [
            'broken' => __('Broken'),
            'expired' => __('Spoiled or expired'),
            'stolen' => __('Stolen'),
            'lost_on_road' => __('Lost on the road'),
            'other' => __('Another reason'),
        ];
    }

    public function product()
    {
        return $this->belongsTo(WarehouseProduct::class, 'warehouse_product_id');
    }

    public function institution()
    {
        return $this->belongsTo(Institution::class)->withoutGlobalScope(BodyScope::class);
    }

    public function move()
    {
        return $this->belongsTo(BranchMove::class, 'branch_move_id')->withoutGlobalScope(BodyScope::class);
    }

    public function purchaseLine()
    {
        return $this->belongsTo(PurchaseLine::class);
    }

    public function stockCount()
    {
        return $this->belongsTo(WarehouseCount::class, 'warehouse_count_id');
    }
}
