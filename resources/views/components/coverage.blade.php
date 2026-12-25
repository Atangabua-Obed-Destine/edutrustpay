@props(['aggregate'])

{{--
    The coverage statement that must accompany any consolidated total which is
    not complete (brief §7.4).

    It is rendered from the same object that produced the total, so it cannot
    drift from it or be left off when someone adds a new summary card. The
    names are given once, folded away under the sentence.
--}}

<p @class([
    'text-sm',
    'text-ink-muted' => $aggregate->isUnqualified(),
    'font-medium text-amber-700' => ! $aggregate->isUnqualified(),
])>
    {{ $aggregate->coverageStatement() }}

    @if ($aggregate->hasStale())
        {{ __('Some of these figures are out of date.') }}
    @endif
</p>

<x-names-fold :groups="$aggregate->missingByReason()" />
