@extends('layouts.console')

@section('title', __('Changes in the Ministry\'s set'))
@section('subtitle', __('What the current version of the set would change here, before anything is changed.'))

@section('content')
    @php
        $fields = ['name_en' => __('name in English'), 'name_fr' => __('name in French'), 'section_en' => __('section in English'), 'section_fr' => __('section in French'), 'value_type' => __('kind of figure'), 'scale' => __('decimals'), 'disaggregation' => __('breakdown'), 'breakdown' => __('breakdown'), 'options' => __('options'), 'frequency' => __('how often'), 'rule' => __('how it is counted')];
        $nothing = ! $plan['new_datasets'] && ! $plan['add'] && ! $plan['update'];
    @endphp
    <x-breadcrumb :items="[__('Statistics') => route('body.indicators.index'), __('Changes in the Ministry\'s set') => null]" />

    <p class="mb-4 max-w-3xl text-sm text-ink-soft">
        {{ __('Lines you have changed here stay as you left them. A line that facilities have already sent figures for keeps its form. Nothing is deleted. Facilities receive the changes at their next daily check.') }}
    </p>

    @if ($nothing)
        <p class="mb-6 rounded border border-rule bg-surface px-4 py-3 text-sm text-ink-soft">{{ __('Nothing to change: your copy matches the set (:n lines the same).', ['n' => $plan['unchanged']]) }}</p>
    @endif

    @if ($plan['new_datasets'])
        <section class="mb-6">
            <h2 class="mb-2 font-serif text-lg text-ink">{{ __('New datasets') }}</h2>
            <ul class="list-inside list-disc text-sm text-ink-soft">
                @foreach ($plan['new_datasets'] as $new)<li>{{ $new['set']['code'] }} · {{ app()->getLocale() === 'fr' ? $new['set']['name_fr'] : $new['set']['name_en'] }} ({{ trans_choice('{1}1 line|[2,*]:count lines', $new['count'], ['count' => $new['count']]) }})</li>@endforeach
            </ul>
        </section>
    @endif

    @if ($plan['add'])
        <section class="mb-6">
            <h2 class="mb-2 font-serif text-lg text-ink">{{ __('Lines to add (:n)', ['n' => count($plan['add'])]) }}</h2>
            <ul class="divide-y divide-rule rounded border border-rule bg-surface text-sm">
                @foreach ($plan['add'] as $add)
                    <li class="px-4 py-2"><span class="font-mono text-xs text-ink-muted">{{ $add['dataset']->code }} / {{ $add['row']['code'] }}</span> {{ app()->getLocale() === 'fr' ? $add['row']['name_fr'] : $add['row']['name_en'] }}</li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($plan['update'])
        <section class="mb-6">
            <h2 class="mb-2 font-serif text-lg text-ink">{{ __('Lines to update (:n)', ['n' => count($plan['update'])]) }}</h2>
            <ul class="divide-y divide-rule rounded border border-rule bg-surface text-sm">
                @foreach ($plan['update'] as $update)
                    <li class="px-4 py-2">
                        <span class="font-mono text-xs text-ink-muted">{{ $update['dataset']->code }} / {{ $update['line']->code }}</span> {{ $update['line']->name() }}
                        <span class="block text-xs text-ink-muted">{{ __('Changes: :what', ['what' => collect($update['changed'])->map(fn ($f) => $fields[$f] ?? $f)->unique()->implode(', ')]) }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($plan['kept'])
        <section class="mb-6">
            <h2 class="mb-2 font-serif text-lg text-ink">{{ __('Left as they are here (:n)', ['n' => count($plan['kept'])]) }}</h2>
            <ul class="divide-y divide-rule rounded border border-rule bg-surface text-sm">
                @foreach ($plan['kept'] as $kept)
                    <li class="px-4 py-2"><span class="font-mono text-xs text-ink-muted">{{ $kept['dataset']->code }}@if ($kept['line']) / {{ $kept['line']->code }}@endif</span> @if ($kept['line']){{ $kept['line']->name() }}@endif <span class="text-xs text-ink-muted">· {{ $kept['why'] }}</span></li>
                @endforeach
            </ul>
        </section>
    @endif

    <div class="flex items-center gap-3">
        @unless ($nothing)
            <form method="POST" action="{{ route('body.indicators.starter.apply', $set) }}" data-confirm="{{ __('The lines listed above change for every facility that reports this set. Lines changed here are left as they are, and nothing is deleted.') }}" data-confirm-title="{{ __('Apply the changes from the Ministry?') }}" data-confirm-ok="{{ __('Apply the changes') }}">
                @csrf
                <button class="rounded bg-accent px-4 py-2 text-sm font-semibold text-white hover:opacity-90">{{ __('Apply these changes') }}</button>
            </form>
        @endunless
        <a href="{{ route('body.indicators.index') }}" class="text-sm text-ink-muted hover:underline">{{ __('Back') }}</a>
    </div>
@endsection
