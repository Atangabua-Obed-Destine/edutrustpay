<?php

namespace App\Services\Warehouse;

use App\Models\BranchMove;
use App\Models\Institution;
use App\Models\ProductMatch;
use Carbon\CarbonImmutable;
use EdutrustPay\Contract\Move;

/**
 * Which code is which product, from one place of an owner to another.
 *
 * Every branch gives its own codes, and one code can be a sofa here and a lamp
 * there. Between the warehouse and a branch only a match a person confirmed
 * counts. Between two branches, products are the same when both are matched to
 * one product of the warehouse, or, where one of them is not matched yet, when
 * code and name say so, as they did before there was a warehouse.
 *
 * An owner without a product list: a code means the same everywhere.
 */
final class Codes
{
    /** Longer codes are cut by the shops' system. */
    public const MAX = 60;

    /** @var array<int, array{items: array<string, array{sku: string, name: string}>, product: array<string, int>, code: array<int, array{sku: string, name: string}>, matched: array<int, true>, used: array<string, true>, road: array<string, string>, known: bool}> */
    private array $places = [];

    public function __construct(private Owner $owner)
    {
    }

    public function forget(?Institution $place = null): void
    {
        if ($place) {
            unset($this->places[$place->id]);
        } else {
            $this->places = [];
        }
    }

    /** The product of the warehouse's list that this code is at that place, or null. */
    public function productOf(Institution $place, string $sku): ?int
    {
        return $this->at($place)['product'][strtolower($sku)] ?? null;
    }

    /**
     * What a place calls a product of the list, or null when nobody has said.
     *
     * @return array{sku: string, name: string}|null
     */
    public function codeAt(Institution $place, int $productId): ?array
    {
        return $this->at($place)['code'][$productId] ?? null;
    }

    /**
     * The same goods at another place: its code and its name for them.
     *
     * @return array{sku: string, name: string}|null null when it is not known which they are there
     */
    public function translate(Institution $here, string $sku, string $name, Institution $there): ?array
    {
        if (! $this->owner->hasProducts() && ! $here->isWarehouse() && ! $there->isWarehouse()) {
            return ['sku' => $sku, 'name' => $name];
        }

        $key = strtolower($sku);
        $product = $this->productOf($here, $sku);
        if ($product !== null && ($code = $this->codeAt($there, $product))) {
            return $code;
        }
        if ($here->isWarehouse() || $there->isWarehouse()) {
            return null;
        }

        $other = $this->at($there);
        $item = $other['items'][$key] ?? null;
        if (! $item) {
            return null;
        }
        // This one is matched, and there its product is another line, or this code another product.
        if ($product !== null && (isset($other['matched'][$product]) || isset($other['product'][$key]))) {
            return null;
        }
        // The one there is matched, and here its product goes by another code.
        if ($product === null && isset($other['product'][$key]) && isset($this->at($here)['matched'][$other['product'][$key]])) {
            return null;
        }

        return Names::alike($name, $item['name']) ? $item : null;
    }

    /**
     * A code nothing has at the place that will read it, for goods it does not
     * know: the one they have already when it is free there, else one made from
     * it. A shop that does not say which codes it uses beside its list always
     * gets one made up, or its goods could be booked on a product it hides.
     *
     * The code it was given in another delivery not in the shop's list yet is
     * given again, and never to another product.
     *
     * @param  array<string, true>  $taken  the codes of the other lines, in lower case
     */
    public function free(Institution $reader, string $wanted, array $taken, ?int $productId = null, string $name = ''): string
    {
        $at = $this->at($reader);
        foreach ($at['road'] as $code => $what) {
            if ($what === self::which($productId, $name) && ! isset($taken[$code]) && ! isset($at['used'][$code])) {
                return $at['given'][$code];
            }
        }
        $used = $at['used'] + $taken + $at['road'];
        if ($at['known'] && strlen($wanted) <= self::MAX && ! isset($used[strtolower($wanted)])) {
            return $wanted;
        }

        return self::derived($wanted, $used);
    }

