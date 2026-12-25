@extends('layouts.console')

@section('title', __('Overview'))
@section('subtitle', period_text($period))

@section('hero')
    @php $heroBody = \App\Support\BodyContext::currentBody(); $heroUser = auth()->user(); @endphp
    @include('body.partials.hero', [
        'line' => ($heroBody?->name).($filter->isOn() ? ' · '.$filter->label() : '').' · '.trans_choice('{0}no :many yet|{1}1 :one|[2,*]:count :many', $institutions->count(), ['count' => $institutions->count()] + institution_words()),
        'actions' => array_values(array_filter([
            $heroUser->can('compliance.view') ? ['label' => __('Compliance'), 'url' => route('body.compliance.index', $filter->query()), 'icon' => 'scale', 'primary' => true] : null,
            $heroUser->can('finding.view') ? ['label' => __('To look into'), 'url' => route('body.findings.index', $filter->query()), 'icon' => 'zoom-question', 'badge' => $findingGroups->count() ?: null] : null,
            $heroUser->can('finance.view') && $heroUser->can('consolidation.view') ? ['label' => __('All :many together', institution_words()), 'url' => route('body.consolidation', ['period' => $period] + $filter->query()), 'icon' => 'coins'] : null,
            $heroUser->can('indicator.view') ? ['label' => __('Statistics'), 'url' => route('body.indicators.index'), 'icon' => 'chart-bar'] : null,
            ['label' => __('Print'), 'url' => null, 'icon' => 'printer', 'print' => true],
        ])),
    ])
@endsection

@php
    $toneText = ['good' => 'text-emerald-700', 'warn' => 'text-amber-700', 'bad' => 'font-medium text-rose-700', 'muted' => 'text-ink-muted'];
    $toneDot = ['good' => 'bg-emerald-500', 'warn' => 'bg-amber-500', 'bad' => 'bg-rose-600', 'muted' => 'bg-rule-strong'];
    $showTotals = $institutions->count() > 1;
    // With many schools the totals stand on their own and each school is folded under them.
    $fold = $institutions->count() > \App\Services\OverviewService::FOLD_ABOVE;
    // A total always says how many schools it covers when it is not all of them.
    $total = fn ($aggregate) => (object) [
        'text' => $aggregate->formatted(),
        'has' => $aggregate->hasFigures(),
        'cover' => ! $aggregate->hasFigures() || $aggregate->isComplete() ? null : __('for :covered of :total :many', [
            'covered' => $aggregate->coveredCount(), 'total' => $aggregate->total_sources(), 'many' => $aggregate->total_sources() === 1 ? $overview->one : $overview->many,
        ]),
    ];
    // Links that leave the page keep the deanery or type chosen here.
    $keep = fn (string $href) => $filter->isOn() && ! str_starts_with($href, '#')
        ? $href.(str_contains($href, '?') ? '&' : '?').http_build_query($filter->query())
        : $href;
@endphp

