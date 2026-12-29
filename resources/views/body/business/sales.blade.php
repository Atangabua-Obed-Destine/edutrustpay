@extends('layouts.console')

@section('title', __('Sales and profit'))
@section('subtitle', __(':from to :to', ['from' => $data['start']->translatedFormat('j M Y'), 'to' => $data['end']->translatedFormat('j M Y')]).' · '.__('Amounts in FCFA'))

{{--
    The owner's dashboard: the branches' sales and profit in a few large
    charts. Each <section data-slide> is one slide in presentation mode
    (desk.js, initPresent): the button, or P, shows them full screen one at a
    time. Sellers by name: the owner chose to see sales by name.
--}}

@section('header-actions')
    <button type="button" data-etp-present class="inline-flex items-center gap-1.5 rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white hover:brightness-110">
        {!! \App\Support\Icon::svg('presentation', 'h-4 w-4') !!} {{ __('Present') }}
    </button>
    <x-print-button />
    <div class="inline-flex overflow-hidden rounded border border-rule-strong text-sm no-print">
        @foreach ([7 => __('7 days'), 30 => __('30 days'), 90 => __('90 days'), 180 => __('6 months'), 365 => __('A year')] as $d => $label)
            <a href="{{ route('body.business.sales', ['days' => $d]) }}" class="px-2.5 py-1.5 {{ $span === $d ? 'bg-accent font-semibold text-white' : 'bg-surface text-ink-soft hover:bg-surface-sunk' }}">{{ $label }}</a>
        @endforeach
    </div>
@endsection

@php
    $svc = app(\App\Services\BusinessService::class);
    $byShop = $data['byShop'];
    $card = 'rounded-2xl border border-rule bg-surface p-5 shadow-[0_1px_2px_rgba(16,24,40,.05)]';
    $h2 = 'flex items-center gap-2 text-[17px] font-bold text-ink';
    $note = 'mt-2 text-xs text-ink-muted';
    $names = array_map(fn ($b) => $b['name'], $byShop);
    $all = ['sales' => 0, 'profit' => 0, 'count' => 0, 'received' => 0, 'on_credit' => 0, 'discounts' => 0, 'returns' => 0, 'expenses' => 0];
    foreach ($byShop as $b) { foreach ($all as $k => $_) { $all[$k] += $b['totals'][$k]; } }
    $margin = fn ($p, $s) => $s > 0 ? share_number($p / $s) : null;
    // A total of the branches that sent some of these days, and it says so when one did not.
    $sent = count(array_filter($byShop, fn ($b) => $b['sent']));
    $covers = \App\Services\BusinessService::covers($sent, count($byShop));
    $nothing = fn (array $b) => $b['never'] ? __('nothing sent yet') : __('nothing sent in these days');
    $noneAtAll = array_filter($byShop, fn ($b) => ! $b['never']) ? __('nothing sent in these days') : __('nothing sent yet');
    $kpi = fn ($v) => $sent === 0 ? null : money_text($v);
    $sub = fn (string $words) => $sent === 0 ? $noneAtAll : $words.($covers ? ' · '.$covers : '');

    // A branch that became a warehouse is in none of this; what it sold before is not kept from the reader.
    $formerWords = implode(' ', array_map(fn ($f) => __(':name has been a warehouse since :date, and is left out here with what it sold before.', ['name' => $f['name'], 'date' => $f['since']->translatedFormat('j F Y')]), $data['former']));

    // Days in the span that a branch which does send has not sent: its line stops there.
    $gaps = array_filter(array_map(fn ($b) => $b['missing'], $byShop)) !== [];
    // What a chart leaves out, branch by branch: "Douala, first day sent: 25 November."
    $said = fn (array $missing) => implode(' ', array_map(fn ($id, $words) => $byShop[$id]['name'].', '.$words.'.', array_keys(array_filter($missing)), array_filter($missing)));

    // Day by day, or week by week over a long span, so the chart stays readable.
    $dates = $data['dates'];
    $weekly = count($dates) > 92;
    $labels = [];
    $daily = [];
    if ($weekly) {
        $groups = [];
        foreach ($dates as $i => $d) { $groups[\Carbon\Carbon::parse($d)->startOfWeek()->toDateString()][] = $i; }
        foreach ($groups as $wk => $idx) {
            $labels[] = \Carbon\Carbon::parse($wk)->translatedFormat('j M');
            foreach ($byShop as $id => $b) { $known = array_filter(array_map(fn ($i) => $b['daily'][$i], $idx), fn ($v) => $v !== null); $daily[$id][] = $known ? array_sum($known) : null; }
        }
    } else {
        $labels = array_map(fn ($d) => \Carbon\Carbon::parse($d)->translatedFormat(count($dates) > 31 ? 'j M' : 'D j'), $dates);
        foreach ($byShop as $id => $b) { $daily[$id] = $b['daily']; }
    }
    $monthLabels = array_map(fn ($m) => \Carbon\Carbon::createFromFormat('Y-m-d', $m.'-01')->translatedFormat('M y'), $data['months']);
    $methodNames = array_map(fn ($m) => __($m), \App\Services\BusinessService::METHODS);
    $topCats = array_slice($data['categories'], 0, 10);
    $topSellers = array_slice($data['sellers'], 0, 12);
    $sellerTotal = array_sum(array_column($data['sellers'], 'amount'));

    // A chart has eight colours: with more branches, the smallest are drawn as one, and the page says which.
    $series = fn (callable $of) => array_map(fn ($g) => ['name' => $g['name'], 'values' => \App\Services\BusinessService::together(array_map($of, $g['ids']))], $data['drawn']);
    $others = collect($data['drawn'])->firstWhere('others', true)['ids'] ?? [];
    $othersAre = $others ? __('“Other branches” in the chart: :names together.', ['names' => collect($others)->map(fn ($id) => $byShop[$id]['name'])->join(', ', ' '.__('and').' ')]) : '';
