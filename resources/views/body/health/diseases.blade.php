@extends('layouts.console')

@section('title', __('Disease alerts'))
@section('subtitle', __('Notifiable diseases reported by the health facilities, over twelve months to :month', ['month' => period_text($period)]))

@section('header-actions')
    <x-print-button />
    <form method="GET" class="flex items-center gap-2">
        <label for="period" class="text-sm text-ink-muted">{{ __('Up to') }}</label>
        <input type="month" id="period" name="period" value="{{ $period }}" max="{{ now()->format('Y-m') }}" onchange="this.form.submit()" class="rounded border border-rule-strong bg-surface px-2 py-1.5 text-sm">
    </form>
@endsection

@section('content')
    <p class="mb-4 max-w-3xl text-sm text-ink-soft">{{ __('Exact counts, as each facility sent them. A month a facility did not report is not counted as no cases: the line below the table says how many reported each month.') }}</p>

    @if ($grid === [])
        <p class="rounded border border-rule bg-surface px-4 py-3 text-sm text-ink-muted">{{ __('No notifiable disease reported in these twelve months.') }}</p>
    @else
        <div class="overflow-x-auto rounded border border-rule">
            <table class="min-w-full divide-y divide-rule text-sm">
                <thead class="bg-surface-sunk text-xs uppercase tracking-wide text-ink-muted">
                    <tr>
                        <th class="px-3 py-2 text-left font-semibold">{{ __('Disease') }}</th>
                        @foreach ($months as $month)
                            <th class="px-2 py-2 text-right font-semibold">{{ \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $month.'-01')->translatedFormat('M y') }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-rule bg-surface">
                    @foreach ($grid as $disease => $byMonth)
                        <tr>
                            <td class="px-3 py-2 font-medium text-ink">{{ $disease }}</td>
                            @foreach ($months as $month)
                                <td class="px-2 py-2 text-right tabular-nums {{ isset($byMonth[$month]) ? 'font-semibold text-rose-800' : 'text-ink-muted' }}" @isset($byMonth[$month]) title="{{ implode(', ', array_filter($byMonth[$month]['at'])) }}" @endisset>
                                    {{ isset($byMonth[$month]) ? count_text($byMonth[$month]['cases']) : '·' }}
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
                <tfoot class="bg-surface-sunk text-xs text-ink-muted">
                    <tr>
                        <td class="px-3 py-2">{{ __('Facilities that reported') }}</td>
                        @foreach ($months as $month)
                            <td class="px-2 py-2 text-right tabular-nums">{{ __(':n/:all', ['n' => $reportedBy[$month] ?? 0, 'all' => $facilityCount]) }}</td>
                        @endforeach
                    </tr>
                </tfoot>
            </table>
        </div>

        @if (collect($grid)->contains(fn ($byMonth) => isset($byMonth[$period])))
            <section class="mt-6">
                <h2 class="mb-2 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('Where, in :month', ['month' => period_text($period)]) }}</h2>
                <ul class="divide-y divide-rule rounded border border-rule bg-surface text-sm">
                    @foreach ($grid as $disease => $byMonth)
                        @isset($byMonth[$period])
                            <li class="px-4 py-2"><span class="font-semibold text-rose-800">{{ $disease }}</span> · {{ implode(', ', array_unique(array_filter($byMonth[$period]['at']))) }}</li>
                        @endisset
                    @endforeach
                </ul>
            </section>
        @endif
    @endif
@endsection
