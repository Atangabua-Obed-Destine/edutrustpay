<?php

namespace App\Models;

use App\Models\Scopes\BodyScope;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * What a warehouse bought, and what of it is still owed. `before` is a debt
 * from before the warehouse was in the console: a sum, and no goods.
 */
class Purchase extends Model
{
    public const GOODS = 'goods';

    public const BEFORE = 'before';

    /** What was in the warehouse on the first day: nobody is owed for it, and it is in no list of purchases. */
    public const OPENING = 'opening';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'bought_on' => 'date:Y-m-d', 'due_on' => 'date:Y-m-d', 'cancelled_at' => 'datetime',
            'total' => 'decimal:2', 'paid' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (self $p) => $p->uuid ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function lines()
    {
        return $this->hasMany(PurchaseLine::class)->orderBy('position');
    }

    public function payments()
    {
        return $this->hasMany(SupplierPayment::class)->orderBy('id');
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function institution()
    {
        return $this->belongsTo(Institution::class)->withoutGlobalScope(BodyScope::class);
    }

    /** What was bought or is owed, without the first stock. */
    public function scopeBought(Builder $q): Builder
    {
        return $q->where('kind', '!=', self::OPENING);
    }

    public function scopeStanding(Builder $q): Builder
    {
        return $q->whereNull('cancelled_at');
    }

    public function scopeOwing(Builder $q): Builder
    {
        return $q->whereNull('cancelled_at')->whereColumn('paid', '<', 'total');
    }

    /** What is still to be paid, "0.00" when nothing is. */
    public function owed(): string
    {
        return $this->cancelled_at ? '0.00' : (string) BigDecimal::of($this->total)->minus($this->paid)->toScale(2);
    }

    /** cancelled, paid, part (paid) or owed */
    public function status(): string
    {
        return match (true) {
            $this->cancelled_at !== null => 'cancelled',
            BigDecimal::of($this->owed())->isLessThanOrEqualTo(0) => 'paid',
            BigDecimal::of($this->paid)->isGreaterThan(0) => 'part',
            default => 'owed',
        };
    }

    public function statusWords(): string
    {
        return match ($this->status()) {
            'cancelled' => __('Cancelled'),
            'paid' => __('Paid'),
            'part' => __('Part paid'),
            default => __('Owed'),
        };
    }

    /** Its day to be paid has passed and something is still owed. */
    public function isOverdue(): bool
    {
        return in_array($this->status(), ['part', 'owed'], true) && $this->due_on !== null && $this->due_on->lt(local_today());
    }
}
