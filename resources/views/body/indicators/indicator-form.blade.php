@extends('layouts.console')

@section('title', $indicator->exists ? __('Edit :name', ['name' => $indicator->name_en]) : __('New indicator'))
@section('subtitle', $dataset->code.' · '.$dataset->name())

@section('content')
    @php $locked = $indicator->exists && \App\Models\IndicatorValue::where('indicator_id', $indicator->id)->exists(); @endphp
    <x-breadcrumb :items="[__('Statistics') => route('body.indicators.index'), $dataset->code => route('body.indicators.show', $dataset), ($indicator->exists ? $indicator->code : __('New indicator')) => null]" />

    <form method="POST" action="{{ $indicator->exists ? route('body.indicators.indicators.update', [$dataset, $indicator]) : route('body.indicators.indicators.store', $dataset) }}" class="max-w-2xl space-y-5 rounded border border-rule bg-surface p-6">
        @csrf
        @if ($indicator->exists) @method('PUT') @endif

        @if ($locked)
            <p class="rounded border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">{{ __('Figures have been sent for this indicator, so its code, its type and how it is broken down stay as they are. Names, sections and the rule can still change.') }}</p>
        @endif

        <div class="grid gap-4 sm:grid-cols-2">
            <x-field name="code" :label="__('Code')" required :hint="__('Such as OPD.NEW or MAL.CASES.')">
                <x-input name="code" :value="old('code', $indicator->code)" required :readonly="$locked" />
            </x-field>
            <x-field name="sort_order" :label="__('Order on the form')">
                <x-input name="sort_order" type="number" min="0" :value="old('sort_order', $indicator->sort_order)" />
            </x-field>
            <x-field name="dhis2_code" :label="__('DHIS2 data element code')" :hint="__('Optional. Used in DHIS2 exports.')" class="sm:col-span-2">
                <x-input name="dhis2_code" :value="old('dhis2_code', $indicator->dhis2_code)" />
            </x-field>
            <x-field name="name_en" :label="__('Name in English')" required>
                <x-input name="name_en" :value="old('name_en', $indicator->name_en)" required />
            </x-field>
            <x-field name="name_fr" :label="__('Name in French')" required>
                <x-input name="name_fr" :value="old('name_fr', $indicator->name_fr)" required />
            </x-field>
            <x-field name="section_en" :label="__('Section in English')" :hint="__('Groups it on the form, such as Malaria.')">
                <x-input name="section_en" :value="old('section_en', $indicator->section_en)" />
            </x-field>
            <x-field name="section_fr" :label="__('Section in French')">
                <x-input name="section_fr" :value="old('section_fr', $indicator->section_fr)" />
            </x-field>
            <x-field name="value_type" :label="__('Kind of figure')" required>
                <x-select name="value_type" :options="['integer' => __('A count (whole number)'), 'number' => __('A number with decimals, such as a rate')]" :selected="old('value_type', $indicator->value_type)" :disabled="$locked" />
            </x-field>
            <x-field name="scale" :label="__('Decimals')" :hint="__('For a number with decimals only.')">
                <x-input name="scale" type="number" min="0" max="6" :value="old('scale', $indicator->scale)" :readonly="$locked" />
            </x-field>
            <x-field name="disaggregation" :label="__('Broken down by')" required class="sm:col-span-2">
                <x-select name="disaggregation" :options="['none' => __('Not broken down'), 'sex' => __('Sex'), 'age' => __('Age band'), 'sex_age' => __('Sex and age band')]" :selected="old('disaggregation', $indicator->disaggregation)" :disabled="$locked" />
            </x-field>
        </div>
        @if ($locked)
            <input type="hidden" name="value_type" value="{{ $indicator->value_type }}">
            <input type="hidden" name="disaggregation" value="{{ $indicator->disaggregation }}">
        @endif
        <p class="text-xs text-ink-muted">{{ __('Age bands: under 1, 1 to 4, 5 to 14, 15 to 24, 25 to 59, 60 and over, and not recorded. Sex: male, female, not recorded.') }}</p>

        <x-field name="rule" :label="__('How a facility\'s system counts it (optional)')" :hint="__('Leave empty to have it typed in each month. For example {&quot;rule_version&quot;: 1, &quot;kind&quot;: &quot;diagnosis&quot;, &quot;icd10_prefixes&quot;: [&quot;B50&quot;, &quot;B54&quot;], &quot;case&quot;: &quot;new&quot;}. PosInnova counts it from its own records.')">
            <textarea name="rule" id="rule" rows="4" class="w-full rounded border border-rule-strong bg-surface px-3 py-2 font-mono text-xs">{{ old('rule', $indicator->rule ? json_encode($indicator->rule, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : '') }}</textarea>
        </x-field>

        <label class="flex items-center gap-2 text-sm text-ink-soft">
            <input type="hidden" name="is_active" value="0">
            <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $indicator->is_active ?? true)) class="rounded border-rule-strong">
            {{ __('In use') }}
        </label>

        <div class="flex items-center gap-3">
            <button class="rounded bg-accent px-4 py-2 text-sm font-semibold text-white hover:opacity-90">{{ __('Save') }}</button>
            <a href="{{ route('body.indicators.show', $dataset) }}" class="text-sm text-ink-muted hover:underline">{{ __('Cancel') }}</a>
        </div>
    </form>
@endsection
