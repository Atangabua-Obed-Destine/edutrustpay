@extends('layouts.console')

@section('title', __('To look into'))
@section('subtitle', __('What the system noticed and cannot explain, most serious first'))

@section('header-actions')
    <x-print-button />
    <nav class="flex flex-wrap gap-1 text-sm">
        @foreach ([\App\Models\Finding::OPEN => __('Open'), 'waiting' => __('Asked, waiting'), \App\Models\Finding::EXPLAINED => __('Explained'), \App\Models\Finding::ACCEPTED => __('Accepted'), 'all' => __('All')] as $key => $label)
            <a href="{{ route('body.findings.index', array_filter(['status' => $key, 'institution' => $school?->uuid, 'rule' => $kind]) + $filter->query()) }}"
               @class([
                   'rounded px-2.5 py-1',
                   'bg-accent text-white' => $status === $key,
                   'text-ink-soft hover:bg-surface-sunk' => $status !== $key,
               ])>
                {{ $label }}@isset($counts[$key]) <span class="opacity-60">{{ $counts[$key] }}</span> @endisset
            </a>
        @endforeach
    </nav>
@endsection

@section('content')

    <x-institution-filter :filter="$filter" />

    @if ($institutions->count() > 1 || $kinds->count() > 1 || $kind)
        <form method="GET" class="no-print mb-4 flex flex-wrap items-center gap-2 text-sm">
            <input type="hidden" name="status" value="{{ $status }}">
            @foreach ($filter->query() as $name => $value)
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endforeach
            @if ($institutions->count() > 1)
                <label for="institution" class="text-ink-muted">{{ __(':One', institution_words()) }}</label>
                <select id="institution" name="institution" onchange="this.form.submit()" class="max-w-full rounded border border-rule-strong bg-surface px-2 py-1.5 text-sm">
                    <option value="">{{ __('All :many', institution_words()) }}</option>
                    @foreach ($institutions as $option)
                        <option value="{{ $option->uuid }}" @selected($school?->uuid === $option->uuid)>{{ $option->name }}</option>
                    @endforeach
                </select>
            @endif
            @if ($kinds->count() > 1 || $kind)
                <label for="rule" class="text-ink-muted">{{ __('About') }}</label>
                <select id="rule" name="rule" onchange="this.form.submit()" class="max-w-full rounded border border-rule-strong bg-surface px-2 py-1.5 text-sm">
                    <option value="">{{ __('Every kind of question') }}</option>
                    @foreach ($kinds as $code => $label)
                        <option value="{{ $code }}" @selected($kind === $code)>{{ $label }}</option>
                    @endforeach
                </select>
            @endif
        </form>
    @endif

    @if ($hidden > 0)
        @include('body.partials.finding-hidden', ['hidden' => $hidden])
    @endif

    @if ($findings->isEmpty())
        <p class="rounded border border-rule bg-surface px-4 py-3 text-sm text-ink-muted">
            {{ match (true) {
                $hidden > 0 => __('Nothing else is open.'),
                $status === 'waiting' => __('No question is waiting for a reply. When you have asked somebody about one, record it on its own page and it is listed here.'),
                default => __('Nothing here.'),
            } }}
        </p>
    @else
        @php
            // Already put to somebody: still open, but listed apart from what nobody has raised yet.
            // The controller has them in this order already, over all the pages.
            [$asked, $fresh] = $status === \App\Models\Finding::OPEN ? $groups->partition(fn ($group) => $group->waiting)->all() : [collect(), $groups];
        @endphp
        <p class="mb-3 text-sm text-ink-muted">{{ auth()->user()->can('finding.resolve')
            ? __('These are questions to ask, not proof of anything. Open one to read it, and answer it once you know what happened. Each one is :a_one and a kind of question; it may cover several months.', institution_words())
            : __('These are questions to ask, not proof of anything. Open one to read it. Each one is :a_one and a kind of question; it may cover several months.', institution_words()) }}</p>
        <div class="space-y-2">
            @foreach ($fresh as $group)
                @include('body.partials.finding-compact', ['group' => $group])
            @endforeach
        </div>

        @if ($asked->isNotEmpty())
            <h2 class="mb-2 mt-6 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('Asked, waiting for the reply (:count)', ['count' => $askedCount]) }}</h2>
            <div class="space-y-2">
                @foreach ($asked as $group)
                    @include('body.partials.finding-compact', ['group' => $group])
                @endforeach
            </div>
        @endif

        <div class="mt-5">{{ $findings->links() }}</div>
    @endif

@endsection
