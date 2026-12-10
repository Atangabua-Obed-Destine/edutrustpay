{{--
    "How to use this page": the page's own help, from App\Support\PageHelp.
    Open the first time a person comes to a page, then as they last left it
    (desk.js, initPageHelp). Never printed.
--}}
@php
    $pageHelp = \App\Support\PageHelp::current();
@endphp
@if ($pageHelp)
    @php
        $helpKey = \Illuminate\Support\Facades\Route::currentRouteName();
        $helpAi = auth()->check() && \App\Support\Ai\BodyAssistant::available(auth()->user());
    @endphp
    <section class="etp-help no-print" data-etp-help="{{ $helpKey }}">
        <button type="button" class="etp-help-toggle" aria-expanded="false" aria-controls="etp-help-body">
            {!! \App\Support\Icon::svg('help-circle', 'etp-help-icon') !!}
            <span class="etp-help-title">{{ __('How to use this page') }}</span>
            <span class="etp-help-hint">{{ __('what it is for, how to read it, what you can do') }}</span>
            {!! \App\Support\Icon::svg('chevron-down', 'etp-help-chev') !!}
        </button>
        <div id="etp-help-body" class="etp-help-body" hidden>
            <p class="etp-help-for"><span>{{ __('What this page is for') }}</span>{{ $pageHelp['for'] }}</p>

            <div class="etp-help-cols">
                @if ($pageHelp['read'])
                    <div>
                        <h2>{{ __('How to read it') }}</h2>
                        <ul>@foreach ($pageHelp['read'] as $line)<li>{{ $line }}</li>@endforeach</ul>
                    </div>
                @endif
                @if ($pageHelp['do'])
                    <div>
                        <h2>{{ __('What you can do here') }}</h2>
                        <ul>@foreach ($pageHelp['do'] as $line)<li>{{ $line }}</li>@endforeach</ul>
                    </div>
                @endif
            </div>

            @if ($pageHelp['words'])
                <div class="etp-help-words">
                    <h2>{{ __('Words on this page') }}</h2>
                    <dl>
                        @foreach ($pageHelp['words'] as $word => $meaning)
                            <div><dt>{{ $word }}</dt><dd>{{ $meaning }}</dd></div>
                        @endforeach
                    </dl>
                </div>
            @endif

            <div class="etp-help-foot">
                @if ($helpAi && $pageHelp['ask'])
                    <button type="button" class="etp-help-ask" data-etp-ask="{{ $pageHelp['ask'] }}">
                        {!! \App\Support\Icon::svg('sparkles', '') !!} {{ __('Ask the assistant') }}: “{{ $pageHelp['ask'] }}”
                    </button>
                @elseif ($pageHelp['ask'])
                    <span class="etp-help-q">{{ __('A good question to start with') }}: “{{ $pageHelp['ask'] }}”</span>
                @endif
                @if (\Illuminate\Support\Facades\Route::has('body.guide') && $helpKey !== 'body.guide' && ! \App\Support\BodyContext::isOperatorAccount())
                    <a href="{{ route('body.guide') }}">{{ __('How the whole console works') }} →</a>
                @endif
                <button type="button" class="etp-help-close" data-etp-help-close>{{ __('Hide this help') }}</button>
            </div>
        </div>
    </section>
@endif
