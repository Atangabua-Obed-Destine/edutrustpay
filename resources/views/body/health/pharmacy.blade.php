@extends('layouts.console')

@section('title', __('Pharmacy and stock'))
@section('subtitle', __('Each facility\'s pharmacy at the end of :month', ['month' => period_text($period)]))

@section('header-actions')
    <x-print-button />
    <form method="GET" class="flex items-center gap-2">
        <label for="period" class="text-sm text-ink-muted">{{ __('Month') }}</label>
        <input type="month" id="period" name="period" value="{{ $period }}" max="{{ now()->format('Y-m') }}" onchange="this.form.submit()" class="rounded border border-rule-strong bg-surface px-2 py-1.5 text-sm">
    </form>
@endsection

@section('content')
    @php $money = auth()->user()->can('finance.view'); @endphp
    <p class="mb-4 max-w-3xl text-sm text-ink-soft">
        {{ __('Essential drugs a facility had none of at the end of the month, and for how many months running.') }}
        @if ($money) {{ __('With the stock\'s value, what expired, what expires within 90 days, and what was lost on stock counts.') }} @endif
    </p>

    <div class="overflow-x-auto rounded border border-rule">
        <table class="min-w-full divide-y divide-rule text-sm">
            <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                <tr>
                    <th class="px-4 py-2 font-semibold">{{ __('Facility') }}</th>
                    <th class="px-4 py-2 font-semibold">{{ __('Out of stock') }}</th>
                    @if ($money)
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Stock value') }}</th>
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Expired') }}</th>
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Expiring in 90 days') }}</th>
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Lost on counts') }}</th>
                    @endif
                </tr>
            </thead>
            <tbody class="divide-y divide-rule bg-surface">
                @foreach ($rows as $row)
                    @php $h = $row->month; @endphp
                    <tr>
                        <td class="px-4 py-2 align-top"><a href="{{ route('body.institutions.monthly', ['institution' => $row->institution, 'period' => $period]) }}" class="font-medium text-ink hover:underline">{{ $row->institution->name }}</a></td>
                        @if (! $h?->pharmacy)
                            <td class="px-4 py-2 text-xs italic text-ink-muted" colspan="{{ $money ? 5 : 1 }}">{{ __('not sent') }}</td>
                        @else
                            <td class="px-4 py-2">
                                @forelse ($stockouts->get($row->institution->id, collect()) as $out)
                                    <span class="mr-2 inline-block text-rose-800">{{ $out->drug }}@if ($out->months > 1) <span class="text-xs font-semibold">({{ trans_choice('{1}1 month|[2,*]:count months', $out->months, ['count' => $out->months]) }})</span>@endif</span>
                                @empty
                                    <span class="text-ink-muted">{{ __('none') }}</span>
                                @endforelse
                            </td>
                            @if ($money)
                                @foreach (['stock_value', 'expired', 'expiring_90_days', 'adjustment_losses'] as $key)
                                    <td class="px-4 py-2 text-right tabular-nums">{{ $h->pharmacyMoney($key) ? money_text($h->pharmacyMoney($key)->value()) : '—' }}</td>
                                @endforeach
                            @endif
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endsection
