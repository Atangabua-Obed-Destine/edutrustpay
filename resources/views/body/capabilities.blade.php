@extends('layouts.console')

@use('EdutrustPay\Contract\Capability')

@section('title', __('What :many send', ['many' => institution_words()['many']]))
@section('subtitle', __('And what it does not send yet'))

@section('header-actions')
    <x-print-button />
@endsection

@php
    $names = \App\Support\CapabilityText::names();

    $cellStyles = [
        'reporting' => ['bg-emerald-100 text-emerald-800', __('sends'), __('Arrives with the monthly report.')],
        'declared' => ['bg-amber-100 text-amber-800', __('expected, never sent'), __('It was set up as something this :one would send, and nothing has arrived. Either its system cannot produce it yet or the setting is wrong; whoever manages the :one\'s connection can say which.', institution_words())],
        'not_reporting' => ['bg-surface-sunk text-ink-muted', __('not yet'), __('Its system cannot produce this yet. The gap closes when it can.')],
        'not_applicable' => ['bg-transparent text-ink-muted opacity-60', __('does not apply'), __('Does not apply to this kind of institution, and never will.')],
    ];

    $order = [Capability::LEDGER, Capability::RECEIVABLES, Capability::PAYABLES, Capability::ENROLMENT, Capability::FEES_CHARGED, Capability::PAYROLL, Capability::BANK_RECON, Capability::INTEGRITY, Capability::BUDGET, Capability::STUDENTS, Capability::STAFF, Capability::FEES, Capability::HEALTH_ACTIVITY, Capability::PHARMACY, Capability::INSURANCE, Capability::HEALTH_CONTROLS, Capability::DAILY, Capability::INDICATORS];
    // Any capability the contract gains later still gets a column, at the end.
    $order = array_merge(array_values(array_intersect($order, $capabilities)), array_values(array_diff($capabilities, $order)));
    // A part that applies to none of these institutions (school fees for a body of
    // hospitals, patients for a body of schools) is left off rather than shown as
    // a column of "does not apply".
    if ($rows !== []) {
        $order = array_values(array_filter($order, fn ($c) => collect($rows)->contains(fn ($row) => ($row->cells[$c] ?? null) !== 'not_applicable')));
    }

    // A document counts as arriving when the latest one held is no older than this.
    $recent = local_today()->startOfMonth()->subMonths(2)->format('Y-m');

    // What each one sends and does not: read by the table, by the phone, and by the list at the foot.
    $w = institution_words();
    $without = \App\Support\CapabilityText::without();
    $names += ['daybook' => [__('Daybook'), __('The money in and out recorded in the month, line by line, with names.')], 'budget_sheet' => [__('Budget sheet'), __('Each budget line against what has been spent so far.')]];
    $states = [];
    foreach ($rows as $row) {
        $id = $row->institution->id;
        foreach ($order as $capability) {
            $state = $row->cells[$capability];
            // Schools send their budget as a budget sheet, not as a total in the report.
            $states[$id][$capability] = $capability === Capability::BUDGET && $state === 'declared' && isset($budgetSheets[$id]) ? 'not_reporting' : $state;
        }
        foreach (['daybook' => $daybooks, 'budget_sheet' => $budgetSheets] as $document => $held) {
            $states[$id][$document] = ! isset($held[$id]) ? 'not_reporting' : ($held[$id] >= $recent ? 'reporting' : 'stopped');
        }
    }
    $missingAt = fn (string $part) => collect($rows)->filter(fn ($row) => ! in_array($states[$row->institution->id][$part], ['reporting', 'not_applicable'], true))->map(fn ($row) => $row->institution->name)->values();
    $stopped = fn (string $part) => collect($states)->contains(fn ($its) => $its[$part] === 'stopped');
    $askedOf = fn (string $part) => collect($rows)->reject(fn ($row) => $states[$row->institution->id][$part] === 'not_applicable')->count();
@endphp

