{{--
    The activity bubble, PosInnova's activity widget brought to the console:
      - collapsed: a round button floating over the page; the badge counts what
        needs you now (red) or what is in progress (grey); a pulse while
        something needs you. Drag it anywhere: it snaps to the nearest side and
        stays where you put it (this device).
      - open: a panel beside it (a bottom sheet on a phone): "Ask about your
        …" (the AI assistant, when the operator has it on), the quick actions,
        the lines grouped NEEDS YOU NOW / NOT FINISHED / CAME IN TODAY, each
        with its button and, for reminders, "Later", and the reports.
      - something new that needs you: a chime, vibration on phones, the tab
        title flashing and a short "peek" card beside the button; a reminder
        every 3 minutes while it waits.
    The lines come from App\Services\ActivityService (GET body.live, at the
    pace the server says). Its look is in desk.css, its working in desk.js
    (initActivity, initAsk). Everything it lists, the person may already open.
--}}
@php
    $me = auth()->user();
    $activityFirst = app(\App\Services\ActivityService::class)->for($me);
    $health = \App\Support\Sector::isHealth();
    $business = \App\Support\Sector::isBusiness();
    $actAi = \App\Support\Ai\BodyAssistant::available($me);
    $svg = fn (string $name, string $class = '') => \App\Support\Icon::svg($name, $class);

    // The quick actions: what this person can start from anywhere.
    $actQuick = array_values(array_filter([
        ['goto', 'search', __('Go to a page or a name'), null],
        $me->can('indicator.view') && ! $business ? ['link', 'chart-bar', $health ? __('Enter or see statistics') : __('Statistics'), route('body.indicators.index')] : null,
        $me->can('institution.create') && Route::has('body.manage.institutions.create') ? ['link', 'building-plus', $business ? __('Add a branch') : ($health ? __('Add a health facility') : __('Add a school')), route('body.manage.institutions.create')] : null,
        $me->can('user.invite') && Route::has('body.manage.users.create') ? ['link', 'user-plus', __('Add a person'), route('body.manage.users.create')] : null,
        ['print', 'printer', __('Print this page'), null],
        $business ? null : ['link', 'help-circle', __('How this console works'), route('body.guide')],
    ]));

    // The reports: the console's pages, one tap away, with what is waiting on them.
    $badges = [];
    if ($me->can('finding.view')) {
        $badges[route('body.findings.index')] = \App\Models\Finding::query()->open()->get(['institution_id', 'rule'])
            ->unique(fn ($f) => $f->institution_id.'|'.$f->rule)->count();
    }
    $badges[route('body.institutions.index')] = collect($activityFirst['items'])->filter(fn ($i) => str_starts_with($i['id'], 'silent:'))->count();
    $actReports = [];
    foreach ($menu ?? \App\Support\ConsoleMenu::groups() as $group) {
        if (in_array($group['label'], [__('Help'), __('Manage')], true)) {
            continue;
        }
        foreach ($group['items'] as $item) {
            $actReports[] = ['url' => $item['url'], 'icon' => $item['icon'], 'name' => $item['label'], 'hint' => $group['label'], 'badge' => $badges[$item['url']] ?? null];
        }
    }

    $askAbout = $business ? __('Ask about your branches') : ($health ? __('Ask about your health facilities') : __('Ask about your schools'));
    $activityWords = [
        'title' => __('Needs your attention'),
        'btn' => __('Your activity'),
        'btn_needs' => __(':n need you'),
        'btn_total' => __(':n in progress'),
        'empty' => __('Nothing waiting for you. All done!'),
        'g_now' => __('Needs you now'),
        'g_unfinished' => __('Not finished'),
        'g_progress' => __('Came in today'),
        'sound_on' => __('Sound: on'),
        'sound_off' => __('Sound: off'),
        'flash' => __('(:n) Needs your attention'),
        'snooze' => __('Later'),
        'snooze_title' => __('Hide until tomorrow'),
        'chat_title' => $askAbout,
        'thinking' => __('Looking at your figures…'),
        'left' => __(':n questions left today'),
        'network' => __('No connection. Check the internet and try again.'),
    ];
    $actIcons = collect(\App\Services\ActivityService::ICONS)->mapWithKeys(fn ($n) => [$n => $svg($n)])->all();
    $suggest = $health
        ? [__('How are our health facilities doing this month?'), __('Which facilities have not reported, and since when?'), __('Are there disease alerts or medicines out of stock to act on?'), __('What should I look into first?'), __('How did outpatients and deliveries change over the year?')]
        : array_values(array_filter([__('How are our schools doing this month?'), __('Which schools have not reported, and since when?'), $me->can('compliance.view') ? __('Which schools break our rules, and what should I ask them?') : null, __('What should I look into first?'), $me->can('finance.view') ? __('How much in fees is owed, and where?') : null]));
