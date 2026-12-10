@extends('layouts.console')

@section('title', $dataset->exists ? __('Edit :name', ['name' => $dataset->name_en]) : __('New dataset'))
@section('subtitle', __('A set of figures reported together each month, such as the service\'s monthly statistics or a project\'s.'))

@section('content')
    <x-breadcrumb :items="[__('Statistics') => route('body.indicators.index'), ($dataset->exists ? $dataset->code : __('New dataset')) => null]" />

    <form method="POST" action="{{ $dataset->exists ? route('body.indicators.update', $dataset) : route('body.indicators.store') }}" class="max-w-xl space-y-5 rounded border border-rule bg-surface p-6">
        @csrf
        @if ($dataset->exists) @method('PUT') @endif

        <x-field name="code" :label="__('Code')" required :hint="__('Short and stable, such as CHS-MONTHLY or GF-MALARIA. Facilities\' systems use it; once figures have been sent against it, it cannot change.')">
            <x-input name="code" :value="old('code', $dataset->code)" required :readonly="$dataset->exists && $dataset->submissions()->exists()" />
        </x-field>

        <x-field name="name_en" :label="__('Name in English')" required>
            <x-input name="name_en" :value="old('name_en', $dataset->name_en)" required />
        </x-field>

        <x-field name="name_fr" :label="__('Name in French')" required>
            <x-input name="name_fr" :value="old('name_fr', $dataset->name_fr)" required />
        </x-field>

        <div class="grid gap-4 sm:grid-cols-2">
            <x-field name="due_day" :label="__('Due by day')" :hint="__('Of the following month, as the service or the district states it. Reports that arrive by then count as on time. Leave empty until it is known.')">
                <x-input name="due_day" type="number" min="1" max="28" :value="old('due_day', $dataset->due_day)" />
            </x-field>
            <x-field name="dhis2_code" :label="__('DHIS2 data set code')" :hint="__('Optional. Used in DHIS2 exports.')">
                <x-input name="dhis2_code" :value="old('dhis2_code', $dataset->dhis2_code)" />
            </x-field>
        </div>

        <details>
            <summary class="cursor-pointer text-sm text-ink-soft">{{ __('DHIS2 category option combos (advanced)') }}</summary>
            <x-field name="dhis2_coc_map" :label="__('Our cells to DHIS2 codes')" class="mt-2" :hint="__('JSON, such as {&quot;m.lt1&quot;: &quot;M_LT1&quot;, &quot;f.1_4&quot;: &quot;F_1_4&quot;}, with the codes from the district or national DHIS2 team. A cell left out is not exported.')">
                <textarea name="dhis2_coc_map" id="dhis2_coc_map" rows="4" class="w-full rounded border border-rule-strong bg-surface px-3 py-2 font-mono text-xs">{{ old('dhis2_coc_map', $dataset->dhis2_coc_map ? json_encode($dataset->dhis2_coc_map, JSON_PRETTY_PRINT) : '') }}</textarea>
            </x-field>
        </details>

        <label class="flex items-center gap-2 text-sm text-ink-soft">
            <input type="hidden" name="is_active" value="0">
            <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $dataset->is_active ?? true)) class="rounded border-rule-strong">
            {{ __('In use: facilities report it each month') }}
        </label>

        <div class="flex items-center gap-3">
            <button class="rounded bg-accent px-4 py-2 text-sm font-semibold text-white hover:opacity-90">{{ __('Save') }}</button>
            <a href="{{ $dataset->exists ? route('body.indicators.show', $dataset) : route('body.indicators.index') }}" class="text-sm text-ink-muted hover:underline">{{ __('Cancel') }}</a>
        </div>
    </form>
@endsection
