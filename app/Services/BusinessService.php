<?php

namespace App\Services;

use App\Models\BranchMove;
use App\Models\Institution;
use App\Models\InstitutionCredential;
use App\Models\ShopPosition;
use App\Models\ShopStock;
use App\Models\ShopStockItem;
use App\Models\TradeDay;
use App\Models\User;
use App\Models\WarehouseStock;
use App\Services\Warehouse\Lines;
use App\Services\Warehouse\Names;
use App\Services\Warehouse\Num;
use App\Services\Warehouse\Owner;
use App\Support\BodyContext;
use App\Support\ShopGroup;
use Carbon\CarbonImmutable;
use EdutrustPay\Contract\Move;
use Illuminate\Support\Collection;

/**
 * An owner's shops in figures (a business body, contract 1.11): what each
 * branch sold today and how that compares with its usual, where its money
 * stands, its stock beside the others' with advice, the goods on their way
 * between branches, and what to look into. Read through the body scope, so a
 * person sees only the branches of their body.
 *
 * Every figure is the branch's own, side by side; a total across branches is
 * the same owner's money, so it is shown too, after the branches.
 *
 * A warehouse (1.12) is kept in this console: it buys and sends goods to the
 * branches and never sells. Its stock is read from its own books, and it is in
 * the stock, the goods on their way and what to look into, and in none of the
 * comparisons of sales. Nothing is ever heard from it, so it is never silent.
 * shops() are those that sell, places() are all.
 */
class BusinessService
{
    /** Opening hours used to call a branch silent, until the owner sets his own. */
    public const OPEN_FROM = 8;

    public const OPEN_TO = 19;

    /** The colours a chart has (components/chart): with more branches than that, the smallest are drawn together. */
    public const COLOURS = 8;

    public const METHODS = ['cash' => 'Cash', 'mobile_money' => 'Mobile money', 'bank' => 'Bank', 'cheque' => 'Cheque', 'card' => 'Card', 'other' => 'Other'];

    /** @var Collection<int, Institution>|null */
    private ?Collection $places = null;

    /** @var array<int, ShopPosition>|null */
    private ?array $positions = null;

    /**
     * Every place of the owner: the branches that sell, then the warehouses.
     *
     * @return Collection<int, Institution>
     */
    public function places(): Collection
    {
        return $this->places ??= Institution::query()->active()->where('type', 'business')->orderBy('name')->get()
            ->sortBy(fn (Institution $s) => $s->isWarehouse() ? 1 : 0)->values();
    }

    /**
     * The branches that sell, compared with each other.
     *
     * @return Collection<int, Institution>
     */
    public function shops(): Collection
    {
        return $this->places()->reject(fn (Institution $s) => $s->isWarehouse())->values();
    }

    /** @return Collection<int, Institution> */
    public function warehouses(): Collection
    {
        return $this->places()->filter(fn (Institution $s) => $s->isWarehouse())->values();
    }

    /** @var array<int, true>|null the branches that ever sent a day of sales */
    private ?array $selling = null;

    /**
     * Has the branch ever sent a day of sales? Until it has, its sales are not
     * known, which is not the same as nothing sold: a page says "nothing sent
     * yet", never 0. A day it sent with no sale in it is a true 0.
     */
    public function hasSentSales(Institution $shop): bool
    {
        $this->selling ??= array_fill_keys(TradeDay::query()->whereIn('institution_id', $this->shops()->pluck('id'))->distinct()->pluck('institution_id')->all(), true);

        return isset($this->selling[$shop->id]);
    }

    /**
     * The branches that ever sent anything at all: sales, where their money
     * stands, a stock list, or goods asked for or sent.
     *
     * @return Collection<int, Institution>
     */
    public function heardShops(): Collection
    {
        $ids = $this->shops()->pluck('id');
        $other = ShopStock::query()->whereIn('institution_id', $ids)->pluck('institution_id')
            // An order of the owner was not started by the shop it names.
            ->merge(BranchMove::query()->whereNull('origin')->whereIn('started_by_institution_id', $ids)->distinct()->pluck('started_by_institution_id'));

        return $this->shops()->filter(fn (Institution $s) => $this->hasSentSales($s) || isset($this->positions()[$s->id]) || $other->contains($s->id))->values();
    }

    /**
     * "from 1 of 2 branches", for a total that some branches are missing from;
     * null when all are in it.
     */
    public static function covers(int $sent, int $of): ?string
    {
        return $sent >= $of ? null : trans_choice('{1}from :n of :all branch|[2,*]from :n of :all branches', $of, ['n' => $sent, 'all' => $of]);
    }

    /** "2 branches · 1 warehouse" */
    public function countWords(): string
    {
        $warehouses = $this->warehouses()->count();
        $shops = $this->shops()->count();

        return trans_choice('{0}no branch|{1}1 branch|[2,*]:count branches', $shops, ['count' => $shops])
            .($warehouses > 0 ? ' · '.trans_choice('{1}1 warehouse|[2,*]:count warehouses', $warehouses, ['count' => $warehouses]) : '');
    }

    public function shortName(Institution $shop): string
    {
        return ShopGroup::shortName($shop, BodyContext::currentBody());
    }

    /** @return array<int, ShopPosition> keyed by institution id */
    public function positions(): array
    {
        return $this->positions ??= ShopPosition::query()->whereIn('institution_id', $this->shops()->pluck('id'))->get()->keyBy('institution_id')->all();
    }

    public function timezone(Institution $shop): string
    {
        return $this->positions()[$shop->id]->timezone ?? 'Africa/Douala';
    }