@endphp

@section('content')
@if (! $byShop)
    <div class="rounded-2xl border border-dashed border-rule-strong bg-surface p-8 text-center text-sm text-ink-muted">{{ __('No branch is connected yet.') }}</div>
@else
<div data-slides class="space-y-8">

    {{-- 1. AT A GLANCE --}}
    <section data-slide data-slide-title="{{ __('At a glance') }}" aria-label="{{ __('At a glance') }}">
        <h2 class="{{ $h2 }} mb-3">{!! \App\Support\Icon::svg('layout-dashboard', 'h-5 w-5 text-ink-soft') !!} {{ __('At a glance') }} <span class="text-sm font-normal text-ink-muted">· {{ trans_choice('{1}the last day|[2,*]the last :count days', $span, ['count' => $span]) }}</span></h2>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <x-kpi :label="__('Sales')" :value="$kpi($all['sales'])" icon="cash" tone="blue" :sub="$sub(trans_choice('{0}no sale|{1}1 sale|[2,*]:count sales', $all['count'], ['count' => count_text($all['count'])]))" />
            <x-kpi :label="__('Profit')" :value="$kpi($all['profit'])" icon="trending-up" tone="green" :sub="$sub($margin($all['profit'], $all['sales']) === null ? '—' : __(':n% of sales', ['n' => $margin($all['profit'], $all['sales'])]))" />
            <x-kpi :label="__('Money received')" :value="$kpi($all['received'])" icon="coins" tone="teal" :sub="$sub(__(':n sold on credit', ['n' => money_text($all['on_credit'])]))" />
            <x-kpi :label="__('Discounts and returns')" :value="$kpi($all['discounts'] + $all['returns'])" icon="receipt" tone="amber" :sub="$sub(__('discounts :d · returns :r', ['d' => money_text($all['discounts']), 'r' => money_text($all['returns'])]))" />
        </div>
        <div class="mt-4 overflow-x-auto rounded-2xl border border-rule bg-surface">
            <table class="min-w-full text-sm">
                <thead><tr class="border-b border-rule text-left text-xs uppercase tracking-wide text-ink-muted">
                    <th class="px-4 py-2 font-semibold">{{ __('Branch') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Sales') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Profit') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Margin') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Number of sales') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Average sale') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Received') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('On credit') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Expenses') }}</th>
                </tr></thead>
                <tbody>
                    @foreach ($byShop as $b)
                        @php $t = $b['totals']; @endphp
                        <tr class="border-b border-rule/60">
                            <td class="px-4 py-2 font-semibold text-ink">{{ $b['name'] }}@if ($b['missing'])<span class="block min-w-44 text-xs font-normal text-ink-muted">{{ $b['missing'] }}</span>@endif</td>
                            @if (! $b['sent'])
                            <td class="px-4 py-2 text-right text-ink-muted">{{ $nothing($b) }}</td>
                            @for ($n = 0; $n < 7; $n++)<td class="px-4 py-2 text-right text-ink-muted">—</td>@endfor
                            @else
                            <td class="px-4 py-2 text-right tabular-nums">{{ money_text($t['sales']) }}</td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ money_text($t['profit']) }}</td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ $margin($t['profit'], $t['sales']) === null ? '—' : $margin($t['profit'], $t['sales']).'%' }}</td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ count_text($t['count']) }}</td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ $t['count'] ? money_text($t['sales'] / $t['count']) : '—' }}</td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ money_text($t['received']) }}</td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ money_text($t['on_credit']) }}</td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ money_text($t['expenses']) }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($formerWords)<p class="{{ $note }}">{{ $formerWords }}</p>@endif
    </section>

    {{-- 2. DAY BY DAY --}}
    <section data-slide data-slide-title="{{ $weekly ? __('Sales week by week') : __('Sales day by day') }}" class="{{ $card }}">
        <h2 class="{{ $h2 }}">{!! \App\Support\Icon::svg('chart-bar', 'h-5 w-5 text-ink-soft') !!} {{ $weekly ? __('Sales week by week, branch by branch') : __('Sales day by day, branch by branch') }}</h2>
        <div class="mt-4">
            <x-chart type="line" :width="1100" :height="300" :categories="$labels" :series="$series(fn ($id) => $daily[$id])" :label="__('Sales by day')" />
        </div>
        <p class="{{ $note }}">{{ __('Each branch\'s own line. A day with no sale shows at zero once the branch has sent that day.') }}@if ($gaps) {{ __('A day a branch did not send is left empty.') }} {{ $said(array_map(fn ($b) => $b['missing'], $byShop)) }}@endif
            @if ($others)<span class="block">{{ $othersAre }} {{ __('The seven that sold most in the last six months each have their own colour.') }}@if (array_filter(array_map(fn ($id) => $byShop[$id]['missing'], $others))) {{ __('On a day one of the others did not send, their line adds up the rest.') }}@endif</span>@endif</p>
    </section>

    {{-- 3. SIX MONTHS --}}
    <section data-slide data-slide-title="{{ __('Six months') }}" class="{{ $card }}">
        <h2 class="{{ $h2 }}">{!! \App\Support\Icon::svg('calendar-event', 'h-5 w-5 text-ink-soft') !!} {{ __('Six months: sales and profit') }}</h2>
        <div class="mt-4 grid gap-6 xl:grid-cols-2">
            <div>
                <p class="mb-1 text-sm font-semibold text-ink-soft">{{ __('Sales by month') }}</p>
                <x-chart type="column" :categories="$monthLabels" :series="$series(fn ($id) => array_values($data['monthly'][$id]['sales']))" :label="__('Sales by month')" />
            </div>
            <div>
                <p class="mb-1 text-sm font-semibold text-ink-soft">{{ __('Profit by month') }}</p>
                <x-chart type="column" :categories="$monthLabels" :series="$series(fn ($id) => array_values($data['monthly'][$id]['profit']))" :label="__('Profit by month')" />
            </div>
        </div>
        <p class="{{ $note }}">{{ __('This month runs to today.') }} {{ $said(array_map(fn ($m) => $m['missing'], $data['monthly'])) }}@if ($others)<span class="block">{{ $othersAre }}</span>@endif</p>
    </section>

    {{-- 4. WHAT SELLS --}}
    <section data-slide data-slide-title="{{ __('What sells') }}" class="{{ $card }}">
        <h2 class="{{ $h2 }}">{!! \App\Support\Icon::svg('package', 'h-5 w-5 text-ink-soft') !!} {{ __('What sells: categories') }}</h2>
        @if (! $topCats)
            <p class="mt-3 text-sm text-ink-muted">{{ $sent === 0 ? \Illuminate\Support\Str::ucfirst($noneAtAll).'.' : __('No sale in this period.') }}</p>
        @else
            <div class="mt-4 grid gap-6 xl:grid-cols-5">
                <div class="xl:col-span-2">
                    <x-chart type="bar" :categories="array_column($topCats, 'name')" :series="$series(fn ($id) => array_map(fn ($c) => $c['by'][$id] ?? ($byShop[$id]['sent'] ? 0 : null), $topCats))" :label="__('Sales by category')" />
                    @if ($others)<p class="{{ $note }}">{{ $othersAre }}</p>@endif
                </div>
                <div class="overflow-x-auto xl:col-span-3">
                    <table class="min-w-full text-sm">
                        <thead><tr class="border-b border-rule text-left text-xs uppercase tracking-wide text-ink-muted">
                            <th class="py-2 pr-4 font-semibold">{{ __('Category') }}</th>
                            <th class="py-2 pr-4 text-right font-semibold">{{ __('Sales') }}</th>
                            <th class="py-2 pr-4 text-right font-semibold">{{ __('Profit') }}</th>
                            <th class="py-2 pr-4 text-right font-semibold">{{ __('Margin') }}</th>
                            <th class="py-2 pr-4 text-right font-semibold">{{ __('Units') }}</th>
                        </tr></thead>
                        <tbody>
                            @foreach ($data['categories'] as $c)
                                @php $p = $c['amount'] - $c['cost']; @endphp
                                <tr class="border-b border-rule/60">
                                    <td class="py-2 pr-4 font-medium text-ink">{{ $c['name'] }}</td>
                                    <td class="py-2 pr-4 text-right tabular-nums">{{ money_text($c['amount']) }}</td>
                                    <td class="py-2 pr-4 text-right tabular-nums">{{ money_text($p) }}</td>
                                    <td class="py-2 pr-4 text-right tabular-nums">{{ $margin($p, $c['amount']) === null ? '—' : $margin($p, $c['amount']).'%' }}</td>
                                    <td class="py-2 pr-4 text-right tabular-nums">{{ \App\Services\BusinessService::q($c['units']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </section>

    {{-- 5. WHO SELLS --}}
    <section data-slide data-slide-title="{{ __('Who sells') }}" class="{{ $card }}">
        <h2 class="{{ $h2 }}">{!! \App\Support\Icon::svg('users', 'h-5 w-5 text-ink-soft') !!} {{ __('Who sells') }}</h2>
        @if (! $topSellers)
            <p class="mt-3 text-sm text-ink-muted">{{ $sent === 0 ? \Illuminate\Support\Str::ucfirst($noneAtAll).'.' : __('No sales by staff in this period.') }}</p>
        @else
            <div class="mt-4 grid gap-6 xl:grid-cols-5">
                <div class="xl:col-span-2">
                    <x-chart type="bar" :categories="array_map(fn ($s) => ($s['name'] ?: $s['staff_number']).' · '.$s['shop'], array_slice($topSellers, 0, 8))" :series="[['name' => __('Sales'), 'values' => array_column(array_slice($topSellers, 0, 8), 'amount')]]" :label="__('Sales by seller')" />
                </div>
                <div class="overflow-x-auto xl:col-span-3">
                    <table class="min-w-full text-sm">
                        <thead><tr class="border-b border-rule text-left text-xs uppercase tracking-wide text-ink-muted">
                            <th class="py-2 pr-4 font-semibold">{{ __('Seller') }}</th>
                            <th class="py-2 pr-4 font-semibold">{{ __('Branch') }}</th>
                            <th class="py-2 pr-4 text-right font-semibold">{{ __('Sales') }}</th>
                            <th class="py-2 pr-4 text-right font-semibold">{{ __('Number') }}</th>
                            <th class="py-2 pr-4 text-right font-semibold">{{ __('Share') }}</th>
                        </tr></thead>
                        <tbody>
                            @foreach ($data['sellers'] as $s)
                                <tr class="border-b border-rule/60">
                                    <td class="py-2 pr-4 font-medium text-ink">{{ $s['name'] ?: $s['staff_number'] }}@if ($s['name'])<span class="block text-xs font-normal text-ink-muted">{{ $s['staff_number'] }}</span>@endif</td>
                                    <td class="py-2 pr-4">{{ $s['shop'] }}</td>
                                    <td class="py-2 pr-4 text-right tabular-nums">{{ money_text($s['amount']) }}</td>
                                    <td class="py-2 pr-4 text-right tabular-nums">{{ count_text($s['count']) }}</td>
                                    <td class="py-2 pr-4 text-right tabular-nums">{{ $sellerTotal > 0 ? share_number($s['amount'] / $sellerTotal).'%' : '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </section>

    {{-- 6. HOW CUSTOMERS PAID --}}
    <section data-slide data-slide-title="{{ __('How customers paid') }}" class="{{ $card }}">
        <h2 class="{{ $h2 }}">{!! \App\Support\Icon::svg('coins', 'h-5 w-5 text-ink-soft') !!} {{ __('How customers paid') }}</h2>
        {{-- A column for each branch: with more than four, the table has the whole width, under the chart. --}}
        @php $wide = count($byShop) > 4; @endphp
        <div class="mt-4 grid gap-6 {{ $wide ? '' : 'xl:grid-cols-5' }}">
            <div class="min-w-0 {{ $wide ? '' : 'xl:col-span-3' }}">
                <x-chart type="column" :width="$wide ? 1100 : 720" :height="$wide ? 300 : 260" :categories="array_values($methodNames)" :series="$series(fn ($id) => array_map(fn ($m) => $data['methods'][$m][$id] ?? ($byShop[$id]['sent'] ? 0 : null), array_keys($methodNames)))" :label="__('Money received by method')" />
                @if ($others)<p class="{{ $note }}">{{ $othersAre }}</p>@endif
            </div>
            <div class="min-w-0 {{ $wide ? '' : 'xl:col-span-2' }}">
                <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead><tr class="border-b border-rule text-left text-xs uppercase tracking-wide text-ink-muted">
                        <th class="py-2 pr-4 font-semibold">{{ __('Method') }}</th>
                        @foreach ($byShop as $b)<th class="py-2 pr-4 text-right font-semibold">{{ $b['name'] }}@if (! $b['sent'])<span class="block font-normal normal-case">{{ $nothing($b) }}</span>@endif</th>@endforeach
                    </tr></thead>
                    <tbody>
                        @foreach ($methodNames as $m => $label)
                            <tr class="border-b border-rule/60">
                                <td class="py-2 pr-4 font-medium text-ink">{{ $label }}</td>
                                @foreach ($byShop as $id => $b)<td class="py-2 pr-4 text-right tabular-nums">{{ $b['sent'] ? money_text($data['methods'][$m][$id] ?? 0) : '—' }}</td>@endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                </div>
                <p class="{{ $note }}">{{ __('Everything customers handed over, old debts and order deposits included.') }}</p>
            </div>
        </div>
    </section>
</div>
@endif
@endsection
