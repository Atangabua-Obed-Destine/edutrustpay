@extends('layouts.console')

@section('title', $institution->name)
@php $w = statistics_words(); $when = $dataset->periodName($period); @endphp
@section('subtitle', $dataset->name().' · '.$when)

@section('header-actions')
    @if ($dataset->frequency() === 'monthly')
        <x-month-picker :period="$period" />
    @else
        <x-form-period :dataset="$dataset" :chosen="$period" />
    @endif
@endsection

@section('content')
    @php
        $sexes = ['m' => __('Male'), 'f' => __('Female'), 'x' => __('Not recorded')];
        $bands = ['lt1' => __('under 1'), '1_4' => '1–4', '5_14' => '5–14', '15_24' => '15–24', '25_59' => '25–59', '60p' => '60+', 'unknown' => __('age ?')];
        $plain = fn ($v) => $v === null ? '' : \App\Http\Controllers\Body\IndicatorController::plain((string) $v);
        $input = 'w-full rounded border border-rule-strong bg-surface px-2 py-1.5 text-right text-base tabular-nums sm:text-sm';
    @endphp
    <x-breadcrumb :items="[__('Statistics') => route('body.indicators.index'), $dataset->code => route('body.indicators.show', ['dataset' => $dataset, 'period' => $period]), $institution->name => null]" />

    @if (session('broken'))
        <div class="mb-4 rounded border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            <p class="font-semibold">{{ __('Saved, but these figures break a check. Please look again:') }}</p>
            <ul class="mt-1 list-inside list-disc">
                @foreach (session('broken') as $line)<li>{{ $line }}</li>@endforeach
            </ul>
        </div>
    @endif

    @if (! $dataset->hasStarted($period))
        <p class="mb-4 rounded border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-900">{{ __(':When has not started yet. Its figures can be typed in once it has.', ['when' => $when]) }}</p>
    @elseif ($dataset->frequency() !== 'monthly')
        <p class="mb-4 text-sm text-ink-soft">{{ __('These figures are for the whole of :when.', ['when' => $when]) }} {{ \App\Support\FormCalendar::rule($dataset->frequency()) }}</p>
    @endif

    @if ($current)
        <p class="mb-4 rounded border border-rule bg-surface px-4 py-2 text-sm text-ink-soft">
            {{ $current->channel === 'report'
                ? __('These figures were sent by the :one\'s own system :when. Saving here replaces them, and the change is recorded.', $w + ['when' => $current->submitted_at?->diffForHumans()])
                : __('Typed in :when by :name. Saving again replaces them, and the change is recorded.', ['when' => $current->submitted_at?->diffForHumans(), 'name' => $current->enteredBy?->name ?? __('someone')]) }}
        </p>
    @endif

    <form method="POST" action="{{ route('body.indicators.entry.save', ['dataset' => $dataset, 'institution' => $institution, 'period' => $period]) }}" class="max-w-3xl space-y-6">
        @csrf
        <p class="text-sm text-ink-muted">{{ __('Leave a box empty if the figure was not recorded: it is kept as "not recorded", never as zero. Type 0 only when the answer really is none.') }} {{ __('In a table by sex or age, once one box is filled the empty boxes of that table are saved as 0, as on the paper tally; leave the whole table empty if the line was not recorded.') }}</p>

        @foreach ($indicators->groupBy(fn ($i) => $i->section() ?? '') as $section => $group)
            <fieldset class="rounded border border-rule bg-surface p-4">
                @if ($section !== '')<legend class="px-1 text-xs font-semibold uppercase tracking-wide text-ink-muted">{{ $section }}</legend>@endif
                <div class="space-y-4">
                    @foreach ($group as $ind)
                        @php
                            $saved = $values->get($ind->id);
                            $cells = $ind->cells();
                            $missing = old('missing.'.$ind->id, $saved && ! $saved->isPresent() ? $saved->reason : '');
                            $grid = $ind->grid();
                            $cellValue = fn (string $cell) => old('v.'.$ind->id.'.'.$cell, $saved && $saved->by ? $plain((string) ($saved->by[$cell] ?? '')) : '');
                        @endphp
                        @if (! $ind->isDue($period))
                            <p class="text-sm text-ink-muted"><span class="font-medium text-ink-soft">{{ $ind->name() }}</span> · {{ \App\Support\FormCalendar::lineNote($ind->frequency) }}</p>
                            @continue
                        @endif
                        <div>
                            <div class="flex flex-wrap items-baseline justify-between gap-2">
                                <label class="text-sm font-medium text-ink" for="v-{{ $ind->id }}">{{ $ind->name() }}</label>
                                <select name="missing[{{ $ind->id }}]" class="rounded border border-rule bg-surface px-1.5 py-0.5 text-xs text-ink-muted" aria-label="{{ __('If not recorded') }}">
                                    <option value="">{{ __('figure below') }}</option>
                                    <option value="not_recorded" @selected($missing === 'not_recorded')>{{ __('not recorded') }}</option>
                                    <option value="not_applicable" @selected($missing === 'not_applicable')>{{ __('does not apply here') }}</option>
                                </select>
                            </div>
                            @error('v.'.$ind->id)<p class="text-xs text-rose-700">{{ $message }}</p>@enderror

                            @if ($ind->value_type === 'option')
                                <select id="v-{{ $ind->id }}" name="v[{{ $ind->id }}]" class="mt-1 {{ $input }} sm:max-w-xs">
                                    <option value="">—</option>
                                    @foreach ($ind->options ?? [] as $option)
                                        <option value="{{ $option['code'] }}" @selected(old('v.'.$ind->id, $saved?->option) === $option['code'])>{{ $ind->optionName($option['code']) }}</option>
                                    @endforeach
                                </select>
                            @elseif ($cells === [])
                                <input id="v-{{ $ind->id }}" name="v[{{ $ind->id }}]" inputmode="{{ $ind->value_type === 'integer' ? 'numeric' : 'decimal' }}"
                                       value="{{ old('v.'.$ind->id, $saved ? $plain($saved->value) : '') }}" class="mt-1 {{ $input }} sm:max-w-[10rem]">
                            @elseif (count($grid['rows']) > 1)
                                <div class="mt-1 overflow-x-auto">
                                    <table class="text-xs">
                                        <tr class="text-ink-muted"><td></td>@foreach ($grid['cols'] as $label)<td class="px-1 text-center">{{ $label }}</td>@endforeach</tr>
                                        @foreach ($grid['rows'] as $row => $rowLabel)
                                            <tr>
                                                <td class="pr-2 text-ink-muted">{{ $rowLabel }}</td>
                                                @foreach (array_keys($grid['cols']) as $col)
                                                    @php $cell = ($grid['key'])($row, $col); @endphp
                                                    <td class="px-0.5 py-0.5"><input name="v[{{ $ind->id }}][{{ $cell }}]" inputmode="numeric" class="{{ $input }} w-14 min-w-[3.5rem]" aria-label="{{ $rowLabel }}, {{ $grid['cols'][$col] }}" value="{{ $cellValue($cell) }}"></td>
                                                @endforeach
                                            </tr>
                                        @endforeach
                                    </table>
                                </div>
                            @else
                                <div class="mt-1 flex flex-wrap gap-2">
                                    @foreach ($grid['cols'] as $col => $label)
                                        @php $cell = ($grid['key'])(array_key_first($grid['rows']), (string) $col); @endphp
                                        <label class="text-xs text-ink-muted">{{ $label }}
                                            <input name="v[{{ $ind->id }}][{{ $cell }}]" inputmode="numeric" class="mt-0.5 block {{ $input }} w-20" value="{{ $cellValue($cell) }}">
                                        </label>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            </fieldset>
        @endforeach

        <div class="sticky bottom-0 flex items-center gap-3 border-t border-rule bg-surface py-3">
            <button class="rounded bg-accent px-5 py-2.5 text-sm font-semibold text-white hover:opacity-90">{{ __('Save :month', ['month' => $when]) }}</button>
            <a href="{{ route('body.indicators.show', ['dataset' => $dataset, 'period' => $period]) }}" class="text-sm text-ink-muted hover:underline">{{ __('Back') }}</a>
        </div>
    </form>
@endsection
