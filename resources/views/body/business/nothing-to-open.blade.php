@extends('layouts.console')

{{-- The home page of somebody whose role opens neither the branches nor a warehouse. --}}

@section('title', __('Welcome'))

@section('content')
@php $pages = collect(\App\Support\ConsoleMenu::groups())->flatMap(fn ($g) => $g['items'])->reject(fn ($i) => $i['active'])->values(); @endphp
<section class="max-w-2xl rounded-2xl border border-rule bg-surface p-5 text-sm">
    <p class="text-ink">{{ __('Your account does not open the figures of the branches or a warehouse. If you need them, ask whoever invited you to change what your role may do.') }}</p>
    @if ($pages->isNotEmpty())
        <p class="mt-4 text-ink-soft">{{ __('What you can open:') }}</p>
        <ul class="mt-2 space-y-1.5">
            @foreach ($pages as $p)
                <li><a href="{{ $p['url'] }}" class="inline-flex items-center gap-2 font-semibold text-accent hover:underline">{!! \App\Support\Icon::svg($p['icon'], 'h-4 w-4') !!} {{ $p['label'] }}</a></li>
            @endforeach
        </ul>
    @endif
</section>
@endsection