    public function todayOf(Institution $shop): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone($shop))->startOfDay();
    }

    /**
     * The days held for the branches, keyed by institution id then date.
     *
     * @return array<int, array<string, TradeDay>>
     */
    public function days(string $from, ?string $to = null): array
    {
        $out = [];
        $q = TradeDay::query()->whereIn('institution_id', $this->shops()->pluck('id'))->where('date', '>=', $from);
        if ($to) {
            $q->where('date', '<=', $to);
        }
        foreach ($q->orderBy('date')->get() as $d) {
            $out[$d->institution_id][substr((string) $d->date, 0, 10)] = $d;
        }

        return $out;
    }

    /**
     * Short names of the branches that sent no day over the last $span days: of
     * them an empty list of things to look into says nothing.
     *
     * @return list<string>
     */
    public function unseen(int $span, ?Institution $only = null): array
    {
        $days = $this->days(CarbonImmutable::now()->subDays($span)->toDateString());

        return ($only ? collect([$only]) : $this->shops())->reject(fn (Institution $s) => $s->isWarehouse() || isset($days[$s->id]))->map(fn (Institution $s) => $this->shortName($s))->values()->all();
    }

    /** Before its opening hours, and on a Sunday, a branch that has sent nothing today is not a silent one. */
    public function maybeClosed(Institution $shop): bool
    {
        $local = CarbonImmutable::now($this->timezone($shop));

        return $local->dayOfWeek === 0 || $local->hour < self::OPEN_FROM + 2;
    }

    /**
     * Has a branch that sent nothing today perhaps not opened yet? Only one
     * that was still heard from the evening before, near its closing hour (on
     * a Monday: on Saturday or Sunday). One silent for longer is a silent one,
     * at any hour of any day.
     */
    private function notOpenYet(Institution $shop, ?CarbonImmutable $heard): bool
    {
        $today = $this->todayOf($shop);
        $since = $today->dayOfWeek === 1 ? $today->subDays(2) : $today->subDay()->setTime(self::OPEN_TO - 2, 0);

        return $heard !== null && $heard->gte($since) && $this->maybeClosed($shop);
    }

    /**
     * What to say of the days between two dates that a branch did not send;
     * null when it sent them all. Today is not missing while it may be closed.
     *
     * @param  list<string>  $dates  the days it sent, oldest first
     */
    public function missingDays(Institution $shop, array $dates, string $from, string $to): ?string
    {
        if ($dates === []) {
            return null;
        }
        $first = $dates[0];
        $last = $dates[count($dates) - 1];
        $today = $this->todayOf($shop);
        if ($to === $today->toDateString() && $last < $to && $this->maybeClosed($shop)) {
            $to = $today->subDay()->toDateString();
        }
        $day = fn (string $d) => CarbonImmutable::parse($d)->translatedFormat(substr($d, 0, 4) === $today->format('Y') ? 'j F' : 'j F Y');
        $between = self::daysIn($first, $last) - count($dates);

        return implode(' · ', array_filter([
            $first > $from ? __('first day sent: :day', ['day' => $day($first)]) : null,
            $last < $to ? __('last day sent: :day', ['day' => $day($last)]) : null,
            $between > 0 ? trans_choice('{1}1 day in between not sent: ask the branch to click “Send now” in its own system|[2,*]:count days in between not sent: ask the branch to click “Send now” in its own system', $between, ['count' => $between]) : null,
        ])) ?: null;
    }

    /** How many days from one date to another, both included. */
    private static function daysIn(string $from, string $to): int
    {
        return (int) round(CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to))) + 1;
    }

    /** What to say of a branch whose sales of today are not known; null when they are. */
    public static function todayWords(string $state): ?string
    {
        return match ($state) {
            'never' => __('nothing sent yet'),
            'early' => __('not heard from yet today'),
            'quiet' => __('not heard from today'),
            'unsent' => __('today\'s sales not sent yet'),
            default => null,
        };
    }

    /** When the branch was last heard from: its last post of anything signed. */
    public function lastHeard(Institution $shop): ?CarbonImmutable
    {
        $used = InstitutionCredential::withoutGlobalScopes()->where('institution_id', $shop->id)->max('last_used_at');
        $pos = $this->positions()[$shop->id] ?? null;
        $seen = array_filter([$used ? CarbonImmutable::parse($used) : null, $pos?->received_at ? CarbonImmutable::parse($pos->received_at) : null]);

        return $seen ? max($seen) : null;
    }

    /**
     * Today, branch by branch: sales, profit, money received, against the same
     * weekday last week and the usual for that weekday (four weeks before), and
     * the month so far against the same days last month. A branch that never
     * sent its sales has null for each of them, and 'sent' is false.
     *
     * A day the branch did not send is not known, and never 0: 'state' says why
     * today is not (never, early, quiet, unsent), and is 'sent' when it is. A
     * day it sent with no sale in it is a true 0.
     *
     * The month adds up the days sent, and 'month_missing' says which are not
     * in it. It is compared with last month, up to the same day, only when
     * every day of both was sent: else 'last_month' is null.
     *
     * @return array<int, array<string, mixed>>
     */
    public function today(): array
    {
        $earliest = CarbonImmutable::now()->subDays(70)->toDateString();
        $days = $this->days($earliest);
        $positions = $this->positions();
        $out = [];

        foreach ($this->shops() as $shop) {
            $today = $this->todayOf($shop);
            $mine = $days[$shop->id] ?? [];
            $day = $mine[$today->toDateString()] ?? null;
            $sent = $this->hasSentSales($shop);
            $heard = $this->lastHeard($shop);
            $state = match (true) {
                $day !== null => 'sent',
                ! $sent => 'never',
                $heard !== null && $heard->gte($today) => 'unsent',
                default => $this->notOpenYet($shop, $heard) ? 'early' : 'quiet',
            };
            $between = fn (string $from, string $to) => array_filter($mine, fn ($d, $k) => $k >= $from && $k <= $to, ARRAY_FILTER_USE_BOTH);
            $sum = fn (string $f, array $rows) => $rows ? array_sum(array_map(fn ($d) => (float) $d->{$f}, $rows)) : null;

            $usual = [];
            foreach ([7, 14, 21, 28] as $back) {
                $d = $mine[$today->subDays($back)->toDateString()] ?? null;
                if ($d) {
                    $usual[] = (float) $d->sales_amount;
                }
            }

            $monthStart = $today->startOfMonth();
            $lastMonthStart = $monthStart->subMonth();
            $month = $between($monthStart->toDateString(), $today->toDateString());
            // Up to the last day it sent: a day not known yet is not a day without a sale.
            $upTo = $month ? CarbonImmutable::parse(array_key_last($month)) : $today;
            $lastMonthSameDay = $lastMonthStart->addDays(min($upTo->day, $lastMonthStart->daysInMonth) - 1);
            $lastMonth = $between($lastMonthStart->toDateString(), $lastMonthSameDay->toDateString());
            $comparable = $month && count($month) === $upTo->day && count($lastMonth) === $lastMonthSameDay->day;

            $out[$shop->id] = [
                'shop' => $shop,
                'name' => $this->shortName($shop),
                'date' => $today,
                'day' => $day,
                'sent' => $sent,
                'state' => $state,
                'sales' => $day ? (float) $day->sales_amount : null,
                'profit' => $day ? (float) $day->profit : null,
                'count' => $day?->sales_count,
                'received' => $day ? (float) $day->received_total : null,
                'on_credit' => $day ? (float) $day->on_credit : null,
                'last_week' => isset($mine[$today->subDays(7)->toDateString()]) ? (float) $mine[$today->subDays(7)->toDateString()]->sales_amount : null,
                'usual' => $usual ? array_sum($usual) / count($usual) : null,
                'month' => $sum('sales_amount', $month),
                'month_profit' => $sum('profit', $month),
                'month_missing' => $this->missingDays($shop, array_keys($month), $monthStart->toDateString(), $today->toDateString()),
                'last_month' => $comparable ? $sum('sales_amount', $lastMonth) : null,
                'position' => $positions[$shop->id] ?? null,
                'now' => ($positions[$shop->id] ?? null)?->figures ?? [],
                'heard' => $heard,
                'series' => array_map(fn ($i) => isset($mine[$today->subDays(29 - $i)->toDateString()]) ? (float) $mine[$today->subDays(29 - $i)->toDateString()]->sales_amount : null, range(0, 29)),
            ];
        }

        return $out;
    }

    /**
     * Sales and profit over a range of days, branch by branch, with the
     * categories, the sellers and the ways customers paid. A branch that sent
     * none of these days is there with 'sent' false and nothing drawn for it
     * ('never' when it never sent any); a day or a month it did not send is
     * null, its line stops there, and 'missing' says so in words.
     *
     * @return array<string, mixed>
     */
    public function sales(int $span): array
    {
        $end = CarbonImmutable::now('Africa/Douala')->startOfDay();
        $start = $end->subDays($span - 1);
        $days = $this->days($start->toDateString(), $end->toDateString());
        $dates = [];
        for ($d = $start; $d <= $end; $d = $d->addDay()) {
            $dates[] = $d->toDateString();
        }

        $byShop = [];
        $categories = [];
        $sellers = [];
        $methods = [];
        foreach ($this->shops() as $shop) {
            $mine = $days[$shop->id] ?? [];
            $name = $this->shortName($shop);
            $t = ['sales' => 0.0, 'profit' => 0.0, 'cost' => 0.0, 'count' => 0, 'received' => 0.0, 'on_credit' => 0.0, 'discounts' => 0.0, 'returns' => 0.0, 'expenses' => 0.0, 'debts_collected' => 0.0];
            foreach ($mine as $d) {
                $t['sales'] += (float) $d->sales_amount;
                $t['profit'] += (float) $d->profit;
                $t['cost'] += (float) $d->cost;
                $t['count'] += $d->sales_count;
                $t['received'] += (float) $d->received_total;
                $t['on_credit'] += (float) $d->on_credit;
                $t['discounts'] += (float) $d->discounts;
                $t['returns'] += (float) $d->returns;
                $t['expenses'] += (float) $d->expenses;
                $t['debts_collected'] += (float) $d->debts_collected;
                foreach (array_keys(self::METHODS) as $m) {
                    $methods[$m][$shop->id] = ($methods[$m][$shop->id] ?? 0) + (float) $d->{'received_'.$m};
                }
                foreach ((array) $d->categories as $c) {
                    $k = $c['name'];
                    $categories[$k] ??= ['name' => $k, 'amount' => 0.0, 'cost' => 0.0, 'units' => 0.0, 'by' => []];
                    $categories[$k]['amount'] += (float) $c['amount'];
                    $categories[$k]['cost'] += (float) $c['cost'];
                    $categories[$k]['units'] += (float) $c['units'];
                    $categories[$k]['by'][$shop->id] = ($categories[$k]['by'][$shop->id] ?? 0) + (float) $c['amount'];
                }
                foreach ((array) $d->sellers as $s) {
                    $k = $shop->id.'|'.$s['staff_number'];
                    $sellers[$k] ??= ['staff_number' => $s['staff_number'], 'name' => $s['name'] ?? null, 'shop' => $name, 'count' => 0, 'amount' => 0.0];
                    $sellers[$k]['count'] += $s['count'];
                    $sellers[$k]['amount'] += (float) $s['amount'];
                    $sellers[$k]['name'] = ($s['name'] ?? null) ?: $sellers[$k]['name'];
                }
            }
            $sent = $mine !== [];
            $byShop[$shop->id] = ['shop' => $shop, 'name' => $name, 'sent' => $sent, 'never' => ! $this->hasSentSales($shop),
                'missing' => $this->missingDays($shop, array_keys($mine), $start->toDateString(), $end->toDateString()), 'totals' => $sent ? $t : array_fill_keys(array_keys($t), null),
                'daily' => array_map(fn ($date) => isset($mine[$date]) ? (float) $mine[$date]->sales_amount : null, $dates)];
        }

        // Six months, month by month: sales and profit per branch.
        $monthsFrom = $end->startOfMonth()->subMonths(5);
        $monthDays = $this->days($monthsFrom->toDateString(), $end->toDateString());
        $months = [];
        for ($m = $monthsFrom; $m <= $end; $m = $m->addMonth()) {
            $months[] = $m->format('Y-m');
        }
        $monthly = [];
        foreach ($this->shops() as $shop) {
            foreach ($months as $ym) {
                $monthly[$shop->id]['sales'][$ym] = null;
                $monthly[$shop->id]['profit'][$ym] = null;
            }
            foreach ($monthDays[$shop->id] ?? [] as $date => $d) {
                $ym = substr($date, 0, 7);
                $monthly[$shop->id]['sales'][$ym] += (float) $d->sales_amount;
                $monthly[$shop->id]['profit'][$ym] += (float) $d->profit;
            }
            $monthly[$shop->id]['missing'] = $this->missingDays($shop, array_keys($monthDays[$shop->id] ?? []), $monthsFrom->toDateString(), $end->toDateString());
        }

        usort($categories, fn ($a, $b) => $b['amount'] <=> $a['amount']);
        usort($sellers, fn ($a, $b) => $b['amount'] <=> $a['amount']);

        $drawn = self::drawn(array_map(fn ($b) => $b['name'], $byShop), array_map(fn ($m) => array_sum($m['sales']), $monthly));

        return compact('start', 'end', 'dates', 'byShop', 'categories', 'sellers', 'methods', 'months', 'monthly', 'drawn');
    }

    /**
     * The branches as a chart draws them, in the order of the list: each its
     * own up to eight; of more, the seven that sold most, then the others as
     * one, so that a bar still adds up to the table beside it. What they sold
     * is that of the six months, whatever days are looked at: a branch keeps
     * its colour from one span to the next.
     *
     * @param  array<int, string>  $names  by institution id
     * @param  array<int, float|int>  $sold  by institution id
     * @return list<array{name: string, ids: list<int>, others: bool}>
     */
    public static function drawn(array $names, array $sold): array
    {
        $own = array_keys($names);
        if (count($names) > self::COLOURS) {
            arsort($sold);
            $own = array_values(array_intersect($own, array_slice(array_keys($sold), 0, self::COLOURS - 1)));
        }
        $out = array_map(fn ($id) => ['name' => $names[$id], 'ids' => [$id], 'others' => false], $own);
        $rest = array_values(array_diff(array_keys($names), $own));

        return $rest ? [...$out, ['name' => __('Other branches'), 'ids' => $rest, 'others' => true]] : $out;
    }

    /**
     * The figures of one line or colour: a branch's own, or those of several
     * added up place by place. What none of them sent stays null.
     *
     * @param  non-empty-list<list<float|int|null>>  $rows
     * @return list<float|int|null>
     */
    public static function together(array $rows): array
    {
        return count($rows) === 1 ? $rows[0] : array_map(function (...$at) {
            $known = array_filter($at, fn ($v) => $v !== null);

            return $known ? array_sum($known) : null;
        }, ...$rows);
    }

    /**
     * The stock of every branch and warehouse, one line per product, with the
     * advice. The advice names no amount unless it is asked for with $money,
     * which is for somebody with finance.view only. 'road' is what is in no
     * list because it is on its way: see road().
     *
     * A branch's stock is its last list; a warehouse's is what its books say
     * now. Branches write their own codes: what is one product is said by the
     * matches to the warehouse's list, else by code and name (Codes). Without
     * such a list it is said by the code alone.
     *
     * @return array{rows: list<array<string, mixed>>, lists: array<int, ShopStock>, advice: list<array<string, mixed>>, value: array<int, float>, road: array{value: float, unknown: int, moves: int}}
     */
    public function stock(bool $money = false): array
    {
        $shops = $this->places();
        $lists = ShopStock::query()->whereIn('institution_id', $shops->pluck('id'))->get()->keyBy('institution_id')->all();
        $items = ShopStockItem::query()->whereIn('institution_id', $shops->pluck('id'))->orderBy('name')->orderBy('id')->get();
        $products = $this->products();
        $lineOf = $this->linesOf($items, $products);

        $rows = [];
        $value = [];
        foreach ($items as $i) {
            $k = $lineOf[$i->institution_id][$i->sku_key];
            $p = str_starts_with($k, 'p:') ? $products[(int) substr($k, 2)] : null;
            $rows[$k] ??= ['sku' => $p->sku ?? $i->sku, 'name' => $p->name ?? $i->name, 'category' => $p->category ?? $i->category, 'unit' => $p->unit ?? $i->unit,
                'product' => $p?->uuid, 'at' => [], 'qty' => 0.0, 'value' => 0.0, 'sold_30' => 0.0];
            $worth = max(0, (float) $i->qty) * (float) $i->cost;
            $rows[$k]['at'][$i->institution_id] = [
                // As this place writes them: each has its own codes and names.
                'sku' => $i->sku, 'name' => $i->name,
                'qty' => (float) $i->qty, 'cost' => (float) $i->cost, 'price' => (float) $i->price, 'alert' => $i->alert === null ? null : (float) $i->alert,
                'sold_30' => (float) $i->sold_30, 'sold_90' => (float) $i->sold_90, 'last_sold' => $i->last_sold, 'in_stock_since' => $i->in_stock_since, 'on_order' => (float) $i->on_order,
            ];
            $rows[$k]['qty'] += (float) $i->qty;
            $rows[$k]['value'] += $worth;
            $rows[$k]['sold_30'] += (float) $i->sold_30;
            $value[$i->institution_id] = ($value[$i->institution_id] ?? 0) + $worth;
        }

        foreach ($this->warehouses() as $w) {
            $held = WarehouseStock::query()->where('institution_id', $w->id)->whereIn('warehouse_product_id', $products->keys())->get()
                ->filter(fn (WarehouseStock $s) => (float) $s->qty > 0 || $products[$s->warehouse_product_id]->is_active);
            $value[$w->id] = 0.0;
            foreach ($held as $s) {
                $p = $products[$s->warehouse_product_id];
                $k = 'p:'.$p->id;
                $rows[$k] ??= ['sku' => $p->sku, 'name' => $p->name, 'category' => $p->category, 'unit' => $p->unit, 'product' => $p->uuid, 'at' => [], 'qty' => 0.0, 'value' => 0.0, 'sold_30' => 0.0];
                $rows[$k]['at'][$w->id] = [
                    'sku' => $p->sku, 'name' => $p->name,
                    'qty' => (float) $s->qty, 'cost' => (float) ((float) $s->qty > 0 ? $s->value / $s->qty : $s->last_cost), 'price' => (float) $p->price, 'alert' => $p->alert === null ? null : (float) $p->alert,
                    'sold_30' => 0.0, 'sold_90' => 0.0, 'last_sold' => null, 'in_stock_since' => null, 'on_order' => 0.0,
                ];
                $rows[$k]['qty'] += (float) $s->qty;
                $rows[$k]['value'] += (float) $s->value;
                $value[$w->id] += (float) $s->value;
            }
            // Its books are kept here, so its list is always of this moment. It is only read, and never saved.
            $lists[$w->id] = new ShopStock(['institution_id' => $w->id, 'generated_at' => now(), 'received_at' => now(), 'item_count' => $held->where('qty', '>', 0)->count(), 'value' => round($value[$w->id], 2)]);
        }
        if ($products->isNotEmpty()) {
            uasort($rows, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']) ?: strcasecmp($a['sku'], $b['sku']));
        }

        // Goods already asked for or on their way count as coming to the branch, and as promised by the other.
        // A list made before they left still counts them there; one made before they arrived does not yet here.
        // What is on the road is worth what its sender said it cost; what has gone since a branch's list was
        // made is worth what that list says, and is taken off again: a load is counted once, wherever it is.
        $coming = $promised = $gone = [];
        $road = ['value' => 0.0, 'unknown' => 0, 'moves' => 0, 'gone' => 0.0];
        foreach ($this->recentMoves() as $m) {
            $from = $m->from_institution_id;
            $to = $m->to_institution_id;
            $left = $m->state !== Move::ASKED;
            $listed = ! $left || ! self::listHas($lists[$from] ?? null, $m->stepAt(Move::SENT));
            $arrived = $m->state === Move::RECEIVED && self::listHas($lists[$to] ?? null, $m->stepAt(Move::RECEIVED));
            $road['moves'] += $left && ! $arrived ? 1 : 0;
            foreach ((array) $m->lines as $l) {
                $here = self::lineOfGoods($l, 'from', $from, $to, $lineOf, $products);
                $cost = Num::cost($l['cost'] ?? null)?->toFloat();
                if (! $arrived) {
                    $there = self::lineOfGoods($l, 'to', $to, $from, $lineOf, $products);
                    $coming[$to][$there] = round(($coming[$to][$there] ?? 0) + (float) ($l['received_qty'] ?? $l['qty']), 3);
                    if ($left) {
                        $road['value'] += (float) ($l['received_qty'] ?? $l['qty']) * $cost;
                        $road['unknown'] += $cost === null ? 1 : 0;
                    }
                }
                if ($listed) {
                    $promised[$from][$here] = round(($promised[$from][$here] ?? 0) + (float) $l['qty'], 3);
                    // On the road at a cost nobody said, they stay counted in the list until its next one.
                    if ($left && ($arrived || $cost !== null)) {
                        $gone[$from][$here] = ($gone[$from][$here] ?? 0) + (float) $l['qty'];
                    }
                }
            }
        }
        foreach ($gone as $id => $of) {
            foreach ($of as $k => $qty) {
                $road['gone'] += min($qty, max(0, $rows[$k]['at'][$id]['qty'] ?? 0)) * ($rows[$k]['at'][$id]['cost'] ?? 0);
            }
        }

        $advice = [];
        $names = $shops->mapWithKeys(fn ($s) => [$s->id => $this->shortName($s)])->all();
        $warehouses = $this->warehouses()->pluck('id')->all();
        foreach ($rows as $k => &$row) {
            foreach ($row['at'] as $id => &$at) {
                $at['coming'] = $coming[$id][$k] ?? 0.0;
                $at['promised'] = $promised[$id][$k] ?? 0.0;
            }
            unset($at);
            $row['advice'] = $this->adviceFor($row, $names, $money, $warehouses);
            foreach ($row['advice'] as $a) {
                // An order names the goods as the place they leave from does.
                $advice[] = $a + ['sku' => $a['kind'] === 'move' ? $row['at'][$a['from']]['sku'] : $row['sku'], 'name' => $row['name']];
            }
        }
        unset($row);

        $order = ['move' => 0, 'order' => 1, 'price' => 2, 'asleep' => 3];
        usort($advice, fn ($a, $b) => [$order[$a['kind']], -$a['weight']] <=> [$order[$b['kind']], -$b['weight']]);

        return ['rows' => array_values($rows), 'lists' => $lists, 'advice' => $advice, 'value' => $value, 'road' => $road];
    }

    /** The owner whose places these are: a part of a business reads his product list too. */
    public function owner(): ?Owner
    {
        return $this->owner ??= ($place = $this->places()->first()) ? Owner::of($place) : null;
    }

    private ?Owner $owner = null;

    /** @return Collection<int, \App\Models\WarehouseProduct> the warehouse's product list by id; empty where there is none */
    private function products(): Collection
    {
        return $this->owner()?->products()->get()->keyBy('id') ?? collect();
    }

    /**
     * On which line of the stock each product of each branch is: "p:7" for one
     * matched to a product of the warehouse's list. One that is not matched is
     * on the line of a sister that writes the same code and a like name,
     * unless the matches say otherwise.
     *
     * @param  Collection<int, ShopStockItem>  $items
     * @param  Collection<int, \App\Models\WarehouseProduct>  $products
     * @return array<int, array<string, string>> institution id => code in lower case => the line
     */
    private function linesOf(Collection $items, Collection $products): array
    {
        $out = [];
        if ($products->isEmpty()) {
            foreach ($items as $i) {
                $out[$i->institution_id][$i->sku_key] = $i->sku_key;
            }

            return $out;
        }

        $product = [];
        $known = [];
        foreach ($this->owner()->matches()->get() as $m) {
            $known[$m->institution_id][$m->warehouse_product_id] = true;
            if ($m->doubt === null) {
                $product[$m->institution_id][$m->sku_key] = $m->warehouse_product_id;
            }
        }
        $lines = []; // code => line => branch => the name there
        [$matched, $others] = $items->partition(fn (ShopStockItem $i) => isset($product[$i->institution_id][$i->sku_key]));
        foreach ($matched as $i) {
            $k = 'p:'.$product[$i->institution_id][$i->sku_key];
            $out[$i->institution_id][$i->sku_key] = $k;
            $lines[$i->sku_key][$k][$i->institution_id] = $i->name;
        }
        $on = [];
        foreach ($others as $i) {
            foreach ($lines[$i->sku_key] ?? [] as $k => $at) {
                if (isset($on[$k][$i->institution_id]) || (str_starts_with($k, 'p:') && isset($known[$i->institution_id][(int) substr($k, 2)])) || ! Names::alike(reset($at), $i->name)) {
                    continue;
                }
                $out[$i->institution_id][$i->sku_key] = $k;
                break;
            }
            $k = $out[$i->institution_id][$i->sku_key] ??= 's:'.$i->sku_key.'@'.$i->institution_id;
            $on[$k][$i->institution_id] = true;
            $lines[$i->sku_key][$k][$i->institution_id] ??= $i->name;
        }

        return $out;
    }

    /** @var Collection<int, BranchMove>|null */
    private ?Collection $recent = null;

    /**
     * The goods that some stock list may not show where they are: asked for, on
     * their way, or received lately, while the receiver's next list is awaited.
     *
     * @return Collection<int, BranchMove>
     */
    private function recentMoves(): Collection
    {
        return $this->recent ??= BranchMove::query()->where(fn ($q) => $q->whereIn('state', Move::OPEN)
            ->orWhere(fn ($r) => $r->where('state', Move::RECEIVED)->where('closed_at', '>=', now()->subDays(90))))->get();
    }

    /** Was this list made at or after that step? Both by the clock of the same place. No list, or no such step: it cannot hold it. */
    private static function listHas(?ShopStock $list, ?CarbonImmutable $step): bool
    {
        return $list === null || $step === null || CarbonImmutable::parse($list->generated_at)->gte($step);
    }

    /**
     * On which line of the stock the goods of a move are at one of its ends
     * ('from' or 'to'): the line of the code they have there; of the product
     * they are, where nobody there knew them; else of what the other end calls
     * them, for one matched since the step was written. '' when nobody can say.
     *
     * @param  array<string, mixed>  $l  a line of a move
     * @param  array<int, array<string, string>>  $lineOf  from linesOf()
     * @param  Collection<int, \App\Models\WarehouseProduct>  $products
     */
    private static function lineOfGoods(array $l, string $end, int $place, int $other, array $lineOf, Collection $products): string
    {
        $code = fn (string $end) => strtolower((string) ($l[$end.'_sku'] ?? $l['sku']));
        if ($products->isEmpty()) {
            return $code($end);
        }
        $known = $lineOf[$place][$code($end)] ?? null;
        $product = isset($l['product_id'], $products[$l['product_id']]) ? 'p:'.$l['product_id'] : null;
        $theirs = $lineOf[$other][$code($end === 'from' ? 'to' : 'from')] ?? '';

        return (($l['open'] ?? null) === $end ? $product ?? null : $known ?? $product)
            ?? (str_starts_with($theirs, 'p:') ? $theirs : null) ?? $known ?? '';
    }

    /**
     * Each warehouse by itself: what it holds, what waits for its people, what
     * it has on the road, what went missing on the way and what it owes its
     * suppliers. No amount without $money.
     *
     * @param  array{value: array<int, float>, lists: array<int, ShopStock>}  $stock  from stock()
     * @return list<array<string, mixed>>
     */
    public function warehouseCards(array $stock, bool $money = false): array
    {
        if ($this->warehouses()->isEmpty()) {
            return [];
        }

        $since = now()->subDays(30);
        $ids = $this->warehouses()->pluck('id');
        $moves = BranchMove::query()->whereIn('from_institution_id', $ids)
            ->where(fn ($q) => $q->whereIn('state', Move::OPEN)->orWhere('closed_at', '>=', $since))->get()->groupBy('from_institution_id');
        $returns = BranchMove::query()->whereIn('to_institution_id', $ids)->where('state', Move::SENT)->get(['id', 'to_institution_id'])->countBy('to_institution_id');
        $owing = $money ? $this->owner()->purchases($this->warehouses())->owing()->get()->groupBy('institution_id') : collect();

        return $this->warehouses()->map(function (Institution $w) use ($stock, $money, $moves, $returns, $owing) {
            $mine = $moves[$w->id] ?? collect();
            $cost = fn (Collection $lines, string $qty) => $lines->sum(fn ($l) => ($qty === 'lost' ? Lines::missing($l) : (float) $l['qty']) * (float) ($l['cost'] ?? 0));
            $road = $mine->where('state', Move::SENT);
            $short = $mine->where('state', Move::RECEIVED)->filter(fn (BranchMove $m) => $m->shortLines() !== []);
            $lines = fn (Collection $of) => $of->flatMap(fn (BranchMove $m) => (array) $m->lines);
            $lostLines = $short->flatMap(fn (BranchMove $m) => $m->shortLines());
            $debts = $owing[$w->id] ?? collect();

            return [
                'shop' => $w,
                'name' => $this->shortName($w),
                'products' => $stock['lists'][$w->id]->item_count,
                'value' => $money ? ($stock['value'][$w->id] ?? 0.0) : null,
                'to_answer' => $mine->where('state', Move::ASKED)->count(),
                'to_receive' => $returns[$w->id] ?? 0,
                'road' => $road->count(),
                'road_value' => $money ? $cost($lines($road), 'sent') : null,
                'road_unknown' => $lines($road)->filter(fn ($l) => ($l['cost'] ?? null) === null)->count(),
                'lost' => $short->count(),
                'lost_goods' => $lostLines->map(fn ($l) => self::q(Lines::missing($l)).' × '.($l['from_name'] ?? $l['name']))->values()->all(),
                'lost_value' => $money ? $cost($lostLines, 'lost') : null,
                'lost_unknown' => $lostLines->filter(fn ($l) => ($l['cost'] ?? null) === null)->count(),
                'owed' => $money ? $debts->sum(fn ($p) => (float) $p->owed()) : null,
                'overdue' => $money ? $debts->filter->isOverdue()->sum(fn ($p) => (float) $p->owed()) : null,
            ];
        })->all();
    }

    /**
     * What to do about one product across the branches.
     *
     * @param  array<string, mixed>  $row
     * @param  array<int, string>  $names
     * @param  list<int>  $warehouses  they need nothing for themselves, and give first, all they hold
     * @return list<array<string, mixed>>
     */
    private function adviceFor(array $row, array $names, bool $money, array $warehouses = []): array
    {
        $out = [];
        $at = $row['at'];
        $isWarehouse = fn (int $id) => in_array($id, $warehouses, true);

        // Who needs it: little left against what sells there. Who can spare it.
        $need = [];
        $spare = [];
        foreach ($at as $id => $s) {
            if ($isWarehouse($id)) {
                $free = floor($s['qty'] - ($s['promised'] ?? 0));
                if ($free >= 1) {
                    $spare[$id] = (int) $free;
                }

                continue;
            }
            $floor = max($s['alert'] ?? 0, 1);
            $monthly = ceil($s['sold_30']);
            // What is held and on its way, less what this branch has been asked to send.
            $have = max(0, $s['qty']) + ($s['coming'] ?? 0) - ($s['promised'] ?? 0);
            if ($s['sold_30'] > 0 && $have < max($floor, $monthly)) {
                $need[$id] = (int) max(1, ceil(max($floor, $monthly) - $have));
            }
            $canGive = $s['sold_30'] <= 0 ? floor($s['qty'] - ($s['promised'] ?? 0)) : floor($s['qty'] - ($s['promised'] ?? 0) - max($monthly, $floor));
            if ($canGive >= 1) {
                $spare[$id] = (int) $canGive;
            }
        }
        arsort($need);
        uksort($spare, fn (int $a, int $b) => [$isWarehouse($b), $spare[$b]] <=> [$isWarehouse($a), $spare[$a]]);

        foreach ($need as $to => $n) {
            $moved = 0;
            $onWay = (float) ($at[$to]['coming'] ?? 0);
            foreach ($spare as $from => $m) {
                if ($from === $to || $m < 1) {
                    continue;
                }
                $q = min($n, $m);
                $out[] = [
                    'kind' => 'move', 'qty' => $q, 'from' => $from, 'to' => $to, 'weight' => $q * ($at[$to]['price'] ?: $at[$from]['price']),
                    'text' => __($isWarehouse($from)
                        ? 'Send :q :name from :from to :to: :from holds :fqty; :to sold :tsold in 30 days and has :tqty left.'
                        : 'Move :q :name from :from to :to: :from sold :fsold in 90 days and holds :fqty; :to sold :tsold in 30 days and has :tqty left.', [
                        'q' => $q, 'name' => $row['name'], 'from' => $names[$from] ?? '?', 'to' => $names[$to] ?? '?',
                        'fsold' => self::q($at[$from]['sold_90']), 'fqty' => self::q($at[$from]['qty']), 'tsold' => self::q($at[$to]['sold_30']), 'tqty' => self::q(max(0, $at[$to]['qty'])),
                    ]),
                ];
                $spare[$from] -= $q;
                $n -= $q;
                $moved += $q;
                if ($n <= 0) {
                    break;
                }
            }
            if ($n > 0) {
                $onOrder = array_sum(array_column($at, 'on_order'));
                if ($onOrder < $n) {
                    $words = ['q' => $n, 'name' => $row['name'], 'to' => $names[$to] ?? '?', 'sold' => self::q($at[$to]['sold_30']), 'left' => self::q(max(0, $at[$to]['qty'])), 'way' => self::q($onWay)];
                    $text = $moved > 0
                        ? __('After that move, order :q more :name for :to: it sold :sold in 30 days.', $words)
                        : ($onWay > 0
                            ? __($warehouses ? 'Order :q more :name for :to: it sold :sold in 30 days, has :left left and :way on the way, and no other place can spare more.' : 'Order :q more :name for :to: it sold :sold in 30 days, has :left left and :way on the way, and no branch can spare more.', $words)
                            : __($warehouses ? 'Order :q :name for :to: it sold :sold in 30 days, has :left left, and no other place can spare any.' : 'Order :q :name for :to: it sold :sold in 30 days, has :left left, and no branch can spare any.', $words));
                    $out[] = ['kind' => 'order', 'qty' => $n, 'to' => $to, 'weight' => $n * $at[$to]['price'], 'text' => $text];
                }
            }
        }

        // Asleep: held, nothing sold in 90 days, and nobody else needs it.
        foreach ($at as $id => $s) {
            if (! $isWarehouse($id) && $s['qty'] >= 1 && $s['sold_90'] <= 0 && ! array_filter($out, fn ($a) => $a['kind'] === 'move' && $a['from'] === $id)) {
                $out[] = [
                    'kind' => 'asleep', 'qty' => $s['qty'], 'from' => $id, 'weight' => $s['qty'] * $s['cost'],
                    'text' => $money
                        ? __(':q :name asleep at :at: nothing sold in 90 days (:value tied up). A lower price, or another branch?', [
                            'q' => self::q($s['qty']), 'name' => $row['name'], 'at' => $names[$id] ?? '?', 'value' => money_text($s['qty'] * $s['cost']),
                        ])
                        : __(':q :name asleep at :at: nothing sold in 90 days. A lower price, or another branch?', ['q' => self::q($s['qty']), 'name' => $row['name'], 'at' => $names[$id] ?? '?']),
                ];
            }
        }

        // The same product at different prices, where it is sold: a warehouse has no customer.
        $sold = array_filter($at, fn (int $id) => ! $isWarehouse($id), ARRAY_FILTER_USE_KEY);
        $prices = array_unique(array_map(fn ($s) => round($s['price'], 2), array_filter($sold, fn ($s) => $s['price'] > 0)));
        if (count($prices) > 1) {
            $list = implode(', ', array_map(fn ($id, $s) => ($names[$id] ?? '?').' '.money_text($s['price']), array_keys($sold), $sold));
            $out[] = ['kind' => 'price', 'weight' => max($prices) - min($prices), 'text' => $money
                ? __(':name is not sold at the same price: :list.', ['name' => $row['name'], 'list' => $list])
                : __(':name is not sold at the same price in every branch.', ['name' => $row['name']])];
        }

        return $out;
    }

    /** @return Collection<int, BranchMove> */
    public function moves(int $closedDays = 30): Collection
    {
        return BranchMove::query()->with(['from', 'to'])
            ->where(fn ($q) => $q->whereIn('state', Move::OPEN)->orWhere('updated_at', '>=', now()->subDays($closedDays)))
            ->orderByDesc('updated_at')->get();
    }

    /** @var array<int, bool> user id => the answer, asked once for each line of an advice */
    private array $orders = [];

    /**
     * May this person order goods to be sent from one of the owner's places to
     * another? With the right to, in the console of the whole business (an
     * order is kept there), and when there are two places to send between.
     */
    public function mayOrder(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return $this->orders[$user->id] ??= $user->can('goods.order') && ! $user->seesOneInstitution() && ! BodyContext::isSuperAdmin()
            && $this->places()->count() > 1 && $this->shops()->isNotEmpty() && ShopGroup::isRoot(BodyContext::currentBody());
    }

    /** A move waiting longer than it should: asked 2 days unanswered, sent 5 days not received. */
    public function isLate(BranchMove $m): bool
    {
        return ($m->state === Move::ASKED && $m->asked_at && $m->asked_at->lt(now()->subDays(2)))
            || ($m->state === Move::SENT && $m->sent_at && $m->sent_at->lt(now()->subDays(5)));
    }

    /**
     * What to look into, newest first: each a branch, a day, what, how much, how serious.
     * How much is money: only with $money, for somebody with finance.view. The others
     * read what it is and how many times. 'ids' are the places it is about. A
     * warehouse sends no days, and is kept here: what there is to look into is
     * in the goods it sends and receives, and in what it owes.
     *
     * @return list<array{shop: string, ids: list<int>, date: ?string, what: string, detail: string, level: string, amount: ?float}>
     */
    public function checks(int $span = 30, bool $money = false): array
    {
        $out = [];
        $positions = $this->positions();
        $from = CarbonImmutable::now()->subDays($span + 30)->toDateString();
        $days = $this->days($from);
        $since = CarbonImmutable::now()->subDays($span)->toDateString();

        foreach ($this->shops() as $shop) {
            $name = $this->shortName($shop);
            $mine = $days[$shop->id] ?? [];
            foreach ($mine as $date => $d) {
                if ($date < $since) {
                    continue;
                }
                $c = (array) $d->checks;
                $sales = (float) $d->sales_amount;
                if (($c['till_short']['count'] ?? 0) > 0) {
                    $out[] = ['shop' => $name, 'ids' => [$shop->id], 'date' => $date, 'what' => __('Till short'), 'level' => 'high', 'amount' => $money ? (float) $c['till_short']['amount'] : null,
                        'detail' => $money
                            ? trans_choice('{1}1 till closed short by :amount.|[2,*]:count tills closed short, :amount in all.', $c['till_short']['count'], ['amount' => money_text($c['till_short']['amount'])])
                            : trans_choice('{1}1 till closed short.|[2,*]:count tills closed short.', $c['till_short']['count'])];
                }
                if (($c['below_cost']['count'] ?? 0) > 0) {
                    $out[] = ['shop' => $name, 'ids' => [$shop->id], 'date' => $date, 'what' => __('Sold below cost'), 'level' => 'high', 'amount' => $money ? (float) $c['below_cost']['amount'] : null,
                        'detail' => $money
                            ? trans_choice('{1}1 sale below what the goods cost (:amount).|[2,*]:count sales below what the goods cost (:amount).', $c['below_cost']['count'], ['amount' => money_text($c['below_cost']['amount'])])
                            : trans_choice('{1}1 sale below what the goods cost.|[2,*]:count sales below what the goods cost.', $c['below_cost']['count'])];
                }
                if (($c['voided']['count'] ?? 0) >= 3 || (($c['voided']['count'] ?? 0) > 0 && $sales > 0 && (float) $c['voided']['amount'] > 0.1 * $sales)) {
                    $out[] = ['shop' => $name, 'ids' => [$shop->id], 'date' => $date, 'what' => __('Many sales cancelled'), 'level' => 'medium', 'amount' => $money ? (float) $c['voided']['amount'] : null,
                        'detail' => $money
                            ? trans_choice('{1}1 sale cancelled, :amount.|[2,*]:count sales cancelled, :amount.', $c['voided']['count'], ['count' => $c['voided']['count'], 'amount' => money_text($c['voided']['amount'])])
                            : trans_choice('{1}1 sale cancelled.|[2,*]:count sales cancelled.', $c['voided']['count'])];
                }
                if (($c['big_discounts']['count'] ?? 0) > 0) {
                    $out[] = ['shop' => $name, 'ids' => [$shop->id], 'date' => $date, 'what' => __('Big discounts'), 'level' => 'medium', 'amount' => $money ? (float) $c['big_discounts']['amount'] : null,
                        'detail' => $money
                            ? trans_choice('{1}1 big discount, :amount.|[2,*]:count big discounts, :amount in all.', $c['big_discounts']['count'], ['amount' => money_text($c['big_discounts']['amount'])])
                            : trans_choice('{1}1 big discount.|[2,*]:count big discounts.', $c['big_discounts']['count'])];
                }
                if (($c['stock_losses']['count'] ?? 0) > 0) {
                    $out[] = ['shop' => $name, 'ids' => [$shop->id], 'date' => $date, 'what' => __('Stock lost or damaged'), 'level' => 'medium', 'amount' => $money ? (float) $c['stock_losses']['amount'] : null,
                        'detail' => $money
                            ? trans_choice('{1}1 loss written off, :amount.|[2,*]:count losses written off, :amount.', $c['stock_losses']['count'], ['amount' => money_text($c['stock_losses']['amount'])])
                            : trans_choice('{1}1 loss written off.|[2,*]:count losses written off.', $c['stock_losses']['count'])];
                }

                // Sales a quarter below the usual for that weekday (four weeks before), on a day that has ended.
                if ($d->ended) {
                    $usual = array_filter(array_map(fn ($b) => isset($mine[CarbonImmutable::parse($date)->subDays($b)->toDateString()]) ? (float) $mine[CarbonImmutable::parse($date)->subDays($b)->toDateString()]->sales_amount : null, [7, 14, 21, 28]), fn ($v) => $v !== null);
                    if (count($usual) >= 2) {
                        $avg = array_sum($usual) / count($usual);
                        if ($avg > 0 && $sales < 0.75 * $avg) {
                            $out[] = ['shop' => $name, 'ids' => [$shop->id], 'date' => $date, 'what' => __('Sales well below the usual'), 'level' => 'low', 'amount' => $money ? $sales : null,
                                'detail' => $money
                                    ? __(':sales against a usual :usual for that weekday (:pct% less).', ['sales' => money_text($sales), 'usual' => money_text($avg), 'pct' => (int) round(100 - 100 * $sales / $avg)])
                                    : __('A quarter or more below the usual for that weekday.')];
                        }
                    }
                }
            }

            $now = ($positions[$shop->id] ?? null)?->figures ?? [];
            if (($now['deliveries']['late'] ?? 0) > 0) {
                $out[] = ['shop' => $name, 'ids' => [$shop->id], 'date' => null, 'what' => __('Deliveries late'), 'level' => 'medium', 'amount' => null,
                    'detail' => trans_choice('{1}1 delivery is late.|[2,*]:count deliveries are late.', $now['deliveries']['late'])];
            }
            if ((float) ($now['customers_owe_over_60'] ?? 0) > 0) {
                $out[] = ['shop' => $name, 'ids' => [$shop->id], 'date' => null, 'what' => __('Old debts'), 'level' => 'medium', 'amount' => $money ? (float) $now['customers_owe_over_60'] : null,
                    'detail' => $money
                        ? __(':old owed for more than 60 days, of :all customers owe.', ['old' => money_text($now['customers_owe_over_60']), 'all' => money_text($now['customers_owe'] ?? 0)])
                        : __('Some customers have owed for more than 60 days.')];
            }

            // Silent in opening hours: nothing heard for two hours while the shop should be open.
            $local = CarbonImmutable::now($this->timezone($shop));
            $heard = $this->lastHeard($shop);
            // A branch added today has its system still to be connected.
            $new = ! $heard && $shop->created_at?->gt(now()->subDay());
            if (! $new && $local->dayOfWeek !== 0 && $local->hour >= self::OPEN_FROM + 2 && $local->hour < self::OPEN_TO && (! $heard || $heard->lt(now()->subHours(2)))) {
                $out[] = ['shop' => $name, 'ids' => [$shop->id], 'date' => $local->toDateString(), 'what' => __('Silent in opening hours'), 'level' => 'high', 'amount' => null,
                    'detail' => $heard ? __('Nothing heard since :when.', ['when' => $heard->setTimezone($this->timezone($shop))->translatedFormat('D j M, H:i')]) : __('Never heard from.')];
            }
        }

        // What a warehouse should have paid by now: an amount, so for who may see the money only.
        if ($money && $this->warehouses()->isNotEmpty()) {
            $late = $this->owner()->purchases($this->warehouses())->owing()->whereNotNull('due_on')->with('supplier')->get()->filter->isOverdue();
            foreach ($late->groupBy(fn ($p) => $p->institution_id.':'.$p->supplier_id) as $of) {
                $w = $this->warehouses()->firstWhere('id', $of[0]->institution_id);
                $sum = $of->sum(fn ($p) => (float) $p->owed());
                $out[] = ['shop' => $this->shortName($w), 'ids' => [$w->id], 'date' => $of->min('due_on')->toDateString(), 'what' => __('Supplier to be paid'), 'level' => 'medium', 'amount' => $sum,
                    'detail' => __(':amount owed to :supplier should have been paid by now.', ['amount' => money_text($sum), 'supplier' => $of[0]->supplier->name ?? __('a supplier')])];
            }
        }

        foreach ($this->moves() as $m) {
            $route = ShopGroup::shortName($m->from, BodyContext::currentBody()).' → '.ShopGroup::shortName($m->to, BodyContext::currentBody());
            if ($m->state === Move::SENT && $m->sent_at && $m->sent_at->lt(now()->subDays(5))) {
                $out[] = ['shop' => $route, 'ids' => [$m->from_institution_id, $m->to_institution_id], 'date' => $m->sent_at->toDateString(), 'what' => __('Goods not received'), 'level' => 'high', 'amount' => null,
                    'detail' => __('Sent :days days ago and not yet received.', ['days' => (int) $m->sent_at->diffInDays(now())])];
            } elseif ($m->state === Move::ASKED && $m->asked_at && $m->asked_at->lt(now()->subDays(2))) {
                $out[] = ['shop' => $route, 'ids' => [$m->from_institution_id, $m->to_institution_id], 'date' => $m->asked_at->toDateString(), 'what' => $m->isOwnersOrder() ? __('Your order unanswered') : __('Request unanswered'), 'level' => $m->isOwnersOrder() ? 'medium' : 'low', 'amount' => null,
                    'detail' => $m->isOwnersOrder()
                        ? __('Ordered here :days days ago, not sent and not refused yet.', ['days' => (int) $m->asked_at->diffInDays(now())])
                        : __('Asked :days days ago, no answer yet.', ['days' => (int) $m->asked_at->diffInDays(now())])];
            } elseif ($m->state === Move::REFUSED && $m->isOwnersOrder()) {
                $out[] = ['shop' => $route, 'ids' => [$m->from_institution_id, $m->to_institution_id], 'date' => $m->closed_at?->toDateString(), 'what' => __('Your order refused'), 'level' => 'medium', 'amount' => null,
                    'detail' => __(':from did not send what was ordered here.', ['from' => ShopGroup::shortName($m->from, BodyContext::currentBody())]).($m->note ? ' “'.$m->note.'”' : '')];
            }
            if ($m->look_into === BranchMove::LATE_SHORT) {
                $out[] = ['shop' => $route, 'ids' => [$m->from_institution_id, $m->to_institution_id], 'date' => $m->closed_at?->toDateString(), 'what' => __('Received after it was taken back'), 'level' => 'high', 'amount' => null,
                    'detail' => __(':to received goods that :from had put back in its stock, and not all of them are in that stock any more. Count these products there.', [
                        'to' => ShopGroup::shortName($m->to, BodyContext::currentBody()), 'from' => ShopGroup::shortName($m->from, BodyContext::currentBody())])];
            }
            if ($m->leftBeforeWithdrawn() && $m->sent_at) {
                $out[] = ['shop' => $route, 'ids' => [$m->from_institution_id, $m->to_institution_id], 'date' => $m->sent_at->toDateString(), 'what' => __('Withdrawn after the goods had left'), 'level' => 'medium', 'amount' => null,
                    'detail' => $m->state === Move::RECEIVED
                        ? __('It was withdrawn, but the goods were already on their way, and they were received.')
                        : __('It was withdrawn, but the goods were already on their way. :to has them to receive, or to send back.', ['to' => ShopGroup::shortName($m->to, BodyContext::currentBody())])];
            }
            if ($m->state === Move::RECEIVED && ($short = $m->shortLines())) {
                $out[] = ['shop' => $route, 'ids' => [$m->from_institution_id, $m->to_institution_id], 'date' => $m->closed_at?->toDateString(), 'what' => __('Arrived short'), 'level' => 'high', 'amount' => null,
                    'detail' => implode('; ', array_map(fn ($l) => __(':name: :got of :sent', ['name' => $l['name'], 'got' => self::q($l['received_qty']), 'sent' => self::q($l['qty'])])
                        .(empty($l['came_back']) ? '' : ' '.__('(:n came back)', ['n' => self::q($l['came_back'])])), $short)).($m->note ? ' · “'.$m->note.'”' : '')];
            }
        }

        $rank = ['high' => 0, 'medium' => 1, 'low' => 2];
        usort($out, fn ($a, $b) => [$b['date'] ?? '9999', $rank[$a['level']]] <=> [$a['date'] ?? '9999', $rank[$b['level']]]);

        return $out;
    }

    /**
     * What to look into about one branch, goods to and from it included.
     *
     * @return list<array<string, mixed>>
     */
    public function checksOf(Institution $shop, int $span = 30, bool $money = false): array
    {
        return array_values(array_filter($this->checks($span, $money), fn ($c) => in_array($shop->id, $c['ids'], true)));
    }

    /** A quantity as written: "4", "2.5". */
    public static function q($v): string
    {
        $s = rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.');

        return $s === '' || $s === '-0' ? '0' : $s;
    }

    /** A change in per cent, or null when there is nothing to compare with. */
    public static function pct(?float $now, ?float $before): ?int
    {
        return $before === null || $before <= 0 || $now === null ? null : (int) round(100 * ($now - $before) / $before);
    }
}
