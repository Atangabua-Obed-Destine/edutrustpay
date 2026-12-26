@extends('layouts.console')

@php
    use App\Http\Controllers\Body\PeopleController;

    $month = period_text($period);
    $words = institution_words();
    $keep = ['period' => $period] + $filter->query();
    $asked = array_filter(['q' => $filters['q'], 'mark' => $filters['mark'], 'school' => $filters['school']?->uuid, 'order' => $filters['order'] === 'school' ? 'school' : '']);
    $filtered = $filters['q'] !== '' || $filters['mark'] !== '' || $filters['school'];
@endphp

@section('title', __('All staff'))
@section('subtitle', __('Every :one\'s staff list for :month, in one', $words + ['month' => $month]))

@section('header-actions')
    <x-print-button />
    @if ($total > 0)
        <a href="{{ route('body.people.staff.export', $keep + $asked) }}"
           class="no-print inline-flex items-center gap-1.5 rounded border border-rule-strong px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">{{ __('Download for Excel') }}</a>
    @endif
    <x-month-picker :period="$period" />
@endsection

@section('content')
<div class="print-wide print-read">

    <p class="mb-4 max-w-3xl text-sm text-ink-soft">
        {{ __('Who was on the staff at the end of :month, as each :one\'s own system records them: staff number, name, department and post. Never pay. Opening this list is recorded.', $words + ['month' => $month]) }}
    </p>

    <x-institution-filter :filter="$filter" />

    @if ($institutions->isEmpty())
        <div class="rounded border border-dashed border-rule-strong bg-surface p-8 text-center text-sm text-ink-muted">{{ __('No :many are connected yet.', $words) }}</div>
    @elseif ($sent === 0)
        <div class="rounded border border-dashed border-rule-strong bg-surface p-8 text-center">
            <p class="text-sm font-medium text-ink">{{ __('No :one has sent a staff list for :month', $words + ['month' => $month]) }}</p>
            <p class="mx-auto mt-1 max-w-xl text-sm text-ink-muted">{{ __('That does not mean they have no staff. Choose another month above.') }}</p>
        </div>
    @else
        <p class="mb-3 text-sm text-ink">
            <span class="font-semibold tabular-nums">{{ trans_choice('{0}No name|{1}1 name|[2,*]:n names', $total, ['n' => count_text($total)]) }}</span>
            {{ $sent === $counted && $settingUp->isEmpty()
                ? trans_choice('{1}on the list of the one :one here.|[2,*]on the lists of all :count :many.', $sent, $words + ['count' => $sent])
                : __('on the lists of :from of :of :many.', institution_words_of($counted, $words) + ['from' => $sent, 'of' => $counted]) }}
            @if ($settingUp->isNotEmpty())<span class="text-ink-soft">{{ \App\Support\FigureAggregate::settingUpText($settingUp->count()) }} {{ __('Not counted here: :names.', ['names' => $settingUp->pluck('name')->implode(', ')]) }}</span>@endif
        </p>
        @if ($missing->isNotEmpty())
            <details class="mb-4 rounded border border-amber-300 bg-amber-50 px-4 py-3 text-sm">
                <summary class="cursor-pointer font-medium text-amber-900">{{ trans_choice('{1}1 :one sent no staff list for :month, so its people are not here|[2,*]:count :many sent no staff list for :month, so their people are not here', $missing->count(), $words + ['count' => $missing->count(), 'month' => $month]) }}</summary>
                <ul class="mt-2 grid gap-x-6 gap-y-1 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($missing as $i)
                        <li><a href="{{ route('body.institutions.staff', $i) }}" class="text-ink hover:underline">{{ $i->name }}</a></li>
                    @endforeach
                </ul>
                <p class="mt-2 text-xs text-ink-soft">{{ __('Open one to see the last list it did send.') }}</p>
            </details>
        @endif

        {{-- Printed only when it narrows the list, so the paper says what was searched for. --}}
        <form method="GET" class="{{ $filtered ? '' : 'no-print ' }}mb-4 flex flex-wrap items-end gap-3 rounded border border-rule bg-surface px-4 py-3">
            @foreach ($keep as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
            <div class="min-w-52 flex-1">
                <label for="q" class="block text-xs font-medium text-ink-muted">{{ __('Search') }}</label>
                <input type="search" id="q" name="q" value="{{ $filters['q'] }}" maxlength="100" placeholder="{{ __('A name, staff number, post or department') }}"
                       class="mt-1 w-full rounded border border-rule-strong bg-surface px-2 py-1.5 text-sm">
            </div>
            @if ($institutions->count() > 1)
                <div class="max-w-full">
                    <label for="school" class="block text-xs font-medium text-ink-muted">{{ __(':One', $words) }}</label>
                    <select id="school" name="school" class="mt-1 w-full max-w-64 rounded border border-rule-strong bg-surface py-1.5 text-sm">
                        <option value="">{{ __('All') }}</option>
                        @foreach ($institutions as $i)
                            <option value="{{ $i->uuid }}" @selected($filters['school']?->id === $i->id)>{{ $i->name }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
            @if ($names->count() > 1)
                <div class="max-w-full">
                    <label for="mark" class="block text-xs font-medium text-ink-muted">{{ __('Worth checking') }}</label>
                    <select id="mark" name="mark" class="mt-1 w-full max-w-72 rounded border border-rule-strong bg-surface py-1.5 text-sm">
                        <option value="">{{ __('everyone') }}</option>
                        @foreach (PeopleController::marksOffered() as $key => $label)
                            <option value="{{ $key }}" @selected($filters['mark'] === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="order" class="block text-xs font-medium text-ink-muted">{{ __('In order') }}</label>
                    <select id="order" name="order" class="mt-1 rounded border border-rule-strong bg-surface py-1.5 text-sm">
                        <option value="name">{{ __('by name') }}</option>
                        <option value="school" @selected($filters['order'] === 'school')>{{ __('by :one', $words) }}</option>
                    </select>
                </div>
            @endif
            <button type="submit" class="rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white">{{ __('Show') }}</button>
            @if ($asked)
                <a href="{{ route('body.people.staff', $keep) }}" class="py-1.5 text-sm text-ink-muted hover:underline">{{ __('Clear') }}</a>
            @endif
        </form>

        @if ($names->count() > 1)
            <div class="mb-4 max-w-3xl text-sm text-ink-soft">
                @if ($worth > 0)
                    <p><a href="{{ route('body.people.staff', $keep + ['mark' => 'both']) }}" class="font-medium text-ink underline underline-offset-2">{{ trans_choice('{1}1 person is on two or more lists with the same name and number|[2,*]:n people are on two or more lists with the same name and number', $worth, ['n' => count_text($worth)]) }}</a>.</p>
                @endif
                <p>{{ __('What is marked here is a question to ask, not an accusation: a person can rightly work at two :many. The same name alone proves little, because two people can share a name.', $words) }}</p>
            </div>
        @endif

        <div class="overflow-x-auto rounded border border-rule">
            <table class="stack min-w-full divide-y divide-rule text-sm">
                <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                    <tr>
                        <th class="px-4 py-2 font-semibold">{{ __('Name') }}</th>
                        <th class="px-4 py-2 font-semibold">{{ __('Staff number') }}</th>
                        <th class="px-4 py-2 font-semibold">{{ __('Post') }}</th>
                        <th class="px-4 py-2 font-semibold">{{ __('Department') }}</th>
                        <th class="px-4 py-2 font-semibold">{{ __(':One', $words) }}</th>
                        @if ($names->count() > 1)<th class="px-4 py-2 font-semibold">{{ __('Worth checking') }}</th>@endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-rule bg-surface">
                    @php $none = '<span class="text-xs italic text-ink-muted">'.e(__('not recorded')).'</span>'; @endphp
                    @forelse ($list as $person)
                        <tr class="align-top">
                            <td class="px-4 py-2 font-medium text-ink">{{ $person->name }}</td>
                            <td data-label="{{ __('Staff number') }}" class="px-4 py-2 text-ink-soft">{!! $person->number === null ? $none : '<span class="font-mono text-xs">'.e($person->number).'</span>' !!}</td>
                            <td data-label="{{ __('Post') }}" class="px-4 py-2 text-ink-soft">{!! $person->designation === null ? $none : e($person->designation) !!}</td>
                            <td data-label="{{ __('Department') }}" class="px-4 py-2 text-ink-soft">{!! $person->department === null ? $none : e($person->department) !!}</td>
                            <td data-label="{{ __(':One', $words) }}" class="px-4 py-2"><a href="{{ route('body.institutions.staff', ['institution' => $uuids[$person->institution_id], 'period' => $period]) }}" class="text-ink hover:underline">{{ $names[$person->institution_id] }}</a></td>
                            @if ($names->count() > 1)
                                <td class="px-4 py-2 text-xs">
                                    @foreach ($marks[$person->id] ?? [] as $mark)
                                        <span @class(['mb-0.5 block', 'text-ink-muted' => $mark->kind === 'name', 'w-fit rounded bg-amber-100 px-1.5 py-0.5 font-medium text-amber-900' => $mark->kind === 'both', 'text-amber-800' => $mark->kind === 'number'])>{{ PeopleController::markText($mark) }}</span>
                                    @endforeach
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-4 py-6 text-center text-sm italic text-ink-muted">{{ $filtered ? __('Nobody matches. If you know the person works at one of the :many that sent no list, look at its last list instead.', $words) : __('These lists hold nobody.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-3 text-sm">
            @if ($list->hasPages()){{ $list->links() }}
            @elseif ($filtered && $list->total() > 0)<p class="text-xs text-ink-muted">{{ trans_choice('{1}1 name found.|[2,*]:n names found.', $list->total(), ['n' => count_text($list->total())]) }}</p>@endif
        </div>
    @endif
</div>
@endsection
