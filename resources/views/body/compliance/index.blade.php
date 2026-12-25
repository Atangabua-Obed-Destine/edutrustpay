@extends('layouts.console')

@section('title', __('Compliance'))
@section('subtitle', $oneSchool ? __('Does your :one follow the rules set for it?', institution_words()) : __('Are the :many following the rules you set?', institution_words()))

@section('header-actions')
    <x-print-button />
    <a href="{{ route('body.compliance.regulations.index') }}"
       class="rounded border border-rule-strong px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">
        {{ __('Rules') }}
    </a>
    @can('compliance.manage')
        <a href="{{ route('body.compliance.regulations.create', $feeSchedules ? [] : ['type' => \App\Models\Regulation::ATTESTATION]) }}"
           class="rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white hover:opacity-90">
            {{ $feeSchedules ? __('New fee schedule') : __('New rule, confirmed by a person') }}
        </a>
    @endcan
@endsection

@section('content')

    <x-institution-filter :filter="$filter" />

    @if ($regulations->isEmpty() && ($notChecked->isNotEmpty() || $elsewhere->isNotEmpty()))
        <p class="mb-3 rounded border border-rule bg-surface px-4 py-3 text-sm text-ink">{{ __('Nothing is being checked today: no rule is in force for the :many shown here.', institution_words()) }}</p>
    @elseif ($regulations->isEmpty() && $oneSchool)
        <p class="mb-3 rounded border border-rule bg-surface px-4 py-3 text-sm text-ink">{{ __('No rule has been set for your :one yet.', institution_words()) }}</p>
    @elseif ($regulations->isEmpty())
        <div class="mb-6 rounded border border-dashed border-rule-strong bg-surface p-8 text-center">
            <p class="text-sm font-medium text-ink">{{ __('No rules yet') }}</p>
            <p class="mx-auto mt-1 max-w-xl text-sm text-ink-muted">
                {{ \App\Support\Sector::isHealth()
                    ? __('Enter a rule, and a person confirms for each :one it applies to whether it is followed.', institution_words())
                    : __('Enter a rule, such as a fee schedule, and every :one it applies to is compared with it automatically. Rules the system cannot measure can be confirmed by a person.', institution_words()) }}
            </p>
            @can('compliance.manage')
                <a href="{{ route('body.compliance.regulations.create', $feeSchedules ? [] : ['type' => \App\Models\Regulation::ATTESTATION]) }}"
                   class="mt-4 inline-block rounded bg-accent px-4 py-2 text-sm font-semibold text-white hover:opacity-90">
                    {{ __('Create the first rule') }}
                </a>
            @endcan
        </div>
    @else
        <div class="grid grid-cols-3 gap-2 sm:gap-4 {{ $settingUp > 0 ? 'mb-2' : 'mb-6' }}">
            @foreach ([
                ['breach', __('Rules broken'), 'text-rose-700'],
                ['unknown', __('Cannot be checked'), 'text-amber-700'],
                ['complies', __('Complying'), 'text-emerald-700'],
            ] as [$key, $label, $colour])
                @php $at = $rows->filter(fn ($row) => collect($row->cells)->contains(fn ($cell) => $cell?->state === $key))->count(); @endphp
                <div class="min-w-0 rounded border border-rule bg-surface p-3 sm:p-4">
                    <p class="text-xs uppercase tracking-wide text-ink-muted">{{ $label }}</p>
                    <p class="mt-1 text-2xl font-semibold tabular-nums {{ $totals[$key] > 0 ? $colour : '' }}">{{ $totals[$key] }}</p>
                    @if ($rows->count() > 1 && $at > 0)
                        <p class="text-xs text-ink-muted">{{ __('at :count of :total :many', institution_words_of($rows->count() - $settingUp) + ['count' => $at, 'total' => $rows->count() - $settingUp]) }}</p>
                    @endif
                </div>
            @endforeach
        </div>
        @if ($settingUp > 0)
            <p class="mb-6 text-xs text-ink-muted">{{ \App\Support\FigureAggregate::settingUpText($settingUp) }} {{ __('Nothing is checked there yet.') }}</p>
        @endif

        <div class="print-wide print-read mb-3 overflow-x-auto rounded border border-rule">
            <table class="stack min-w-full divide-y divide-rule text-sm">
                <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                    <tr>
                        <th class="px-4 py-2 font-semibold">{{ __(':One', institution_words()) }}</th>
                        @foreach ($regulations as $regulation)
                            <th class="px-4 py-2 font-semibold">{{ $regulation->title }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-rule bg-surface">
                    @foreach ($rows as $row)
                        <tr>
                            <td class="px-4 py-2 font-medium text-ink">
                                {{ $row->institution->name }}
                                <span class="block text-xs font-normal text-ink-muted">{{ $row->institution->body->name }}</span>
                            </td>
                            @foreach ($regulations as $regulation)
                                @php $cell = $row->cells[$regulation->id]; @endphp
                                <td @class(['px-4 py-2 align-top', 'stack-skip' => ! $cell])>
                                    @if ($cell)
                                        <a href="{{ route('body.compliance.show', [$regulation->id, $row->institution]) }}" class="group block">
                                            {{-- On a phone each rule stands under the school's name, with its own. --}}
                                            <span class="mt-1 block text-xs font-medium text-ink-soft sm:hidden">{{ $regulation->title }}</span>
                                            @include('body.compliance.partials.state', ['state' => $cell->state])
                                            <span class="mt-1 block text-xs leading-snug text-ink-muted group-hover:underline sm:max-w-56">{{ $cell->summary }}</span>
                                        </a>
                                    @else
                                        <span class="text-xs text-ink-muted" title="{{ __('This rule does not apply to this type of institution.') }}">{{ __('does not apply') }}</span>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @unless (\App\Support\Sector::isHealth())
            <p class="mb-3 text-xs text-ink-muted">
                {{ __('This compares what is recorded in each :one\'s system. Money collected off the books cannot show here, so a clean board is not proof of a clean :one.', institution_words()) }}
            </p>
        @endunless
    @endif

    {{-- Rules that are not on the board today, and why, so nobody takes their absence for a clean result. --}}
    @if ($notChecked->isNotEmpty() || $elsewhere->isNotEmpty())
        <div class="mb-3 rounded border border-rule bg-surface px-4 py-3 text-sm">
            <h2 class="font-semibold text-ink">{{ __('Not checked today') }}</h2>
            <ul class="mt-1 space-y-1 text-ink-soft">
                @foreach ($notChecked as $rule)
                    <li><span class="font-medium text-ink">{{ $rule->title }}</span>: {{ $rule->standingText() }}</li>
                @endforeach
                @foreach ($elsewhere as $rule)
                    <li><span class="font-medium text-ink">{{ $rule->title }}</span>: {{ __('applies to none of the :many shown here', institution_words()) }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <section class="mt-8">
        <h2 class="mb-3 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('Open follow-ups') }}</h2>

        @if ($cases->isEmpty())
            <p class="rounded border border-rule bg-surface px-4 py-3 text-sm text-ink-muted">{{ $onlyHisOwn ? __('None has been given to you.') : __('None open.') }}</p>
        @else
            <div class="overflow-x-auto rounded border border-rule">
                <table class="stack min-w-full divide-y divide-rule text-sm">
                    <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                        <tr>
                            <th class="px-4 py-2 font-semibold">{{ __(':One', institution_words()) }}</th>
                            <th class="px-4 py-2 font-semibold">{{ __('Rule') }}</th>
                            <th class="px-4 py-2 font-semibold">{{ __('Assigned to') }}</th>
                            <th class="px-4 py-2 font-semibold">{{ __('Due') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-rule bg-surface">
                        @foreach ($cases as $case)
                            <tr>
                                <td class="px-4 py-2">
                                    <a href="{{ route('body.compliance.show', [$case->regulation_id, $case->institution]) }}#follow-up" class="font-medium text-ink hover:underline">{{ $case->institution->name }}</a>
                                </td>
                                <td data-label="{{ __('Rule') }}" class="px-4 py-2 text-ink-soft">{{ $case->regulation->title }}</td>
                                <td data-label="{{ __('Assigned to') }}" class="px-4 py-2 text-ink-soft">{{ $case->assigned_to === auth()->id() ? __('you') : ($case->assignee?->name ?? __('nobody yet')) }}</td>
                                <td data-label="{{ __('Due') }}" class="px-4 py-2 {{ $case->isOverdue() ? 'font-medium text-rose-700' : 'text-ink-soft' }}">
                                    {{ $case->due_on?->translatedFormat('j F Y') ?? '—' }}
                                    @if ($case->isOverdue()) · {{ __('overdue') }} @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

@endsection
