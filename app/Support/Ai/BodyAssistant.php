<?php

namespace App\Support\Ai;

use App\Models\Finding;
use App\Models\Institution;
use App\Models\User;
use App\Services\ComplianceService;
use App\Services\ConsolidationService;
use App\Services\DaybookCheck;
use App\Services\HealthOverviewService;
use App\Services\OverviewService;
use App\Support\BodyContext;
use App\Support\ConsoleMenu;
use App\Support\FigureAggregate;
use App\Support\ReportingState;
use App\Support\Sector;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * "Ask about your body": the AI assistant in the activity bubble, PosInnova's
 * BusinessAssistant brought to the console.
 *
 * It answers from the console's own figures only, the ones this person may
 * already see: a compact brief of who reported, the findings to look into,
 * the rules, the health statistics (in the health panel) and the money (with
 * "See the money" only). Institutions are named; people never are. Gemini
 * first, Grok if Gemini cannot answer: the order, keys and limits are the
 * operator's (AiSettings), and a body can have it switched off.
 */
final class BodyAssistant
{
    public const BRIEF_MINUTES = 15;

    /** May this person use the assistant now? On for the platform, a key set, not off for the body, a body's own person. */
    public static function available(?User $user): bool
    {
        try {
            if (! $user || BodyContext::isOperatorAccount()) {
                return false;
            }
            $body = BodyContext::currentBody();

            return $body !== null && ! $body->ai_off && AiSettings::ready();
        } catch (\Throwable) {
            return false;
        }
    }

    /** Questions left today for this person: the smaller of their limit and the body's. */
    public static function left(User $user): int
    {
        $s = AiSettings::all();
        $today = now(config('platform.timezone'))->startOfDay()->utc();
        $mine = DB::table('ai_questions')->where('user_id', $user->id)->where('created_at', '>=', $today)->count();
        $body = DB::table('ai_questions')->where('body_id', BodyContext::current())->where('created_at', '>=', $today)->count();

        return max(0, min($s['per_user_daily'] - $mine, $s['per_body_daily'] - $body));
    }

    // ------------------------------------------------------------------ the brief

    /** The body's figures for the model, as this person may see them; kept a quarter of an hour. */
    public function brief(User $user): array
    {
        // A person held to one school never shares a brief with one who sees them all.
        $key = 'etp_ai_brief:'.BodyContext::current().':'.Sector::panel().':'.md5(json_encode([$user->permissionNames(), $user->institution_id]))
            .':'.app()->getLocale().':'.local_today()->format('Y-m-d');

        return Cache::remember($key, now()->addMinutes(self::BRIEF_MINUTES), fn () => $this->buildBrief($user));
    }

