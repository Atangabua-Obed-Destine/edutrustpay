@extends('layouts.console')

@section('title', __('To look into'))
@section('subtitle', __('What the branches\' figures say needs a look, over the last 30 days'))

{{--
    Worked out by the console from what the branches send: tills short, sales
    below cost, many cancelled sales, big discounts, stock losses, sales well
    below the usual for that weekday, a branch silent in opening hours (8:00
    to 19:00 for now), late deliveries, old debts, goods not received or
    arrived short, an order of the owner refused or unanswered, a supplier of
    the warehouse not paid in time, and goods received after the warehouse had
    put them back in its stock.
--}}

@section('content')
@php
    $levels = ['high' => 'bg-rose-50 text-rose-800 ring-rose-200', 'medium' => 'bg-amber-50 text-amber-800 ring-amber-200', 'low' => 'bg-slate-100 text-slate-700 ring-slate-200'];
    $levelWords = ['high' => __('Act now'), 'medium' => __('Look into'), 'low' => __('Keep an eye')];
    $count = collect($checks)->countBy('level');
@endphp
<div class="space-y-6">
    @if ($only)
        <p class="text-sm text-ink-soft">{{ __('Only what concerns :branch.', ['branch' => $only]) }} <a href="{{ route('body.business.checks') }}" class="no-print font-semibold text-accent hover:underline">{{ __('Show all branches') }}</a></p>
    @endif
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <x-kpi :label="__('Act now')" :value="(string) ($count['high'] ?? 0)" icon="alert-triangle" :tone="($count['high'] ?? 0) ? 'red' : ($unseen ? 'slate' : 'green')" :sub="__('tills short, below cost, goods missing, a branch silent')" />
        <x-kpi :label="__('Look into')" :value="(string) ($count['medium'] ?? 0)" icon="zoom-question" tone="amber" :sub="__('cancelled sales, discounts, losses, late, old debts')" />
        <x-kpi :label="__('Keep an eye')" :value="(string) ($count['low'] ?? 0)" icon="activity" tone="slate" :sub="__('quiet days, requests unanswered')" />
    </div>

    <section class="rounded-2xl border border-rule bg-surface p-5">
        @if (! $checks)
            @include('body.partials.shops-nothing', ['of' => $only ? 1 : $shops->count(), 'when' => __('over the last 30 days')])
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead>
                        <tr class="border-b border-rule text-left text-xs uppercase tracking-wide text-ink-muted">
                            <th class="py-2 pr-4 font-semibold">{{ __('How serious') }}</th>
                            <th class="py-2 pr-4 font-semibold">{{ __('What') }}</th>
                            <th class="py-2 pr-4 font-semibold">{{ __('Branch') }}</th>
                            <th class="py-2 pr-4 font-semibold">{{ __('Day') }}</th>
                            <th class="py-2 pr-4 font-semibold">{{ __('Details') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($checks as $c)
                            <tr class="border-b border-rule/60 align-top">
                                <td class="py-2 pr-4"><span class="rounded-full px-2 py-0.5 text-xs font-semibold ring-1 {{ $levels[$c['level']] }}">{{ $levelWords[$c['level']] }}</span></td>
                                <td class="py-2 pr-4 font-semibold text-ink">{{ $c['what'] }}</td>
                                <td class="py-2 pr-4">{{ $c['shop'] }}</td>
                                <td class="whitespace-nowrap py-2 pr-4 text-ink-soft">{{ $c['date'] ? \Carbon\Carbon::parse($c['date'])->translatedFormat('D j M') : __('now') }}</td>
                                <td class="py-2 pr-4 text-ink-soft">{{ $c['detail'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <p class="mt-3 text-xs text-ink-muted">{{ __('A branch counts as silent when nothing has been heard for two hours between 10:00 and 19:00, Monday to Saturday, in its own time.') }}</p>
    </section>
</div>
@endsection
