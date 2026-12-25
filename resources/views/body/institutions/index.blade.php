@extends('layouts.console')

@section('title', __('All :many', ['many' => institution_words()['many']]))
@section('subtitle', $filter->isOn()
    ? __(':count of :total :many', ['count' => $institutions->count(), 'total' => $filter->total()] + institution_words_of($filter->total()))
    : trans_choice('{1}1 :one|[2,*]:count :many', $institutions->count(), ['count' => $institutions->count()] + institution_words()))

@section('header-actions')
    @can('institution.create')
        <a href="{{ route('body.manage.institutions.create') }}"
           class="rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white hover:opacity-90">
            {{ __('Add :a_one', institution_words()) }}
        </a>
    @endcan
@endsection

@php
    // Where every institution sits in the same place, a column saying so is noise.
    $showPart = $institutions->pluck('body_id')->unique()->count() > 1;
    $mayCall = auth()->user()->can('institution.contact') || auth()->user()->can('institution.update');
    $badge = [
        'good' => 'text-emerald-700',
        'warn' => 'rounded bg-amber-100 px-1.5 py-0.5 font-semibold text-amber-900',
        'bad' => 'rounded bg-rose-100 px-1.5 py-0.5 font-semibold text-rose-800',
        'muted' => 'text-ink-muted',
    ];

    // The page in a sentence, counted from the same states the rows show.
    $of = $states->countBy(fn ($state) => $state->key);
    $expected = $states->filter(fn ($state) => ! in_array($state->key, [\App\Support\ReportingState::OFF, \App\Support\ReportingState::NOT_LIVE], true))->count();
    $sum = collect([
        [$of->get('late', 0), '{1}1 has a month missing|[2,*]:count have a month missing'],
        [$of->get('never', 0), '{1}1 has not sent anything yet|[2,*]:count have not sent anything yet'],
        [$of->get('due', 0), '{1}1 has a month that is not late yet|[2,*]:count have a month that is not late yet'],
    ])->filter(fn ($part) => $part[0] > 0)->map(fn ($part) => trans_choice($part[1], $part[0], ['count' => $part[0]]))->implode('; ');
@endphp

@section('content')

    <x-institution-filter :filter="$filter" />

    {{-- One school alone needs no count: its own row says it. --}}
    @if ($expected > 1)
        <p class="mb-4 text-sm text-ink-soft">
            {{ __(':count of :total :many are up to date.', ['count' => $of->get('up_to_date', 0), 'total' => $expected] + institution_words()) }}
            @if ($sum !== '') {{ \Illuminate\Support\Str::ucfirst($sum) }}. @endif
        </p>
    @endif

    {{-- Printed on its side: upright, a long name was broken over five lines. --}}
    <div class="print-wide print-read overflow-x-auto rounded border border-rule">
        <table class="stack min-w-full divide-y divide-rule text-sm">
            <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                <tr>
                    <th class="px-4 py-2 font-semibold">{{ \Illuminate\Support\Str::ucfirst(institution_words()['one']) }}</th>
                    <th class="px-4 py-2 font-semibold">{{ \App\Support\Sector::isBusiness() ? __('Sending') : __('Its monthly reports') }}</th>
                    <th class="px-4 py-2 font-semibold">{{ __('Latest month') }}</th>
                    @if ($showPart)
                        <th class="px-4 py-2 font-semibold">{{ __('Part of') }}</th>
                    @endif
                    <th class="px-4 py-2 font-semibold">{{ __('Type') }}</th>
                    <th class="px-4 py-2 font-semibold">{{ __('Parts sent') }}</th>
                    <th class="px-4 py-2 font-semibold">{{ \App\Support\Sector::isHealth() ? __('Its system') : __('Accounting system') }}</th>
                    <th class="px-4 py-2"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-rule bg-surface">
                @foreach ($institutions as $institution)
                    @php $state = $states[$institution->id]; @endphp
                    <tr class="align-top">
                        <td class="px-4 py-2">
                            <a href="{{ route('body.institutions.show', $institution) }}"
                               class="font-medium text-ink hover:underline">{{ $institution->name }}</a>
                            @if ($institution->city)
                                <span class="block text-xs text-ink-muted">{{ $institution->city }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-2">
                            <span class="text-xs {{ $badge[$state->tone] }}"
                                  @if ($state->key === \App\Support\ReportingState::OFF) title="{{ __('Switched off: not expected to report, and left out of the Overview\'s counts.') }}" @endif>{{ $state->text }}</span>
                            @if ($state->needsACall())
                                {{-- Whom to ring about it, here and not seven clicks away. --}}
                                <x-who-to-call :institution="$institution" class="mt-1" />
                                @if ($mayCall && ! $institution->contact_phone)
                                    <a href="{{ route('body.institutions.show', $institution) }}#contact" class="block text-xs text-accent underline-offset-2 hover:underline">{{ __('Add a number') }}</a>
                                @endif
                                <span class="mt-0.5 block text-xs text-ink-muted">{{ $state->inTouchText() ?? __('Its computer has never been in touch.') }}</span>
                            @endif
                        </td>
                        <td class="whitespace-nowrap px-4 py-2 text-ink-muted" data-label="{{ __('Latest month') }}">{{ $institution->last_period_received ? period_text($institution->last_period_received) : __('none yet') }}</td>
                        @if ($showPart)
                            <td class="px-4 py-2 text-ink-muted" data-label="{{ __('Part of') }}">{{ $institution->body->name }}</td>
                        @endif
                        <td class="px-4 py-2 text-ink-muted" data-label="{{ __('Type') }}">{{ \App\Support\InstitutionType::shortLabel($institution->type) }}</td>
                        <td class="px-4 py-2 text-ink-muted tabular-nums" data-label="{{ __('Parts sent') }}" title="{{ __('Parts of the monthly report it sends, of those that apply to it. See What :many send.', institution_words()) }}">
                            {{ $institution->capabilities->whereNotNull('first_seen_at')->count() }} / {{ count($institution->applicableCapabilities()) }}
                        </td>
                        <td class="stack-skip px-4 py-2 text-ink-muted">{{ $institution->system }}</td>
                        <td class="px-4 py-2 text-right">@canany(['institution.update', 'capability.declare', 'credential.view'])<a href="{{ route('body.manage.institutions.show', $institution) }}" class="whitespace-nowrap text-xs font-medium text-ink-soft hover:underline">{{ __('Set up') }}</a>@endcanany</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

@endsection
