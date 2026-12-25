@extends('layouts.console')

@section('title', __(':name staff list', ['name' => $institution->name]))
@section('subtitle', period_text($period))

@section('header-actions')
    <x-print-button />
    @if ($staff)
        <a href="{{ route('body.institutions.staff.xlsx', ['institution' => $institution, 'period' => $period]) }}"
           class="no-print inline-flex items-center gap-1.5 rounded border border-rule-strong px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">{{ __('Download for Excel') }}</a>
    @endif
    <x-month-picker :period="$period" :options="$months" />
@endsection

@section('content')

    <x-breadcrumb :items="[__('All :many', ['many' => institution_words()['many']]) => route('body.institutions.index'), $institution->name => route('body.institutions.show', ['institution' => $institution, 'period' => $period]), __('Staff list') => null]" />

    @if (! $staff)
        <div class="rounded border border-dashed border-rule-strong bg-surface p-8 text-center">
            <p class="text-sm font-medium text-ink">{{ __(':name has not sent a staff list for :month', ['name' => $institution->name, 'month' => period_text($period)]) }}</p>
            <p class="mx-auto mt-1 max-w-xl text-sm text-ink-muted">
                {{ $months->isEmpty()
                    ? __('Its system does not send its staff yet. That does not mean it has none.')
                    : __('Choose another month above; the newest list is for :month.', ['month' => period_text($months->first())]) }}
            </p>
        </div>
    @else
        <p class="mb-4 max-w-3xl text-sm text-ink-soft">
            {{ __('Who was on the :one\'s books at the end of :month, as its own system records them: staff number, name, department and post. Never pay. Opening this list is recorded.', institution_words_for($institution->type ?? null) +  ['month' => period_text($period)]) }}
        </p>

        <div class="mb-6 grid gap-4 sm:grid-cols-3">
            @foreach ([
                [__('Staff'), number_format((int) $staff['total'])],
                [__('Departments'), number_format(collect($staff['by_department'])->whereNotNull('name')->count())],
                [__('Posts'), number_format(collect($staff['by_designation'])->whereNotNull('name')->count())],
            ] as [$label, $value])
                <div class="rounded border border-rule bg-surface p-4">
                    <p class="text-xs uppercase tracking-wide text-ink-muted">{{ $label }}</p>
                    <p class="mt-1 text-xl font-semibold tabular-nums">{{ $value }}</p>
                </div>
            @endforeach
        </div>

        {{-- WHO CAME AND WHO WENT, since the list before this one. --}}
        @if ($changes)
            @php
                $since = period_text($comparedWith);
                $new = count($changes->new);
                $gone = count($changes->gone);
                $skipped = $comparedWith < \App\Services\PeopleService::monthsBack($period, 1);
            @endphp
            <section class="mb-6 rounded border border-rule bg-surface px-4 py-3 text-sm">
                <h2 class="font-semibold text-ink">{{ __('Since :month', ['month' => $since]) }}</h2>
                @if ($new + $gone === 0)
                    <p class="mt-1 text-ink-soft">{{ __('The same people. Nobody is new and nobody is gone.') }}</p>
                @else
                    <p class="mt-1 text-ink-soft">
                        @if ($new > 0)<a href="{{ route('body.institutions.staff', ['institution' => $institution, 'period' => $period, 'only' => 'new']) }}" class="font-medium text-ink underline underline-offset-2">{{ trans_choice('{1}1 person is new|[2,*]:count people are new', $new, ['count' => $new]) }}</a>{{ __(', marked in the list below.') }}
                        @else{{ __('Nobody is new.') }}@endif
                        {{ $gone > 0 ? trans_choice('{1}1 person is gone:|[2,*]:count people are gone:', $gone, ['count' => $gone]) : __('Nobody is gone.') }}
                    </p>
                    @if ($gone > 0)
                        <ul class="mt-2 grid gap-x-6 gap-y-1 sm:grid-cols-2">
                            @foreach ($changes->gone as $person)
                                <li><span class="font-medium text-ink">{{ $person['name'] }}</span>
                                    <span class="text-xs text-ink-muted">{{ collect([$person['number'] ?? null, $person['designation'] ?? null, $person['department'] ?? null])->filter()->implode(' · ') }}</span></li>
                            @endforeach
                        </ul>
                    @endif
                @endif
                <p class="mt-2 text-xs text-ink-muted">
                    @if ($skipped){{ __('No list came for the months between, so this is compared with the last one before them.') }}@endif
                    {{ __('People are matched by staff number, or by name. A new name can also be the same person written another way, so ask before drawing a conclusion.') }}
                </p>
            </section>
        @else
            <p class="mb-6 text-sm text-ink-muted">{{ __('This is the first staff list it sent, so there is nothing to say who is new or gone.') }}</p>
        @endif

        @php $filtered = $onlyNew || $filters['q'] !== '' || $filters['department'] !== '' || $filters['designation'] !== ''; @endphp
        <form method="GET" class="{{ $filtered ? '' : 'no-print ' }}mb-4 flex flex-wrap items-end gap-3 rounded border border-rule bg-surface px-4 py-3">
            <input type="hidden" name="period" value="{{ $period }}">
            <div class="min-w-48 flex-1">
                <label for="q" class="block text-xs font-medium text-ink-muted">{{ __('Search') }}</label>
                <input type="search" id="q" name="q" value="{{ $filters['q'] }}" placeholder="{{ __('A name or a staff number') }}"
                       class="mt-1 w-full rounded border border-rule-strong bg-surface px-2 py-1.5 text-sm">
            </div>
            @foreach (['department' => [__('Department'), $departments], 'designation' => [__('Post'), $designations]] as $key => [$label, $options])
                <div>
                    <label for="{{ $key }}" class="block text-xs font-medium text-ink-muted">{{ $label }}</label>
                    <select id="{{ $key }}" name="{{ $key }}" class="mt-1 max-w-56 rounded border border-rule-strong bg-surface py-1.5 text-sm">
                        <option value="">{{ __('All') }}</option>
                        @foreach ($options->filter() as $option)
                            <option value="{{ $option }}" @selected($filters[$key] === $option)>{{ $option }}</option>
                        @endforeach
                    </select>
                </div>
            @endforeach
            <button type="submit" class="rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white">{{ __('Show') }}</button>
            @if ($filtered)
                <a href="{{ route('body.institutions.staff', ['institution' => $institution, 'period' => $period]) }}" class="py-1.5 text-sm text-ink-muted hover:underline">{{ __('Clear') }}</a>
            @endif
        </form>

        <div class="overflow-x-auto rounded border border-rule">
            <table class="stack min-w-full divide-y divide-rule text-sm">
                <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                    <tr>
                        <th class="px-4 py-2 font-semibold">{{ __('Name') }}</th>
                        <th class="px-4 py-2 font-semibold">{{ __('Staff number') }}</th>
                        <th class="px-4 py-2 font-semibold">{{ __('Department') }}</th>
                        <th class="px-4 py-2 font-semibold">{{ __('Post') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-rule bg-surface">
                    @forelse ($people as $person)
                        <tr>
                            <td class="px-4 py-2 font-medium text-ink">{{ $person['name'] }}@if ($person['new']) <span class="ml-1 rounded bg-accent-soft px-1.5 py-0.5 text-xs font-semibold text-accent" title="{{ __('Not on the list for :month', ['month' => period_text($comparedWith)]) }}">{{ __('new') }}</span>@endif</td>
                            <td data-label="{{ __('Staff number') }}" class="whitespace-nowrap px-4 py-2 {{ $person['number'] ? 'text-ink-soft' : 'italic text-ink-muted' }}"><span class="{{ $person['number'] ? 'font-mono text-xs' : '' }}">{{ $person['number'] ?? __('none') }}</span></td>
                            <td data-label="{{ __('Department') }}" class="px-4 py-2 text-ink-soft"><span class="{{ $person['department'] ? '' : 'italic text-ink-muted' }}">{{ $person['department'] ?? __('not recorded') }}</span></td>
                            <td data-label="{{ __('Post') }}" class="px-4 py-2 text-ink-soft"><span class="{{ $person['designation'] ? '' : 'italic text-ink-muted' }}">{{ $person['designation'] ?? __('not recorded') }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="px-4 py-6 text-center text-sm italic text-ink-muted">{{ __('Nobody matches.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <p class="mt-2 text-xs text-ink-muted">
            {{ trans_choice('{0}Showing none of :total.|{1}Showing 1 of :total.|[2,*]Showing :count of :total.', $people->count(), ['count' => $people->count(), 'total' => (int) $staff['total']]) }}
            {{ __('"Not recorded" means the :one has not filled it in on its own system.', institution_words_for($institution->type ?? null)) }}
        </p>
    @endif

@endsection
