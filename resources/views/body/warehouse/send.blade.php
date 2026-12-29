@extends('layouts.console')

@section('title', __('Send goods to :branch', ['branch' => $name]))
@section('subtitle', __('They leave the stock of :warehouse at once, and enter that of :branch when it receives them', ['warehouse' => $here->name(), 'branch' => $name]))

@php $card = 'rounded-2xl border border-rule bg-surface p-5'; @endphp
@section('content')
<x-breadcrumb :items="[__('Deliveries') => $here->url('moves'), __('Send goods') => $here->url('send'), $name => null]" />
<form method="POST" action="{{ $here->url('send.store') }}" class="max-w-4xl space-y-6" id="etp-send">
    @csrf
    <input type="hidden" name="id" value="{{ $id }}"><input type="hidden" name="to" value="{{ $branch->uuid }}">
    @error('to')<p class="text-sm font-semibold text-rose-700">{{ $message }}</p>@enderror
    @foreach ($waiting as $m)<p class="rounded-lg border-l-4 border-amber-500 bg-amber-50 px-4 py-3 text-sm text-amber-900">{{ __(':branch has asked for goods already, on :day.', ['branch' => $name, 'day' => local_time($m->asked_at ?? $m->created_at, 'j F')]) }} <a href="{{ $here->url('moves.show', move: $m) }}" class="font-semibold underline">{{ __('Answer that instead') }}</a></p>@endforeach
    @unless ($hasList)<p class="rounded-lg border-l-4 border-amber-500 bg-amber-50 px-4 py-3 text-sm text-amber-900">{{ __(':branch has not sent its stock list yet, so nobody can say here which of its products these are. Whatever you send is new there.', ['branch' => $name]) }}</p>@endunless

    <section class="{{ $card }}">
        <x-field name="place" :label="__('To which location of :branch', ['branch' => $name])" :hint="$locations ? null : __('The branch has not said which locations it has.')">
            <x-select name="place" :options="['' => __(':branch decides when it arrives', ['branch' => $name])] + collect($locations)->mapWithKeys(fn ($l) => [(string) $l['id'] => implode(' · ', array_filter([$l['name'], $l['city'] ?? null]))])->all()" />
        </x-field>
    </section>
    <section class="{{ $card }}">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-3"><h2 class="text-[17px] font-bold text-ink">{{ __('What is sent') }}</h2>
            @if ($advised)<button type="button" data-advised='@json($advised)' class="rounded-lg border border-rule-strong px-3 py-1.5 text-sm font-semibold text-accent">{{ trans_choice('{1}Add the 1 product it is running out of|[2,*]Add the :count products it is running out of', count($advised)) }}</button>@endif
        </div>
        <x-goods :goods="$goods" :max="$max" :match="$match" :draft="'send:'.$here->warehouse->uuid.':'.$branch->uuid" :columns="[['key' => 'qty', 'label' => __('How many'), 'kind' => 'qty', 'required' => true]]" />
    </section>
    <section class="{{ $card }}"><x-field name="note" :label="__('Note for the branch')"><x-input name="note" maxlength="500" data-draft /></x-field></section>
    <div class="flex items-center gap-3"><button class="rounded bg-accent px-4 py-2 text-sm font-semibold text-white">{{ __('The goods are leaving') }}</button><a href="{{ $here->url('moves') }}" class="text-sm text-ink-muted hover:underline">{{ __('Cancel') }}</a></div>
</form>
@endsection

@push('scripts')
<script>
document.querySelector('[data-advised]')?.addEventListener('click', (e) => {
    const goods = document.querySelector('[data-goods-form]').goods;
    JSON.parse(e.currentTarget.dataset.advised).forEach((a) => { if (! goods.has(a.id)) { goods.add(a.id, { qty: a.qty }); } });
});
</script>
@endpush
