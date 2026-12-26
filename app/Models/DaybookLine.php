<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBody;
use App\Support\Sector;
use Illuminate\Database\Eloquent\Model;

/**
 * One movement of money in a school's daybook. Can name a person.
 */
class DaybookLine extends Model
{
    use BelongsToBody;

    public $timestamps = false;

    public const KINDS = [
        'fee' => 'Fees',
        'income' => 'Other income',
        'expense' => 'Expenses',
        'payroll' => 'Staff pay',
        'refund' => 'Refunds',
        'remittance' => 'Taxes paid over',
        'other' => 'Other',
    ];

    /** The kinds in the words of the panel: what a hospital's patients pay is not a fee, and a shop has sales and no fees. */
    public static function kinds(): array
    {
        return array_map('__', match (true) {
            Sector::isHealth() => ['fee' => 'Paid by patients'] + self::KINDS,
            Sector::isBusiness() => ['income' => 'Sales and other income'] + array_diff_key(self::KINDS, ['fee' => true]),
            default => self::KINDS,
        });
    }

    public const METHODS = [
        'cash' => 'Cash',
        'bank' => 'Bank',
        'cheque' => 'Cheque',
        'card' => 'Card',
        'mobile_money' => 'Mobile money',
        'online' => 'Online',
        'other' => 'Other',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['line_date' => 'date', 'amount' => 'decimal:2'];
    }
}