@section('content')
<div class="print-wide">

    <x-institution-filter :filter="$filter" />

    <p class="mb-5 max-w-3xl text-sm text-ink-soft">
        {{ __('Wherever the console says "doesn\'t send this", this page is the reason. Something :a_one does not send is missing information, never a zero. Gaps close as :a_one\'s system gains the part that produces them.', institution_words()) }}
    </p>

    <div class="overflow-x-auto rounded border border-rule">
        <table class="stack min-w-full divide-y divide-rule text-sm">
            <thead class="bg-surface-sunk text-xs text-ink-muted">
                <tr class="text-center">
                    <th class="px-4 pt-2"></th>
                    <th class="border-l border-rule px-3 pt-2 font-semibold uppercase tracking-wide" colspan="{{ count($order) }}">{{ __('In the monthly report') }}</th>
                    <th class="border-l border-rule px-3 pt-2 font-semibold uppercase tracking-wide" colspan="2">{{ __('Sent separately') }}</th>
                </tr>
                <tr class="text-left">
                    <th class="px-4 py-2 font-semibold">{{ __(':One', institution_words()) }}</th>
                    @foreach ($order as $i => $capability)
                        <th @class(['px-2 py-2 text-center align-bottom font-medium', 'border-l border-rule' => $i === 0])
                            title="{{ $names[$capability][1] ?? '' }}">{{ $names[$capability][0] ?? str_replace('_', ' ', $capability) }}</th>
                    @endforeach
                    <th class="border-l border-rule px-2 py-2 text-center align-bottom font-medium">{{ __('Daybook') }}</th>
                    <th class="px-2 py-2 text-center align-bottom font-medium">{{ __('Budget sheet') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-rule bg-surface">
                @foreach ($rows as $row)
                    @php $id = $row->institution->id; @endphp
                    <tr>
                        <td class="px-4 py-2 sm:whitespace-nowrap">
                            <a href="{{ route('body.institutions.show', $row->institution) }}"
                               class="font-medium text-ink hover:underline">{{ $row->institution->name }}</a>
                            <span class="block text-xs text-ink-muted">{{ __(':n of :total parts of the report', ['n' => $row->coverage, 'total' => $row->applicable]) }}</span>
                            {{-- Eighteen columns cannot be read on a phone: the same thing said in words. --}}
                            <span class="mt-1 block space-y-0.5 text-xs sm:hidden print:hidden">
                                @foreach (['reporting' => [__('Sends:'), 'text-emerald-800'], 'declared' => [__('Expected, never sent:'), 'text-amber-800'], 'stopped' => [__('Stopped:'), 'text-amber-800'], 'not_reporting' => [__('Not yet:'), 'text-ink-soft']] as $state => [$heading, $tone])
                                    @if ($these = array_keys($states[$id], $state, true))
                                        <span class="block"><span class="font-semibold {{ $tone }}">{{ $heading }}</span> {{ implode(', ', array_map(fn ($part) => $names[$part][0] ?? str_replace('_', ' ', $part), $these)) }}</span>
                                    @endif
                                @endforeach
                            </span>
                        </td>

                        @foreach ($order as $i => $capability)
                            @php [$classes, $label] = $cellStyles[$states[$id][$capability]]; @endphp
                            <td @class(['stack-skip px-2 py-2 text-center', 'border-l border-rule' => $i === 0])>
                                <span class="inline-block rounded px-1.5 py-0.5 text-[11px] font-medium {{ $classes }}">{{ $label }}</span>
                            </td>
                        @endforeach

                        @foreach ([[$daybooks, 'border-l border-rule'], [$budgetSheets, '']] as [$held, $border])
                            @php $last = $held[$id] ?? null; @endphp
                            <td class="stack-skip px-2 py-2 text-center {{ $border }}">
                                @if ($last === null)
                                    <span class="inline-block rounded bg-surface-sunk px-1.5 py-0.5 text-[11px] font-medium text-ink-muted">{{ __('not yet') }}</span>
                                @else
                                    <span class="inline-block rounded px-1.5 py-0.5 text-[11px] font-medium {{ $last >= $recent ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800' }}">
                                        {{ $last >= $recent ? __('sends') : __('stopped') }}
                                    </span>
                                    <span class="block text-[10px] text-ink-muted">{{ __('latest :month', ['month' => preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $last) ? \Carbon\Carbon::createFromFormat('!Y-m', $last)->translatedFormat('M Y') : $last]) }}</span>
                                @endif
                            </td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <dl class="mt-5 grid max-w-4xl gap-x-8 gap-y-2 text-xs text-ink-muted sm:grid-cols-2">
        @foreach ($cellStyles as [$classes, $label, $meaning])
            <div class="flex items-start gap-2">
                <dt class="shrink-0"><span class="inline-block rounded px-1.5 py-0.5 font-medium {{ $classes }}">{{ $label }}</span></dt>
                <dd>{{ $meaning }}</dd>
            </div>
        @endforeach
        <div class="flex items-start gap-2">
            <dt class="shrink-0"><span class="inline-block rounded bg-amber-100 px-1.5 py-0.5 font-medium text-amber-800">{{ __('stopped') }}</span></dt>
            <dd>{{ __('It used to arrive but nothing recent has: the latest month held is shown.') }}</dd>
        </div>
    </dl>

    <section class="mt-8 max-w-4xl">
        <h2 class="mb-1 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('What each part is') }}</h2>
        <p class="mb-3 text-sm text-ink-soft">{{ __('And, where some :many do not send it, what this console cannot show for them.', $w) }}</p>
        <dl class="grid gap-x-8 gap-y-4 text-sm sm:grid-cols-2">
            @foreach (array_merge($order, ['daybook', 'budget_sheet']) as $part)
                @php $missing = $missingAt($part); $of = $askedOf($part); @endphp
                <div class="break-inside-avoid">
                    <dt class="font-medium text-ink">{{ $names[$part][0] ?? str_replace('_', ' ', $part) }}</dt>
                    <dd class="text-xs text-ink-muted">{{ $names[$part][1] ?? '' }}</dd>
                    @if ($missing->isNotEmpty())
                        <dd class="mt-1 border-l-2 border-amber-300 pl-2 text-xs text-ink-soft">
                            {{ $missing->count() === $of
                                ? ($of === 1 ? ($stopped($part) ? __('No longer sent.') : __('Not sent yet.')) : __('Not sent by any of the :of :many.', ['of' => $of] + $w))
                                : __($stopped($part) ? 'Not sent, or no longer sent, by :n of the :of :many.' : 'Not sent by :n of the :of :many.', ['n' => $missing->count(), 'of' => $of] + $w) }}
                            {{ $without[$part] ?? '' }}
                            @if ($missing->count() < $of)
                                <details class="mt-0.5 text-ink-muted print:hidden"><summary class="cursor-pointer">{{ __('Which ones') }}</summary>{{ $missing->implode(', ') }}</details>
                            @endif
                        </dd>
                    @elseif ($of > 0)
                        <dd class="mt-1 text-xs text-emerald-800">{{ $of === 1 ? __('Sent.') : __('Sent by all :of :many.', ['of' => $of] + $w) }}</dd>
                    @endif
                </div>
            @endforeach
        </dl>
    </section>

</div>
@endsection
