@extends('layouts.console')

@section('title', __('How this console works'))
@section('subtitle', $body?->name)

@php
    $user = auth()->user();
    $money = $user->can('finance.view');

    // Each page is described only if this person can open it.
    $pages = array_values(array_filter([
        [__('Overview'), route('body.dashboard'), __('Where you land. Who has reported for the month and who to call, how the statistics stand, the service\'s patients, admissions, births and deaths over a year, the diseases to report and the medicines that ran out. Change the month at the top right.'), true],
        [__('Statistics (RMA, CHS)'), route('body.indicators.index'), __('The forms the facilities fill each month: the Ministry\'s RMA, the service\'s own statistics, and any project\'s. Who has sent each one, the totals by facility and by level, the data set report to print, and the DHIS2 export. A facility with no computer has its figures typed in here.'), $user->can('indicator.view')],
        [__('Disease alerts'), route('body.health.diseases'), __('Every notifiable disease the facilities reported, month by month for a year, and where. Exact counts.'), $user->can('institution.view')],
        [__('Pharmacy and stock'), route('body.health.pharmacy'), $money ? __('The essential drugs each facility ran out of, and for how many months running, with the stock\'s value, what expired and what was lost.') : __('The essential drugs each facility ran out of, and for how many months running.'), $user->can('institution.view')],
        [__('All health facilities'), route('body.institutions.index'), __('The list of your facilities. Open one for its own page: its month in patients, births, deaths, diseases and medicines, and a year of each.'), $user->can('institution.view')],
        [__('To look into'), route('body.findings.index'), __('Things the system noticed, most serious first: a maternal death, a disease to report, a drug that ran out, a caesarean rate out of line. Each says what was seen and what to ask. Record the answer once you know.'), $user->can('finding.view')],
        [__('Compliance'), route('body.compliance.index'), __('Your rules, checked against what each facility reports.'), $user->can('compliance.view')],
        [__('What health facilities send'), route('body.capabilities'), __('Which parts of the report each facility\'s system sends. A part it does not send shows "doesn\'t send this", never a zero.'), $user->can('capability.view')],
        [__('All health facilities together'), route('body.consolidation'), __('Every facility\'s income, spending and cash added up for a month, to print or save.'), $money && $user->can('consolidation.view')],
        [__('Budgets compared'), route('body.budgets.compare'), __('Every facility\'s budget for the year, side by side.'), $money && $user->can('consolidation.view')],
        [__('People'), route('body.manage.users.index'), __('Who can sign in to this console, and what each person may see and do. The money is shown only to roles given "See the money".'), $user->can('user.view')],
    ], fn ($page) => $page[3]));

    $words = array_values(array_filter([
        [__('Report'), __('The summary a facility\'s system sends for one month: patients, maternity, deaths, diseases, pharmacy and its statistics. It arrives by itself, signed; nobody types it in.'), true],
        [__('Statistics, data set, indicator'), __('A data set is a form filled each month, such as the Ministry\'s RMA; each line on it is an indicator, such as "new consultations by sex and age". A facility\'s system counts most lines from its own records; the rest are typed in.'), true],
        [__('Not recorded, does not apply'), __('A figure a facility could not give. It is never counted as zero, and a total that leaves it out says so.'), true],
        [__('Quarterly line'), __('A line filled only in March, June, September and December, for the whole quarter.'), true],
        [__('On time'), __('Sent by the due day set on the data set (the RMA: by the 5th of the next month). No due day, no on-time figure.'), true],
        [__('Check broken'), __('Two figures that cannot both be right, such as more malaria positives than malaria tests. The month is kept; the figure is a question to ask the facility.'), true],
        [__('Notifiable disease'), __('A disease the health authorities must be told about, such as measles or cholera. Exact counts, from the facility\'s own records.'), true],
        [__('Fewer than 5'), __('A diagnosis seen fewer than five times in a month shows this way, so nobody can be picked out. No patient is ever named.'), true],
        [__('Beds used'), __('The nights patients spent in beds over the nights the beds were available.'), true],
        [__('Doesn\'t send this'), __('That facility\'s system does not report this part. It does not mean zero.'), true],
        [__('Version, corrected'), __('When a facility\'s figures for a month change, its system sends the month again. Every version is kept.'), true],
        [__('DHIS2 export'), __('The month\'s figures in the Ministry\'s DHIS2 format, for facilities and lines given their DHIS2 codes. Anything without a code is left out and listed, never guessed.'), $user->can('indicator.view')],
        [__('See the money'), __('Cash, insurers, stock values, budgets and the questions about them, shown only to roles given it.'), true],
    ], fn ($w) => $w[2]));
@endphp