    /**
     * "0040-2", or the next number that is free.
     *
     * @param  array<string, true>  $used
     */
    public static function derived(string $code, array $used): string
    {
        for ($n = 2; ; $n++) {
            $try = substr($code, 0, self::MAX - strlen((string) $n) - 1).'-'.$n;
            if (! isset($used[strtolower($try)])) {
                return $try;
            }
        }
    }

    private static function which(?int $productId, string $name): string
    {
        return $productId ? 'p'.$productId : 'n'.Names::plain($name);
    }

    /**
     * The codes made up for a branch in deliveries its list does not show yet:
     * code => which goods it was made for.
     */
    private function road(Institution $branch, ?string $listed, array &$out): void
    {
        $since = $listed ? CarbonImmutable::parse($listed) : now()->subDays(90);
        $moves = BranchMove::withoutGlobalScopes()->where(fn ($q) => $q->where('to_institution_id', $branch->id)->orWhere('from_institution_id', $branch->id))
            ->where(fn ($q) => $q->whereIn('state', Move::OPEN)
                ->orWhere(fn ($q) => $q->where('state', Move::RECEIVED)->where('closed_at', '>=', $since))
                // Taken back: it may still be received.
                ->orWhere(fn ($q) => $q->where('state', Move::CANCELLED)->where('closed_at', '>=', now()->subDays(90))))
            ->orderBy('id')->get(['id', 'from_institution_id', 'to_institution_id', 'lines']);
        foreach ($moves as $move) {
            $end = $move->to_institution_id === $branch->id ? 'to' : 'from';
            foreach ((array) $move->lines as $l) {
                if (($l['open'] ?? null) === $end && isset($l[$end.'_sku'])) {
                    $code = strtolower((string) $l[$end.'_sku']);
                    $out['road'][$code] ??= self::which(isset($l['product_id']) ? (int) $l['product_id'] : null, (string) $l['name']);
                    $out['given'][$code] ??= (string) $l[$end.'_sku'];
                }
            }
        }
    }

    /** What is known of the codes of one place, read once. */
    private function at(Institution $place): array
    {
        return $this->places[$place->id] ??= $place->isWarehouse() ? $this->ofList() : $this->ofBranch($place);
    }

    private function ofList(): array
    {
        $out = ['items' => [], 'product' => [], 'code' => [], 'matched' => [], 'used' => [], 'road' => [], 'given' => [], 'known' => true];
        foreach ($this->owner->products()->get(['id', 'sku', 'sku_key', 'name']) as $p) {
            $out['items'][$p->sku_key] = $out['code'][$p->id] = ['sku' => $p->sku, 'name' => $p->name];
            $out['product'][$p->sku_key] = $p->id;
            $out['matched'][$p->id] = $out['used'][$p->sku_key] = true;
        }

        return $out;
    }

    private function ofBranch(Institution $branch): array
    {
        $out = ['items' => [], 'product' => [], 'code' => [], 'matched' => [], 'used' => [], 'road' => [], 'given' => [], 'known' => false];
        foreach ($this->owner->items($branch)->toBase()->get(['sku', 'sku_key', 'name']) as $i) {
            $out['items'][$i->sku_key] = ['sku' => $i->sku, 'name' => $i->name];
            $out['used'][$i->sku_key] = true;
        }
        /** @var ProductMatch $m */
        foreach ($this->owner->matches($branch)->get() as $m) {
            $out['matched'][$m->warehouse_product_id] = $out['used'][$m->sku_key] = true;
            if ($m->doubt === null) {
                $out['product'][$m->sku_key] = $m->warehouse_product_id;
                $out['code'][$m->warehouse_product_id] = ['sku' => $m->sku, 'name' => $m->name];
            }
        }
        $list = $this->owner->list($branch);
        $this->road($branch, $list?->generated_at === null ? null : (string) $list->generated_at, $out);
        $taken = $list?->taken;
        $out['known'] = is_array($taken);
        foreach ((array) $taken as $sku) {
            $out['used'][strtolower((string) $sku)] = true;
        }

        return $out;
    }
}
