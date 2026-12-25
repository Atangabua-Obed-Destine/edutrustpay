@extends('layouts.console')

@php
    $words = institution_words();
    $of = $counted;
    $none = $of - $reached;
    $keep = $filter->query();
    $asked = array_filter(['school' => $chosen['school']?->uuid, 'by' => $chosen['by'], 'type' => $chosen['type']]);
    $day = fn ($on) => $on?->translatedFormat('j M Y');
    $mayWrite = auth()->user()->can('institution.note') && ! \App\Support\BodyContext::isImpersonating() && $writable->isNotEmpty();
    $unwritten = '<span class="text-xs italic text-ink-muted">'.e(__('none written')).'</span>';
    $writing = $errors->hasAny(['school', 'kind', 'noted_on', 'body']);
@endphp

@section('title', __('Visits and calls'))
@section('subtitle', __('What was written after each visit, call and meeting, for every :one', $words))

@section('header-actions')
    <x-print-button />
    <nav class="flex gap-1 text-sm">
        @foreach (['notes' => __('What was written'), 'schools' => __('Last contact with each :one', $words)] as $key => $label)
            <a href="{{ route('body.visits.index', $keep + ($key === 'notes' ? [] : ['view' => $key])) }}" @if ($view === $key) aria-current="page" @endif
               @class(['rounded px-2.5 py-1', 'bg-accent text-white' => $view === $key, 'text-ink-soft hover:bg-surface-sunk' => $view !== $key])>{{ $label }}</a>
        @endforeach
    </nav>
@endsection

