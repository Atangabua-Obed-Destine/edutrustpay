@extends('layouts.console')

@section('title', __('Pupils and staff'))
@section('subtitle', __('At the end of :month', ['month' => period_text($period)]))

@php
    use App\Http\Controllers\Body\PeopleController;

    $o = $overview;
    $month = period_text($period);
    $beforeText = period_text($o->before);
    $words = institution_words();

    // "From 33 of 40 schools": a total never stands without it.
    $from = fn (object $total) => match (true) {
        $total->value === null => __('No :one sent this for :month.', $words + ['month' => $month]),
        $total->from === $total->of => $o->setting_up->isNotEmpty()
            ? __('From :from of :of :many.', institution_words_of($total->of, $words) + ['from' => $total->from, 'of' => $total->of])
            : trans_choice('{1}From the one :one here.|[2,*]From all :count :many.', $total->of, $words + ['count' => $total->of]),
        default => __('From :from of :of :many.', institution_words_of($total->of, $words) + ['from' => $total->from, 'of' => $total->of]),
    };
    $signed = fn (int $n) => $n === 0 ? '0' : ($n > 0 ? '+' : '−').count_text(abs($n));
    // Somebody with one school is not told of "the same schools".
    $alone = $o->rows->count() === 1;
    $changeNote = fn (object $total) => $alone ? __('since :month', ['month' => $beforeText]) : trans_choice('{1}since :month, in the 1 :one that sent both months|[2,*]since :month, in the :count :many that sent both months', $total->from, $words + ['count' => $total->from, 'month' => $beforeText]);
    $classWord = fn (int $n) => trans_choice('{1}1 class|[2,*]:count classes', $n, ['count' => $n]);
    $departmentWord = fn (int $n) => trans_choice('{1}1 department|[2,*]:count departments', $n, ['count' => $n]);
    $columns = $money ? 8 : 7;
    $showDepartments = 12;
@endphp

@section('header-actions')
    <x-print-button />
    @can('report.export')
        <a href="{{ route('body.people.export', ['period' => $period] + $filter->query()) }}"
           class="no-print inline-flex items-center gap-1.5 rounded border border-rule-strong px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">{{ __('Download for Excel') }}</a>
    @endcan
    <x-month-picker :period="$period" />
@endsection

