@extends('layouts.console')

@php
    $card = 'rounded-2xl border border-rule bg-surface p-5';
    $box = 'mt-0.5 block w-full rounded border border-rule-strong bg-surface px-3 py-2 text-sm text-ink';
    $q = fn ($v) => \App\Services\Warehouse\Num::q($v);
    $branch = $here->owner->shortName($other);
    [$mine, $theirs] = $fromHere ? ['from', 'to'] : ['to', 'from'];
    $costs = $here->costs() && $m->wasSentBefore();
    $received = $m->state === 'received';
    $steps = ['asked' => __('Asked for'), 'sent' => __('Sent'), 'received' => __('Received'), 'refused' => __('Refused'), 'cancelled' => __('Cancelled')];
    $names = [$m->from->uuid => $here->owner->shortName($m->from), $m->to->uuid => $here->owner->shortName($m->to)];
@endphp
@section('title', $fromHere ? ($m->state === 'asked' ? __(':branch asks for goods', ['branch' => $branch]) : __('Delivery to :branch', ['branch' => $branch])) : __('Sent back by :branch', ['branch' => $branch]))
@section('subtitle', implode(' · ', array_filter([__('Number :code', ['code' => $code]), $fromHere && $m->to_place ? __('for :place', ['place' => $m->to_place['name']]) : null, $m->isOwnersOrder() ? __('ordered by the owner') : null])))
@section('header-actions')
    @if ($fromHere && in_array($m->state, ['sent', 'received'], true))<a href="{{ $here->url('moves.note', move: $m) }}" class="inline-flex items-center gap-1.5 rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white hover:brightness-110">{!! \App\Support\Icon::svg('receipt', 'h-4 w-4') !!} {{ __('Delivery note') }}</a>@endif
    <x-print-button />
@endsection

