@extends('layouts.console')

@php $health = \App\Support\Sector::isHealth(); $w = statistics_words(); $often = $dataset->period_type ?: 'monthly'; @endphp
@section('title', $indicator->exists ? __('Edit :name', ['name' => $indicator->name_en]) : __('New :line', $w))
@section('subtitle', $dataset->code.' · '.$dataset->name())

@section('content')
    @php $locked = $indicator->exists && \App\Models\IndicatorValue::where('indicator_id', $indicator->id)->exists(); @endphp
    <x-breadcrumb :items="[__('Statistics') => route('body.indicators.index'), $dataset->code => route('body.indicators.show', $dataset), ($indicator->exists ? $indicator->code : __('New :line', $w)) => null]" />

    <form method="POST" action="{{ $indicator->exists ? route('body.indicators.indicators.update', [$dataset, $indicator]) : route('body.indicators.indicators.store', $dataset) }}" class="max-w-2xl space-y-5 rounded border border-rule bg-surface p-6">
        @csrf
        @if ($indicator->exists) @method('PUT') @endif

        @if ($locked)
            <p class="rounded border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">{{ $health ? __('Figures have been sent for this indicator, so its code, its type and how it is broken down stay as they are. Names, sections and the rule can still change.') : __('Figures are already in for this line, so its code, its kind, how it is broken down and how often it is filled stay as they are. Its names, its section and how it is read over several months can still change.') }}</p>
        @endif

        <div class="grid gap-4 sm:grid-cols-2">
            <x-field name="code" :label="__('Code')" required :hint="$health ? __('Such as OPD.NEW or MAL.CASES.') : __('A short name in capitals, such as PUPILS.F1 or TEACHERS.')">
                <x-input name="code" :value="old('code', $indicator->code)" required :readonly="$locked" />
            </x-field>
            <x-field name="sort_order" :label="__('Order on the form')">
                <x-input name="sort_order" type="number" min="0" :value="old('sort_order', $indicator->sort_order)" />
            </x-field>
            @if ($health)
            <x-field name="dhis2_code" :label="__('DHIS2 data element code')" :hint="__('Optional. Used in DHIS2 exports.')" class="sm:col-span-2">
                <x-input name="dhis2_code" :value="old('dhis2_code', $indicator->dhis2_code)" />
            </x-field>
            @endif
            <x-field name="name_en" :label="__('Name in English')" required>
                <x-input name="name_en" :value="old('name_en', $indicator->name_en)" required />
            </x-field>
            <x-field name="name_fr" :label="__('Name in French')" required>
                <x-input name="name_fr" :value="old('name_fr', $indicator->name_fr)" required />
            </x-field>
            <x-field name="section_en" :label="__('Section in English')" :hint="$health ? __('Groups it on the form, such as Malaria.') : __('Groups it on the form, such as Pupils or Teachers.')">
                <x-input name="section_en" :value="old('section_en', $indicator->section_en)" />
            </x-field>
            <x-field name="section_fr" :label="__('Section in French')">
                <x-input name="section_fr" :value="old('section_fr', $indicator->section_fr)" />
            </x-field>
            <x-field name="value_type" :label="__('Kind of figure')" required>
                <x-select name="value_type" :options="['integer' => __('A count (whole number)'), 'number' => __('A number with decimals, such as a rate'), 'option' => $health ? __('A choice, such as functional or not') : __('A choice, such as yes or no')]" :selected="old('value_type', $indicator->value_type)" :disabled="$locked" />
            </x-field>
            <x-field name="scale" :label="__('Decimals')" :hint="__('For a number with decimals only.')">
                <x-input name="scale" type="number" min="0" max="6" :value="old('scale', $indicator->scale)" :readonly="$locked" />
            </x-field>
            <x-field name="disaggregation" :label="__('Broken down by')" required class="sm:col-span-2">
                <x-select name="disaggregation" :options="['none' => __('Not broken down'), 'sex' => __('Sex'), 'age' => __('Age band'), 'sex_age' => __('Sex and age band'), 'custom' => __('Its own breakdown, as on the form (below)')]" :selected="old('disaggregation', $indicator->disaggregation)" :disabled="$locked" />
            </x-field>
            @php
                // In the health panel a line is monthly or quarterly, as the Ministry's forms have it.
                $frequencies = \App\Support\FormCalendar::lineOptions($often);
                $frequencies = $health ? array_diff_key($frequencies, array_flip(array_diff(['termly', 'yearly'], [$indicator->frequency]))) : $frequencies;
            @endphp
            @if (count($frequencies) > 1)
            <x-field name="frequency" :label="__('How often')" class="sm:col-span-2" :hint="$health
                ? __('A quarterly line is filled only in March, June, September and December, for the whole quarter.')
                : __('A line filled less often than its form is asked only in the last month of its quarter, term or year, for the whole of it. To ask everything once a term or once a year, set it on the form itself.')">
                <x-select name="frequency" :options="$frequencies" :selected="old('frequency', $indicator->frequency ?? 'monthly')" :disabled="$locked" />
            </x-field>
            @endif

            {{-- A head count is the same people again each month; what happened in a month is not. --}}
            @php
                $over = $indicator->exists ? ($indicator->choosesOverMonths() ? $indicator->overTime() : null) : '';
            @endphp
            @if ($over !== null)
            <x-field name="over_months" :label="__('Over several :ofs', ['of' => \App\Support\FormCalendar::one($often)])" class="sm:col-span-2" :hint="$health
                ? __('For a whole number only. Beds and staff in post are there again next month: take the last month. Cases, visits and deliveries happen in a month: add them up.')
                : __('For a whole number only. Pupils and teachers are the same people again next :of: take the last one, or 150 pupils over three would read as 450. What happens in the :of, such as days taught or meals given, is added up.', ['of' => \App\Support\FormCalendar::one($often)])">
                <select name="over_months" id="over_months" data-suggest="{{ $indicator->exists ? '' : '1' }}" class="w-full rounded border border-rule-strong bg-surface px-3 py-2 text-sm text-ink">
                    <option value="sum" @selected(old('over_months', $over) === 'sum')>{{ __('Add them up') }}</option>
                    <option value="last" @selected(old('over_months', $over) === 'last')>{{ __('Take the last :of', ['of' => \App\Support\FormCalendar::one($often)]) }}</option>
                </select>
            </x-field>
            @endif
        </div>
        @if ($locked)
            <input type="hidden" name="value_type" value="{{ $indicator->value_type }}">
            <input type="hidden" name="disaggregation" value="{{ $indicator->disaggregation }}">
            <input type="hidden" name="frequency" value="{{ $indicator->frequency ?? 'monthly' }}">
        @endif

        <fieldset class="rounded border border-rule p-4">
            <legend class="px-1 text-xs font-semibold uppercase tracking-wide text-ink-muted">{{ __('Its own breakdown') }}</legend>
            <p class="mb-3 text-xs text-ink-muted">{{ $health ? __('Only when "Broken down by" is "its own breakdown". Each part of the Ministry\'s forms splits ages its own way; write them as the form prints them.') : __('Only when "Broken down by" is "its own breakdown": boys and girls, and age groups you write yourself.') }}</p>
            <div class="flex flex-wrap gap-5 text-sm text-ink-soft">
                <label class="flex items-center gap-2"><input type="hidden" name="by_sex" value="0"><input type="checkbox" name="by_sex" value="1" @checked(old('by_sex', $indicator->breakdown['sex'] ?? false)) @disabled($locked) class="rounded border-rule-strong"> {{ __('By sex') }}</label>
                @if ($health)<label class="flex items-center gap-2"><input type="hidden" name="by_pregnancy" value="0"><input type="checkbox" name="by_pregnancy" value="1" @checked(old('by_pregnancy', $indicator->breakdown['pregnancy'] ?? false)) @disabled($locked) class="rounded border-rule-strong"> {{ __('By pregnancy (pregnant, not pregnant)') }}</label>@endif
            </div>
            <x-field name="age_groups" :label="__('Age groups, one per line')" class="mt-3" :hint="$health
                ? __('Such as 0-59m, 5-14y, 15y+ or <18m, 18m-4y. d days, m months, y years; the upper figure is included, as on paper. A box for “age not recorded” is always added.')
                : __('Such as 3-5y, 6-11y, 12-18y, 19y+. y means years, and the upper figure is included: 6-11y is from 6 to 11 years old. A box for “age not recorded” is always added.')">
                <textarea name="age_groups" id="age_groups" rows="4" @readonly($locked) class="w-full rounded border border-rule-strong bg-surface px-3 py-2 font-mono text-xs">{{ old('age_groups', \App\Http\Controllers\Body\IndicatorController::ageGroupsText($indicator->breakdown)) }}</textarea>
            </x-field>
        </fieldset>

        <x-field name="options" :label="__('Options, one per line (for a choice)')" :hint="$health ? __('code: English / French, such as functional: Functional / Fonctionnel. Codes are lower case and stay once answered.') : __('code: English / French, such as yes: Yes / Oui. Codes are lower case and stay once answered.')">
            <textarea name="options" id="options" rows="3" class="w-full rounded border border-rule-strong bg-surface px-3 py-2 font-mono text-xs">{{ old('options', collect($indicator->options ?? [])->map(fn ($o) => $o['code'].': '.$o['name_en'].' / '.$o['name_fr'])->implode("\n")) }}</textarea>
        </x-field>
        <p class="text-xs text-ink-muted">{{ __('Age bands: under 1, 1 to 4, 5 to 14, 15 to 24, 25 to 59, 60 and over, and not recorded. Sex: male, female, not recorded.') }}</p>

        @if ($health)
        @php $ruleHint = __('Leave empty to have it typed in each month. For example {"rule_version": 1, "kind": "diagnosis", "icd10_prefixes": ["B50", "B54"], "case": "new"}. PosInnova counts it from its own records.'); @endphp
        <x-field name="rule" :label="__('How a facility\'s system counts it (optional)')" :hint="$ruleHint">
            <textarea name="rule" id="rule" rows="4" class="w-full rounded border border-rule-strong bg-surface px-3 py-2 font-mono text-xs">{{ old('rule', $indicator->rule ? json_encode($indicator->rule, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : '') }}</textarea>
        </x-field>
        <details class="text-xs text-ink-muted">
            <summary class="cursor-pointer">{{ __('What a facility\'s system can count (rule_version 2)') }}</summary>
            <ul class="mt-2 space-y-1 font-mono">
                @foreach (\EdutrustPay\Contract\Indicators::RULE_KINDS as $kind => $spec)
                    <li><span class="text-ink">{{ $kind }}</span> {{ collect($spec['params'])->map(fn ($type, $name) => $name.': '.(is_array($type) ? implode('|', $type) : $type))->implode(', ') }}</li>
                @endforeach
            </ul>
            <p class="mt-2">{{ __('For example {"rule_version": 2, "kind": "lab_tests", "test_tag": "malaria", "result": "positive"}. A tag is a word you choose; each facility matches its own tests, products or roles to it.') }}</p>
            <p class="mt-1">{{ __('"who" counts only some people: {"sex": "f", "age_from": [15, "y"], "age_to": [50, "y"], "pregnant": true}, any of them. Newborns referred: {"rule_version": 2, "kind": "referrals_out", "who": {"age_to": [28, "d"]} }. These need a facility on contract 1.8.') }}</p>
            <p class="mt-1">{{ __('"sum" adds up 2 to 10 rules that do not overlap, each a full rule. Suspected malaria, everyone tested plus everyone diagnosed without a test: {"rule_version": 2, "kind": "sum", "of": [ {"rule_version": 2, "kind": "lab_tests", "test_tag": "malaria_test", "result": "any", "measure": "patients"}, {"rule_version": 2, "kind": "diagnosis", "icd10_prefixes": ["B50", "B54"], "case": "all", "test_tag": "malaria_test", "tested": "no"} ]}. These need a facility on contract 1.9.') }}</p>
        </details>
        @endif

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

    @unless ($indicator->exists)
        {{-- Suggest "Over several months" from the name as it is typed, until the person chooses. The server suggests the same way when nothing is sent. --}}
        <script>
            (() => {
                const over = document.getElementById('over_months'), name = document.getElementById('name_en');
                if (!over || !name || !over.dataset.suggest || @json(old('over_months')) !== null) return;
                const words = @json(\App\Models\Indicator::nameWords());
                const there = new RegExp(words.there, 'iu'), happened = new RegExp(words.happened, 'iu'), standing = words.standing && new RegExp(words.standing, 'giu');
                const read = (text) => standing ? text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/œ/gi, 'oe').replace(standing, 'pupils ') : text;
                over.addEventListener('change', () => { over.dataset.suggest = ''; });
                name.addEventListener('input', () => {
                    if (over.dataset.suggest) over.value = there.test(read(name.value)) && !happened.test(read(name.value)) ? 'last' : 'sum';
                });
            })();
        </script>
    @endunless
@endsection
