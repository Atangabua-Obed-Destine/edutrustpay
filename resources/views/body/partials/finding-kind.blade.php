{{--
    One kind of question open at several schools, on one line, with the list
    behind it. $line comes from OverviewService::questions().
--}}
@php
    $chip = [
        'critical' => 'bg-rose-100 text-rose-800',
        'high' => 'bg-amber-100 text-amber-800',
    ][$line->severity] ?? 'bg-surface-sunk text-ink-soft';
    $inTime = $line->waiting - $line->overdue;
    $asked = array_filter([
        $line->overdue > 0 ? trans_choice('{1}1 reply overdue|[2,*]:count replies overdue', $line->overdue, ['count' => $line->overdue]) : null,
        $inTime > 0 ? trans_choice('{1}1 asked, waiting|[2,*]:count asked, waiting', $inTime, ['count' => $inTime]) : null,
    ]);
    $names = $line->groups->map(fn ($group) => $group->latest->institution->name);
@endphp
@can('finding.view')
    <a href="{{ route('body.findings.index', ['rule' => $line->rule] + $filter->query()) }}" class="flex items-center justify-between gap-3 rounded border border-rule bg-surface px-4 py-2.5 text-sm hover:border-rule-strong">
        <span class="min-w-0">
            <span class="mr-1.5 inline-block rounded px-1.5 py-0.5 text-xs font-medium {{ $chip }}">{{ \App\Models\Finding::severityLabel($line->severity) }}</span>
            <span class="font-medium text-ink">{{ $line->label }}:</span>
            <span class="text-ink-soft">{{ __(':count :many', ['count' => $line->groups->count(), 'many' => $line->groups->count() === 1 ? $overview->one : $overview->many]) }}</span>
            @if ($asked)<span class="text-xs text-ink-muted">· {{ implode(', ', $asked) }}</span>@endif
        </span>
        <span class="shrink-0 font-medium text-ink underline underline-offset-2">{{ __('See them') }}</span>
    </a>
@else
    {{-- Without the list to open, the names stand here. --}}
    <details class="rounded border border-rule bg-surface">
        <summary class="cursor-pointer px-4 py-2.5 text-sm">
            <span class="mr-1.5 inline-block rounded px-1.5 py-0.5 text-xs font-medium {{ $chip }}">{{ \App\Models\Finding::severityLabel($line->severity) }}</span>
            <span class="font-medium text-ink">{{ $line->label }}:</span>
            <span class="text-ink-soft">{{ __(':count :many', ['count' => $line->groups->count(), 'many' => $line->groups->count() === 1 ? $overview->one : $overview->many]) }}</span>
        </summary>
        <p class="border-t border-rule px-4 py-3 text-sm text-ink-soft">{{ $names->implode(', ') }}</p>
    </details>
@endcan