@section('content')
<x-breadcrumb :items="[__('Deliveries') => $here->url('moves'), $code => null]" />
<div class="space-y-6">
    @if ($errors->hasAny(['move', 'why', 'where', 'place', 'note', 'id', 'count']))<div class="rounded border border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-900" role="alert">@foreach (['move', 'why', 'where', 'place', 'note', 'id', 'count'] as $f)@error($f)<p>{{ $message }}</p>@enderror @endforeach</div>@endif
    @if ($m->look_into)<div class="rounded-lg border-l-4 border-rose-500 bg-rose-50 px-4 py-3 text-sm text-rose-900"><p class="font-semibold">{{ __('To look into') }}</p><p>{{ __('This delivery was taken back here, and :branch received it all the same. Its goods had to leave the stock again, but not all of them were still here. Count these products.', ['branch' => $branch]) }}</p></div>@endif

    <section class="{{ $card }}">
        <div class="flex flex-wrap items-center gap-3"><h2 class="text-[17px] font-bold text-ink">{{ __('The goods') }}</h2> @include('body.warehouse.partials.move-state', ['m' => $m])</div>
        @if ($m->note)<p class="mt-2 text-sm italic text-ink-soft">“{{ $m->note }}”</p>@endif
        <div class="mt-3 overflow-x-auto"><table class="min-w-full text-sm">
            <thead><tr class="border-b border-rule text-left text-xs uppercase tracking-wide text-ink-muted"><th class="py-2 pr-4 font-semibold">{{ __('Product') }}</th><th class="py-2 pr-4 font-semibold">{{ __('At :branch', ['branch' => $branch]) }}</th><th class="py-2 pr-4 text-right font-semibold">{{ $m->state === 'asked' || ! $m->wasSentBefore() ? __('Asked for') : __('Sent') }}</th>@if ($received)<th class="py-2 pr-4 text-right font-semibold">{{ __('Arrived') }}</th>@endif @if ($costs)<th class="py-2 pr-4 text-right font-semibold">{{ __('Value (FCFA)') }}</th>@endif</tr></thead>
            <tbody>
            @foreach ($lines as $i => $l)
                @php $p = $products[$i] ?? null; $gone = \App\Services\Warehouse\Lines::missing($l); @endphp
                <tr class="border-b border-rule/60 align-top">
                    <td class="min-w-32 py-2 pr-4">@if ($p)<a href="{{ $here->url('products.show', product: $p) }}" class="font-medium text-ink hover:underline">{{ $p->name }}</a><span class="block text-xs text-ink-muted">{{ $p->sku }}</span>@else<span class="font-medium text-ink">{{ $l[$mine.'_name'] ?? $l['name'] }}</span><span class="block text-xs text-amber-800">{{ __('not matched with the list yet') }}</span>@endif</td>
                    <td class="min-w-32 py-2 pr-4 text-ink-soft">@if (($l['open'] ?? null) === $theirs){{ __('new there') }}@if (! empty($l['matched_sku'])) · {{ __('booked on :code', ['code' => $l['matched_sku']]) }}@endif @else{{ $l[$theirs.'_name'] ?? $l['name'] }}<span class="block text-xs text-ink-muted">{{ $l[$theirs.'_sku'] ?? $l['sku'] }}</span>@endif</td>
                    <td class="whitespace-nowrap py-2 pr-4 text-right tabular-nums">{{ \App\Services\Warehouse\Forms::withUnit($q($l['qty']), $l['unit'] ?? null) }}</td>
                    @if ($received)<td class="whitespace-nowrap py-2 pr-4 text-right tabular-nums {{ $gone > 0 ? 'font-semibold text-rose-700' : '' }}">{{ $q($l['received_qty'] ?? $l['qty']) }}@if (! empty($l['came_back']))<span class="block text-xs font-normal text-ink-muted">{{ __(':n came back', ['n' => $q($l['came_back'])]) }}</span>@endif @if (! empty($l['broken']))<span class="block text-xs font-normal text-rose-700">{{ __(':n broken', ['n' => $q($l['broken'])]) }}</span>@endif @if ($gone > 0)<span class="block text-xs">{{ __(':n missing', ['n' => $q($gone)]) }}</span>@endif</td>@endif
                    @if ($costs)<td class="whitespace-nowrap py-2 pr-4 text-right tabular-nums">{{ isset($l['cost']) ? money_text((float) $l['cost'] * (float) $l['qty']) : '—' }}</td>@endif
                </tr>
            @endforeach
            </tbody>
        </table></div>
        @foreach ($m->sentLess() as $l)<p class="mt-2 text-sm font-semibold text-amber-800">{{ $l['sent'] > 0 ? __(':name: :sent sent of :ordered ordered', ['name' => $l['name'], 'sent' => $q($l['sent']), 'ordered' => $q($l['ordered'])]) : __(':name: none sent of :ordered ordered', ['name' => $l['name'], 'ordered' => $q($l['ordered'])]) }}</p>@endforeach
    </section>

    @if ($form === 'answer')
        <form method="POST" action="{{ $here->url('moves.answer', move: $m) }}" class="{{ $card }} no-print">
            @csrf <input type="hidden" name="id" value="{{ $m->uuid }}">
            <h2 class="text-[17px] font-bold text-ink">{{ __('Send them') }}</h2>
            <p class="mb-3 mt-1 text-sm text-ink-muted">{{ __('Send fewer when there are not enough, and 0 to leave a product out.') }}</p>
            <x-goods :goods="$goods" :fixed="true" :match="$match" :max="200" :draft="'answer:'.$m->uuid"
                     :lines="array_map(fn ($g) => ['id' => $g['id']], $goods)" :columns="[['key' => 'qty', 'label' => __('Sent'), 'kind' => 'qty', 'required' => true]]" />
            <div class="mt-4 grid gap-4 sm:grid-cols-2">
                @if ($locations)<label class="block text-sm text-ink-soft">{{ __('To which location') }}<select name="place" class="{{ $box }}"><option value="">{{ __(':branch decides when it arrives', ['branch' => $branch]) }}</option>@foreach ($locations as $l)<option value="{{ $l['id'] }}" @selected((string) old('place') === (string) $l['id'])>{{ $l['name'] }}</option>@endforeach</select></label>@endif
                <label class="block text-sm text-ink-soft">{{ __('Note for the branch') }}<input name="note" value="{{ old('note') }}" maxlength="500" class="{{ $box }}"></label>
            </div>
            <button class="mt-4 rounded bg-accent px-4 py-2 text-sm font-semibold text-white">{{ __('The goods are leaving') }}</button>
        </form>
        <details class="{{ $card }} no-print"><summary class="cursor-pointer font-semibold text-rose-700">{{ __('Send nothing, and say why') }}</summary>
            <form method="POST" action="{{ $here->url('moves.refuse', move: $m) }}" class="mt-3 flex flex-wrap gap-2">@csrf <input name="why" required maxlength="500" placeholder="{{ __('Why? The branch reads it.') }}" aria-label="{{ __('Why?') }}" class="min-w-0 flex-1 rounded border border-rule-strong bg-surface px-3 py-2 text-sm"><button class="rounded border border-rose-300 px-4 py-2 text-sm font-semibold text-rose-700">{{ __('Refuse') }}</button></form>
        </details>
    @elseif ($form === 'receive')
        <form method="POST" action="{{ $here->url('moves.receive', move: $m) }}" class="{{ $card }} no-print">
            @csrf <input type="hidden" name="id" value="{{ $m->uuid }}">
            <h2 class="text-[17px] font-bold text-ink">{{ __('Count them and receive them') }}</h2>
            <p class="mb-3 mt-1 text-sm text-ink-muted">{{ __('Write what is really here, 0 for what did not arrive, and how many of them are broken. Broken ones are written off.') }}</p>
            <x-goods :goods="$goods" :fixed="true" :match="$match" :max="200" :draft="'receive:'.$m->uuid" :lines="array_map(fn ($g) => ['id' => $g['id']], $goods)"
                     :columns="array_merge([['key' => 'arrived', 'label' => __('Arrived'), 'kind' => 'qty', 'required' => true], ['key' => 'broken', 'label' => __('Of these broken'), 'kind' => 'qty', 'placeholder' => '0']], $askCost ? [['key' => 'cost', 'label' => __('One cost (FCFA), if nobody said'), 'kind' => 'money']] : [])" />
            @if ($match && $here->may('products'))<p class="mt-2 text-sm text-ink-muted">{{ __('Something is not in the list of the warehouse at all?') }} <a href="{{ $here->url('products.create', for: $m->uuid) }}" class="font-semibold text-accent hover:underline">{{ __('Add it to the list first') }}</a></p>@endif
            <label class="mt-4 block text-sm text-ink-soft">{{ __('Note') }}<input name="note" value="{{ old('note') }}" maxlength="500" class="{{ $box }}"></label>
            <button class="mt-4 rounded bg-accent px-4 py-2 text-sm font-semibold text-white">{{ __('Receive them into the stock') }}</button>
        </form>
    @elseif ($form === 'back')
        <details class="{{ $card }} no-print" @if ($errors->hasAny(['why', 'where'])) open @endif><summary class="cursor-pointer font-semibold text-ink">{{ __('The delivery does not happen') }}</summary>
            <form method="POST" action="{{ $here->url('moves.take-back', move: $m) }}" class="mt-3 space-y-3 text-sm">
                @csrf
                <p class="font-semibold text-ink">{{ __('Are all these goods in the warehouse now?') }}</p>
                <label class="flex items-start gap-2"><input type="radio" name="where" value="here" required class="mt-1"> <span>{{ __('Yes: they never left, or they all came back. They go into the stock again.') }}</span></label>
                @if ($mayReceive)
                    <p class="text-ink-soft">{{ __('If not, leave it as it is. When some of them arrive, or none, :branch says so by receiving them, 0 for what is missing.', ['branch' => $branch]) }}</p>
                @else
                    <label class="flex items-start gap-2"><input type="radio" name="where" value="lost" class="mt-1"> <span>{{ __('No, they are lost. :branch can no longer say what it received: they are written off.', ['branch' => $branch]) }}</span></label>
                @endif
                <label class="block text-ink-soft">{{ __('Why') }}<input name="why" value="{{ old('why') }}" maxlength="500" class="{{ $box }}"></label>
                <button class="rounded border border-rose-300 px-4 py-2 font-semibold text-rose-700">{{ __('Confirm') }}</button>
            </form>
        </details>
    @elseif ($form === 'van')
        <details class="{{ $card }} no-print" @if ($errors->has('lines')) open @endif><summary class="cursor-pointer font-semibold text-ink">{{ __('Some of what is missing came back with the van') }}</summary>
            <form method="POST" action="{{ $here->url('moves.came-back', move: $m) }}" class="mt-3">
                @csrf <input type="hidden" name="id" value="{{ $id }}">
                <x-goods :goods="$goods" :fixed="true" :max="200" :lines="array_map(fn ($g) => ['id' => $g['id']], $goods)" :columns="[['key' => 'qty', 'label' => __('Came back'), 'kind' => 'qty', 'placeholder' => '0']]" />
                <button class="mt-4 rounded bg-accent px-4 py-2 text-sm font-semibold text-white">{{ __('Put them into the stock again') }}</button>
            </form>
        </details>
    @endif

    <section class="{{ $card }}">
        <h2 class="text-[17px] font-bold text-ink">{{ __('What happened') }}</h2>
        <ol class="mt-2 divide-y divide-rule/60 text-sm">
            @foreach ((array) $m->history as $s)
                <li class="flex flex-wrap gap-x-4 py-2"><span class="w-36 text-ink-soft">{{ empty($s['at']) ? '' : local_time(\Carbon\Carbon::parse($s['at']), 'j M Y, H:i') }}</span><span class="font-semibold text-ink">{{ ($s['origin'] ?? null) === 'owner' ? __('Ordered by the owner') : ($steps[$s['state']] ?? $s['state']) }}</span><span class="text-ink-soft">{{ implode(' · ', array_filter([($s['origin'] ?? null) === 'owner' ? null : ($names[$s['by_ref'] ?? ''] ?? null), $s['by']['name'] ?? null, isset($s['to_place']['name']) ? __('for :place', ['place' => $s['to_place']['name']]) : null])) }}</span>@if (! empty($s['note']))<span class="italic text-ink-muted">“{{ $s['note'] }}”</span>@endif</li>
            @endforeach
        </ol>
    </section>
</div>
@endsection
