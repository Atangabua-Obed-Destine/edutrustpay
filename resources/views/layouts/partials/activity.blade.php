{{--
    The activity bubble: what needs you now, what is not finished, what came in
    today. Its look is in desk.css and its working in desk.js (initActivity). Shown to a body's people only. The first list is drawn here; after
    that the page asks body.live every 30 or 60 seconds (the server says which),
    straight away when the tab comes back, and less often after a failure.
    A new serious alert rings once and is shown for a few seconds; the sound
    can be switched off. Everything it lists, the person may already open.
--}}
@php
    $activityFirst = app(\App\Services\ActivityService::class)->for(auth()->user());
    $activityWords = [
        'title' => __('Activity'),
        'now' => __('Needs you now'),
        'unfinished' => __('Not finished'),
        'progress' => __('Came in today'),
        'empty' => __('Nothing needs you right now.'),
        'updated' => __('Updated :time'),
        'offline' => __('Could not refresh; trying again.'),
        'mute' => __('Sound off'),
        'unmute' => __('Sound on'),
        'close' => __('Close'),
        'open' => __('Activity: :n need you', ['n' => ':n']),
        'new' => __('New'),
    ];
@endphp
<div id="etp-act" class="no-print" data-url="{{ route('body.live') }}" data-locale="{{ str_replace('_', '-', app()->getLocale()) }}">
    <button type="button" id="etp-act-btn" aria-expanded="false" aria-controls="etp-act-panel" title="{{ __('Activity') }}">
        <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 16V11a6 6 0 1112 0v5l1.5 2h-15L6 16z"/><path d="M10 20.5a2 2 0 004 0"/></svg>
        <span id="etp-act-badge" hidden></span>
        <span class="etp-act-sr" id="etp-act-label">{{ __('Activity') }}</span>
    </button>

    <div id="etp-act-peek" hidden role="status" aria-live="polite"></div>

    <section id="etp-act-panel" hidden aria-labelledby="etp-act-heading">
        <header>
            <h2 id="etp-act-heading">{{ __('Activity') }}</h2>
            <button type="button" id="etp-act-sound" class="etp-act-tool"></button>
            <button type="button" id="etp-act-close" class="etp-act-tool" aria-label="{{ __('Close') }}">
                <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M18 6L6 18M6 6l12 12"/></svg>
            </button>
        </header>
        <div id="etp-act-list"></div>
        <footer id="etp-act-foot"></footer>
    </section>
</div>
<script type="application/json" id="etp-act-first">{!! json_encode($activityFirst, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
<script type="application/json" id="etp-act-words">{!! json_encode($activityWords, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!}</script>
