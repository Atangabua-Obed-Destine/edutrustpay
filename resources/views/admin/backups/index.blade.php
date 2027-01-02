@extends('layouts.console')

@section('title', __('Backups'))
@section('subtitle', __('The backups of every school that runs EduTrust, as each one said at its last check-in. Red first.'))

@section('content')
    @if ($rows->isEmpty())
        <x-card><p class="text-sm text-ink-muted">{{ __('No school has said anything about its backups yet.') }}</p></x-card>
    @else
        <div class="overflow-x-auto rounded border border-rule">
            <table class="min-w-full divide-y divide-rule text-sm">
                <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                    <tr>
                        <th class="px-4 py-2 font-semibold">{{ __('School') }}</th>
                        <th class="px-4 py-2 font-semibold">{{ __('Last backup') }}</th>
                        <th class="px-4 py-2 font-semibold">{{ __('In the cloud') }}</th>
                        <th class="px-4 py-2 font-semibold">{{ __('Last check-in') }}</th>
                        <th class="px-4 py-2 font-semibold">{{ __('How it stands') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-rule bg-surface">
                    @foreach ($rows as $row)
                        @php $i = $row['institution']; $b = (array) ($i->backup ?? []); @endphp
                        <tr data-level="{{ $row['level'] }}">
                            <td class="px-4 py-2">
                                <a href="{{ route('admin.institutions.show', $i) }}" class="font-medium text-ink hover:underline">{{ $i->name }}</a>
                                <p class="text-xs text-ink-muted">{{ $i->body?->name }}</p>
                            </td>
                            <td class="px-4 py-2 tabular-nums">{{ isset($b['made_at']) ? local_time(\Illuminate\Support\Carbon::parse($b['made_at']), 'd/m/Y H:i') : '—' }}</td>
                            <td class="px-4 py-2 tabular-nums">{{ isset($b['cloud_at']) ? local_time(\Illuminate\Support\Carbon::parse($b['cloud_at']), 'd/m/Y H:i') : (($b['cloud'] ?? false) ? __('not yet') : __('not set up')) }}</td>
                            <td class="px-4 py-2 tabular-nums text-ink-muted">{{ $i->last_heartbeat_at ? local_time($i->last_heartbeat_at, 'd/m/Y H:i') : __('never') }}</td>
                            <td class="px-4 py-2">
                                <span @class([
                                    'rounded px-1.5 py-0.5 text-xs font-semibold',
                                    'bg-emerald-100 text-emerald-800' => $row['level'] === 'ok',
                                    'bg-amber-100 text-amber-800' => $row['level'] === 'warn',
                                    'bg-rose-100 text-rose-700' => $row['level'] === 'error',
                                ])>{{ ['ok' => __('fine'), 'warn' => __('look at it'), 'error' => __('act now')][$row['level']] }}</span>
                                <span class="ml-1 text-ink-soft">{{ $row['says'] }}</span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
@endsection