@section('content')
<div class="max-w-4xl space-y-10">

    <section>
        <h2 class="font-serif text-xl text-ink">{{ __('What this console is') }}</h2>
        <div class="mt-3 space-y-3 text-[15px] leading-relaxed text-ink-soft">
            <p>{{ trans_choice('{1}Your health facility keeps its records in its own system.|[2,*]Each of your :count health facilities keeps its records in its own system.', max($facilityCount, 1), ['count' => $facilityCount]) }} {{ __('Every month, and again whenever its figures change, that system sends its month here by itself: patients, maternity, deaths, diseases, pharmacy, and the statistics you ask for. It is signed, so it cannot be altered on the way.') }}</p>
            <p>{{ __('Here you can see who has reported, read the service\'s figures, follow diseases and medicines, print the forms the Ministry asks for, and see what is worth asking each facility about.') }}</p>
            <p class="rounded border-l-4 border-accent bg-surface px-4 py-3 text-ink">{{ __('This console never changes a facility\'s records and never names a patient. When a figure here looks wrong, it is checked in the facility\'s own records.') }}</p>
        </div>
    </section>

    <section>
        <h2 class="font-serif text-xl text-ink">{{ __('Your monthly round') }}</h2>
        <p class="mt-2 text-[15px] text-ink-soft">{{ __('Facilities send last month in the first days of the new month; the RMA is due in DHIS2 by the 5th. Early in the month is a good time.') }}</p>
        <ol class="mt-4 space-y-4">
            @foreach (array_values(array_filter([
                [__('Has every facility reported?'), __('On the Overview, the first figure says how many reported, and the list below names the others with who to call. Call them first.'), true],
                [__('Are the statistics complete?'), __('Open Statistics. Each form shows who has sent it, who is late, and checks that are broken. Type in the figures of a facility with no computer, then print the data set report or take the DHIS2 export.'), $user->can('indicator.view')],
                [__('Any disease to report?'), __('Look at Disease alerts. A notifiable disease is reported to the district as the rules require, whatever the console says.'), true],
                [__('Any medicine run out?'), __('Look at Pharmacy and stock. A drug out for more than a month is shown in red.'), true],
                [__('What is worth asking about?'), __('Open To look into, most serious first, read what was seen, and record what you learned.'), $user->can('finding.view')],
                [__('How is the money?'), __('Open Finances for everything added up, or a facility for its month and year.'), $money],
            ], fn ($step) => $step[2])) as $i => [$title, $text])
                <li class="flex gap-4">
                    <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-accent text-sm font-semibold text-white">{{ $i + 1 }}</span>
                    <div>
                        <p class="font-medium text-ink">{{ $title }}</p>
                        <p class="mt-0.5 text-[15px] text-ink-soft">{{ $text }}</p>
                    </div>
                </li>
            @endforeach
        </ol>
    </section>

    <section>
        <h2 class="font-serif text-xl text-ink">{{ __('What each page is for') }}</h2>
        <dl class="mt-4 divide-y divide-rule rounded border border-rule bg-surface">
            @foreach ($pages as [$name, $href, $text])
                <div class="grid gap-1 px-4 py-3 sm:grid-cols-[12rem_1fr] sm:gap-4">
                    <dt><a href="{{ $href }}" class="font-medium text-ink underline underline-offset-2 hover:text-ink-soft">{{ $name }}</a></dt>
                    <dd class="text-sm text-ink-soft">{{ $text }}</dd>
                </div>
            @endforeach
        </dl>
    </section>

    <section>
        <h2 class="font-serif text-xl text-ink">{{ __('Words you will see') }}</h2>
        <dl class="mt-4 divide-y divide-rule rounded border border-rule bg-surface">
            @foreach ($words as [$word, $meaning])
                <div class="grid gap-1 px-4 py-3 sm:grid-cols-[14rem_1fr] sm:gap-4">
                    <dt class="font-medium text-ink">{{ $word }}</dt>
                    <dd class="text-sm text-ink-soft">{{ $meaning }}</dd>
                </div>
            @endforeach
        </dl>
    </section>

    <section>
        <h2 class="font-serif text-xl text-ink">{{ __('When something looks wrong') }}</h2>
        <div class="mt-3 space-y-3 text-[15px] leading-relaxed text-ink-soft">
            <p>{{ __('Ask the facility\'s medical director, matron or the person who keeps its records. Each item under To look into says what was noticed and what to ask. Most have an ordinary explanation; the point is to know it.') }}</p>
            <p>{{ __('If a facility has stopped sending, or the console itself seems wrong, tell the people who run this console. They can see whether the facility\'s system is still connected.') }}</p>
        </div>
    </section>

    @if ($user->guide_hidden_at && ! \App\Support\BodyContext::isImpersonating())
        <section class="border-t border-rule pt-6">
            <form method="POST" action="{{ route('body.guide.restore') }}" class="flex flex-wrap items-center gap-3 text-sm">
                @csrf
                <span class="text-ink-soft">{{ __('You hid the "Start here" box on the Overview.') }}</span>
                <button type="submit" class="rounded border border-rule-strong px-3 py-1 text-ink-soft hover:bg-surface-sunk">{{ __('Show it again') }}</button>
            </form>
        </section>
    @endif
</div>
@endsection
