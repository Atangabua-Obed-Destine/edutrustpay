@extends('layouts.console')

@section('title', __('Rules'))
@section('subtitle', $school ? __('What your :one is expected to follow.', institution_words()) : __('What your :many are expected to follow.', institution_words()))

@section('header-actions')
    @can('compliance.manage')
        <a href="{{ route('body.compliance.regulations.create', ['type' => \App\Models\Regulation::ATTESTATION]) }}"
           class="rounded border border-rule-strong px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">
            {{ __('New rule, confirmed by a person') }}
        </a>
        @if ($feeSchedules)
            <a href="{{ route('body.compliance.regulations.create') }}"
               class="rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white hover:opacity-90">
                {{ __('New fee schedule') }}
            </a>
        @endif
    @endcan
@endsection

@section('content')

    <x-breadcrumb :items="[__('Compliance') => route('body.compliance.index'), __('Rules') => null]" />

    @if ($regulations->isEmpty())
        <p class="rounded border border-rule bg-surface px-4 py-3 text-sm text-ink-muted">{{ __('No rules yet.') }}</p>
    @else
        <div class="overflow-x-auto rounded border border-rule">
            <table class="stack min-w-full divide-y divide-rule text-sm">
                <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                    <tr>
                        <th class="px-4 py-2 font-semibold">{{ __('Rule') }}</th>
                        <th class="px-4 py-2 font-semibold">{{ __('Area') }}</th>
                        <th class="px-4 py-2 font-semibold">{{ __('Checked by') }}</th>
                        <th class="px-4 py-2 font-semibold">{{ __('Applies to') }}</th>
                        <th class="px-4 py-2 font-semibold">{{ __('From') }}</th>
                        <th class="px-4 py-2 font-semibold">{{ __('Until') }}</th>
                        <th class="px-4 py-2 font-semibold">{{ __('Status') }}</th>
                        <th class="px-4 py-2"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-rule bg-surface">
                    @foreach ($regulations as $regulation)
                        @php
                            $standing = $regulation->standing();
                            // A fee schedule opens for whoever may see its amounts.
                            $opens = $regulation->check_type !== \App\Models\Regulation::FEE_SCHEDULE || $feeSchedules;
                        @endphp
                        <tr @class(['text-ink-muted' => in_array($standing, [\App\Models\Regulation::RETIRED, \App\Models\Regulation::ENDED], true)])>
                            <td class="px-4 py-2 font-medium">
                                @if ($school)
                                    <a href="{{ route('body.compliance.show', [$regulation->id, $school]) }}" class="text-ink underline-offset-2 hover:underline">{{ $regulation->title }}</a>
                                @else
                                    {{ $regulation->title }}
                                @endif
                            </td>
                            <td data-label="{{ __('Area') }}" class="px-4 py-2">{{ \App\Models\Regulation::areas()[$regulation->area] ?? __($regulation->area) }}</td>
                            <td data-label="{{ __('Checked by') }}" class="px-4 py-2">
                                {{ $regulation->check_type === \App\Models\Regulation::FEE_SCHEDULE
                                    ? trans_choice('{1}The system, 1 fee|[0,*]The system, :count fees', $regulation->fee_items_count, ['count' => $regulation->fee_items_count])
                                    : __('A person') }}
                            </td>
                            <td data-label="{{ __('Applies to') }}" class="px-4 py-2">{{ \App\Support\InstitutionType::plurals()[$regulation->applies_to] ?? __('All :many', ['many' => institution_words()['many']]) }}</td>
                            <td data-label="{{ __('From') }}" class="px-4 py-2">{{ $regulation->effective_from->translatedFormat('j F Y') }}</td>
                            <td data-label="{{ __('Until') }}" class="px-4 py-2">{{ $regulation->effective_to?->translatedFormat('j F Y') ?? __('no end date') }}</td>
                            <td data-label="{{ __('Status') }}" @class(['px-4 py-2', 'text-emerald-700' => $standing === \App\Models\Regulation::IN_FORCE, 'text-amber-700' => $standing === \App\Models\Regulation::UPCOMING])>{{ $regulation->standingText() }}</td>
                            <td class="px-4 py-2">
                                @can('compliance.manage')
                                    <div class="flex flex-wrap items-baseline gap-3 sm:justify-end">
                                        @if ($opens)
                                            <a href="{{ route('body.compliance.regulations.edit', $regulation) }}" class="text-xs text-ink-soft hover:underline">{{ __('Edit') }}</a>
                                        @endif
                                        @if ($opens && $regulation->is_active)
                                            <a href="{{ route('body.compliance.regulations.next', $regulation) }}" class="text-xs text-ink-soft hover:underline">{{ __('Copy for next year') }}</a>
                                        @endif
                                        <form method="POST" action="{{ route('body.compliance.regulations.toggle', $regulation) }}"
                                              @if ($regulation->is_active) data-confirm="{{ __('Retire this rule? It leaves the board for every :one.', institution_words()) }}" @endif>
                                            @csrf
                                            <button type="submit" class="text-xs text-ink-soft hover:underline">{{ $regulation->is_active ? __('Retire') : __('Restore') }}</button>
                                        </form>
                                    </div>
                                @endcan
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

@endsection