@section('content')

    {{--
        0. WHO THIS IS FOR, AND WHERE TO START.

        Someone signing in for the first time met a wall of tables with no word
        on what the console is for. The welcome says it in two sentences, and
        the guide below it stays open until the person hides it themselves.
    --}}
    @php
        $user = auth()->user();
        $roleName = $user->roles->first()?->display_name;
        $canAct = ! \App\Support\BodyContext::isImpersonating();
        $showGuide = $user->guide_hidden_at === null;
    @endphp

    @if ($institutions->isNotEmpty())
        <p class="mb-5 max-w-3xl text-sm text-ink-soft">
            {{ trans_choice(
                '{1}Here is how your :one stands for :month: whether its report arrived, whether it follows :rules, and what is worth asking about.|[2,*]Here is how your :count :many stand for :month: whether their reports arrived, whether they follow :rules, and what is worth asking about.',
                $institutions->count(),
                ['count' => $institutions->count(), 'one' => $overview->one, 'many' => $overview->many, 'month' => period_text($period), 'rules' => $overview->oneSchool ? __('the rules set for it') : __('your rules')]
            ) }}
            @if ($roleName)<span class="text-ink-muted">· {{ __('Signed in as :role', ['role' => $roleName]) }}</span>@endif
        </p>
    @endif

    <x-institution-filter :filter="$filter" />

    {{-- WORK FOR THIS PERSON BY NAME: a follow-up he was given, one he opened that is late, a reply that did not come. --}}
    @if ($waitingForYou->isNotEmpty())
        <section aria-label="{{ __('Waiting for you') }}" class="mb-6 rounded border border-amber-300 bg-amber-50 px-4 py-3">
            <h2 class="text-sm font-semibold text-ink">{{ __('Waiting for you') }}</h2>
            <ul class="mt-1 divide-y divide-amber-200">
                @foreach ($waitingForYou->take(6) as $line)
                    <li class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-2 text-sm">
                        <span class="min-w-0">
                            <span class="font-medium {{ $line->overdue ? 'text-rose-800' : 'text-ink' }}">{{ $line->title }}</span>
                            <span class="block text-ink-soft">{{ $line->text }}</span>
                        </span>
                        <a href="{{ $line->url }}" class="shrink-0 font-medium text-ink underline underline-offset-2 hover:text-ink-soft">{{ __('Open') }}</a>
                    </li>
                @endforeach
            </ul>
            @if ($waitingForYou->count() > 6)
                <p class="mt-1 text-xs text-ink-soft">{{ __('And :count more. The follow-ups are at the foot of Compliance, the questions under To look into.', ['count' => $waitingForYou->count() - 6]) }}</p>
            @endif
        </section>
    @endif

    @if ($institutions->isEmpty())
        <div class="mb-8 rounded border border-dashed border-rule-strong bg-surface p-8 text-center text-sm text-ink-muted">
            {{ $filter->isOn()
                ? __('None of your :many is both of these. Choose another part or another type.', institution_words())
                : __('No :many are connected yet. Once one is, this page shows how it is doing.', institution_words()) }}
        </div>
    @else
        {{--
            1. THE KEY FIGURES.

            Reporting comes first on purpose: knowing who has gone quiet is worth
            more than any total (brief section 10). A state carries a symbol and
            words as well as its colour; an amount is plain ink, with what it
            leaves out said beside it.
        --}}
        @php
            $tileMark = [
                'good' => ['✓', 'bg-emerald-100 text-emerald-800'],
                'warn' => ['!', 'bg-amber-100 text-amber-800'],
                'bad' => ['✕', 'bg-rose-100 text-rose-800'],
                'muted' => ['–', 'bg-surface-sunk text-ink-muted'],
            ];
        @endphp
        <section aria-label="{{ __('Key figures') }}" class="mb-6 grid grid-cols-2 gap-2 sm:gap-3 xl:grid-cols-3">
            @foreach ($overview->tiles as $tile)
                <a href="{{ $keep($tile->href) }}" class="group flex min-w-0 flex-col rounded border border-rule bg-surface px-3 py-3 transition-colors hover:border-rule-strong sm:px-4">
                    <span class="flex items-center justify-between gap-2">
                        <span class="text-xs font-medium text-ink-muted">{{ $tile->label }}</span>
                        @if ($tile->tone)
                            <span class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-[11px] font-bold {{ $tileMark[$tile->tone][1] }}" aria-hidden="true">{{ $tileMark[$tile->tone][0] }}</span>
                        @endif
                    </span>
                    <span class="mt-1 text-xl font-semibold tabular-nums leading-tight text-ink sm:text-2xl">
                        @if ($tile->value === null)
                            <span class="text-base font-normal italic text-ink-muted">{{ __('not sent') }}</span>
                        @else
                            {{ $tile->value }}@if ($tile->unit)<span class="ml-1 text-sm font-normal text-ink-muted">{{ $tile->unit }}</span>@endif
                        @endif
                    </span>
                    @if ($tile->caveat)
                        <span class="mt-1 text-xs font-medium text-amber-800">{{ $tile->caveat }}</span>
                    @endif
                    @if ($tile->hint)
                        <span class="mt-1 text-xs leading-snug text-ink-soft group-hover:underline">{{ $tile->hint }}</span>
                    @endif
                </a>
            @endforeach
        </section>
        @can('finance.view')
            <x-part-months :parts="$parts" class="-mt-3 mb-6" />
        @endcan

        {{-- 2. WHERE TO START, until the person hides it. --}}
        @if ($showGuide)
            <section class="no-print mb-8 rounded border border-rule bg-surface px-5 py-4" aria-labelledby="start-here">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 id="start-here" class="font-serif text-lg text-ink">{{ __('Start here') }}</h2>
                    <span class="text-xs text-ink-muted">{{ __('About 15 minutes, once a month') }}</span>
                </div>
                <p class="mt-1 max-w-3xl text-sm text-ink-soft">
                    {{ __('Each :one\'s own accounting system sends its figures here by itself every month. Nobody types them in, and nothing you do here changes a :one\'s books. Your job is to notice what needs asking about. Go through these steps, in this order:', ['one' => $overview->one]) }}
                </p>

                <ol class="mt-4 grid gap-3 md:grid-cols-2 xl:grid-cols-4">
                    @php
                        $steps = [
                            $overview->oneSchool
                                ? [__('Did the report arrive?'), __('If it did not, find out why it was not sent.'), '#schools', __('Your :one, below', ['one' => $overview->one]), true]
                                : [__('Did every report arrive?'), __('A :one that sends nothing tells you nothing, so call it first.', ['one' => $overview->one]), '#schools', __('Your :many, below', ['many' => $overview->many]), true],
                            [$overview->oneSchool ? __('Are the rules followed?') : __('Are your rules followed?'), __('See which fee or rule is out of line, and by how much.'), route('body.compliance.index'), __('Compliance'), $user->can('compliance.view')],
                            [__('What is worth asking about?'), $user->can('finding.resolve')
                                ? __('Questions the system cannot explain. They are not proof of anything. Answer each one once you know what happened.')
                                : __('Questions the system cannot explain. They are not proof of anything. You will see who answered each one and what they said.'),
                                $user->can('finding.view') ? route('body.findings.index') : '#look-into', __('To look into'), true],
                            $user->can('consolidation.view')
                                ? [__('How is the money?'), __('Open a :one for its month, its year so far and its daybook, or see all of them added up.', ['one' => $overview->one]), route('body.consolidation', ['period' => $period]), __('All :many together', institution_words()), true]
                                : [__('How is the money?'), __('Open a :one for its month and its year so far.', ['one' => $overview->one]), '#money', __('The money, below'), $user->can('finance.view')],
                        ];
                        $steps = array_values(array_filter($steps, fn ($step) => $step[4]));
                    @endphp
                    @foreach ($steps as $i => [$title, $text, $href, $linkText])
                        <li class="flex gap-3 rounded border border-rule bg-surface-sunk/50 p-3">
                            <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-accent text-xs font-semibold text-white">{{ $i + 1 }}</span>
                            <span class="min-w-0 text-sm">
                                <span class="block font-medium text-ink">{{ $title }}</span>
                                <span class="mt-0.5 block text-ink-soft">{{ $text }}</span>
                                <a href="{{ $href }}" class="mt-1 inline-block font-medium text-ink underline underline-offset-2 hover:text-ink-soft">{{ $linkText }} →</a>
                            </span>
                        </li>
                    @endforeach
                </ol>

                <div class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-rule pt-3 text-sm">
                    <p class="text-ink-muted">{{ __('"Doesn\'t send this" means a :one\'s system does not report that figure. It does not mean zero.', ['one' => $overview->one]) }}</p>
                    <div class="flex items-center gap-4">
                        <a href="{{ route('body.guide') }}" class="text-ink underline underline-offset-2 hover:text-ink-soft">{{ __('Read the full guide') }}</a>
                        @if ($canAct)
                            <form method="POST" action="{{ route('body.guide.hide') }}">
                                @csrf
                                <button type="submit" class="rounded border border-rule-strong px-3 py-1 text-ink-soft hover:bg-surface-sunk">{{ __('I know my way, hide this') }}</button>
                            </form>
                        @endif
                    </div>
                </div>
            </section>
        @endif

        {{--
            3. ONE ROW PER SCHOOL, THOSE TO ACT ON FIRST.

            Among forty rows in the order of the alphabet, the seven that sent
            nothing are easily passed over. A long list folds what needs nothing.
        --}}
        <section id="schools" class="mb-8 scroll-mt-4">
            <h2 class="mb-3 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ $overview->oneSchool ? __('Your :one', ['one' => $overview->one]) : __('Your :many', ['many' => $overview->many]) }}</h2>

            @if (! $fold)
                @include('body.partials.overview-schools', ['rows' => $overview->attention->concat($overview->others)])
            @else
                @if ($overview->attention->isNotEmpty())
                    <p class="mb-2 text-sm text-ink">{{ trans_choice('{1}1 :one needs your attention: its report is late, it breaks a rule or a question needs action.|[2,*]:count :many need your attention: a report is late, a rule is broken or a question needs action.', $overview->attention->count(), ['count' => $overview->attention->count(), 'one' => $overview->one, 'many' => $overview->many]) }}</p>
                    @include('body.partials.overview-schools', ['rows' => $overview->attention])
                @endif
                @if ($overview->others->isNotEmpty())
                    <details class="mt-3 rounded border border-rule bg-surface" data-open-on-paper>
                        <summary class="cursor-pointer px-4 py-3 text-sm font-medium text-ink">
                            {{ trans_choice('{1}1 :one with nothing to do|[2,*]:count :many with nothing to do', $overview->others->count(), ['count' => $overview->others->count(), 'one' => $overview->one, 'many' => $overview->many]) }}
                            <span class="block text-xs font-normal text-ink-muted sm:inline">{{ $compliance ? __('No report is late, no rule is broken and no question needs action.') : __('No report is late and no question needs action.') }}
                                @php $unchecked = $overview->others->filter(fn ($row) => ($row->rules?->unknown ?? 0) > 0)->count(); @endphp
                                @if ($unchecked > 0){{ trans_choice('{1}At 1 of them a rule cannot be checked yet.|[2,*]At :count of them a rule cannot be checked yet.', $unchecked, ['count' => $unchecked]) }}@endif
                            </span>
                        </summary>
                        @include('body.partials.overview-schools', ['rows' => $overview->others])
                    </details>
                @endif
            @endif
            <p class="mt-2 text-xs text-ink-muted">
                @can('finance.view'){{ __('Amounts are in :currency. Fees are running totals up to the end of the month chosen above.', ['currency' => config('platform.currency')]) }}@endcan
                {{ __('Rules and things to look into are as they stand today.') }}
            </p>
        </section>
    @endif

    {{-- 4. WHAT TO ASK ABOUT, ONE LINE A KIND, MOST SERIOUS FIRST. --}}
    @php $mayList = auth()->user()->can('finding.view'); $lines = $mayList ? $overview->questions->take(6) : $overview->questions; @endphp
    <section id="look-into" class="mb-8 scroll-mt-4">
        <div class="mb-3 flex items-center justify-between">
            <h2 class="text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('To look into') }}</h2>
            @can('finding.view')
                <a href="{{ route('body.findings.index', $filter->query()) }}" class="text-sm text-ink-muted hover:underline">{{ __('See all') }}</a>
            @endcan
        </div>

        @if ($overview->hidden > 0)
            @include('body.partials.finding-hidden', ['hidden' => $overview->hidden])
        @endif

        @if ($findingGroups->isEmpty())
            <p class="rounded border border-rule bg-surface px-4 py-3 text-sm text-ink-muted">{{ $overview->hidden > 0 ? __('Nothing else is open.') : __('Nothing at the moment.') }}</p>
        @else
            <p class="mb-3 text-sm text-ink-muted">{{ __('The system noticed these and cannot explain them. They are questions to ask, not proof of anything. Click one to read it.') }}</p>
            <div class="space-y-2">
                @foreach ($lines as $line)
                    @if ($line->groups->count() === 1)
                        @include('body.partials.finding-compact', ['group' => $line->groups->first()])
                    @else
                        @include('body.partials.finding-kind', ['line' => $line])
                    @endif
                @endforeach
            </div>
            @if ($overview->questions->count() > $lines->count())
                <p class="mt-3 text-sm"><a href="{{ route('body.findings.index', $filter->query()) }}" class="text-ink underline underline-offset-2 hover:text-ink-soft">{{ trans_choice('{1}1 more kind of question|[2,*]:count more kinds of question', $overview->questions->count() - $lines->count(), ['count' => $overview->questions->count() - $lines->count()]) }}</a></p>
            @endif
        @endif
    </section>

    {{-- Everything below is money: shown to those given "See the money". --}}
    @can('finance.view')

    {{--
        5. THE MONEY, SCHOOL BY SCHOOL.

        A total of the schools that happened to send a figure reads as the whole
        body's position when it is not, so each total says how many schools it
        covers right beside the amount (brief section 7.4). With forty schools one
        is nearly always missing: leaving the total out meant never having it.
    --}}
    <section id="money" class="mb-8 scroll-mt-4">
        <div class="mb-3 flex items-center justify-between">
            <h2 class="text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('Money for :month', ['month' => period_text($period)]) }}</h2>
            @can('consolidation.view')
                <a href="{{ route('body.consolidation', ['period' => $period] + $filter->query()) }}" class="text-sm text-ink-muted hover:underline">{{ __('All :many together', institution_words()) }}</a>
            @endcan
        </div>

        @if ($fold)
            @include('body.partials.overview-totals', ['items' => [
                __('Income') => $total($position['income']), __('Spending') => $total($position['expenditure']),
                __('Income less spending') => $total($position['surplus']), __('Cash at month end') => $total($position['cash_closing']),
            ]])
            @php $unbalanced = collect($position['rows'])->filter(fn ($row) => $row->balanced === false); @endphp
            @if ($unbalanced->isNotEmpty())
                <p class="mt-2 text-sm font-medium text-rose-700">{{ __('The books do not add up at :names.', ['names' => $unbalanced->map(fn ($row) => $row->institution->name)->implode(', ')]) }}</p>
            @endif
            @include('body.partials.overview-fold')
        @endif
        <div class="overflow-x-auto rounded border border-rule">
            <table class="stack min-w-full divide-y divide-rule text-sm">
                <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                    <tr>
                        <th class="px-4 py-2 font-semibold">{{ ucfirst($overview->one) }}</th>
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Income') }}</th>
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Spending') }}</th>
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Income less spending') }}</th>
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Cash at month end') }}</th>
                        <th class="px-4 py-2 font-semibold">{{ __('Books add up') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-rule bg-surface">
                    @foreach ($position['rows'] as $row)
                        <tr>
                            <td class="px-4 py-2">
                                <a href="{{ route('body.institutions.show', ['institution' => $row->institution, 'period' => $period]) }}"
                                   class="font-medium text-ink underline-offset-2 hover:underline">{{ $row->institution->name }}</a>
                            </td>
                            <td data-label="{{ __('Income') }}" class="px-4 py-2 text-right"><x-figure :figure="$row->income" /></td>
                            <td data-label="{{ __('Spending') }}" class="px-4 py-2 text-right"><x-figure :figure="$row->expenditure" /></td>
                            <td data-label="{{ __('Income less spending') }}" class="px-4 py-2 text-right"><x-figure :figure="$row->surplus" /></td>
                            <td data-label="{{ __('Cash at month end') }}" class="px-4 py-2 text-right"><x-figure :figure="$row->cash_closing" /></td>
                            <td data-label="{{ __('Books add up') }}" class="px-4 py-2">
                                @if ($row->balanced === null)
                                    <span class="text-xs text-ink-muted">—</span>
                                @elseif ($row->balanced)
                                    <span class="text-xs text-emerald-700">{{ __('yes') }}</span>
                                @else
                                    {{-- Accepted at ingest on purpose: refusing it would
                                         make this institution look silent rather than alarming. --}}
                                    <span class="rounded bg-rose-100 px-1.5 py-0.5 text-xs font-semibold text-rose-800">{{ __('no') }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
                @if ($showTotals)
                    <tfoot class="border-t-2 border-rule-strong bg-surface-sunk font-medium">
                        <tr>
                            <td class="px-4 py-2 text-ink">{{ __('All :many', ['many' => $overview->many]) }}</td>
                            @foreach (['income' => __('Income'), 'expenditure' => __('Spending'), 'surplus' => __('Income less spending'), 'cash_closing' => __('Cash at month end')] as $key => $label)
                                @php $sum = $total($position[$key]); @endphp
                                <td data-label="{{ $label }}" class="px-4 py-2 text-right tabular-nums {{ $sum->has ? 'text-ink' : 'text-xs font-normal text-ink-muted' }}"><span class="block">{{ $sum->text }}@if ($sum->cover)<span class="block text-xs font-normal text-amber-800">{{ $sum->cover }}</span>@endif</span></td>
                            @endforeach
                            <td></td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
        @if ($fold) </details> @endif
    </section>

    {{-- 6. FEES, SCHOOL BY SCHOOL. Only for schools: a hospital has no school fees. --}}
    @if ($institutions->contains(fn ($i) => \App\Support\InstitutionType::isSchool($i->type)))
    <section id="fees" class="mb-8 scroll-mt-4">
        @php
            $feeRows = collect($collections['rows'])->filter(fn ($row) => \App\Support\InstitutionType::isSchool($row->institution->type));
            $yearRows = $feeRows->where('basis', 'year');
            $runningRows = $feeRows->filter(fn ($row) => $row->basis === 'running' && $row->expected->state() !== \App\Support\Figure::NOT_APPLICABLE);
            // Over the schools listed here, and only those: a shop in the same body has no fees to be missing.
            $sumFees = fn (string $key) => \App\Support\Figure::sum($feeRows->mapWithKeys(fn ($row) => [$row->institution->id => $row->{$key}])->all());
            $feeTotals = [__('Expected') => $total($sumFees('expected')), __('Collected') => $total($sumFees('collected')), __('Still owed') => $total($sumFees('receivables'))];
            // The overall share only over the schools of which both are known: what they expect, and how much of it is paid.
            $bothSent = $feeRows->filter(fn ($row) => $row->expected->hasValue() && $row->collection_rate !== null);
            // One still being set up is not waited for, here as in the count of reports.
            $feesFrom = $feeRows->reject(fn ($row) => $row->expected->state() === \App\Support\Figure::SETTING_UP)->count();
            $expectedOfBoth = \EdutrustPay\Contract\Money::sum($bothSent->map(fn ($row) => $row->expected->money())->values()->all());
            $paidOfBoth = $bothSent->sum(fn ($row) => (float) $row->expected->money()->value() * (float) $row->collection_rate);
            $shareKnown = $bothSent->isNotEmpty() && ! $expectedOfBoth->isZero();
            $feeTotals[__('Share paid')] = (object) [
                'text' => $shareKnown ? round($paidOfBoth / (float) $expectedOfBoth->value() * 100).'%' : __('not known'),
                'has' => $shareKnown,
                'cover' => $shareKnown && $bothSent->count() < $feesFrom
                    ? __('for :covered of :total :many', ['covered' => $bothSent->count(), 'total' => $feesFrom, 'many' => $feesFrom === 1 ? $overview->one : $overview->many]) : null,
            ];
            $isLow = fn ($row) => $row->collection_rate !== null && (float) $row->collection_rate < 0.5;
        @endphp
        <h2 class="mb-1 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('Fees for the school year, as at the end of :month', ['month' => period_text($period)]) }}</h2>
        <p class="mb-3 text-xs text-ink-muted">
            {{ __('What each :one expects in fees for the year, what it has collected and what is still owed, from its own fee records.', institution_words()) }}
            {{ __('Money paid ahead is in what was collected and not in the share paid.') }}
            @if ($runningRows->isNotEmpty())
                {{ __('Marked *: the :one\'s system does not send its fees for the year yet, so its figures run from the day it started using the system, and what is owed comes from its books.', institution_words()) }}
            @endif
        </p>

        @if ($fold)
            @include('body.partials.overview-totals', ['items' => $feeTotals])
            @if ($runningRows->isNotEmpty() && $yearRows->isNotEmpty())
                <p class="mt-1 text-xs text-ink-muted">{{ __('The totals add the figures for the year to those marked * in the list.') }}</p>
            @endif
            @php $low = $feeRows->filter($isLow)->sortBy(fn ($row) => (float) $row->collection_rate); @endphp
            @if ($low->isNotEmpty())
                <p class="mt-2 text-sm text-ink-soft"><span class="font-medium text-amber-800">{{ trans_choice('{1}Less than half of the fees paid at 1 :one:|[2,*]Less than half of the fees paid at :count :many:', $low->count(), ['count' => $low->count(), 'one' => $overview->one, 'many' => $overview->many]) }}</span>
                    {{ $low->take(5)->map(fn ($row) => $row->institution->name.' ('.round((float) $row->collection_rate * 100).'%)')->implode(', ') }}{{ $low->count() > 5 ? ' '.__('and :count more', ['count' => $low->count() - 5]) : '' }}.</p>
            @endif
            @include('body.partials.overview-fold')
        @endif
        <div class="overflow-x-auto rounded border border-rule">
            <table class="stack min-w-full divide-y divide-rule text-sm">
                <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                    <tr>
                        <th class="px-4 py-2 font-semibold">{{ ucfirst($overview->one) }}</th>
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Expected') }}</th>
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Collected') }}</th>
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Still owed') }}</th>
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Share paid') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-rule bg-surface">
                    @foreach ($feeRows as $row)
                        <tr>
                            <td class="px-4 py-2">
                                <a href="{{ route('body.institutions.monthly', ['institution' => $row->institution, 'period' => $period]) }}#fees" class="font-medium text-ink underline-offset-2 hover:underline">{{ $row->institution->name }}</a>
                                @if ($row->basis === 'year')
                                    <span class="block text-xs text-ink-muted">{{ $row->fee_session }}</span>
                                @elseif ($row->basis === 'running' && $row->expected->state() !== \App\Support\Figure::NOT_APPLICABLE)
                                    <span class="text-ink-muted" title="{{ __('Since it started using its system; owed from its books.') }}">*</span>
                                @endif
                            </td>
                            <td data-label="{{ __('Expected') }}" class="px-4 py-2 text-right"><x-figure :figure="$row->expected" /></td>
                            <td data-label="{{ __('Collected') }}" class="px-4 py-2 text-right"><x-figure :figure="$row->collected" /></td>
                            <td data-label="{{ __('Still owed') }}" class="px-4 py-2 text-right"><x-figure :figure="$row->receivables" /></td>
                            <td data-label="{{ __('Share paid') }}" class="px-4 py-2 text-right tabular-nums {{ $isLow($row) ? 'font-medium text-amber-800' : 'text-ink-soft' }}">
                                {{ $row->collection_rate !== null ? round((float) $row->collection_rate * 100).'%' : '—' }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
                @if ($showTotals)
                    <tfoot class="border-t-2 border-rule-strong bg-surface-sunk font-medium">
                        <tr>
                            <td class="px-4 py-2 text-ink">
                                {{ __('All :many', ['many' => $overview->many]) }}
                                @if ($runningRows->isNotEmpty() && $yearRows->isNotEmpty())
                                    <span class="block text-xs font-normal text-ink-muted">{{ __('Adds the year\'s figures to those marked *') }}</span>
                                @endif
                            </td>
                            @foreach ($feeTotals as $label => $sum)
                                <td data-label="{{ $label }}" class="px-4 py-2 text-right tabular-nums {{ $sum->has ? 'text-ink' : 'text-xs font-normal text-ink-muted' }}"><span class="block">{{ $sum->text }}@if ($sum->cover)<span class="block text-xs font-normal text-amber-800">{{ $sum->cover }}</span>@endif</span></td>
                            @endforeach
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
        @if ($fold) </details> @endif
    </section>
    @endif

    {{-- 7. BUDGETS, FROM EACH SCHOOL'S OWN BUDGET SHEET. --}}
    @if ($budgetSheets->isNotEmpty())
        <section>
            <div class="mb-3 flex items-center justify-between">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('Budgets up to the end of :month', ['month' => period_text($period)]) }}</h2>
                @can('consolidation.view')
                    <a href="{{ route('body.budgets.compare', ['period' => $period] + $filter->query()) }}" class="text-sm text-ink-muted hover:underline">{{ __('Budgets compared') }}</a>
                @endcan
            </div>

            @php $isAhead = fn ($sheet) => $sheet !== null && $sheet->spentShare() !== null && $sheet->spentShare() > $sheet->yearGoneShare() + 10; @endphp
            @if ($fold)
                @php
                    $ahead = $institutions->filter(fn ($i) => $isAhead($budgetSheets->get($i->id)));
                    $asked = $institutions->filter(fn ($i) => $i->counts($budgetSheets->has($i->id)))->count();
                @endphp
                <p class="rounded border border-rule bg-surface px-4 py-3 text-sm text-ink">
                    {{ __(':count of :total :many sent a budget sheet for this month.', ['count' => $budgetSheets->count(), 'total' => $asked, 'many' => $asked === 1 ? $overview->one : $overview->many]) }}
                    @if ($ahead->isEmpty())
                        {{ __('None of them is spending well ahead of its year.') }}
                    @else
                        <span class="font-medium text-rose-700">{{ trans_choice('{1}1 is spending well ahead of its year:|[2,*]:count are spending well ahead of their year:', $ahead->count(), ['count' => $ahead->count()]) }}</span>
                        {{ $ahead->take(5)->map(fn ($i) => $i->name)->implode(', ') }}{{ $ahead->count() > 5 ? ' '.__('and :count more', ['count' => $ahead->count() - 5]) : '' }}.
                    @endif
                </p>
                @include('body.partials.overview-fold')
            @endif
            <div class="overflow-x-auto rounded border border-rule">
                <table class="stack min-w-full divide-y divide-rule text-sm">
                    <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                        <tr>
                            <th class="px-4 py-2 font-semibold">{{ ucfirst($overview->one) }}</th>
                            <th class="px-4 py-2 font-semibold">{{ __('Budget year') }}</th>
                            <th class="px-4 py-2 text-right font-semibold">{{ __('Year gone') }}</th>
                            <th class="px-4 py-2 text-right font-semibold">{{ __('Budget used') }}</th>
                            <th class="px-4 py-2 text-right font-semibold">{{ __('Budgeted income received') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-rule bg-surface">
                        @foreach ($institutions as $institution)
                            @php $sheet = $budgetSheets->get($institution->id); @endphp
                            <tr>
                                <td class="px-4 py-2">
                                    <a href="{{ route('body.institutions.budget', ['institution' => $institution, 'period' => $period]) }}" class="font-medium text-ink underline-offset-2 hover:underline">{{ $institution->name }}</a>
                                </td>
                                @if ($sheet)
                                    <td data-label="{{ __('Budget year') }}" class="px-4 py-2 text-ink-soft">{{ $sheet->budget_title }}</td>
                                    <td data-label="{{ __('Year gone') }}" class="px-4 py-2 text-right tabular-nums text-ink-soft">{{ $sheet->yearGoneShare() }}%</td>
                                    <td data-label="{{ __('Budget used') }}" class="px-4 py-2 text-right tabular-nums {{ $isAhead($sheet) ? 'font-medium text-rose-700' : '' }}">
                                        {{ $sheet->spentShare() !== null ? $sheet->spentShare().'%' : __('nothing budgeted') }}
                                    </td>
                                    <td data-label="{{ __('Budgeted income received') }}" class="px-4 py-2 text-right tabular-nums">{{ $sheet->receivedShare() !== null ? $sheet->receivedShare().'%' : __('nothing budgeted') }}</td>
                                @else
                                    <td colspan="4" class="px-4 py-2 text-right text-sm italic text-ink-muted">{{ __('no budget sheet for this month') }}</td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="mt-2 text-xs text-ink-muted">{{ __('Spending well ahead of the year is shown in red. "Nothing budgeted" means the :one has a budget sheet with no amounts allocated.', institution_words()) }}</p>
            @if ($fold) </details> @endif
        </section>
    @elseif ($institutions->isNotEmpty())
        <p class="text-sm text-ink-muted">{{ __('Budgets: no :one has sent a budget sheet for this month yet.', ['one' => $overview->one]) }}</p>
    @endif

    @endcan

@endsection

@push('scripts')
    {{-- The schools with nothing to do are opened for paper, which has nothing to click. The long tables under the totals are not: they print when the reader opened them. --}}
    <script>
        window.addEventListener('beforeprint', function () {
            document.querySelectorAll('details[data-open-on-paper]:not([open])').forEach(function (d) { d.open = true; d.dataset.wasShut = '1'; });
        });
        window.addEventListener('afterprint', function () {
            document.querySelectorAll('details[data-was-shut]').forEach(function (d) { d.open = false; delete d.dataset.wasShut; });
        });
    </script>
@endpush
