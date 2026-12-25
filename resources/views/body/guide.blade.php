@extends('layouts.console')

@section('title', __('How this console works'))
@section('subtitle', $body?->name)

@php
    $user = auth()->user();
    $one = __(':one', institution_words());
    $money = $user->can('finance.view');
    // A page that may not be there yet, or not in this console.
    $to = fn (string $route) => \Illuminate\Support\Facades\Route::has($route) ? route($route) : null;
    $schools = \App\Support\Sector::isSchools();

    // Each page is described only if this person can open it.
    $pages = array_values(array_filter([
        [__('Overview'), route('body.dashboard'), __('Where you land. The key figures, each :one\'s report for the month, what is worth asking about, and the money, :one by :one. Change the month at the top right.', institution_words()), true],
        [__('Compliance'), route('body.compliance.index'), __('Your rules, such as the fees each :one may charge, checked against what each :one reports. It shows which rule is out of line, at which :one, and by how much.', institution_words()), $user->can('compliance.view')],
        [__('To look into'), route('body.findings.index'), __('Things the system noticed and cannot explain, most serious first. Each one says what was seen and what to ask. Record the answer once you know what happened.'), $user->can('finding.view')],
        [__('All :many together', institution_words()), route('body.consolidation'), __('Every :one\'s income, spending and cash added up for a month, with a version you can print or save as a PDF.', institution_words()), $money && $user->can('consolidation.view')],
        [__('All :many', ['many' => institution_words()['many']]), route('body.institutions.index'), __('The list of your :many, and which of them are sending their reports. Open one for its own page: the month in full, the year so far, its budget sheet and its daybook, whom to call, and your notes on it.', institution_words()), $user->can('institution.view')],
        [__('Statistics'), route('body.indicators.index'), __('Your own forms: figures you ask your :many for every month, term or year, such as pupils by class or exam results. Who has answered, the totals, a report to print and charts. Where a :one\'s system does not send them, they are typed in here.', institution_words()), $schools && $user->can('indicator.view')],
        [__('Pupils and staff'), $to('body.people.index'), __('How many pupils and staff each :one has, how that has changed, and how many :many the totals cover. No one is named.', institution_words()), $schools && $to('body.people.index') && $user->can('report.view')],
        [__('All staff'), $to('body.people.staff'), __('One list of the staff of all your :many, to search by name, number or post. Every opening is recorded.', institution_words()), $schools && $to('body.people.staff') && $user->can('staff.view')],
        [__('Visits and calls'), $to('body.visits.index'), __('The notes written on your :many after a visit, a call or a meeting, newest first, and the :many nobody has visited lately.', institution_words()), $schools && $to('body.visits.index') && $user->can('institution.view')],
        [__('Budgets compared'), route('body.budgets.compare'), __('Every :one\'s budget for the year on its totals, side by side: income, spending and capital, budgeted against what has come in or gone out, and how much of the year has gone.', institution_words()), $money && $user->can('consolidation.view')],
        [__('What is owed'), route('body.owed'), __('A row for each :one: what it is owed and for how long, what it owes, its staff pay, and the tax and social insurance not yet paid over.', institution_words()), $schools && $money && $user->can('consolidation.view')],
        [__('Compare :many', institution_words()), route('body.daybook.compare'), __('The :many\' daybooks side by side, so you can see how each one spends on the same kind of thing.', institution_words()), $money && $user->can('daybook.compare')],
        [__('What :many send', institution_words()), route('body.capabilities'), __('Which parts of the report each :one\'s system sends. :A_one that does not send a part shows "doesn\'t send this" there, never a zero.', institution_words()), $user->can('capability.view')],
        [__('People'), route('body.manage.users.index'), __('Who can sign in to this console, and what each person may see and do.'), $user->can('user.view')],
        [__('Activity'), route('body.activity'), __('Who did what in this console, newest first: each sign-in, each opening of a daybook or a staff list, each download, answer and change.'), $user->can('audit.view')],
    ], fn ($page) => $page[3]));

    $words = [
        // What the statistics pages say, for whoever may open them.
        ...($schools && $user->can('indicator.view') ? [
            [__('Form, line'), __('A form is a set of figures you ask for together, under Statistics. Each figure on it is a line, such as "Pupils in Form 1".')],
            [__('Added up, or the last one'), __('How a line is read over several months. Days taught are added up. Pupils are the same people again each month, so the last figure is taken.')],
        ] : []),
        [__('Report'), __('The summary :a_one\'s system sends for one month: money in and out, fees, students, staff pay and more. It arrives by itself; nobody types it in.', institution_words())],
        [__('Version, sent again, Corrected'), __('When :a_one\'s figures for a month change, its system sends the month again as a new version. Every version is kept, so you can always see what changed.', institution_words())],
        [__('Still open, closed'), __('A month still open may change as the :one finishes its books. A closed month should not change. If it does, it appears under To look into.', institution_words())],
        [__('Doesn\'t send this'), __('That :one\'s system does not report this figure. It does not mean the figure is zero.', institution_words())],
        [__('From 1 of 2 :many only', institution_words()), __('A total that leaves out :a_one because it did not send that figure. The total for all your :many is not known until every :one sends it.', institution_words())],
        [__('Rule broken, cannot be checked, waived'), __('Broken: the :one\'s figures go against your rule. Cannot be checked: the :one has not sent what the rule needs. Waived: you have allowed an exception.', institution_words())],
        [__('Act now, Needs action, Worth a look'), __('How serious something under To look into is. None of them is proof of wrongdoing; each is a question to ask the :one.', institution_words())],
        // Only where a question can be marked that way.
        ...(\Illuminate\Support\Facades\Route::has('body.findings.ask') ? [[__('Asked, waiting'), __('A question put to the :one that has not been answered yet. It stays open until the answer is recorded.', institution_words())]] : []),
        [__('Daybook'), __('Every entry in :a_one\'s books for a month, line by line, as the :one recorded it.', institution_words())],
        [__('Budget sheet'), __('The :one\'s own budget for the year, with how much of each line has been used so far.', institution_words())],
        [__('Students per class'), __('How many students each class has in the session, as the :one counts them. No student is named.', institution_words())],
        // School fees mean nothing to a body of health facilities.
        ...(institution_words()['one'] === __('health facility') ? [] : [
            [__('Fees for the year'), __('For the school year, as at the end of the month: what the school expects in fees, what it has collected, and what is still owed, by class and by fee, with how many students have paid everything, part or nothing, and how many were never charged. No student is named.')],
        ]),
        [__('Staff list'), __('Who is on :a_one\'s books at the end of a month: staff number, name, department and post, as the :one records them. Never pay. Only some roles can open it, and every opening is recorded.', institution_words())],
        [__('Class 71 · Scolarites'), __('An account class, numbered as in the :one\'s chart of accounts and named in the :one\'s own words.', institution_words())],
    ];