@section('content')
<div class="print-wide print-read">

    <p class="mb-4 max-w-3xl text-sm text-ink-soft">
        {{ __('How many pupils were enrolled, and how many people were on the staff, at the end of the month, as each :one\'s own system counts them. University and institute students are counted as pupils. Nobody is named here.', $words) }}
    </p>

    <x-institution-filter :filter="$filter" />

    @if ($o->rows->isEmpty())
        <div class="rounded border border-dashed border-rule-strong bg-surface p-8 text-center text-sm text-ink-muted">{{ __('No :many are connected yet.', $words) }}</div>
    @else

    {{-- 1. THE TOTALS, each with how many schools it covers. --}}
    <section class="mb-5 grid gap-4 sm:grid-cols-2 {{ $money ? 'xl:grid-cols-4' : 'xl:grid-cols-3' }}">
        <x-kpi :label="__('Pupils')" :value="$o->pupils->value === null ? null : count_text($o->pupils->value)" icon="school" tone="blue"
               :delta="$o->change->value === null ? null : ['diff' => $o->change->value, 'note' => $changeNote($o->change)]" :sub="$from($o->pupils)" :alert="$o->pupils->from < $o->pupils->of" />
        <x-kpi :label="__('Pupils since the school year began')" :value="$o->year->value === null ? null : $signed($o->year->value)" icon="trending-up" tone="teal"
               :sub="$o->year->value === null
                    ? __('Not known yet: it needs an earlier month of the same school year.')
                    : trans_choice('{1}In 1 :one, counted from :from.|[2,*]In :count :many, counted from :from.', $o->year->from, $words + ['count' => $o->year->from, 'from' => $o->year_from ? period_text($o->year_from) : __('the first month each one sent')])" />
        <x-kpi :label="__('Staff')" :value="$o->staff->value === null ? null : count_text($o->staff->value)" icon="users" tone="violet"
               :delta="$o->staff_change->value === null ? null : ['diff' => $o->staff_change->value, 'note' => $changeNote($o->staff_change)]" :sub="$from($o->staff)" :alert="$o->staff->from < $o->staff->of" />
        @if ($money)
            <x-kpi :label="__('Pupils never charged a fee')" :value="$o->never_charged->value === null ? null : count_text($o->never_charged->value)" icon="coins" tone="amber"
                   :sub="$from($o->never_charged)" :alert="$o->never_charged->from < $o->never_charged->of" />
        @endif
    </section>

    {{-- 2. WHO IS NOT IN THEM. Named, because a total that leaves a school out must say which. --}}
    @if ($o->no_pupils->isNotEmpty())
        <details class="mb-5 rounded border border-amber-300 bg-amber-50 px-4 py-3 text-sm" @if ($o->no_pupils->count() <= 10) open @endif>
            <summary class="cursor-pointer font-medium text-amber-900">{{ trans_choice('{1}1 :one sent no pupil numbers for :month and is not in the total|[2,*]:count :many sent no pupil numbers for :month and are not in the total', $o->no_pupils->count(), $words + ['count' => $o->no_pupils->count(), 'month' => $month]) }}</summary>
            <ul class="mt-2 grid gap-x-6 gap-y-1 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($o->no_pupils as $row)
                    <li><a href="{{ route('body.institutions.show', ['institution' => $row->institution, 'period' => $period]) }}" class="font-medium text-ink hover:underline">{{ $row->institution->name }}</a>
                        <span class="block text-xs text-ink-soft">{{ PeopleController::why($row, $period) }}</span></li>
                @endforeach
            </ul>
        </details>
    @endif
    @if ($o->setting_up->isNotEmpty())
        <p class="mb-5 text-sm text-ink-soft">{{ \App\Support\FigureAggregate::settingUpText($o->setting_up->count()) }} {{ __('Not counted above: :names.', ['names' => $o->setting_up->pluck('name')->implode(', ')]) }}</p>
    @endif
    @php $onlyStaffMissing = $o->no_staff->whereNotNull('pupils'); @endphp
    @if ($onlyStaffMissing->isNotEmpty())
        <p class="mb-5 text-sm text-ink-soft">{{ __('Pupils but no staff numbers came from: :names.', ['names' => $onlyStaffMissing->map(fn ($row) => $row->institution->name)->implode(', ')]) }}</p>
    @endif

    {{-- 3. MONTH BY MONTH, for the same schools throughout: only then is a rise a rise. --}}
    @if ($trend->months->isNotEmpty())
        <section class="mb-8">
            <h2 class="mb-1 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('Pupils month by month') }}</h2>
            @php $drawn = $trend->months->whereNotNull('same')->values(); @endphp
            @if ($drawn->count() > 1)
                <p class="mb-3 max-w-3xl text-sm text-ink-soft">{{ trans_choice('{1}The chart shows 1 :one, the one that sent every month since :from.|[2,*]The chart shows the same :count :many in every month, those that sent all of them since :from. A rise or fall in it is pupils, not one more :one reporting.', $trend->same, $words + ['count' => $trend->same, 'from' => period_text($trend->from)]) }}
                    {{ __('A fall when a new school year opens is usual: pupils are counted again as they enrol.') }}</p>
            @endif
            <div class="grid gap-4 lg:grid-cols-5">
                <div class="rounded border border-rule bg-surface p-4 lg:col-span-3">
                    @if ($drawn->count() > 1)
                        <x-chart type="column" :height="240" :label="trans_choice('{1}Pupils month by month in 1 :one|[2,*]Pupils month by month in the same :count :many', $trend->same, $words + ['count' => $trend->same])"
                                 :categories="$drawn->map(fn ($m) => \Illuminate\Support\Carbon::createFromFormat('!Y-m', $m->period)->translatedFormat('M y'))->all()"
                                 :series="[['name' => __('Pupils'), 'values' => $drawn->pluck('same')->all()]]" />
                    @else
                        <p class="py-6 text-center text-sm text-ink-muted">{{ __('No chart yet. It needs two months sent by the same :many.', $words) }}</p>
                    @endif
                </div>
                <div class="overflow-x-auto rounded border border-rule lg:col-span-2">
                    <table class="min-w-full divide-y divide-rule text-sm">
                        <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                            <tr>
                                <th class="px-3 py-2 font-semibold">{{ __('Month') }}</th>
                                @if ($trend->same > 0 && ! $alone)<th class="px-3 py-2 text-right font-semibold">{{ __('The same :count', ['count' => $trend->same]) }}</th>@endif
                                <th class="px-3 py-2 text-right font-semibold">{{ $alone ? __('Pupils') : __('All that sent') }}</th>
                                @unless ($alone)<th class="px-3 py-2 text-right font-semibold">{{ __(':Many that sent', $words) }}</th>@endunless
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-rule bg-surface">
                            @foreach ($trend->months->reverse() as $m)
                                <tr>
                                    <td class="whitespace-nowrap px-3 py-1.5 text-ink">{{ period_text($m->period) }}</td>
                                    @if ($trend->same > 0 && ! $alone)<td class="px-3 py-1.5 text-right tabular-nums {{ $m->same === null ? 'text-ink-muted' : 'font-medium text-ink' }}">{{ $m->same === null ? '—' : count_text($m->same) }}</td>@endif
                                    <td class="px-3 py-1.5 text-right tabular-nums text-ink-soft">{{ count_text($m->pupils) }}</td>
                                    @unless ($alone)<td class="px-3 py-1.5 text-right tabular-nums text-ink-soft">{{ __(':from of :of', ['from' => $m->schools, 'of' => $o->counted]) }}</td>@endunless
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
    @endif

    {{-- 4. SCHOOL BY SCHOOL. A row opens to its classes and departments. --}}
    <section class="mb-8">
        <div class="mb-3 flex flex-wrap items-end justify-between gap-3">
            <h2 class="text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __(':One by :one', $words) }}</h2>
            @if ($rows->count() > 1)
                <form method="GET" class="no-print flex min-w-0 max-w-full items-center gap-2 text-sm">
                    @foreach (['period' => $period] + $filter->query() as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
                    <label for="order" class="whitespace-nowrap text-ink-muted">{{ __('In order') }}</label>
                    <select id="order" name="order" onchange="this.form.submit()" class="min-w-0 max-w-full rounded border border-rule-strong bg-surface px-2 py-1.5 text-sm text-ink">
                        @foreach ($orders as $key => $label)
                            <option value="{{ $key }}" @selected($order === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <noscript><button type="submit" class="rounded border border-rule-strong px-3 py-1.5">{{ __('Show') }}</button></noscript>
                </form>
            @endif
        </div>
        <div class="overflow-x-auto rounded border border-rule">
            <table class="stack min-w-full divide-y divide-rule text-sm">
                <thead class="bg-surface-sunk text-left text-xs uppercase tracking-wide text-ink-muted">
                    <tr>
                        <th class="px-4 py-2 font-semibold">{{ __(':One', $words) }}</th>
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Pupils') }}</th>
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Since :month', ['month' => $beforeText]) }}</th>
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Since the school year began') }}</th>
                        @if ($money)<th class="px-4 py-2 text-right font-semibold">{{ __('Never charged') }}</th>@endif
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Staff') }}</th>
                        <th class="px-4 py-2 text-right font-semibold">{{ __('Pupils for each member of staff') }}</th>
                        <th class="no-print px-4 py-2"><span class="sr-only">{{ __('Classes and departments') }}</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-rule bg-surface">
                    @foreach ($rows as $row)
                        @php
                            $i = $row->institution;
                            $opens = $row->classes || $row->departments;
                            $notSent = '<span class="text-xs italic text-ink-muted">'.e(__('not sent')).'</span>';
                        @endphp
                        <tr>
                            <td class="px-4 py-2">
                                <a href="{{ route('body.institutions.show', ['institution' => $i, 'period' => $period]) }}" class="font-medium text-ink hover:underline">{{ $i->name }}</a>
                            </td>
                            @if ($row->pupils === null && $row->staff === null)
                                <td colspan="{{ $columns - 1 }}" class="px-4 py-2 text-sm italic text-ink-muted">{{ PeopleController::why($row, $period) }}</td>
                            @else
                                <td data-label="{{ __('Pupils') }}" class="px-4 py-2 text-right font-medium tabular-nums text-ink">{!! $row->pupils === null ? $notSent : e(count_text($row->pupils)) !!}</td>
                                <td data-label="{{ __('Since :month', ['month' => $beforeText]) }}" class="px-4 py-2 text-right tabular-nums text-ink-soft">
                                    @if ($row->change !== null){{ $signed($row->change) }}
                                    @elseif ($row->new_year)<span class="text-xs italic text-ink-muted">{{ __('new school year') }}</span>
                                    @elseif ($row->pupils === null)<span class="text-xs italic text-ink-muted">—</span>
                                    @else<span class="text-xs italic text-ink-muted">{{ __('not sent then') }}</span>@endif
                                </td>
                                <td data-label="{{ __('Since the school year began') }}" class="px-4 py-2 text-right tabular-nums text-ink-soft">
                                    @if ($row->year_change !== null)<span title="{{ __('Counted from :month, the first month it sent for this school year.', ['month' => period_text($row->year_from)]) }}">{{ $signed($row->year_change) }}</span>
                                        @unless ($o->year_from)<span class="block text-xs text-ink-muted">{{ __('from :month', ['month' => period_text($row->year_from)]) }}</span>@endunless
                                    @elseif ($row->session !== null)<span class="text-xs italic text-ink-muted" title="{{ __('It needs an earlier month of the same school year.') }}">{{ __('not known yet') }}</span>
                                    @else<span class="text-xs italic text-ink-muted">{{ $row->pupils === null ? '—' : __('year not sent') }}</span>@endif
                                </td>
                                @if ($money)
                                    <td data-label="{{ __('Never charged') }}" class="px-4 py-2 text-right tabular-nums {{ $row->never_charged ? 'font-medium text-ink' : 'text-ink-soft' }}">{!! $row->never_charged === null ? $notSent : e(count_text($row->never_charged)) !!}</td>
                                @endif
                                <td data-label="{{ __('Staff') }}" class="px-4 py-2 text-right tabular-nums text-ink"><span>{!! $row->staff === null ? $notSent : e(count_text($row->staff)) !!}@if ($row->staff_change)<span class="ml-1 text-xs text-ink-muted" title="{{ __('Since :month', ['month' => $beforeText]) }}">({{ $signed($row->staff_change) }})</span>@endif</span></td>
                                <td data-label="{{ __('Pupils for each member of staff') }}" class="px-4 py-2 text-right tabular-nums text-ink-soft">{{ $row->per_staff === null ? '—' : number_format($row->per_staff, $row->per_staff < 10 ? 1 : 0, '.', ' ') }}</td>
                                <td class="no-print px-4 py-2 text-right">
                                    @if ($opens)
                                        <button type="button" aria-expanded="false" aria-controls="more-{{ $i->id }}" class="whitespace-nowrap text-xs font-medium text-accent hover:underline"
                                                onclick="const m=document.getElementById('more-{{ $i->id }}'),o=m.style.display==='none';m.style.display=o?'':'none';this.setAttribute('aria-expanded',o)">{{ __('Classes and departments') }}</button>
                                    @endif
                                </td>
                            @endif
                        </tr>
                        @if ($opens)
                            <tr id="more-{{ $i->id }}" style="display: none">
                                <td colspan="{{ $columns }}" class="bg-surface-sunk px-4 py-3">
                                    <div class="grid gap-x-10 gap-y-4 md:grid-cols-2">
                                        <div>
                                            <p class="mb-1 text-xs font-semibold text-ink-soft">{{ $row->session ? __('Pupils by class, :session', ['session' => $row->session]) : __('Pupils by class') }}</p>
                                            @forelse ($row->classes ?? [] as $class)
                                                <p class="flex justify-between gap-4 border-b border-rule py-0.5"><span class="text-ink">{{ $class['name'] }}</span><span class="tabular-nums">{{ count_text($class['pupils']) }}</span></p>
                                            @empty
                                                <p class="text-xs italic text-ink-muted">{{ $row->classes === null ? __('It did not send its classes.') : __('No pupil is enrolled yet.') }}</p>
                                            @endforelse
                                        </div>
                                        <div>
                                            <p class="mb-1 text-xs font-semibold text-ink-soft">{{ __('Staff by department') }}</p>
                                            @forelse ($row->departments ?? [] as $department)
                                                <p class="flex justify-between gap-4 border-b border-rule py-0.5"><span class="{{ $department['name'] === null ? 'italic text-ink-muted' : 'text-ink' }}">{{ $department['name'] ?? __('not recorded') }}</span><span class="tabular-nums">{{ count_text($department['staff']) }}</span></p>
                                            @empty
                                                <p class="text-xs italic text-ink-muted">{{ $row->departments === null ? __('It did not send its staff.') : __('Nobody is on its staff list.') }}</p>
                                            @endforelse
                                            @can('staff.view')
                                                @if ($row->staff)
                                                    <a href="{{ route('body.institutions.staff', ['institution' => $i, 'period' => $period]) }}" class="no-print mt-2 inline-block text-xs font-medium text-accent hover:underline">{{ __('See its staff list, with names') }}</a>
                                                @endif
                                            @endcan
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        @endif
                    @endforeach
                </tbody>
                @if ($rows->count() > 1 && $o->pupils->value !== null)
                    <tfoot class="border-t-2 border-rule-strong bg-surface-sunk font-medium">
                        <tr>
                            <td class="px-4 py-2 text-ink">{{ __('Total') }}</td>
                            @php $cover = fn (object $t) => $t->from === $t->of ? '' : '<span class="block !whitespace-nowrap text-xs font-normal text-ink-muted">'.e(__('from :from of :of', ['from' => $t->from, 'of' => $t->of])).'</span>'; @endphp
                            @foreach (array_filter([
                                [__('Pupils'), $o->pupils, false],
                                [__('Since :month', ['month' => $beforeText]), $o->change, true],
                                [__('Since the school year began'), $o->year, true],
                                $money ? [__('Never charged'), $o->never_charged, false] : null,
                                [__('Staff'), $o->staff, false],
                            ]) as [$label, $t, $sign])
                                <td data-label="{{ $label }}" class="px-4 py-2 text-right tabular-nums"><span>{{ $t->value === null ? '—' : ($sign ? $signed($t->value) : count_text($t->value)) }}{!! $cover($t) !!}</span></td>
                            @endforeach
                            <td class="stack-skip" colspan="2"></td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
        <p class="mt-2 max-w-3xl text-xs text-ink-muted">
            {{ __('A change is given only where the :one sent both months. "Staff" is everybody on its staff list, not teachers alone, so pupils for each member of staff is not a class size.', $words) }}
            @if ($o->new_year > 0) {{ trans_choice('{1}1 :one began a new school year this month, so its pupils are not compared with the month before.|[2,*]:count :many began a new school year this month, so their pupils are not compared with the month before.', $o->new_year, $words + ['count' => $o->new_year]) }} @endif
            @if ($money) {{ __('"Never charged" is pupils enrolled for the year with no fee against their name. It is worth asking why.') }} @endif
        </p>
    </section>

    {{-- 5. STAFF BY DEPARTMENT, over all of them. --}}
    @if ($o->departments->isNotEmpty() && $rows->count() > 1)
        <section class="mb-4">
            <h2 class="mb-1 text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('Staff by department, :many together', $words) }}</h2>
            <p class="mb-3 max-w-3xl text-sm text-ink-soft">{{ __('Each :one names its own departments. Only those written the same way are added together.', $words) }} {{ $from($o->staff) }}</p>
            @include('body.people.partials.departments', ['departments' => $o->departments->take($showDepartments)])
            @if ($o->departments->count() > $showDepartments)
                <details class="mt-2">
                    <summary class="cursor-pointer text-sm font-medium text-accent">{{ __('The other :count', ['count' => $o->departments->count() - $showDepartments]) }}</summary>
                    <div class="mt-2">@include('body.people.partials.departments', ['departments' => $o->departments->slice($showDepartments)])</div>
                </details>
            @endif
        </section>
    @endif

    @endif
</div>
@endsection