@section('content')

    <x-institution-filter :filter="$filter" />

    @if ($institutions->isEmpty())
        <div class="rounded border border-dashed border-rule-strong bg-surface p-8 text-center text-sm text-ink-muted">{{ __('No :many are connected yet.', $words) }}</div>
    @else

    {{-- 1. WHO HAS NOT BEEN REACHED, in a sentence. --}}
    @if ($of > 0)
        <div class="mb-5 rounded border bg-surface px-4 py-3 text-sm {{ $none > 0 ? 'border-amber-300' : 'border-rule' }}">
            <p class="text-ink">
                <span class="font-semibold">{{ $none === 0
                    ? trans_choice('{1}The :one was visited, called or met :term.|[2,*]All :count :many were visited, called or met :term.', $of, $words + ['count' => $of, 'term' => $term->name])
                    : ($of === 1 ? __(':Term, no visit, call or meeting with this :one is written here.', $words + ['term' => $term->name])
                    : trans_choice('{1}:Term, 1 of :of :many has no visit, call or meeting written here.|[2,*]:Term, :count of :of :many have no visit, call or meeting written here.', $none, $words + ['count' => $none, 'of' => $of, 'term' => $term->name])) }}</span>
                {{ \App\Support\FigureAggregate::settingUpText($settingUp) }}
                @if ($none > 0 && $of > 1 && $view === 'notes')
                    <a href="{{ route('body.visits.index', $keep + ['view' => 'schools']) }}" class="no-print ml-1 font-medium text-accent underline-offset-2 hover:underline">{{ __('See which') }} →</a>
                @endif
            </p>
            <p class="mt-0.5 text-xs text-ink-muted">{{ __('Counted from :dates. A visit nobody wrote down is not counted.', ['dates' => $term->dates()]) }}</p>
        </div>
    @endif

    {{-- 2. WRITE ONE. --}}
    @if ($mayWrite)
        <details id="write" class="no-print mb-6 rounded border border-rule bg-surface" @if ($writing || request()->query('write')) open @endif>
            <summary class="cursor-pointer px-4 py-3 text-sm font-semibold text-accent">{{ __('Write a note on a visit or a call') }}</summary>
            <form method="POST" action="{{ route('body.visits.store') }}" class="grid gap-3 border-t border-rule p-4 text-sm sm:grid-cols-4">
                @csrf
                @php $about = old('school', request()->query('write') ?: $chosen['school']?->uuid); @endphp
                <div class="sm:col-span-2">
                    <label for="note-school" class="block text-xs text-ink-muted">{{ __('Which :one', $words) }}</label>
                    <select id="note-school" name="school" required class="mt-1 w-full rounded border border-rule-strong bg-surface py-1.5 text-sm">
                        @if ($writable->count() > 1)<option value="">{{ __('Choose') }}</option>@endif
                        @foreach ($writable as $i)
                            <option value="{{ $i->uuid }}" @selected($about === $i->uuid)>{{ $i->name }}</option>
                        @endforeach
                    </select>
                    @error('school')<p class="mt-1 text-xs text-rose-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="note-kind" class="block text-xs text-ink-muted">{{ __('What it was') }}</label>
                    <select id="note-kind" name="kind" class="mt-1 w-full rounded border border-rule-strong bg-surface py-1.5 text-sm">
                        @foreach (\App\Models\InstitutionNote::KINDS as $key => $label)
                            <option value="{{ $key }}" @selected(old('kind', 'visit') === $key)>{{ __($label) }}</option>
                        @endforeach
                    </select>
                    @error('kind')<p class="mt-1 text-xs text-rose-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="note-date" class="block text-xs text-ink-muted">{{ __('When') }}</label>
                    <input id="note-date" type="date" name="noted_on" required value="{{ old('noted_on', local_today()->toDateString()) }}" max="{{ local_today()->toDateString() }}" class="mt-1 w-full rounded border border-rule-strong bg-surface px-2 py-1.5 text-sm">
                    @error('noted_on')<p class="mt-1 text-xs text-rose-700">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-4">
                    <label for="note-body" class="block text-xs text-ink-muted">{{ __('What happened, and what was agreed') }}</label>
                    <textarea id="note-body" name="body" rows="4" required minlength="3" maxlength="5000" class="mt-1 w-full rounded border border-rule-strong bg-surface px-2 py-1.5 text-sm">{{ old('body') }}</textarea>
                    @error('body')<p class="mt-1 text-xs text-rose-700">{{ $message }}</p>@enderror
                </div>
                <div class="flex flex-wrap items-center gap-3 sm:col-span-4">
                    <button type="submit" class="rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white hover:opacity-90">{{ __('Save note') }}</button>
                    <p class="text-xs text-ink-muted">{{ __('It is kept with your name on the :one\'s own page too, and never deleted.', $words) }}</p>
                </div>
            </form>
        </details>
    @endif

    @if ($view === 'schools')

        {{-- 3a. EVERY SCHOOL: the ones nobody has reached this term first. --}}
        <div class="overflow-x-auto rounded border border-rule">
            <table class="stack min-w-full divide-y divide-rule text-sm">
                <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                    <tr>
                        <th class="px-4 py-2 font-semibold">{{ __(':One', $words) }}</th>
                        <th class="px-4 py-2 font-semibold">{{ __('Last visit') }}</th>
                        <th class="px-4 py-2 font-semibold">{{ __('Last call or meeting') }}</th>
                        <th class="px-4 py-2 font-semibold">{{ \Illuminate\Support\Str::ucfirst($term->name) }}</th>
                        <th class="no-print px-4 py-2"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-rule bg-surface">
                    @foreach ($rows as $row)
                        <tr class="align-top">
                            <td class="px-4 py-2">
                                <a href="{{ route('body.institutions.show', $row->institution) }}#notes" class="font-medium text-ink hover:underline">{{ $row->institution->name }}</a>
                                <x-who-to-call :institution="$row->institution" />
                            </td>
                            <td data-label="{{ __('Last visit') }}" class="px-4 py-2 text-ink-soft">{!! $row->visit ? e($day($row->visit)) : $unwritten !!}</td>
                            <td data-label="{{ __('Last call or meeting') }}" class="px-4 py-2 text-ink-soft">{!! $row->call ? e($day($row->call)) : $unwritten !!}</td>
                            <td data-label="{{ \Illuminate\Support\Str::ucfirst($term->name) }}" class="px-4 py-2">
                                @if ($row->reached)<span class="text-emerald-700">{{ trans_choice('{1}once|{2}twice|[3,*]:count times', $row->this_term, ['count' => $row->this_term]) }}</span>
                                @elseif (! $row->counted)<span class="text-xs italic text-ink-muted">{{ __('still being set up') }}</span>
                                @else<span class="rounded bg-amber-100 px-1.5 py-0.5 text-xs font-semibold text-amber-900">{{ __('none :term', ['term' => $term->name]) }}</span>@endif
                            </td>
                            <td class="no-print px-4 py-2 sm:text-right">
                                @if ($row->latest)<a href="{{ route('body.visits.index', ['school' => $row->institution->uuid]) }}" class="mr-3 text-xs font-medium text-ink-soft hover:underline">{{ __('Read') }}</a>@endif
                                @if ($mayWrite)<a href="{{ route('body.visits.index', $keep + ['view' => 'schools', 'write' => $row->institution->uuid]) }}#write" class="whitespace-nowrap text-xs font-medium text-accent hover:underline">{{ __('Write a note') }}</a>@endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

    @else

        {{-- 3b. WHAT WAS WRITTEN, newest first. --}}
        <form method="GET" class="{{ $asked ? '' : 'no-print ' }}mb-4 flex flex-wrap items-end gap-3 text-sm">
            @foreach ($keep as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
            @if ($institutions->count() > 1)
                <div class="max-w-full">
                    <label for="school" class="block text-xs font-medium text-ink-muted">{{ __(':One', $words) }}</label>
                    <select id="school" name="school" onchange="this.form.submit()" class="mt-1 w-full max-w-72 rounded border border-rule-strong bg-surface py-1.5 text-sm">
                        <option value="">{{ __('All') }}</option>
                        @foreach ($institutions as $i)
                            <option value="{{ $i->uuid }}" @selected($chosen['school']?->id === $i->id)>{{ $i->name }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
            @if ($authors->isNotEmpty())
                <div>
                    <label for="by" class="block text-xs font-medium text-ink-muted">{{ __('Written by') }}</label>
                    <select id="by" name="by" onchange="this.form.submit()" class="mt-1 rounded border border-rule-strong bg-surface py-1.5 text-sm">
                        <option value="">{{ __('Everyone') }}</option>
                        @foreach ($authors as $id => $name)
                            <option value="{{ $id }}" @selected($chosen['by'] === (int) $id)>{{ $name }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
            <div>
                <label for="type" class="block text-xs font-medium text-ink-muted">{{ __('What') }}</label>
                <select id="type" name="type" onchange="this.form.submit()" class="mt-1 rounded border border-rule-strong bg-surface py-1.5 text-sm">
                    <option value="">{{ __('Everything') }}</option>
                    @foreach (\App\Models\InstitutionNote::KINDS as $key => $label)
                        <option value="{{ $key }}" @selected($chosen['type'] === $key)>{{ __($label) }}</option>
                    @endforeach
                </select>
            </div>
            <noscript><button type="submit" class="rounded border border-rule-strong px-3 py-1.5">{{ __('Show') }}</button></noscript>
            @if ($asked)<a href="{{ route('body.visits.index', $keep) }}" class="py-1.5 text-ink-muted hover:underline">{{ __('Clear') }}</a>@endif
        </form>

        @if ($notes->isEmpty())
            <p class="rounded border border-dashed border-rule-strong bg-surface px-4 py-6 text-center text-sm italic text-ink-muted">{{ $asked || $keep ? __('Nothing was written that matches.') : ($mayWrite ? __('No notes yet. Write one after each visit or call, so everyone sees what was already asked.') : __('No notes yet.')) }}</p>
        @else
            <ul class="divide-y divide-rule rounded border border-rule bg-surface">
                @foreach ($notes as $note)
                    <li class="px-4 py-3 text-sm">
                        <p class="flex flex-wrap items-baseline gap-x-2 text-xs text-ink-muted">
                            <a href="{{ route('body.institutions.show', $note->institution) }}#notes" class="text-sm font-semibold text-ink hover:underline">{{ $note->institution->name }}</a>
                            <span><span class="font-semibold text-ink-soft">{{ $day($note->noted_on) }}</span> · {{ $note->kindLabel() }} · {{ $note->author?->name ?? __('someone') }}</span>
                        </p>
                        <p class="mt-1 max-w-4xl whitespace-pre-line break-words text-ink-soft">{{ $note->body }}</p>
                    </li>
                @endforeach
            </ul>
            <div class="mt-4 text-sm">{{ $notes->links() }}</div>
        @endif
    @endif

    @endif
@endsection
