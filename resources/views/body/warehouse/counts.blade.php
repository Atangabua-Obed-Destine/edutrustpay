@extends('layouts.console')

@section('title', __('Counting'))
@section('subtitle', __('What is really in :warehouse, against what the books say', ['warehouse' => $here->name()]))
@php $card = 'rounded-2xl border border-rule bg-surface p-5'; @endphp
@section('content')
<div class="space-y-6">
    @error('count')<p class="text-sm font-semibold text-rose-700" role="alert">{{ $message }}</p>@enderror
    @if ($open)
        <section class="{{ $card }}"><h2 class="text-[17px] font-bold text-ink">{{ __('A count is open') }}</h2><p class="mt-1 text-sm text-ink-soft">{{ __('Started by :name on :when. :n numbers typed so far.', ['name' => $open->opened_by_name, 'when' => local_time($open->created_at), 'n' => $open->lines_count]) }}</p><a href="{{ $here->url('counts.show', count: $open) }}" class="mt-3 inline-block rounded bg-accent px-4 py-2 text-sm font-semibold text-white">{{ __('Go on counting') }}</a></section>
    @elseif ($here->may('count'))
        <form method="POST" action="{{ $here->url('counts.store') }}" class="{{ $card }}">@csrf
            <h2 class="text-[17px] font-bold text-ink">{{ __('Start a count') }}</h2>
            <p class="mt-1 text-sm text-ink-soft">{{ __('Count everything or only a few products, alone or with others, in an hour or in several days. Before you start, enter what was bought, and what is already in a van as sent.') }}</p>
            <div class="mt-3 flex flex-wrap gap-2"><input name="note" maxlength="500" placeholder="{{ __('Note, for example: end of the year') }}" aria-label="{{ __('Note') }}" class="w-72 rounded border border-rule-strong bg-surface px-3 py-2 text-sm"><button class="rounded bg-accent px-4 py-2 text-sm font-semibold text-white">{{ __('Start counting') }}</button></div>
        </form>
    @endif
    <section class="{{ $card }}">
        <h2 class="text-[17px] font-bold text-ink">{{ __('Counts of before') }}</h2>
        <ul class="mt-2 divide-y divide-rule/60 text-sm">
            @forelse ($closed as $c)
                <li class="flex flex-wrap gap-x-5 gap-y-1 py-2"><a href="{{ $here->url('counts.show', count: $c) }}" class="font-semibold text-accent hover:underline">{{ local_time($c->closed_at, 'j M Y, H:i') }}</a><span class="text-ink-soft">{{ trans_choice('{1}1 product counted|[2,*]:count products counted', (int) ($c->result['counted'] ?? 0)) }}</span><span class="text-ink-soft">{{ __(':less less than the books, :more more', ['less' => $c->result['less'] ?? 0, 'more' => $c->result['more'] ?? 0]) }}</span><span class="text-ink-muted">{{ $c->closed_by_name }}{{ $c->note ? ' · '.$c->note : '' }}</span></li>
            @empty
                <li class="py-4 text-ink-muted">{{ __('None yet.') }}</li>
            @endforelse
        </ul>
        <div class="mt-4">{{ $closed->links() }}</div>
    </section>
</div>
@endsection
