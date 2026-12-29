<?php

namespace App\Services\Warehouse;

use App\Models\BranchMove;
use App\Models\Institution;
use App\Models\ShopStockItem;
use Brick\Math\BigDecimal;
use EdutrustPay\Contract\Move;

/**
 * How the branches stand for the goods a warehouse sends them: what each holds
 * of a product, sold in 30 days and has on its way, and what it is short of.
 * Quantities only: whoever runs the warehouse reads them, and never a
 * branch's prices of cost, amounts or profit.
 *
 * The same rule as the advice on the stock page (BusinessService::adviceFor):
 * a branch should hold what it sells in a month, and never less than the
 * level it set itself.
 */
final class Needs
{
    /** @var array<int, array<int, array{held: string, sold: string, coming: string, need: int}>> */
    private array $of = [];

    public function __construct(private Owner $owner, private Codes $codes)
    {
    }

    /**
     * The branch, product by product of the warehouse's list it is matched to.
     *
     * @return array<int, array{held: string, sold: string, coming: string, need: int}> by product id
     */
    public function of(Institution $branch): array
    {
        if (isset($this->of[$branch->id])) {
            return $this->of[$branch->id];
        }

        $coming = $this->coming($branch);
        $out = [];
        /** @var ShopStockItem $i */
        foreach ($this->owner->items($branch)->get(['sku', 'sku_key', 'qty', 'sold_30', 'alert']) as $i) {
            $id = $this->codes->productOf($branch, (string) $i->sku);
            if (! $id) {
                continue;
            }
            $sold = max(0, (float) $i->sold_30);
            $have = max(0, (float) $i->qty) + (float) (string) ($coming[$id] ?? '0');
            $level = max((float) $i->alert, 1, ceil($sold));
            $out[$id] = [
                'held' => Num::q($i->qty), 'sold' => Num::q($i->sold_30), 'coming' => Num::q($coming[$id] ?? '0'),
                'need' => $sold > 0 && $have < $level ? (int) max(1, ceil($level - $have)) : 0,
            ];
        }

        return $this->of[$branch->id] = $out;
    }

    /**
     * What is asked for, on its way, or received after the branch wrote its last list.
     *
     * @return array<int, BigDecimal> by product id
     */
    private function coming(Institution $branch): array
    {
        $list = $this->owner->list($branch)?->generated_at;
        $out = [];
        $moves = BranchMove::withoutGlobalScopes()->where('body_id', $this->owner->root->id)->where('to_institution_id', $branch->id)
            ->where(fn ($q) => $q->whereIn('state', Move::OPEN)->when($list, fn ($q) => $q->orWhere(fn ($q) => $q->where('state', Move::RECEIVED)->where('closed_at', '>', $list))))
            ->get(['id', 'state', 'lines']);
        foreach ($moves as $m) {
            foreach ((array) $m->lines as $l) {
                $id = $l['product_id'] ?? null;
                if ($id) {
                    $out[$id] = ($out[$id] ?? BigDecimal::zero())->plus(Num::of($m->state === Move::RECEIVED ? ($l['received_qty'] ?? '0') : $l['qty']));
                }
            }
        }

        return $out;
    }

    /** "Douala has 2, sold 4 in 30 days, 3 on the way"; null when nobody has said which of its products it is. */
    public function words(Institution $branch, int $productId): ?string
    {
        $s = $this->of($branch)[$productId] ?? null;
        if (! $s) {
            return null;
        }
        $name = $this->owner->shortName($branch);

        return $s['coming'] !== '0'
            ? __(':branch has :held, sold :sold in 30 days, :coming on the way', ['branch' => $name, 'held' => $s['held'], 'sold' => $s['sold'], 'coming' => $s['coming']])
            : __(':branch has :held, sold :sold in 30 days', ['branch' => $name, 'held' => $s['held'], 'sold' => $s['sold']]);
    }
}
