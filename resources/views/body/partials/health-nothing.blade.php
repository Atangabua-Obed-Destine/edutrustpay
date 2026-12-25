{{--
    Nothing in the list: because the facilities sent it and there is nothing
    (a tick), because only some sent it, or because nobody did. Only the first
    is good news.

    Expects $sent and $expected (facilities), $clear (the sentence when there is
    nothing) and $unknown (the sentence when nothing arrived).
--}}
@if ($sent === 0)
    <p class="px-5 py-6 text-sm text-ink-muted">{{ $unknown }}</p>
@elseif ($sent < $expected)
    <p class="px-5 py-6 text-sm text-ink-muted">{{ $clear }} {{ trans_choice('{1}The facility has not sent it.|[2,*]From :n of :all facilities; the others have not sent it.', $expected, ['n' => $sent, 'all' => $expected]) }}</p>
@else
    <p class="flex items-center gap-2 px-5 py-6 text-sm text-ink-muted">{!! \App\Support\Icon::svg('check', 'h-5 w-5 text-emerald-600') !!} {{ $clear }}</p>
@endif
