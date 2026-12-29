@extends('layouts.console')

@section('title', __('Overview'))

{{--
    The owner's home (a business body, contract 1.11): each branch's day side
    by side, as it stands at the branch's last word ("as of 14:20"), against
    the same weekday last week and the usual for that weekday; the money each
    branch holds or is owed; then what to look into, what to do with the stock,
    and the goods on their way between branches. A warehouse has its own card
    after the branches: it is compared with none of them.
--}}

@php
    $user = auth()->user();
    $body = \App\Support\BodyContext::currentBody();
    $money = $user->can('finance.view');
    $svc = app(\App\Services\BusinessService::class);
    $card = 'rounded-2xl border border-rule bg-surface p-5 shadow-[0_1px_2px_rgba(16,24,40,.05)]';
    $h2 = 'flex items-center gap-2 text-[17px] font-bold text-ink';
    $pct = fn ($now, $before) => \App\Services\BusinessService::pct($now, $before);
    // Until the day is over, a few hours are compared with a whole day: the change is shown in grey.
    $arrow = function (?int $p, bool $neutral = false) {
        if ($p === null) return '<span class="text-ink-muted">—</span>';
        $cls = $neutral ? 'text-ink-soft' : ($p >= 0 ? 'text-emerald-700' : 'text-rose-700');
        return '<span class="font-semibold '.$cls.'">'.($p >= 0 ? '▲ ' : '▼ ').abs($p).'%</span>';
    };
    $open = $moves->filter->isOpen();
    $levels = ['high' => 'bg-rose-50 text-rose-800 ring-rose-200', 'medium' => 'bg-amber-50 text-amber-800 ring-amber-200', 'low' => 'bg-slate-100 text-slate-700 ring-slate-200'];
    $levelWords = ['high' => __('Act now'), 'medium' => __('Look into'), 'low' => __('Keep an eye')];
    $tot = ['sales' => 0, 'profit' => 0, 'month' => 0, 'last_month' => 0, 'received' => 0, 'cash' => 0, 'owe' => 0];
    foreach ($today as $t) {
        $tot['sales'] += $t['sales']; $tot['profit'] += $t['profit']; $tot['month'] += $t['month']; $tot['last_month'] += $t['last_month'];
        $tot['received'] += $t['received']; $tot['cash'] += (float) ($t['now']['cash_in_tills'] ?? 0); $tot['owe'] += (float) ($t['now']['customers_owe'] ?? 0);
    }
    // A total of the branches that sent it, and it says so when one is missing.
    $sent = count(array_filter($today, fn ($t) => $t['sent']));
    // Of those, the branches heard from today: the others' sales of today are not known, which is not 0.
    $heardToday = count(array_filter($today, fn ($t) => $t['state'] === 'sent'));
    $month = count(array_filter($today, fn ($t) => $t['month'] !== null));
    // Compared with last month only when every branch in it can be: one that began later would read as growth.
    $monthCompares = $month > 0 && count(array_filter($today, fn ($t) => $t['month'] !== null && $t['last_month'] === null)) === 0;
    $has = fn (string $k) => count(array_filter($today, fn ($t) => isset($t['now'][$k])));
    $covers = fn (int $n) => \App\Services\BusinessService::covers($n, count($today));
    $total = fn ($v, int $n) => $n === 0 ? '—' : money_text($v);
@endphp

@section('hero')
    @include('body.partials.hero', [
        'line' => ($body?->name).' · '.$svc->countWords(),
        'actions' => array_values(array_filter([
            $money ? ['label' => __('Sales and profit'), 'url' => route('body.business.sales'), 'icon' => 'chart-pie', 'primary' => true] : null,
            ['label' => __('Stock across the branches'), 'url' => route('body.business.stock'), 'icon' => 'package', 'badge' => $adviceCount ?: null],
            ['label' => __('Goods between branches'), 'url' => route('body.business.moves'), 'icon' => 'truck', 'badge' => $open->count() ?: null],
            $svc->mayOrder($user) ? ['label' => __('Send goods'), 'url' => route('body.business.order'), 'icon' => 'send'] : null,
            ['label' => __('To look into'), 'url' => route('body.business.checks'), 'icon' => 'zoom-question', 'badge' => $checkCount ?: null],
            ['label' => __('Print'), 'url' => null, 'icon' => 'printer', 'print' => true],
        ])),
    ])
@endsection

@section('content')
@if ($places === 0)
    <div class="rounded-2xl border border-dashed border-rule-strong bg-surface p-8 text-center text-sm text-ink-muted">
        {{ __('No branch is connected yet. Once one sends its first day, this page shows how each branch is doing.') }}
    </div>