@endphp

@section('content')
<div class="max-w-4xl space-y-10">

    <section>
        <h2 class="font-serif text-xl text-ink">{{ __('What this console is') }}</h2>
        <div class="mt-3 space-y-3 text-[15px] leading-relaxed text-ink-soft">
            <p>{{ trans_choice(
                '{1}Your :one keeps its accounts in its own system.|[2,*]Each of your :count :many keeps its accounts in its own system.',
                max($schoolCount, 1), institution_words() + ['count' => $schoolCount]
            ) }} {{ __('Every month, and again whenever its figures change, that system sends a summary here by itself. It is signed, so it cannot be altered on the way, and nobody types it in.') }}</p>
            <p>{{ __('Here you can see each :one\'s month and year, check them against your rules, see what is worth asking about, and compare the :many.', institution_words()) }}</p>
            <p class="rounded border-l-4 border-accent bg-surface px-4 py-3 text-ink">{{ __('This console never changes :a_one\'s books, never holds or moves money, and is not the official record. When a figure here looks wrong, it is checked in the :one\'s own books.', institution_words()) }}</p>
        </div>
    </section>

    <section>
        <h2 class="font-serif text-xl text-ink">{{ __('Your monthly round') }}</h2>
        <p class="mt-2 text-[15px] text-ink-soft">{{ __(':Many send last month\'s report in the first days of the new month, so early in the month is a good time. It takes about 15 minutes.', institution_words()) }}</p>
        <ol class="mt-4 space-y-4">
            @foreach (array_values(array_filter([
                [__('Did every report arrive?'), __('On the Overview, the first figure says how many :many sent their report, and the table names any that did not. :A_one that sends nothing tells you nothing, so call it first.', institution_words()), true],
                [__('Are your rules followed?'), __('Open Compliance. Red is a rule broken; amber is a rule that cannot be checked because the :one has not sent what it needs.', institution_words()), $user->can('compliance.view')],
                [__('What is worth asking about?'), $user->can('finding.resolve')
                    ? __('Open To look into, most serious first. Read what was seen, ask the :one, and record what you learned. An answered item leaves the list but is kept.', institution_words())
                    : __('Open To look into, most serious first, and read what was seen. Recording the answer is for the people responsible for the money; you will see who answered and what they said.'), true],
                [__('Are your own forms filled in?'), __('Open Statistics. Each form shows how many :many have answered. Open it for those that have not, with whom to call.', institution_words()), $schools && $user->can('indicator.view')],
                [__('How is the money?'), $user->can('consolidation.view')
                    ? __('Open :a_one for its month, its year so far and its daybook, or All :many together for everything added up. Where a total leaves :a_one out, it says so.', institution_words())
                    : __('Open :a_one for its month and its year so far.', institution_words()), $money],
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
            <p>{{ __('Ask the :one\'s bursar or principal. Each item under To look into says what was noticed and what to ask. Most have an ordinary explanation; the point is to know it.', institution_words()) }}</p>
            <p>{{ __('If :a_one has stopped sending, or the console itself seems wrong, tell the people who run this console. They can see whether the :one\'s system is still connected.', institution_words()) }}</p>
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
