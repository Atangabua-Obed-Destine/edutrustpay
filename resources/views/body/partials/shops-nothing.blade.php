{{--
    Nothing in the list of what to look into. Green only for the branches whose
    days came in: of the others nothing is known.

    Expects $unseen (short names of the branches that sent no day), $of (how
    many branches are looked at) and $when ("this week").
--}}
@if ($of > 0 && count($unseen) === $of)
    <p class="text-sm text-ink-muted">{{ $of === 1
        ? __(':branch has sent no day :when, so there is nothing to look at.', ['branch' => $unseen[0], 'when' => $when])
        : __('No branch has sent a day :when, so there is nothing to look at.', ['when' => $when]) }}</p>
@else
    <p class="text-sm text-emerald-700">{{ __('Nothing to look into :when.', ['when' => $when]) }}</p>
    @if ($unseen)
        <p class="mt-1 text-sm text-ink-muted">{{ trans_choice('{1}No day came in from :names, so nothing is known of it.|[2,*]No day came in from :names, so nothing is known of them.', count($unseen), ['names' => implode(', ', $unseen)]) }}</p>
    @endif
@endif