@else
<div class="space-y-8">

    {{-- 1. TODAY, BRANCH BY BRANCH --}}
    <section aria-label="{{ __('Today, branch by branch') }}">
        <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
            <h2 class="{{ $h2 }}">{!! \App\Support\Icon::svg('building-store', 'h-5 w-5 text-ink-soft') !!} {{ __('Today, branch by branch') }}</h2>
            <p class="no-print text-xs text-ink-muted" data-etp-fresh>{{ $money ? __('Amounts in FCFA').' · ' : '' }}{{ __('Page updated at :time · it refreshes itself every minute', ['time' => now('Africa/Douala')->format('H:i')]) }}</p>
        </div>
        @if (count($today) === 0)
            <p class="rounded-2xl border border-dashed border-rule-strong bg-surface p-5 text-sm text-ink-muted">{{ __('No branch is connected yet. Once one sends its first day, this page shows how each branch is doing.') }}</p>
        @endif
        <div class="grid gap-4 {{ count($today) > 1 ? 'xl:grid-cols-2' : '' }}">
            @foreach ($today as $t)
                @php
                    $tz = $t['position']?->timezone ?? 'Africa/Douala';
                    $asOf = $t['position']?->as_of?->setTimezone($tz);
                    $heard = $t['heard'];
                    $fresh = $heard && $heard->gt(now()->subHours(2));
                    $now = $t['now'];
                    $why = \App\Services\BusinessService::todayWords($t['state']);
                    $margin = $t['sales'] > 0 ? share_number($t['profit'] / $t['sales']) : null;
                @endphp
                <article class="{{ $card }}" data-branch="{{ $t['name'] }}">
                    <header class="flex flex-wrap items-start justify-between gap-2">
                        <div class="min-w-0">
                            <h3 class="truncate text-lg font-bold text-ink">{{ $t['name'] }}</h3>
                            <p class="text-xs text-ink-muted">{{ ucfirst($t['date']->translatedFormat('l j F')) }}</p>
                        </div>
                        <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold ring-1 {{ $fresh ? 'bg-emerald-50 text-emerald-800 ring-emerald-200' : ($t['state'] === 'early' ? 'bg-slate-100 text-slate-700 ring-slate-200' : 'bg-amber-50 text-amber-800 ring-amber-200') }}">
                            <span class="h-2 w-2 rounded-full {{ $fresh ? 'bg-emerald-500' : ($t['state'] === 'early' ? 'bg-slate-400' : 'bg-amber-500') }}"></span>
                            @if ($asOf)
                                {{ __('as of :time', ['time' => $asOf->format('H:i')]) }}@if (! $asOf->isSameDay(now($tz))) · {{ $asOf->translatedFormat('j M') }}@endif
                            @elseif ($heard)
                                {{ __('last heard :when', ['when' => $heard->setTimezone($tz)->translatedFormat('j M H:i')]) }}
                            @else
                                {{ __('not heard from yet') }}
                            @endif
                        </span>
                    </header>

                    @if ($money)
                        <div class="mt-4 grid grid-cols-2 gap-4 sm:grid-cols-3">
                            <div>
                                <p class="text-[13px] font-medium text-ink-soft">{{ __('Sales today') }}</p>
                                @if ($t['state'] === 'sent')
                                <p class="text-[28px] font-bold leading-tight tabular-nums text-ink">{{ money_text($t['sales']) }}</p>
                                <p class="text-xs text-ink-muted">{{ trans_choice('{0}no sale yet|{1}1 sale|[2,*]:count sales', $t['count'], ['count' => $t['count']]) }}</p>
                                @elseif ($t['sent'])
                                <p class="text-[28px] font-bold leading-tight text-ink-muted">—</p>
                                <p class="text-xs text-ink-muted">{{ $why }}</p>
                                @else
                                <p class="mt-1 text-base font-semibold leading-tight text-ink-muted">{{ __('nothing sent yet') }}</p>
                                @endif
                            </div>
                            <div>
                                <p class="text-[13px] font-medium text-ink-soft">{{ __('Profit today') }}</p>
                                @if ($t['state'] === 'sent')
                                <p class="text-[28px] font-bold leading-tight tabular-nums text-ink">{{ money_text($t['profit']) }}</p>
                                <p class="text-xs text-ink-muted">{{ $margin === null ? '—' : __(':n% of sales', ['n' => $margin]) }}</p>
                                @elseif ($t['sent'])
                                <p class="text-[28px] font-bold leading-tight text-ink-muted">—</p>
                                <p class="text-xs text-ink-muted">{{ $why }}</p>
                                @else
                                <p class="mt-1 text-base font-semibold leading-tight text-ink-muted">{{ __('nothing sent yet') }}</p>
                                @endif
                            </div>
                            <div class="col-span-2 sm:col-span-1">
                                <p class="text-[13px] font-medium text-ink-soft">{{ __('Against') }}</p>
                                @php $dayOpen = ! ($t['day']?->ended ?? false); @endphp
                                <p class="text-xs leading-6">{!! $arrow($pct($t['sales'], $t['last_week']), $dayOpen) !!} <span class="text-ink-muted">{{ __('same day last week') }}</span></p>
                                <p class="text-xs leading-6">{!! $arrow($pct($t['sales'], $t['usual']), $dayOpen) !!} <span class="text-ink-muted">{{ __('the usual :day', ['day' => $t['date']->translatedFormat('l')]) }}</span></p>
                                @if ($dayOpen && $t['state'] === 'sent')<p class="text-[11px] text-ink-muted">{{ __('The day is not over yet: a whole day is compared with the hours so far.') }}</p>@endif
                            </div>
                        </div>

                        <div class="mt-3 overflow-hidden [&_svg]:h-9 [&_svg]:w-full"><x-sparkline :series="array_map(fn ($v) => ['period' => '', 'value' => $v], $t['series'])" :width="560" :height="36" :label="__('Sales, the last 30 days')" :missing="__('a day not sent is left empty')" /></div>

                        <dl class="mt-4 grid grid-cols-2 gap-x-6 gap-y-2 border-t border-rule pt-4 text-sm sm:grid-cols-3">
                            <div><dt class="text-xs text-ink-muted">{{ __('Received today') }}</dt><dd class="font-semibold tabular-nums">{{ $t['received'] !== null ? money_text($t['received']) : '—' }}</dd></div>
                            <div><dt class="text-xs text-ink-muted">{{ __('Sold on credit today') }}</dt><dd class="font-semibold tabular-nums">{{ $t['on_credit'] !== null ? money_text($t['on_credit']) : '—' }}</dd></div>
                            <div><dt class="text-xs text-ink-muted">{{ __('Cash in the tills') }}</dt><dd class="font-semibold tabular-nums">{{ isset($now['cash_in_tills']) ? money_text($now['cash_in_tills']) : '—' }} <span class="text-xs font-normal text-ink-muted">{{ isset($now['tills_open']) ? trans_choice('{0}· no till open|{1}· 1 till open|[2,*]· :count tills open', $now['tills_open'], ['count' => $now['tills_open']]) : '' }}</span></dd></div>
                            <div><dt class="text-xs text-ink-muted">{{ __('Customers owe') }}</dt><dd class="font-semibold tabular-nums">{{ isset($now['customers_owe']) ? money_text($now['customers_owe']) : '—' }}
                                @if ((float) ($now['customers_owe_over_60'] ?? 0) > 0)<span class="block text-xs font-normal text-rose-700">{{ __(':n over 60 days', ['n' => money_text($now['customers_owe_over_60'])]) }}</span>@endif</dd></div>
                            <div><dt class="text-xs text-ink-muted">{{ __('Owed to suppliers') }}</dt><dd class="font-semibold tabular-nums">{{ isset($now['suppliers_owed']) ? money_text($now['suppliers_owed']) : '—' }}</dd></div>
                            <div><dt class="text-xs text-ink-muted">{{ __('Deposits held') }}</dt><dd class="font-semibold tabular-nums">{{ isset($now['deposits_held']) ? money_text($now['deposits_held']) : '—' }}</dd></div>
                            <div><dt class="text-xs text-ink-muted">{{ __('Orders open') }}</dt><dd class="font-semibold tabular-nums">{{ isset($now['orders_open']) ? trans_choice('{0}none|{1}1 · :amount|[2,*]:count · :amount', $now['orders_open']['count'], ['count' => $now['orders_open']['count'], 'amount' => money_text($now['orders_open']['amount'])]) : '—' }}</dd></div>
                            <div><dt class="text-xs text-ink-muted">{{ __('Deliveries') }}</dt><dd class="font-semibold tabular-nums">
                                @if (isset($now['deliveries']))
                                    {{ __(':today today · :next in 7 days', ['today' => $now['deliveries']['today'], 'next' => $now['deliveries']['next_7_days']]) }}
                                    @if ($now['deliveries']['late'] > 0)<span class="block text-xs font-semibold text-rose-700">{{ trans_choice('{1}1 late|[2,*]:count late', $now['deliveries']['late'], ['count' => $now['deliveries']['late']]) }}</span>@endif
                                @else — @endif
                            </dd></div>
                            <div><dt class="text-xs text-ink-muted">{{ __('Stock held (at cost)') }}</dt><dd class="font-semibold tabular-nums">{{ isset($stockValue[$t['shop']->id]) ? money_text($stockValue[$t['shop']->id]) : '—' }}</dd></div>
                        </dl>

                        <p class="mt-4 rounded-xl bg-surface-sunk px-3 py-2 text-sm">
                            <span class="text-ink-soft">{{ __('This month so far') }}</span>
                            @if ($t['month'] !== null)
                            <strong class="tabular-nums">{{ money_text($t['month']) }}</strong>
                            <span class="text-ink-muted">· {{ __('profit :p', ['p' => money_text($t['month_profit'])]) }} ·</span>
                            @if ($t['month_missing'])<span class="text-ink-muted">{{ $t['month_missing'] }} ·</span>@endif
                            @if ($t['last_month'] !== null)
                            {!! $arrow($pct($t['month'], $t['last_month'])) !!} <span class="text-ink-muted">{{ __('against the same days last month') }}</span>
                            @else
                            <span class="text-ink-muted">{{ __('not compared with last month: some days were not sent') }}</span>
                            @endif
                            @else
                            <span class="text-ink-muted">· {{ $t['sent'] ? __('nothing sent this month') : __('nothing sent yet') }}</span>
                            @endif
                        </p>
                    @else
                        <p class="mt-4 text-sm text-ink-muted">{{ $why === null ? trans_choice('{0}No sale yet today.|{1}1 sale today.|[2,*]:count sales today.', $t['count'], ['count' => $t['count']]) : \Illuminate\Support\Str::ucfirst($why).'.' }} {{ __('Amounts are shown to those allowed to see the money.') }}</p>
                    @endif
                </article>
            @endforeach
        </div>

        @if ($money && count($today) > 1)
            <div class="mt-4 flex flex-wrap items-center gap-x-8 gap-y-2 rounded-2xl border border-rule bg-surface px-5 py-3 text-sm">
                <span class="font-semibold text-ink">{{ __('All branches') }}@if ($covers($sent)) <span class="font-normal text-ink-muted">{{ $covers($sent) }}</span>@endif</span>
                @foreach ([[__('Sales today'), $tot['sales']], [__('Profit today'), $tot['profit']]] as [$label, $amount])
                    <span>{{ $label }} <strong class="tabular-nums">{{ $total($amount, $heardToday) }}</strong>@if ($heardToday !== $sent) <span class="text-ink-muted">{{ $covers($heardToday) }}</span>@endif</span>
                @endforeach
                {{-- Where the money stands comes apart from the days: another number of branches is said at the figure. --}}
                @foreach (['cash_in_tills' => [__('Cash in the tills'), $tot['cash']], 'customers_owe' => [__('Customers owe'), $tot['owe']]] as $key => [$label, $amount])
                    <span>{{ $label }} <strong class="tabular-nums">{{ $total($amount, $has($key)) }}</strong>@if ($has($key) !== $sent && $covers($has($key))) <span class="text-ink-muted">{{ $covers($has($key)) }}</span>@endif</span>
                @endforeach
                <span>{{ __('Month so far') }} <strong class="tabular-nums">{{ $total($tot['month'], $month) }}</strong>@if ($month !== $sent) <span class="text-ink-muted">{{ $covers($month) }}</span>@endif @if ($monthCompares){!! $arrow($pct($tot['month'], $tot['last_month'])) !!}@elseif ($month > 0)<span class="text-ink-muted">{{ __('not compared with last month: some days were not sent') }}</span>@endif</span>
            </div>
        @endif
    </section>

    @if ($warehouses)
        {{-- THE WAREHOUSE: what it holds, what it has to answer, what is on the road. --}}
        <section aria-label="{{ trans_choice('{1}The warehouse|[2,*]The warehouses', count($warehouses)) }}">
            <h2 class="mb-3 {{ $h2 }}">{!! \App\Support\Icon::svg('building-warehouse', 'h-5 w-5 text-ink-soft') !!} {{ trans_choice('{1}The warehouse|[2,*]The warehouses', count($warehouses)) }}</h2>
            <div class="grid gap-4 {{ count($warehouses) > 1 ? 'xl:grid-cols-2' : '' }}">
                @foreach ($warehouses as $w)
                    @include('body.business.partials.warehouse-card', ['w' => $w, 'open' => in_array($w['shop']->id, $mayOpen, true)])
                @endforeach
            </div>
            @if ($money)
                @include('body.business.partials.stock-total', ['value' => $stockValue, 'road' => $road, 'service' => $svc])
            @endif
        </section>
    @endif

    <div class="grid gap-6 xl:grid-cols-2">
        {{-- 2. TO LOOK INTO --}}
        <section class="{{ $card }}" aria-label="{{ __('To look into') }}">
            <div class="flex items-center justify-between gap-2">
                <h2 class="{{ $h2 }}">{!! \App\Support\Icon::svg('zoom-question', 'h-5 w-5 text-ink-soft') !!} {{ __('To look into, this week') }}</h2>
                <a href="{{ route('body.business.checks') }}" class="text-sm font-semibold text-accent hover:underline">{{ __('All (:n)', ['n' => $checkCount]) }}</a>
            </div>
            @forelse ($checks as $c)
                <div class="mt-3 flex items-start gap-3">
                    <span class="mt-0.5 rounded-full px-2 py-0.5 text-[11px] font-semibold ring-1 {{ $levels[$c['level']] }}">{{ $levelWords[$c['level']] }}</span>
                    <div class="min-w-0 text-sm">
                        <p><strong>{{ $c['what'] }}</strong> · {{ $c['shop'] }}@if ($c['date']) · <span class="text-ink-muted">{{ \Carbon\Carbon::parse($c['date'])->translatedFormat('D j M') }}</span>@endif</p>
                        <p class="text-ink-soft">{{ $c['detail'] }}</p>
                    </div>
                </div>
            @empty
                <div class="mt-3">@include('body.partials.shops-nothing', ['of' => count($today), 'when' => __('this week')])</div>
            @endforelse
        </section>

        {{-- 3. WHAT TO DO WITH THE STOCK --}}
        <section class="{{ $card }}" aria-label="{{ __('What to do with the stock') }}">
            <div class="flex items-center justify-between gap-2">
                <h2 class="{{ $h2 }}">{!! \App\Support\Icon::svg('package', 'h-5 w-5 text-ink-soft') !!} {{ __('What to do with the stock') }}</h2>
                <a href="{{ route('body.business.stock') }}" class="text-sm font-semibold text-accent hover:underline">{{ __('All (:n)', ['n' => $adviceCount]) }}</a>
            </div>
            @php $kinds = ['move' => [__('Move'), 'bg-sky-50 text-sky-800 ring-sky-200'], 'order' => [__('Order'), 'bg-violet-50 text-violet-800 ring-violet-200'], 'asleep' => [__('Asleep'), 'bg-slate-100 text-slate-700 ring-slate-200'], 'price' => [__('Price'), 'bg-amber-50 text-amber-800 ring-amber-200']]; @endphp
            @forelse ($advice as $a)
                <div class="mt-3 flex items-start gap-3">
                    <span class="mt-0.5 rounded-full px-2 py-0.5 text-[11px] font-semibold ring-1 {{ $kinds[$a['kind']][1] }}">{{ $kinds[$a['kind']][0] }}</span>
                    <p class="min-w-0 text-sm text-ink">{{ $a['text'] }} @include('body.business.partials.order-link', ['a' => $a, 'service' => $svc])</p>
                </div>
            @empty
                <p class="mt-3 text-sm text-ink-muted">{{ __('Nothing to suggest: either the stock lists have not come in yet, or every branch holds what it sells.') }}</p>
            @endforelse
        </section>
    </div>

    {{-- 4. GOODS BETWEEN BRANCHES --}}
    <section class="{{ $card }}" aria-label="{{ __('Goods between branches') }}">
        <div class="flex items-center justify-between gap-2">
            <h2 class="{{ $h2 }}">{!! \App\Support\Icon::svg('truck', 'h-5 w-5 text-ink-soft') !!} {{ __('Goods between branches') }}</h2>
            <a href="{{ route('body.business.moves') }}" class="text-sm font-semibold text-accent hover:underline">{{ __('All goods between branches') }}</a>
        </div>
        @include('body.business.partials.moves-table', ['moves' => $moves->take(6), 'service' => $svc])
    </section>
</div>
@endif
@endsection

@push('scripts')
<script>
    // A sale rung up at a till reaches this page within minutes: the page fetches itself again
    // every minute while it is on screen (not while printing, presenting or typing).
    setInterval(() => {
        const busy = document.documentElement.classList.contains('etp-present') || document.activeElement?.matches('input, textarea, select');
        if (document.visibilityState === 'visible' && ! busy) { location.reload(); }
    }, 60000);
</script>
@endpush
