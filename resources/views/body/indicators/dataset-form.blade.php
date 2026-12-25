@extends('layouts.console')

@php $health = \App\Support\Sector::isHealth(); $w = statistics_words(); @endphp
@section('title', $dataset->exists ? __('Edit :name', ['name' => $dataset->name_en]) : __('New :form', $w))
@section('subtitle', $health
    ? __('A set of figures reported together each month, such as the service\'s monthly statistics or a project\'s.')
    : __('A set of figures you ask your :many for together, such as pupils and teachers, or the results of an exam.', $w))

@section('content')
    <x-breadcrumb :items="[__('Statistics') => route('body.indicators.index'), ($dataset->exists ? $dataset->code : __('New :form', $w)) => null]" />

    <form method="POST" action="{{ $dataset->exists ? route('body.indicators.update', $dataset) : route('body.indicators.store') }}" class="max-w-xl space-y-5 rounded border border-rule bg-surface p-6">
        @csrf
        @if ($dataset->exists) @method('PUT') @endif

        <x-field name="code" :label="__('Code')" required :hint="$health
            ? __('Short and stable, such as CHS-MONTHLY or GF-MALARIA. Facilities\' systems use it; once figures have been sent against it, it cannot change.')
            : __('A short name in capitals, such as PUPILS-MONTHLY or EXAM-RESULTS. Once figures are in, it cannot change.')">
            <x-input name="code" :value="old('code', $dataset->code)" required :readonly="$dataset->exists && $dataset->submissions()->exists()" />
        </x-field>

        <x-field name="name_en" :label="__('Name in English')" required>
            <x-input name="name_en" :value="old('name_en', $dataset->name_en)" required />
        </x-field>

        <x-field name="name_fr" :label="__('Name in French')" required>
            <x-input name="name_fr" :value="old('name_fr', $dataset->name_fr)" required />
        </x-field>

        @if (! $health || $dataset->period_type !== 'monthly')
            <x-field name="period_type" :label="__('How often')" required :hint="__('How often the :many fill this :form. :terms :year', ['terms' => \App\Support\FormCalendar::rule('termly'), 'year' => \App\Support\FormCalendar::rule('yearly')] + $w)">
                <x-select name="period_type" :options="\App\Support\FormCalendar::options()" :selected="$dataset->period_type ?: 'monthly'" />
            </x-field>
        @endif

        <div class="grid gap-4 sm:grid-cols-2">
            <x-field name="due_day" :label="__('Due by day')" :hint="$health
                ? __('Of the following month, as the service or the district states it. Reports that arrive by then count as on time. Leave empty until it is known.')
                : __('Of the month after the month, term or year has ended: 10 means by the 10th. Figures that arrive by then count as on time. Leave empty if you set no date.')">
                <x-input name="due_day" type="number" min="1" max="28" :value="old('due_day', $dataset->due_day)" />
            </x-field>
            @if ($health)
            <x-field name="dhis2_code" :label="__('DHIS2 data set code')" :hint="__('Optional. Used in DHIS2 exports.')">
                <x-input name="dhis2_code" :value="old('dhis2_code', $dataset->dhis2_code)" />
            </x-field>
            @endif
        </div>

        @if ($health)
        <details>
            <summary class="cursor-pointer text-sm text-ink-soft">{{ __('DHIS2 category option combos (advanced)') }}</summary>
            @php $cellHint = __('JSON, such as {"m.lt1": "M_LT1", "f.1_4": "F_1_4"}, with the codes from the district or national DHIS2 team. A cell left out is not exported.'); @endphp
            <x-field name="dhis2_coc_map" :label="__('Our cells to DHIS2 codes')" class="mt-2" :hint="$cellHint">
                <textarea name="dhis2_coc_map" id="dhis2_coc_map" rows="4" class="w-full rounded border border-rule-strong bg-surface px-3 py-2 font-mono text-xs">{{ old('dhis2_coc_map', $dataset->dhis2_coc_map ? json_encode($dataset->dhis2_coc_map, JSON_PRETTY_PRINT) : '') }}</textarea>
            </x-field>
        </details>
        @endif

        <label class="flex items-center gap-2 text-sm text-ink-soft">
            <input type="hidden" name="is_active" value="0">
            <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $dataset->is_active ?? true)) class="rounded border-rule-strong">
            {{ $health ? __('In use: facilities report it each month') : __('In use: the :many are asked to fill it', $w) }}
        </label>

        {{-- A form made before forms belonged to a panel shows in both, until somebody says whose it is. --}}
        @if ($dataset->exists && $dataset->madeFor() === null && \App\Support\Sector::hasPanels())
            <label class="flex items-start gap-2 text-sm text-ink-soft">
                <input type="checkbox" name="this_panel_only" value="1" @checked(old('this_panel_only')) class="mt-0.5 rounded border-rule-strong">
                <span>{{ __('Only for :many. This :form was made before forms were kept apart, so the other panel lists it too. Tick this and it is listed here only, and nobody else is asked for it.', $w) }}</span>
            </label>
        @endif

        <div class="flex items-center gap-3">
            <button class="rounded bg-accent px-4 py-2 text-sm font-semibold text-white hover:opacity-90">{{ __('Save') }}</button>
            <a href="{{ $dataset->exists ? route('body.indicators.show', $dataset) : route('body.indicators.index') }}" class="text-sm text-ink-muted hover:underline">{{ __('Cancel') }}</a>
        </div>
    </form>
@endsection
