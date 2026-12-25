<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBody;
use Illuminate\Database\Eloquent\Model;

/**
 * One trading day of one shop (contract 1.11 "trade"). The same day sent
 * again replaces this row when it was generated later: today is sent many
 * times a day. Sellers carry staff number and name, as the owner chose.
 */
class TradeDay extends Model
{
    use BelongsToBody;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [

            'ended' => 'boolean',
            'sales_count' => 'integer',
            'sales_amount' => 'decimal:2',
            'cost' => 'decimal:2',
            'discounts' => 'decimal:2',
            'returns' => 'decimal:2',
            'profit' => 'decimal:2',
            'received_cash' => 'decimal:2',
            'received_mobile_money' => 'decimal:2',
            'received_bank' => 'decimal:2',
            'received_cheque' => 'decimal:2',
            'received_card' => 'decimal:2',
            'received_other' => 'decimal:2',
            'received_total' => 'decimal:2',
            'debts_collected' => 'decimal:2',
            'deposits_taken' => 'decimal:2',
            'on_credit' => 'decimal:2',
            'expenses' => 'decimal:2',
            'units' => 'decimal:3',
            'categories' => 'array',
            'sellers' => 'array',
            'checks' => 'array',
            'received_at' => 'datetime',
        ];
    }

    public function institution()
    {
        return $this->belongsTo(Institution::class);
    }
}
