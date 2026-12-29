<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Money given to a supplier for one purchase. One sum that covers several
 * purchases is one row for each, with the same uuid.
 */
class SupplierPayment extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'paid_on' => 'date:Y-m-d', 'cancelled_at' => 'datetime', 'with_purchase' => 'boolean'];
    }

    /** @return array<string, string> how it was paid */
    public static function methods(): array
    {
        return ['cash' => __('Cash'), 'mobile_money' => __('Mobile money'), 'bank' => __('Bank'), 'cheque' => __('Cheque'), 'other' => __('Other')];
    }

    public function scopeStanding(Builder $q): Builder
    {
        return $q->whereNull('cancelled_at');
    }

    public function purchase()
    {
        return $this->belongsTo(Purchase::class);
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }
}
