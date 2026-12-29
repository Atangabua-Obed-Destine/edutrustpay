<?php

namespace App\Services\Warehouse;

use App\Models\BranchMove;
use App\Models\Institution;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WarehouseCount;
use App\Models\WarehouseEntry;
use App\Models\WarehouseProduct;
use App\Models\WarehouseStock;
use App\Support\BodyContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * The warehouse a page is about, its owner, and who is looking. The pages and
 * their controllers get everything through it: a product, a purchase, a
 * supplier, a delivery or a count whose number came with a link or a form is
 * read again here, and is not found when it is not this warehouse's.
 */
final class Here
{
    public readonly Codes $codes;

    public readonly Catalogue $catalogue;

    public readonly Dispatch $dispatch;

    public readonly Purchasing $purchasing;

    public readonly Counting $counting;

    public readonly Needs $needs;

    public readonly Forms $forms;

    public function __construct(public readonly Owner $owner, public readonly Institution $warehouse, public readonly User $user)
    {
        $this->codes = new Codes($owner);
        $this->catalogue = new Catalogue($owner, $this->codes);
        $this->dispatch = new Dispatch($owner, $this->codes);
        $this->purchasing = new Purchasing($owner);
        $this->counting = new Counting($owner);
        $this->needs = new Needs($owner, $this->codes);
        $this->forms = new Forms($this);
    }

    /** May this person do it: view, products, purchase, costs, pay, send, receive or count? */
    public function may(string $what): bool
    {
        // The operator looks at everything and changes nothing.
        return BodyContext::isImpersonating() ? in_array($what, ['view', 'costs'], true) : $this->user->can('warehouse.'.$what);
    }

    /** May they read what goods cost, what the stock is worth and what is owed? */
    public function costs(): bool
    {
        return $this->may('costs');
    }

    public function name(): string
    {
        return $this->owner->shortName($this->warehouse);
    }

    public function url(string $page, mixed ...$more): string
    {
        return route('body.warehouse.'.$page, ['warehouse' => $this->warehouse, ...$more]);
    }

    public function product(mixed $uuid): WarehouseProduct
    {
        return $this->owner->products()->where('uuid', self::uuid($uuid))->firstOrFail();
    }

    public function supplier(mixed $uuid): Supplier
    {
        return $this->owner->suppliers()->where('uuid', self::uuid($uuid))->firstOrFail();
    }

    /** @return Builder<Purchase> what this warehouse bought, first stock included */
    public function purchases(): Builder
    {
        return $this->owner->purchases(collect([$this->warehouse]));
    }

    public function purchase(mixed $uuid): Purchase
    {
        return $this->purchases()->where('uuid', self::uuid($uuid))->firstOrFail();
    }

    /** @return Builder<BranchMove> the goods sent from here, asked of here or sent back here */
    public function moves(): Builder
    {
        return BranchMove::withoutGlobalScopes()->with(['from', 'to'])->where('body_id', $this->owner->root->id)
            ->where(fn (Builder $q) => $q->where('from_institution_id', $this->warehouse->id)->orWhere('to_institution_id', $this->warehouse->id));
    }

    public function move(mixed $uuid): BranchMove
    {
        return $this->moves()->where('uuid', self::uuid($uuid))->firstOrFail();
    }

    public function count(mixed $uuid): WarehouseCount
    {
        return $this->counts()->where('uuid', self::uuid($uuid))->firstOrFail();
    }

    /** @return Builder<WarehouseCount> */
    public function counts(): Builder
    {
        return WarehouseCount::query()->where('institution_id', $this->warehouse->id);
    }

    /** @return Builder<WarehouseEntry> everything that ever changed what it holds */
    public function entries(): Builder
    {
        return WarehouseEntry::query()->where('warehouse_entries.institution_id', $this->warehouse->id);
    }

    /** @return Builder<WarehouseStock> what it holds, a row for each product it ever held */
    public function stock(): Builder
    {
        return WarehouseStock::query()->where('warehouse_stock.institution_id', $this->warehouse->id);
    }

    private static function uuid(mixed $v): string
    {
        return is_string($v) ? strtolower($v) : '';
    }
}
