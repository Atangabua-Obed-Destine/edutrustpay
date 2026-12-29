@extends('layouts.console')

{{-- The paper that goes with the van: in the codes of the one who receives it, and without a word of what the goods cost. --}}
@section('title', __('Delivery note :code', ['code' => $code]))
@section('subtitle', $here->name().' → '.$here->owner->shortName($m->to))
@section('header-actions')<x-print-button /> <a href="{{ $here->url('moves.show', move: $m) }}" class="no-print text-sm text-ink-muted hover:underline">{{ __('Back to the delivery') }}</a>@endsection

@section('content')
<div class="rounded-2xl border border-rule bg-surface p-6 print:border-0 print:p-0">
    @if ($m->state === 'cancelled')<p class="mb-4 border-2 border-rose-600 p-3 text-center text-lg font-bold text-rose-700">{{ __('Taken back: do not receive goods with this paper') }}</p>@endif
    <div class="flex flex-wrap items-start justify-between gap-6 text-sm">
        <div><p class="text-ink-muted">{{ __('From') }}</p><p class="text-base font-bold text-ink">{{ $m->from->name }}</p><p>{{ implode(' · ', array_filter([$m->from->city, $m->from->phone])) }}</p></div>
        <div><p class="text-ink-muted">{{ __('To') }}</p><p class="text-base font-bold text-ink">{{ $m->to->name }}</p><p>{{ implode(' · ', array_filter([$m->to_place['name'] ?? null, $m->to->city, $m->to->phone])) }}</p></div>
        <div class="text-right"><p class="text-ink-muted">{{ __('Number') }}</p><p class="font-mono text-2xl font-bold tracking-wider text-ink">{{ $code }}</p><p>{{ $sender ? local_time(\Carbon\Carbon::instance($sender), 'j F Y, H:i') : '' }}</p></div>
    </div>
    @if ($m->isOwnersOrder())<p class="mt-4 text-sm">{{ __('Ordered by the owner.') }}</p>@endif
    @if ($m->note)<p class="mt-4 text-sm">{{ __('Note') }}: {{ $m->note }}</p>@endif
    <table class="mt-6 w-full border-collapse text-sm">
        <thead><tr>@foreach (['#', __('Code'), __('Product'), __('Unit'), __('Sent'), __('Arrived')] as $h)<th class="border border-ink/40 px-2 py-2 text-left font-semibold">{{ $h }}</th>@endforeach</tr></thead>
        <tbody>
        @foreach ($lines as $i => $l)
            <tr><td class="border border-ink/40 px-2 py-2">{{ $i + 1 }}</td><td class="border border-ink/40 px-2 py-2">{{ empty($l['to_match']) ? $l['sku'] : '' }}</td><td class="border border-ink/40 px-2 py-2">{{ $l['name'] }}@if (! empty($l['to_match'])) <em>({{ __('new for you') }}: {{ $l['sku'] }})</em>@endif</td><td class="border border-ink/40 px-2 py-2">{{ $l['unit'] ?? '' }}</td><td class="border border-ink/40 px-2 py-2 text-right font-semibold tabular-nums">{{ \App\Services\Warehouse\Num::q($l['qty']) }}</td><td class="w-24 border border-ink/40 px-2 py-2"></td></tr>
        @endforeach
        </tbody>
    </table>
    <p class="mt-3 text-sm">{{ trans_choice('{1}1 product in this delivery|[2,*]:count products in this delivery', count($lines)) }}. {{ __('Without Internet, the branch can receive these goods with the number above, and write what arrived in the last column.') }}</p>
    <div class="mt-12 grid grid-cols-3 gap-8 text-sm" style="break-inside: avoid">
        @foreach ([__('Prepared by'), __('Driver'), __('Received by')] as $who)<div class="border-t border-ink/60 pt-1">{{ $who }}<span class="block text-xs text-ink-muted">{{ __('Name, day and signature') }}</span></div>@endforeach
    </div>
</div>
@endsection
