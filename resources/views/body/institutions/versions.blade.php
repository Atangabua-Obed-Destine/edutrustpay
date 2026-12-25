@extends('layouts.console')

@php
    $month = period_text($period);
    $show = fn ($value, $row) => $value === null ? null : match ($row->as) {
        'share' => share_number($value, share_decimals($row->before, $row->after)).'%',
        default => money_text($value),
    };
    $named = fn ($version) => __('Version :n, sent :date', ['n' => $version->sequence, 'date' => local_time($version->generated_at)]);
@endphp

@section('title', __('What changed in :month', ['month' => $month]))
@section('subtitle', $institution->name)

@section('header-actions')
    <x-print-button />
@endsection

@section('content')

    <x-breadcrumb :items="[
        __('All :many', ['many' => institution_words()['many']]) => route('body.institutions.index'),
        $institution->name => route('body.institutions.show', ['institution' => $institution, 'period' => $period]),
        $month => route('body.institutions.monthly', [$institution, $period]),
        __('What changed') => null,
    ]" />

    @if (! $before)
        <p class="rounded border border-rule bg-surface px-5 py-4 text-sm text-ink-soft">{{ __(':name has sent :month once, so there is nothing to compare it with.', ['name' => $institution->name, 'month' => $month]) }}</p>
    @else
        <form method="GET" class="no-print mb-4 flex flex-wrap items-end gap-3 rounded border border-rule bg-surface px-4 py-3 text-sm">
            @foreach ([['from', __('This version'), $before], ['to', __('against this one'), $after]] as [$name, $label, $chosen])
                <div class="min-w-0">
                    <label for="{{ $name }}" class="block text-xs font-medium text-ink-muted">{{ $label }}</label>
                    <select id="{{ $name }}" name="{{ $name }}" class="mt-1 max-w-full rounded border border-rule-strong bg-surface px-2 py-1.5 text-sm">
                        @foreach ($versions as $version)
                            <option value="{{ $version->sequence }}" @selected($version->is($chosen))>{{ $named($version) }}{{ $version->is_current ? ' ('.__('in use').')' : '' }}</option>
                        @endforeach
                    </select>
                </div>
            @endforeach
            <button type="submit" class="rounded border border-rule-strong px-3 py-1.5 font-medium hover:bg-surface-sunk">{{ __('Compare') }}</button>
        </form>

        <div @class(['mb-6 rounded border-l-4 px-4 py-3 text-sm', 'border-amber-400 bg-amber-50 text-amber-900' => $changes > 0, 'border-emerald-500 bg-emerald-50 text-emerald-900' => $changes === 0])>
            @if ($before->is($after))
                {{ __('The same version is chosen on both sides. Choose two different ones.') }}
            @elseif ($changes === 0)
                {{ __('No figure differs between version :a and version :b. Something else in the report changed, such as a name, the list of fees or the staff.', ['a' => $before->sequence, 'b' => $after->sequence]) }}
            @else
                <strong>{{ trans_choice('{1}One figure changed between version :a and version :b.|[2,*]:count figures changed between version :a and version :b.', $changes, ['count' => $changes, 'a' => $before->sequence, 'b' => $after->sequence]) }}</strong>
                {{ $after->is_current ? __('Version :n is the one in use.', ['n' => $after->sequence]) : __('Neither is the one in use: a later version replaced both.') }}
            @endif
        </div>

        @if ($sections)
            <div class="overflow-x-auto rounded border border-rule">
                <table class="stack min-w-full divide-y divide-rule text-sm">
                    <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                        <tr>
                            <th class="px-4 py-2 font-semibold">{{ __('Figure') }}</th>
                            <th class="px-4 py-2 text-right font-semibold">{{ __('Version :n', ['n' => $before->sequence]) }}</th>
                            <th class="px-4 py-2 text-right font-semibold">{{ __('Version :n', ['n' => $after->sequence]) }}</th>
                            <th class="px-4 py-2 text-right font-semibold">{{ __('Change') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-rule bg-surface">
                        @foreach ($sections as $section)
                            <tr class="bg-surface-sunk"><td colspan="4" class="px-4 py-1.5 text-xs font-semibold uppercase tracking-wide text-ink-muted">{{ $section->title }}</td></tr>
                            @foreach ($section->rows as $row)
                                <tr @class(['bg-amber-50' => $row->changed])>
                                    <td class="px-4 py-2 {{ $row->changed ? 'font-medium text-ink' : 'text-ink-soft' }}">{{ $row->label }}</td>
                                    @foreach ([[$row->before, $before], [$row->after, $after]] as [$value, $version])
                                        <td data-label="{{ __('Version :n', ['n' => $version->sequence]) }}" class="whitespace-nowrap px-4 py-2 text-right tabular-nums {{ $row->changed ? 'text-ink' : 'text-ink-soft' }}">
                                            @if ($value === null)
                                                <span class="text-xs italic text-ink-muted">{{ __('not sent') }}</span>
                                            @else
                                                {{ $show($value, $row) }}
                                            @endif
                                        </td>
                                    @endforeach
                                    <td data-label="{{ __('Change') }}" class="whitespace-nowrap px-4 py-2 text-right tabular-nums">
                                        @if (! $row->changed)
                                            <span class="text-xs text-ink-muted">{{ __('same') }}</span>
                                        @elseif ($row->change === null)
                                            <span class="font-medium text-amber-900">{{ $row->before === null ? __('sent now') : __('no longer sent') }}</span>
                                        @elseif ($row->as === 'share')
                                            <span class="font-medium text-amber-900">{{ __(':points points', ['points' => ($row->change > 0 ? '+' : '').round($row->change * 100, share_decimals($row->before, $row->after))]) }}</span>
                                        @else
                                            <span class="font-medium text-amber-900">{{ ($row->change > 0 ? '+' : '').money_text($row->change) }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="mt-2 max-w-4xl text-xs text-ink-muted">
                {{ __('Amounts are in :currency.', ['currency' => $after->currency]) }}
                {{ __('Only figures at least one of the two versions carries are listed. Some systems count what is owed on the day the report is made; there it can change though nothing in the month did. The console does not know who changed the books or why: ask :name.', ['name' => $institution->name]) }}
            </p>
        @endif

        <p class="no-print mt-4 flex flex-wrap gap-x-6 gap-y-1 text-sm">
            @foreach (collect([$before, $after])->unique('id') as $version)
                <a href="{{ route('body.institutions.monthly', array_filter(['institution' => $institution, 'period' => $period, 'version' => $version->is_current ? null : $version->sequence])) }}" class="text-accent underline-offset-2 hover:underline">{{ __('Open version :n in full', ['n' => $version->sequence]) }}</a>
            @endforeach
        </p>
    @endif

@endsection