@endphp
<div class="etp-actw no-print" id="etp-act" hidden data-url="{{ route('body.live') }}" @if ($actAi) data-ask="{{ route('body.ask') }}" @endif>
    <button type="button" class="etp-act-btn" id="etp-act-btn" aria-expanded="false" aria-controls="etp-act-panel" aria-label="{{ __('Your activity') }}">
        {!! $svg('clipboard-list') !!}<span class="etp-act-badge" id="etp-act-badge" hidden></span>
    </button>
    <div class="etp-act-peek" id="etp-act-peek" hidden role="status" aria-live="assertive"><b></b><span></span></div>
</div>
<div class="etp-act-back no-print" id="etp-act-back" hidden></div>
<section class="etp-act-panel no-print" id="etp-act-panel" hidden role="dialog" aria-labelledby="etp-act-title">
    <div class="etp-act-grab" aria-hidden="true"></div>
    <div class="etp-act-head">
        <h3 id="etp-act-title">{{ __('Needs your attention') }}</h3>
        <button type="button" class="etp-act-mute" id="etp-act-mute"></button>
        <button type="button" class="etp-act-x" id="etp-act-close" aria-label="{{ __('Close') }}">&times;</button>
    </div>

    @if ($actAi)
        <button type="button" class="etp-ai-open" id="etp-ai-open"><span aria-hidden="true">✨</span> {{ $askAbout }} {!! $svg('chevron-right', 'etp-ai-chev') !!}</button>
        {{-- The AI assistant's chat (Support\Ai\BodyAssistant via POST body.ask); kept for the tab session. --}}
        <div class="etp-ai-view" id="etp-ai-view" hidden>
            <div class="etp-ai-bar">
                <button type="button" class="etp-ai-back" id="etp-ai-back">{!! $svg('arrow-left') !!} {{ __('Back') }}</button>
                <button type="button" class="etp-ai-new" id="etp-ai-new">{{ __('New conversation') }}</button>
            </div>
            <div class="etp-ai-msgs" id="etp-ai-msgs" aria-live="polite">
                <div class="etp-ai-intro">{{ $health
                    ? __('I answer from your body\'s own figures: which facilities reported, patients, births and deaths, disease alerts, medicines, and the findings to look into. I never see a patient\'s name.')
                    : __('I answer from your body\'s own figures: which schools reported, the rules they follow or break, the findings to look into, and the money when you may see it. I never see a pupil\'s name.') }}</div>
                <div class="etp-ai-sugg" id="etp-ai-sugg">
                    @foreach ($suggest as $sg)
                        <button type="button" class="etp-ai-chip">{{ $sg }}</button>
                    @endforeach
                </div>
            </div>
            <form class="etp-ai-form" id="etp-ai-form">
                <textarea id="etp-ai-q" rows="1" maxlength="600" placeholder="{{ __('Ask a question… (e.g. How did we do last month?)') }}" aria-label="{{ __('Your question') }}"></textarea>
                <button type="submit" id="etp-ai-send" aria-label="{{ __('Send') }}">{!! $svg('send') !!}</button>
            </form>
            <div class="etp-ai-foot"><span id="etp-ai-left"></span> · {{ __('AI can make mistakes: check important figures in the reports.') }}</div>
        </div>
    @endif

    @if (count($actQuick) > 1)
        <button type="button" class="etp-qa-tog" id="etp-qa-tog" aria-controls="etp-qa" aria-expanded="false">
            {!! $svg('bolt') !!}<span>{{ __('Quick actions (:n)', ['n' => count($actQuick)]) }}</span>{!! $svg('chevron-down', 'etp-qa-chev') !!}
        </button>
        <div class="etp-qa" id="etp-qa" hidden>
            @foreach ($actQuick as [$kind, $icon, $label, $url])
                @if ($kind === 'link')
                    <a class="etp-qa-tile" href="{{ $url }}">{!! $svg($icon) !!}<span>{{ $label }}</span></a>
                @elseif ($kind === 'goto')
                    <button type="button" class="etp-qa-tile" data-etp-goto data-act-close>{!! $svg($icon) !!}<span>{{ $label }}</span></button>
                @else
                    <button type="button" class="etp-qa-tile" data-act-print>{!! $svg($icon) !!}<span>{{ $label }}</span></button>
                @endif
            @endforeach
        </div>
    @endif

    <div class="etp-act-list" id="etp-act-list"></div>

    @if ($actReports)
        {{-- The reports, one tap away; open or closed is remembered on this device. --}}
        <details class="etp-act-rep" id="etp-act-rep">
            <summary>{!! $svg('chart-pie') !!} {{ __('Reports') }} {!! $svg('chevron-down', 'etp-act-rep-caret') !!}</summary>
            <div class="etp-act-rep-grid">
                @foreach ($actReports as $t)
                    <a href="{{ $t['url'] }}" title="{{ $t['hint'] }}">{!! $svg($t['icon']) !!}<span>{{ $t['name'] }}</span>@if ($t['badge'])<em>{{ $t['badge'] }}</em>@endif</a>
                @endforeach
            </div>
        </details>
    @endif
</section>
<script type="application/json" id="etp-act-first">{!! json_encode($activityFirst, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
<script type="application/json" id="etp-act-words">{!! json_encode($activityWords, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!}</script>
<script type="application/json" id="etp-act-icons">{!! json_encode($actIcons, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
