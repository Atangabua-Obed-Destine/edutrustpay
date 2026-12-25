@props(['aggregate', 'names' => null])

{{--
    The coverage statement that must accompany any consolidated total which is
    not complete (brief §7.4).

    It is rendered from the same object that produced the total, so it cannot
    drift from it or be left off when someone adds a new summary card. The
    names are given once, folded away under the sentence; a page that knows
    more about them (since when a school is silent) passes its own $names.
--}}

<p @class([
    'text-sm',
    'text-ink-muted' => $aggregate->isUnqualified(),
    'font-medium text-amber-700' => ! $aggregate->isUnqualified(),
])>
    {{ $aggregate->coverageStatement() }}

    @if ($aggregate->hasStale())
        {{ trans_choice('{1}Some of these figures were sent more than a day ago.|[2,*]Some of these figures were sent more than :count days ago.', (int) config('findings.stale_after_days', 45), ['count' => (int) config('findings.stale_after_days', 45)]) }}
    @endif
</p>

<x-names-fold :groups="$names ?? $aggregate->missingByReason()" />
