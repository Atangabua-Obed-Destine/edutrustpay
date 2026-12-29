<?php

namespace App\Services\Warehouse;

use App\Models\Body;
use App\Models\Institution;
use App\Models\ProductMatch;
use App\Models\Purchase;
use App\Models\ShopStock;
use App\Models\ShopStockItem;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WarehouseProduct;
use App\Support\BodyContext;
use App\Support\InstitutionType;
use App\Support\ShopGroup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * One owner: his warehouses, his branches, his product list, his suppliers.
 *
 * The one door to everything about a warehouse. It starts at the owner's top
 * body and looks nowhere else, without the body scope: a storekeeper held to
 * the warehouse would otherwise see no branch to send to, and somebody in a
 * part of the business no product list. What a person may do and which
 * warehouse is theirs is asked apart from it (warehousesFor, and the rights).
 */
final class Owner
{
    /** @var Collection<int, Institution>|null */
    private ?Collection $places = null;

    /** @var array<int, ?ShopStock> */
    private array $lists = [];

    private ?bool $hasProducts = null;

    private function __construct(public readonly Body $root)
    {
    }

    /** The owner this place belongs to; null when it is not one of a business. */
    public static function of(Institution $place): ?self
    {
        $root = ShopGroup::root($place);

        return $root ? new self($root) : null;
    }

    public static function ofBody(?Body $body): ?self
    {
        return ShopGroup::isRoot($body) ? new self($body) : null;
    }

    /** The owner whose whole business this request works in; null in a part of it, and anywhere else. */
    public static function current(): ?self
    {
        return BodyContext::isActive() && ! BodyContext::isSuperAdmin() ? self::ofBody(BodyContext::currentBody()) : null;
    }

    /**
     * Every active place of the owner, by name.
     *
     * @return Collection<int, Institution>
     */
    public function places(): Collection
    {
        return $this->places ??= ShopGroup::shops($this->root)->where('type', InstitutionType::BUSINESS)->values();
    }

    /** @return Collection<int, Institution> his branches: the places that sell */
    public function branches(): Collection
    {
        return $this->places()->reject(fn (Institution $p) => $p->isWarehouse())->values();
    }

    /** @return Collection<int, Institution> */
    public function warehouses(): Collection
    {
        return $this->places()->filter(fn (Institution $p) => $p->isWarehouse())->values();
    }

    /**
     * The warehouses this person may open: all of them, or the one they are held to.
     *
     * @return Collection<int, Institution>
     */
    public function warehousesFor(?User $user): Collection
    {
        if (! $user || ! ($user->can('warehouse.view') || BodyContext::isImpersonating())) {
            return collect();
        }

        return $user->seesOneInstitution() ? $this->warehouses()->where('id', $user->institution_id)->values() : $this->warehouses();
    }

    public function branch(?string $uuid): ?Institution
    {
        return $uuid === null ? null : $this->branches()->firstWhere('uuid', strtolower($uuid));
    }

    public function shortName(Institution $place): string
    {
        return ShopGroup::shortName($place, $this->root);
    }

    // The product list ------------------------------------------------

    /** @return Builder<WarehouseProduct> */
    public function products(): Builder
    {
        return WarehouseProduct::query()->where('body_id', $this->root->id);
    }

    /** With one, goods are known by the product and not by a code; without, everything goes by code, as before 1.12. */
    public function hasProducts(): bool
    {
        return $this->hasProducts ??= $this->products()->exists();
    }

    public function forgetProducts(): void
    {
        $this->hasProducts = null;
    }

    /** @return Builder<ProductMatch> the matches of his branches, or of one of them */
    public function matches(?Institution $branch = null): Builder
    {
        return ProductMatch::query()->whereIn('warehouse_product_id', $this->products()->select('id'))
            ->when($branch, fn (Builder $q) => $q->where('institution_id', $branch->id));
    }

    /** @return Builder<Supplier> */
    public function suppliers(): Builder
    {
        return Supplier::query()->where('body_id', $this->root->id);
    }

    /**
     * The purchases of these warehouses: those the reader may open.
     *
     * @param  Collection<int, Institution>  $warehouses
     * @return Builder<Purchase>
     */
    public function purchases(Collection $warehouses): Builder
    {
        return Purchase::query()->whereIn('institution_id', $warehouses->pluck('id')->intersect($this->warehouses()->pluck('id')));
    }

    // What the branches say they hold ---------------------------------

    /** A branch's last stock list, without its lines. */
    public function list(Institution $branch): ?ShopStock
    {
        return array_key_exists($branch->id, $this->lists) ? $this->lists[$branch->id]
            : $this->lists[$branch->id] = ShopStock::withoutGlobalScopes()->where('institution_id', $branch->id)->first();
    }

    public function forgetList(Institution $branch): void
    {
        unset($this->lists[$branch->id]);
    }

    /** @return Builder<ShopStockItem> */
    public function items(Institution $branch): Builder
    {
        return ShopStockItem::withoutGlobalScopes()->where('institution_id', $branch->id);
    }

    /**
     * The business locations a branch said it has.
     *
     * @return list<array{id: string, name: string, city: ?string}>
     */
    public function locations(Institution $branch): array
    {
        return array_values((array) ($this->list($branch)?->places ?? []));
    }

    /** One of its locations, by the id the branch gave it: {id, name}. */
    public function location(Institution $branch, ?string $id): ?array
    {
        $l = $id === null || $id === '' ? null : collect($this->locations($branch))->first(fn ($p) => (string) ($p['id'] ?? '') === $id);

        return $l ? ['id' => (string) $l['id'], 'name' => (string) $l['name']] : null;
    }
}