    private function buildBrief(User $user): array
    {
        $body = BodyContext::currentBody();

        // A business body: an owner's branches, from what their tills send each day.
        if (Sector::isBusiness()) {
            return $this->businessBrief($user, $body);
        }

        $period = ReportingState::lastFinishedMonth();
        $health = Sector::isHealth();
        $money = $user->can('finance.view');
        $words = institution_words();
        $institutions = Institution::query()->reporting()->active()->with('capabilities')->orderBy('name')->get();

        $b = ['body' => [
            'name' => $body?->name,
            'kind' => $health ? 'health facilities (Catholic health services)' : 'schools',
            'oversees' => $institutions->count().' '.institution_words_of($institutions->count(), $words)['many'],
            'country' => $body?->country,
            'currency' => 'XAF',
            'today' => local_today()->format('Y-m-d'),
            'last_complete_month' => $period,
            'person_may_see_money' => $money,
        ]];

        if ($user->seesOneInstitution()) {
            $b['body']['person_sees_only'] = $user->institution?->name;
        }

        $consolidation = app(ConsolidationService::class);

        // Every institution: has it reported, is it breaking a rule, what to look into.
        try {
            $position = $consolidation->position($institutions, $period);
            $states = ReportingState::forMany($institutions);
            $silent = $consolidation->notReporting($institutions, $states);
            $collections = $consolidation->collections($institutions, $period);
            $compliance = $user->can('compliance.view') ? app(ComplianceService::class)->board($institutions) : null;
            $groups = Finding::grouped(Finding::query()->open()->with('institution')->get());
            $ov = app(OverviewService::class)->build($institutions, $period, $position, $collections, $compliance, $groups, $states);

            $b['headlines'] = array_map(fn ($h) => strip_tags((string) $h->text), $ov->headlines);
            $b['key_figures'] = array_map(fn ($t) => array_filter(['what' => $t->label, 'value' => $t->value, 'note' => $t->hint ? strip_tags((string) $t->hint) : null]), $ov->tiles);
            $b['institutions'] = $ov->rows->map(fn ($row) => array_filter([
                'name' => $row->institution->name,
                'type' => $row->institution->type,
                'report_for_'.$period => trim($row->report->text.($row->report->note ? ' ('.$row->report->note.')' : '')),
                'rules' => $row->rules?->text,
                'open_findings' => $row->issues->count,
                'urgent_findings' => $row->issues->urgent,
                'fees_collected' => $money && $row->collected ? $row->collected->formatted() : null,
                'fees_owed' => $money && $row->owed ? $row->owed->formatted() : null,
            ], fn ($v) => $v !== null && $v !== ''))->values()->all();
            $b['gone_quiet'] = array_map(fn ($r) => [
                'name' => $r->institution->name,
                'never_reported' => (bool) $r->never_reported,
                'days_without_a_report' => $r->never_reported ? null : $r->days_silent,
            ], array_slice($silent, 0, 20));

            $b['findings_to_look_into'] = $groups->take(25)->map(fn ($g) => [
                'title' => $g->latest->title,
                'severity' => $g->severity,
                'institution' => $g->latest->institution?->name,
                'months_seen' => $g->findings->count(),
                'latest_month' => $g->latest->period,
                // That of a daybook names lines of it, which are never sent: its totals only.
                'why' => $g->latest->rule === DaybookCheck::RULE
                    ? collect($g->latest->figureLines())->map(fn (string $value, string $what) => $what.': '.$value)->implode('; ')
                    : Str::limit(strip_tags((string) $g->latest->explanation), 280),
            ])->values()->all();

            if ($money && ! $health) {
                $agg = fn ($a) => $a instanceof FigureAggregate ? ['total' => $a->formatted(), 'from' => $a->coveredCount(), 'of' => $a->total_sources()] : null;
                $b['money_'.$period] = array_filter([
                    'income' => $agg($position['income']),
                    'spending' => $agg($position['expenditure']),
                    'income_less_spending' => $agg($position['surplus']),
                    'cash_at_month_end' => $agg($position['cash_closing']),
                    'fees_collected_so_far' => $agg($collections['collected'] ?? null),
                    'fees_owed' => $agg($collections['receivables'] ?? null),
                    'by_institution' => array_map(fn ($r) => array_filter([
                        'name' => $r->institution->name,
                        'income' => $r->income instanceof FigureAggregate ? $r->income->formatted() : null,
                        'spending' => $r->expenditure instanceof FigureAggregate ? $r->expenditure->formatted() : null,
                        'income_less_spending' => $r->surplus?->formatted(),
                        'cash_at_month_end' => $r->cash_closing?->formatted(),
                        'books_balance' => $r->balanced,
                    ], fn ($v) => $v !== null), $position['rows']),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('AI brief: overview failed', ['error' => $e->getMessage()]);
        }

        // The health panel: patients, births and deaths, disease alerts, medicines, a year month by month.
        if ($health) {
            try {
                $h = app(HealthOverviewService::class)->build($institutions, $period);
                $b['health_'.$period] = [
                    'facilities_reported' => $h->reporting->received.' of '.$h->reporting->expected,
                    'reporting' => $h->reporting->headline?->text,
                    'who_to_call' => $h->reporting->toCall->map(fn ($row) => ['facility' => $row->institution->name, 'why' => $row->report->text])->all(),
                    'figures_come_from' => $h->reported.' of '.$h->expected,
                    'totals' => $h->totals,
                    'bed_occupancy_pct' => $h->occupancy,
                    // Not sent is null, never an empty list: an empty list reads as "none".
                    'disease_alerts' => ! $h->reported ? null : $h->alerts->take(15)->map(fn ($a) => ['facility' => $a->institution?->name, 'disease' => $a->disease, 'cases' => $a->cases, 'cases_month_before' => $a->last_month])->all(),
                    'pharmacy_reported' => $h->stock_reported.' of '.$h->expected,
                    'medicines_out_of_stock' => ! $h->stock_reported ? null : $h->stockouts->take(15)->map(fn ($s) => ['facility' => $s->institution?->name, 'medicine' => $s->drug, 'months_running' => $s->months])->all(),
                    // A form may be filled by the quarter or the year: which months it counts, and by when, so that "missing" is not taken for late.
                    'statistics_forms' => $h->statistics->map(fn ($r) => array_filter([
                        'form' => $r->dataset->name(),
                        'for' => $r->dataset->periodName($r->dataset->periodOf($period)),
                        'complete' => $r->completeness['complete'],
                        'partial' => $r->completeness['partial'],
                        'missing' => $r->completeness['missing'],
                        'due_by' => $r->completeness['deadline']?->format('Y-m-d'),
                    ], fn ($v) => $v !== null))->all(),
                ];
                $b['health_last_12_months'] = collect($h->trends)->map(fn ($months) => array_map(fn ($m) => [$m['period'], $m['value'] === null ? null : (int) $m['value'], $m['from']], $months))->all();
                $b['health_last_12_months_format'] = '[month, total, facilities it comes from]';
            } catch (\Throwable $e) {
                Log::warning('AI brief: health failed', ['error' => $e->getMessage()]);
            }
        }

        return $b;
    }

    /** The brief of a business body: today, the last 30 days, stock advice, goods between branches, what to look into. */
    private function businessBrief(User $user, ?\App\Models\Body $body): array
    {
        // Who runs the warehouse and has no right to the branches reads nothing of their sales.
        if (! $user->can('institution.view')) {
            return ['body' => ['name' => $body?->name, 'kind' => 'the warehouse of one owner: it buys goods, sends them to his branches and gets some back; it sells nothing', 'currency' => 'XAF', 'now' => now('Africa/Douala')->format('Y-m-d H:i').' (Douala time)', 'person_may_see_money' => false, 'person_sees_only' => 'the warehouse, never the sales or the profit of a branch']]
                + $this->warehouseBrief($user);
        }

        $svc = app(\App\Services\BusinessService::class);
        $money = $user->can('finance.view');
        // What a branch did not send is null, not 0: it is left out of its line, and the line says why.
        $m = fn ($v) => $money && $v !== null ? money_text($v) : null;
        // How the sales moved is about the money too: the Overview does not show it to the others.
        $pct = fn ($now, $before) => $money ? \App\Services\BusinessService::pct($now, $before) : null;
        $b = ['body' => [
            'name' => $body?->name,
            'kind' => 'shops: one owner\'s branches, each on its own till system that reports within minutes',
            'branches' => $svc->shops()->map(fn ($s) => $svc->shortName($s))->values()->all(),
            // A warehouse sends goods to the branches and never sells: it is in the stock and the moves, and in no sales figure.
            ...($svc->warehouses()->isNotEmpty() ? ['warehouses' => $svc->warehouses()->map(fn ($s) => $svc->shortName($s))->values()->all()] : []),
            'currency' => 'XAF',
            'now' => now('Africa/Douala')->format('Y-m-d H:i').' (Douala time)',
            'person_may_see_money' => $money,
        ]];

        try {
            $b['today_by_branch'] = array_values(array_map(fn ($t) => array_filter([
                'branch' => $t['name'],
                'note' => match ($t['state']) {
                    'sent' => null,
                    'never' => 'has sent no sales yet: its sales are not known, they are not zero',
                    'early' => 'has not been heard from yet today, and may still be closed: its sales today are not known, they are not zero',
                    default => 'has not sent today\'s sales: they are not known, they are not zero',
                },
                'figures_as_of' => $t['position']?->as_of?->setTimezone('Africa/Douala')->format('Y-m-d H:i'),
                'last_heard' => $t['heard']?->setTimezone('Africa/Douala')->format('Y-m-d H:i'),
                'day_over' => (bool) ($t['day']?->ended ?? false),
                'sales_today' => $m($t['sales']),
                'number_of_sales_today' => $t['count'],
                'profit_today' => $m($t['profit']),
                'received_today' => $m($t['received']),
                'sold_on_credit_today' => $m($t['on_credit']),
                'change_vs_same_day_last_week_pct' => $pct($t['sales'], $t['last_week']),
                'change_vs_usual_for_this_weekday_pct' => $pct($t['sales'], $t['usual']),
                'month_so_far' => $m($t['month']),
                'month_so_far_profit' => $m($t['month_profit']),
                'month_so_far_leaves_out' => $t['month_missing'],
                'change_vs_same_days_last_month_pct' => $pct($t['month'], $t['last_month']),
                'cash_in_tills' => isset($t['now']['cash_in_tills']) ? $m($t['now']['cash_in_tills']) : null,
                'tills_open' => $t['now']['tills_open'] ?? null,
                'customers_owe' => isset($t['now']['customers_owe']) ? $m($t['now']['customers_owe']) : null,
                'customers_owe_over_60_days' => isset($t['now']['customers_owe_over_60']) ? $m($t['now']['customers_owe_over_60']) : null,
                'owed_to_suppliers' => isset($t['now']['suppliers_owed']) ? $m($t['now']['suppliers_owed']) : null,
                'deposits_held' => isset($t['now']['deposits_held']) ? $m($t['now']['deposits_held']) : null,
                'orders_open' => isset($t['now']['orders_open']) ? ($money ? $t['now']['orders_open'] : ['count' => $t['now']['orders_open']['count']]) : null,
                'deliveries' => $t['now']['deliveries'] ?? null,
            ], fn ($v) => $v !== null && $v !== []), $svc->today()));

            if ($money) {
                $sales = $svc->sales(30);
                $b['last_30_days_by_branch'] = array_values(array_map(fn ($x) => ['branch' => $x['name']] + ($x['missing'] ? ['leaves_out' => $x['missing']] : []) + array_map(fn ($v) => is_float($v) ? money_text($v) : $v, $x['totals']), $sales['byShop']));
                $b['last_30_days_categories'] = array_map(fn ($c) => ['category' => $c['name'], 'sales' => money_text($c['amount']), 'profit' => money_text($c['amount'] - $c['cost']), 'units' => \App\Services\BusinessService::q($c['units'])], array_slice($sales['categories'], 0, 12));
                $b['last_30_days_sellers'] = array_map(fn ($x) => ['seller' => $x['name'] ?: $x['staff_number'], 'branch' => $x['shop'], 'sales' => money_text($x['amount']), 'number' => $x['count']], array_slice($sales['sellers'], 0, 15));
                $b['last_30_days_paid_by'] = array_map(fn ($byShop) => array_map(fn ($v) => money_text($v), $byShop), $sales['methods']);
                // A month a branch did not send is null: its sales are not known.
                $b['six_months_sales_by_branch'] = array_map(fn ($x) => array_map(fn ($v) => $m($v), $x['sales']), $sales['monthly']);
            }

            $stock = $svc->stock($money);
            $b['stock_advice'] = array_map(fn ($a) => $a['kind'].': '.$a['text'], array_slice($stock['advice'], 0, 20));
            if ($money) {
                $names = $svc->places()->mapWithKeys(fn ($s) => [$s->id => $svc->shortName($s)]);
                $b['stock_value_at_cost_by_branch'] = collect($stock['value'])->mapWithKeys(fn ($v, $id) => [$names[$id] ?? $id => money_text($v)])->all();
            }
            if ($cards = $svc->warehouseCards($stock, $money)) {
                $b['warehouses_now'] = array_map(fn ($w) => array_filter([
                    'warehouse' => $w['name'],
                    'products_held' => $w['products'],
                    'stock_at_cost' => $m($w['value']),
                    'requests_and_orders_to_answer' => $w['to_answer'],
                    'loads_sent_not_received' => $w['road'],
                    'arrived_short_in_30_days' => $w['lost_goods'],
                    'returns_to_receive' => $w['to_receive'] ?: null,
                    'owed_to_suppliers' => $m($w['owed']),
                    'owed_and_should_have_been_paid' => $w['overdue'] ? $m($w['overdue']) : null,
                ], fn ($v) => $v !== null && $v !== []), $cards);
                if ($money) {
                    $b['stock_on_the_road_at_cost'] = money_text($stock['road']['value']).($stock['road']['unknown'] > 0 ? ', and '.$stock['road']['unknown'].' lines sent without their cost' : '');
                }
            }
            $b['goods_between_branches'] = $svc->moves(30)->take(20)->map(fn ($mv) => array_filter([
                'from' => $svc->shortName($mv->from), 'to' => $svc->shortName($mv->to), 'kind' => $mv->isOwnersOrder() ? 'ordered by the owner in this console' : $mv->kind, 'state' => $mv->state,
                'goods' => collect($mv->lines)->map(fn ($l) => $l['qty'].' x '.$l['name'].(isset($l['received_qty']) ? ' ('.$l['received_qty'].' arrived)' : ''))->implode('; '),
                'waiting_too_long' => $svc->isLate($mv) ?: null, 'note' => $mv->note, 'updated' => $mv->updated_at?->setTimezone('Africa/Douala')->format('Y-m-d H:i'),
            ]))->values()->all();
            $b['to_look_into'] = array_map(fn ($c) => array_filter(['what' => $c['what'], 'where' => $c['shop'], 'day' => $c['date'], 'level' => $c['level'], 'detail' => $c['detail']]), array_slice($svc->checks(30, $money), 0, 25));
        } catch (\Throwable $e) {
            Log::warning('AI brief: business failed', ['error' => $e->getMessage()]);
        }

        return $b + $this->warehouseBrief($user);
    }

    /** What the warehouse this person may open holds, waits for and owes: the amounts only with the right to its costs. */
    private function warehouseBrief(User $user): array
    {
        $out = [];
        try {
            $owner = \App\Services\Warehouse\Owner::current();
            foreach ($owner?->warehousesFor($user) ?? [] as $w) {
                $here = new \App\Services\Warehouse\Here($owner, $w, $user);
                $q = fn ($v) => \App\Services\Warehouse\Num::q($v);
                $stock = $here->stock()->with('product')->get()->filter(fn ($s) => (float) $s->qty > 0);
                $line = fn ($mv) => ($mv->from_institution_id === $w->id ? 'to '.$owner->shortName($mv->to) : 'from '.$owner->shortName($mv->from)).': '
                    .collect($mv->linesFor($mv->from_institution_id === $w->id ? 'from' : 'to'))->take(12)->map(fn ($l) => $q($l['qty']).' x '.$l['name'])->implode('; ');
                $open = $here->moves()->whereIn('state', ['asked', 'sent'])->orderByDesc('updated_at')->limit(40)->get();
                $byProduct = $stock->keyBy('warehouse_product_id');
                $owing = $here->costs() ? $here->purchases()->owing()->with('supplier')->get() : collect();
                $out[] = array_filter([
                    'warehouse' => $owner->shortName($w),
                    'person_may_see_what_goods_cost' => $here->costs(),
                    'products_held' => $stock->count(),
                    'stock_at_cost' => $here->costs() ? money_text($stock->sum(fn ($s) => (float) $s->value)) : null,
                    'held_most' => $stock->sortByDesc(fn ($s) => (float) ($here->costs() ? $s->value : $s->qty))->take(25)->map(fn ($s) => $s->product->name.': '.$q($s->qty))->values()->all(),
                    'at_or_below_alert_level' => $owner->products()->where('is_active', true)->where('alert', '>', 0)->get()
                        ->filter(fn ($p) => (float) ($byProduct[$p->id]->qty ?? 0) <= (float) $p->alert)->take(25)->map(fn ($p) => $p->name.': '.$q($byProduct[$p->id]->qty ?? 0).' held, alert at '.$q($p->alert))->values()->all(),
                    'asked_of_it_and_not_answered' => $open->filter(fn ($mv) => $mv->state === 'asked' && $mv->from_institution_id === $w->id)->map($line)->values()->all(),
                    'sent_and_not_received_yet' => $open->filter(fn ($mv) => $mv->state === 'sent' && $mv->from_institution_id === $w->id)->map($line)->values()->all(),
                    'sent_back_to_it_to_receive' => $open->filter(fn ($mv) => $mv->state === 'sent' && $mv->to_institution_id === $w->id)->map($line)->values()->all(),
                    'owed_to_suppliers' => $owing->groupBy(fn ($p) => $p->supplier?->name ?? '?')->map(fn ($of) => money_text($of->sum(fn ($p) => (float) $p->owed()))
                        .($of->contains->isOverdue() ? ', part of it should have been paid by now' : ''))->all(),
                ], fn ($v) => $v !== null && $v !== []);
            }
        } catch (\Throwable $e) {
            Log::warning('AI brief: warehouse failed', ['error' => $e->getMessage()]);
        }

        return $out ? ['your_warehouse' => $out] : [];
    }

    // ------------------------------------------------------------------ asking

    /** @return array<string, array{0: string, 1: string}> key => [name, url], the pages this person may open */
    public static function pages(): array
    {
        $out = [];
        foreach (ConsoleMenu::groups() as $group) {
            foreach ($group['items'] as $item) {
                $out[Str::slug($item['label'])] = [$item['label'], $item['url']];
            }
        }

        return $out;
    }

    private function system(string $bodyName, string $lang, bool $money, array $pages): string
    {
        $catalog = implode("\n", array_map(fn ($k, $p) => $k.': '.$p[0], array_keys($pages), $pages));

        return 'You are the adviser built into '.platform_name().', the oversight console of "'.$bodyName.'". '
            .(Sector::isBusiness()
                ? 'It is a business: one owner\'s shops (branches), each on its own till system, which sends the console its sales, money and stock within minutes. '
                    .'The console puts the branches side by side, advises on the stock (move, order, asleep, price), passes on goods asked for or sent between branches, and raises things to look into. It never changes a branch\'s stock. '
                    .'A person with the right to can order goods to be sent, on the page Send goods: the staff of the place that holds them send them or refuse. '
                    .'A warehouse, where there is one, is run by people in this console itself: they enter what it buys, send goods to the branches, receive what comes back, count it, and enter what is paid to suppliers. It sells nothing: never compare it with the branches, and never call its missing sales a problem. '
                : 'Each of its institutions (schools or health facilities) has its own management system, which sends the console a report every month (some every day). '
                    .'The console compares those reports with the body\'s own rules and raises findings to look into. It never holds money and never writes into an institution\'s system. ')
            .'You help the body\'s people understand how their institutions are doing and what to do next.'."\n\n"
            ."PAGES (key: name) this person may open:\n".$catalog."\n\n"
            ."Rules:\n"
            ."0. Know the body: read body in BODY DATA and adapt (health facilities and schools are run differently). For \"how do I…\" or \"where is…\" questions, answer with the page to open.\n"
            ."1. Use ONLY the facts in BODY DATA, PAGE and PAGES. Never invent a figure, an institution, a page or a trend. If they do not hold the answer, say so in one sentence and name the page to open.\n"
            ."1b. PAGE is what the person is looking at now: \"this\", \"here\", \"these figures\" mean that page. CONVERSATION is what was said before: answer follow-ups in that light.\n"
            ."2. Answer first, in plain words, then give at most 3 concrete actions (which institution to call, what to ask, which page to open). Mention the numbers that matter (amounts in XAF, months, how many institutions).\n"
            ."3. Be short: under 150 words unless the person asks for detail. No jargon. Write in ".($lang === 'fr' ? 'French' : 'English').".\n"
            ."4. An institution that has not reported is missing, never zero. When a total comes from only some institutions, say from how many.\n"
            ."5. Findings are things to look into, not proof of wrongdoing: put them as questions to ask the institution.\n"
            .($money ? '' : "6. This person may not see money figures: if asked about money, say it needs the \"See the money\" permission from their administrator.\n")
            ."7. Never give medical, legal or tax-filing advice.\n"
            .'Reply with JSON only: {"answer": "text (you may use **bold** and lines starting with \'- \' for lists)", "pages": [up to 3 keys from PAGES], "follow_up": [up to 3 short questions the person may ask next, in the same language]}';
    }

    /**
     * Ask a question. Returns ['ok' => bool, 'html' => answer, 'text' => answer, 'links' => [[name, url]], 'follow_up' => [], 'left' => n, 'error' => code].
     *
     * @param  list<array{q: string, a: string}>  $history  the last exchanges, for follow-ups
     */
    public function ask(User $user, string $question, ?string $page = null, ?string $url = null, array $history = []): array
    {
        $question = trim(mb_substr(strip_tags($question), 0, 600));
        if ($question === '') {
            return ['ok' => false, 'error' => 'empty'];
        }
        if (! self::available($user)) {
            return ['ok' => false, 'error' => 'off'];
        }
        if (self::left($user) <= 0) {
            return ['ok' => false, 'error' => 'limit', 'left' => 0];
        }

        $body = BodyContext::currentBody();
        $lang = app()->getLocale() === 'fr' ? 'fr' : 'en';
        $pages = self::pages();

        $msg = "BODY DATA (JSON):\n".json_encode($this->brief($user), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($page || $url) {
            $msg .= "\n\nPAGE (JSON): ".json_encode(array_filter(['title' => $page, 'address' => $url]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $history = array_slice(array_values(array_filter($history, fn ($h) => ! empty($h['q']) && ! empty($h['a']))), -3);
        if ($history) {
            $msg .= "\n\nCONVERSATION SO FAR:";
            foreach ($history as $h) {
                $msg .= "\nQ: ".mb_substr(strip_tags((string) $h['q']), 0, 300)."\nA: ".mb_substr(strip_tags((string) $h['a']), 0, 700);
            }
        }
        $msg .= "\n\nQUESTION: ".$question;

        $system = $this->system((string) $body?->name, $lang, $user->can('finance.view'), $pages);
        $row = ['body_id' => BodyContext::current() ?: null, 'user_id' => $user->id, 'page' => $page ? mb_substr($page, 0, 80) : null, 'question' => $question,
            'created_at' => now(), 'updated_at' => now()];
        $errors = [];

        foreach (AiSettings::all()['providers'] as $p) {
            if (! $p['enabled'] || $p['key'] === '' || Cache::has('etp_ai_rest_'.$p['name'])) {
                continue;
            }
            $t = microtime(true);
            try {
                $out = self::parse(AiSettings::client($p['name'])->complete($system, $msg, $p['key'], $p['model']));
                DB::table('ai_questions')->insert($row + ['answer' => $out['answer'], 'provider' => $p['name'], 'model' => $p['model'],
                    'ms' => (int) ((microtime(true) - $t) * 1000), 'ok' => true]);
                $links = [];
                foreach (array_slice($out['pages'], 0, 3) as $k) {
                    if (isset($pages[$k])) {
                        $links[] = $pages[$k];
                    }
                }

                return ['ok' => true, 'html' => self::html($out['answer']), 'text' => $out['answer'], 'links' => $links,
                    'follow_up' => array_slice($out['follow_up'], 0, 3), 'left' => self::left($user), 'provider' => $p['name']];
            } catch (ProviderUnavailable $e) {
                $errors[] = $e->getMessage();
                Cache::put('etp_ai_rest_'.$p['name'], true, min(600, max(30, $e->retryAfter)));
            } catch (\Throwable $e) {
                $errors[] = $p['label'].': '.$e->getMessage();
            }
        }

        DB::table('ai_questions')->insert($row + ['ok' => false, 'error' => mb_substr(implode(' | ', $errors) ?: 'no service available', 0, 255)]);

        return ['ok' => false, 'error' => 'busy', 'left' => self::left($user)];
    }

    /** The model's JSON (or plain text) as answer, pages, follow-up. */
    public static function parse(string $text): array
    {
        $t = trim($text);
        $t = (string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $t);
        $j = json_decode($t, true);
        if (! is_array($j) && preg_match('/\{.*\}/s', $t, $m)) {
            $j = json_decode($m[0], true);
        }
        if (! is_array($j) || ! isset($j['answer'])) {
            return ['answer' => $t, 'pages' => [], 'follow_up' => []];
        }

        return [
            'answer' => (string) $j['answer'],
            'pages' => array_values(array_filter((array) ($j['pages'] ?? $j['reports'] ?? []), 'is_string')),
            'follow_up' => array_values(array_filter(array_map(fn ($x) => is_string($x) ? mb_substr(trim($x), 0, 120) : null, (array) ($j['follow_up'] ?? [])))),
        ];
    }

    /** The answer as safe HTML: **bold**, "- " lists, paragraphs. Everything else is escaped. */
    public static function html(string $answer): string
    {
        $out = '';
        $inList = false;
        foreach (preg_split('/\r?\n/', e($answer)) as $l) {
            $l = (string) preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $l);
            if (preg_match('/^\s*(?:[-*•]|\d+[.)])\s+(.*)$/u', $l, $m)) {
                if (! $inList) {
                    $out .= '<ul>';
                    $inList = true;
                }
                $out .= '<li>'.$m[1].'</li>';

                continue;
            }
            if ($inList) {
                $out .= '</ul>';
                $inList = false;
            }
            if (trim($l) !== '') {
                $out .= '<p>'.$l.'</p>';
            }
        }

        return $out.($inList ? '</ul>' : '');
    }
}
