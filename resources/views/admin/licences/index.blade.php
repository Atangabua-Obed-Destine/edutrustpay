@extends('layouts.console')

@section('title', __('Licences'))
@section('subtitle', __('The schools that run EduTrust: until when each may work, for how many pupils, and what it paid.'))

@php
    $words = ['open' => [__('open'), 'text-emerald-700'], 'later' => [__('starts later'), 'text-ink-muted'], 'grace' => [__('ended, 30 days left to work'), 'text-amber-700'],
        'over' => [__('run out, read only'), 'text-rose-600'], 'none' => [__('no code yet'), 'text-ink-muted']];
    $parts = \App\Models\LicenceItem::partNames();
    $select = 'w-full rounded border border-rule-strong bg-surface px-3 py-2 text-sm text-ink';
@endphp

@section('content')
<div class="space-y-6">
    @if (! $hasKey)
        <div class="rounded border border-amber-300 bg-amber-50 px-4 py-3">
            <p class="text-sm font-semibold text-amber-900">{{ __('Make the signing key first') }}</p>
            <p class="mt-1 text-sm text-amber-800">{{ __('Every school\'s list is signed with one key, so that EduTrust can tell it came from here. It is made once, on the server where the licences are kept.') }}</p>
            <form method="POST" action="{{ route('admin.licences.key') }}" class="mt-3">@csrf
                <button class="rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white">{{ __('Make the signing key') }}</button>
            </form>
        </div>
    @endif

    @php $adding = $schools->isEmpty() || $errors->hasAny(['school', 'town', 'phone', 'contact', 'levels']); @endphp
    <details id="add" class="rounded border border-rule bg-surface" @if ($adding) open @endif>
        <summary class="cursor-pointer px-4 py-3 text-sm font-semibold text-ink">{{ __('Add a school') }}</summary>
        <div class="border-t border-rule px-4 py-4">
            <p class="mb-4 text-sm text-ink-soft">{{ __('For a school that belongs to no body here. It needs no connection and sends no reports. A school that is enrolled is in the list already.') }}</p>
            <form method="POST" action="{{ route('admin.licences.schools.store') }}" class="grid gap-4 sm:grid-cols-2">@csrf
                @include('admin.licences._school', ['school' => null])
                <div class="sm:col-span-2"><button class="rounded bg-accent px-4 py-2 text-sm font-semibold text-white">{{ __('Add the school') }}</button></div>
            </form>
        </div>
    </details>

    @if ($schools->isEmpty())
        <x-card><p class="text-sm text-ink-muted">{{ __('There is no school yet. Add the first one here.') }}</p></x-card>
    @else
    <div class="overflow-x-auto rounded border border-rule">
        <table class="min-w-full divide-y divide-rule text-sm">
            <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                <tr>
                    <th class="px-4 py-2 font-semibold">{{ __('School') }}</th>
                    <th class="px-4 py-2 font-semibold">{{ __('Licence') }}</th>
                    <th class="px-4 py-2 font-semibold">{{ __('Until') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Pupils paid for') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('In its last report') }}</th>
                    <th class="px-4 py-2 text-right font-semibold">{{ __('Still to pay') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-rule bg-surface">
                @foreach ($schools as $school)
                    @php $s = $standing[$school->uuid]; $n = $counts[$school->uuid]; @endphp
                    <tr>
                        <td class="px-4 py-2"><a class="font-medium text-ink hover:underline" href="{{ route('admin.licences.show', $school) }}">{{ $school->called() }}</a>
                            <span class="block text-xs text-ink-muted">{{ collect([$school->institution_id ? $school->institution?->body?->name : __('independent'), $school->place()])->filter()->implode(' · ') }}</span></td>
                        <td class="px-4 py-2 text-xs {{ $words[$s['state']][1] }}">{{ $school->book ? $words[$s['state']][0] : __('no list yet') }}</td>
                        <td class="px-4 py-2 text-ink-muted">{{ $s['until']?->translatedFormat('j F Y') ?? '—' }}</td>
                        <td class="px-4 py-2 text-right tabular-nums">{{ $s['size'] === null ? '—' : ($s['size'] === 0 ? __('any') : $s['size']) }}</td>
                        <td class="px-4 py-2 text-right tabular-nums">
                            <span @class(['font-semibold text-rose-600' => $n && $s['size'] && $n->pupils > $s['size']])>{{ $n?->pupils ?? '—' }}</span>
                            @if ($n)<span class="block text-xs text-ink-muted">{{ period_text($n->period) }}</span>@endif
                        </td>
                        <td class="px-4 py-2 text-right tabular-nums">{{ $s['owed'] ? money_text($s['owed']) : '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @endif

    <div class="grid gap-6 lg:grid-cols-2">
        <x-card :title="__('Price of one pupil for one year')" :subtitle="__('In FCFA, for every school. A school\'s own page can hold another price.')">
            <form method="POST" action="{{ route('admin.licences.rates') }}" class="grid gap-4 sm:grid-cols-2">@csrf @method('PUT')
                <x-field name="rate_primary" :label="__('Nursery and primary')"><x-input name="rate_primary" type="number" min="0" required :value="$rates['nursery_primary']" /></x-field>
                <x-field name="rate_secondary" :label="__('Secondary and high school')"><x-input name="rate_secondary" type="number" min="0" required :value="$rates['secondary']" /></x-field>
                <div><button class="rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white">{{ __('Save prices') }}</button></div>
            </form>
        </x-card>

        <x-card id="key" :title="__('Signing key')" :subtitle="__('The public half goes into EduTrust. The other half never leaves this server.')">
            @if ($key)
                <p class="text-sm text-ink-soft">{{ __('The key is made. EduTrust must hold its public half, or schools will refuse their list.') }}</p>
                <a href="{{ route('admin.licences.key.public') }}" class="mt-3 inline-block rounded border border-rule-strong px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">{{ __('Download the public half') }}</a>
            @elseif ($hasKey)
                <p class="text-sm text-rose-600">{{ __('The key is here but cannot be read: the application key of this server was changed since. Put the old one back.') }}</p>
            @else
                <p class="text-sm text-ink-muted">{{ __('Not made yet.') }}</p>
            @endif
        </x-card>
    </div>

    <x-card id="items" :title="__('Sold beside the pupils')" :subtitle="__('A training, a visit, or a part of EduTrust. An item that opens a part gives the school a code for it.')">
        <div class="space-y-4">
            @foreach ($items->concat([null]) as $item)
                <form method="POST" action="{{ $item ? route('admin.licences.items.update', $item) : route('admin.licences.items.store') }}"
                      class="flex flex-wrap items-end gap-3 {{ $loop->first ? '' : 'border-t border-rule pt-4' }}">@csrf @if ($item) @method('PUT') @endif
                    @php $k = $item?->id ?? 'new'; @endphp
                    <div class="min-w-56 flex-1"><label class="block text-xs text-ink-muted" for="n{{ $k }}">{{ $item ? __('Name') : __('A new item') }}</label>
                        <input id="n{{ $k }}" name="name" required maxlength="120" value="{{ $item?->name }}" class="mt-1 {{ $select }}"></div>
                    <div><label class="block text-xs text-ink-muted" for="p{{ $k }}">{{ __('Price, FCFA') }}</label>
                        <input id="p{{ $k }}" name="price" type="number" min="0" required value="{{ $item?->price }}" class="mt-1 {{ $select }}"></div>
                    <div><label class="block text-xs text-ink-muted" for="t{{ $k }}">{{ __('Opens') }}</label>
                        <select id="t{{ $k }}" name="part" class="mt-1 {{ $select }}"><option value="">{{ __('nothing in EduTrust') }}</option>
                            @foreach ($parts as $code => $name)<option value="{{ $code }}" @selected($item?->part === $code)>{{ $name }}</option>@endforeach</select></div>
                    <label class="flex items-center gap-2 pb-2 text-sm"><input type="checkbox" name="per_pupil" value="1" @checked($item?->per_pupil) class="rounded border-rule-strong">{{ __('for each pupil') }}</label>
                    <label class="flex items-center gap-2 pb-2 text-sm"><input type="checkbox" name="is_active" value="1" @checked($item?->is_active ?? true) class="rounded border-rule-strong">{{ __('on sale') }}</label>
                    <button class="rounded border border-rule-strong px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">{{ $item ? __('Save') : __('Add') }}</button>
                </form>
            @endforeach
        </div>
    </x-card>
</div>
@endsection
