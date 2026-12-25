@extends('layouts.console')

@section('title', $institution->name)
@section('subtitle', $regulation->title)

@section('header-actions')
    <x-print-button />
@endsection

@section('content')

    <x-breadcrumb :items="[__('Compliance') => route('body.compliance.index'), $institution->name => null]" />

    <div class="mb-6 rounded border border-rule bg-surface px-4 py-3">
        @include('body.compliance.partials.state', ['state' => $result->state])
        <p class="mt-2 text-sm text-ink">{{ $result->summary }}</p>
        @if ($result->state === 'waived' && $result->found !== 'waived')
            <p class="mt-1 text-xs text-ink-muted">{{ __('Without the waiver this would read:') }} @include('body.compliance.partials.state', ['state' => $result->found])</p>
        @endif
        @if ($regulation->description)
            <p class="mt-2 text-xs text-ink-muted">{{ $regulation->description }}</p>
        @endif
        <p class="mt-2 text-xs text-ink-muted">{{ __('This rule :standing.', ['standing' => $regulation->standingPhrase()]) }}</p>
        {{-- The rule itself, for whoever has to follow it or read it without changing it. --}}
        @if ($regulation->feeItems->isNotEmpty())
            <details class="mt-2 text-sm">
                <summary class="cursor-pointer text-ink-soft">{{ trans_choice('{1}What the rule allows: 1 fee|[2,*]What the rule allows: :count fees', $regulation->feeItems->count(), ['count' => $regulation->feeItems->count()]) }}</summary>
                <ul class="mt-2 grid gap-x-6 gap-y-1 text-ink-soft sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($regulation->feeItems as $item)
                        <li class="flex items-baseline justify-between gap-3 border-b border-rule/60 py-1"><span>{{ $item->level }}, {{ $item->category }}</span>@if ($seesAmounts)<span class="tabular-nums text-ink">{{ money_text($item->amount) }}</span>@endif</li>
                    @endforeach
                </ul>
                <p class="mt-2 text-xs text-ink-muted">{{ $regulation->fee_mode === 'exact' ? __('Charging more or less than this breaks the rule.') : __('Charging more than this breaks the rule. Charging less does not.') }}</p>
            </details>
        @endif
    </div>

    {{-- Full width: the comparison is the point of this page, and it needs the room. --}}
    @if ($regulation->check_type === \App\Models\Regulation::FEE_SCHEDULE)
        <div class="mb-6">
                <x-card :title="__('What the :one charges', institution_words())"
                        :subtitle="$result->lines->isNotEmpty() && $regulation->standing() !== \App\Models\Regulation::UPCOMING ? __('From the report for :period. No student is named. Problems are listed first.', ['period' => period_text($result->report->period)]).(auth()->user()->can('compliance.manage') ? ' '.__('Where the :one names a class or fee differently from your rule, choose under “Counts as” which line of the rule it is, then click Save matching; it stays matched.', institution_words()) : '') : null">
                    @if (! $seesAmounts)
                        <p class="mb-3 text-sm text-ink-soft">{{ __('The amounts are shown only to people who may see the money.') }}</p>
                    @endif
                    @if ($regulation->standing() === \App\Models\Regulation::UPCOMING)
                        <p class="text-sm text-ink-muted">{{ __('Fees are compared with this rule from :date.', ['date' => $regulation->effective_from->translatedFormat('j F Y')]) }}</p>
                    @elseif ($result->lines->isEmpty())
                        <p class="text-sm text-ink-muted">{{ __('No fee figures to compare yet. They arrive with the :one\'s monthly report.', institution_words()) }}</p>
                    @else
                        @php
                            $lineStates = [
                                'ok' => ['text-emerald-700', __('within schedule')],
                                'over' => ['font-medium text-rose-700', __('above schedule')],
                                'under' => ['font-medium text-rose-700', __('below schedule')],
                                'unmatched' => ['text-amber-700', __('not matched')],
                                'ignored' => ['text-ink-muted', __('outside this rule')],
                            ];
                        @endphp
                        <form method="POST" action="{{ route('body.compliance.mappings', [$regulation->id, $institution]) }}">
                            @csrf
                            @php $unmatched = $result->lines->where('state', 'unmatched')->unique(fn ($l) => $l->level.'|'.$l->category); @endphp
                            @can('compliance.manage')
                                {{-- Many at once: a primary section inside a secondary school's list, for one. --}}
                                @if ($unmatched->count() > 1)
                                    <div class="mb-4 rounded border border-amber-300 bg-amber-50 px-3 py-3 text-sm text-ink">
                                        <p>{{ __(':count fees are not matched to a line of the rule. Match the ones it covers first. Then leave the rest outside: they are no longer checked.', ['count' => $unmatched->count()]) }}</p>
                                        <div class="mt-2 flex flex-wrap items-center gap-2">
                                            @if ($unmatched->pluck('level')->unique()->count() > 1)
                                                <label for="outside_class" class="text-ink-soft">{{ __('Class') }}</label>
                                                <select id="outside_class" name="outside_class" class="max-w-full rounded border border-rule-strong bg-surface px-2 py-1.5 text-sm">
                                                    @foreach ($unmatched->countBy('level') as $level => $left)
                                                        <option value="{{ $level }}">{{ $level }} ({{ $left }})</option>
                                                    @endforeach
                                                </select>
                                                <button type="submit" name="outside" value="class" class="rounded border border-rule-strong bg-surface px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">{{ __('All remaining fees of this class are outside this rule') }}</button>
                                            @endif
                                            <button type="submit" name="outside" value="all" class="rounded border border-rule-strong bg-surface px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">{{ __('All :count unmatched fees are outside this rule', ['count' => $unmatched->count()]) }}</button>
                                        </div>
                                        @error('outside_class')<p class="mt-1 text-xs font-medium text-rose-700">{{ $message }}</p>@enderror
                                    </div>
                                @endif
                            @endcan
                            <div class="-mx-4 overflow-x-auto">
                                <table class="stack min-w-full divide-y divide-rule text-sm">
                                    <thead class="text-left text-xs uppercase tracking-wide text-ink-muted">
                                        <tr>
                                            <th class="px-4 py-2 font-semibold">{{ __('Class') }}</th>
                                            <th class="px-4 py-2 font-semibold">{{ __('Fee') }}</th>
                                            @if ($seesAmounts)
                                                <th class="px-4 py-2 text-right font-semibold">{{ __('Charged') }}</th>
                                                <th class="px-4 py-2 text-right font-semibold">{{ __('Allowed') }}</th>
                                            @endif
                                            <th class="px-4 py-2 text-right font-semibold">{{ __('Students') }}</th>
                                            <th class="px-4 py-2 font-semibold">{{ __('Result') }}</th>
                                            @can('compliance.manage')
                                                <th class="px-4 py-2 font-semibold" title="{{ __('When the :one names a class or fee differently from your rule, choose which line of the rule it is, then Save matching. It stays matched.', institution_words()) }}">{{ __('Counts as') }}</th>
                                            @endcan
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-rule">
                                        @foreach ($result->lines->sortBy(fn ($l) => ['over' => 0, 'under' => 0, 'unmatched' => 1, 'ok' => $l->varies ? 2 : 3, 'ignored' => 4][$l->state]) as $i => $line)
                                            <tr @class([
                                                'bg-rose-50' => in_array($line->state, ['over', 'under'], true),
                                                'bg-amber-50' => $line->state === 'unmatched',
                                            ])>
                                                @php $by = $seesAmounts && $line->difference !== null && (float) $line->difference !== 0.0 && $line->state !== 'ok' ? '('.((float) $line->difference > 0 ? '+' : '').money_text($line->difference).')' : ''; @endphp
                                                <td class="px-4 py-2 text-ink-soft max-sm:font-medium max-sm:text-ink">{{ $line->level }}<span class="sm:hidden">, {{ $line->category }}</span>
                                                    {{-- On a phone the answer comes straight under the name. --}}
                                                    <span class="block text-xs font-normal sm:hidden {{ $lineStates[$line->state][0] }}">{{ trim($lineStates[$line->state][1].' '.$by) }}{{ $line->varies ? ', '.__('more than one amount in this class') : '' }}</span>
                                                </td>
                                                <td class="stack-skip px-4 py-2 text-ink-soft">{{ $line->category }}</td>
                                                @if ($seesAmounts)
                                                <td data-label="{{ __('Charged') }}" class="px-4 py-2 text-right tabular-nums">{{ money_text($line->amount) }}</td>
                                                <td data-label="{{ __('Allowed') }}" @class(['px-4 py-2 text-right tabular-nums text-ink-muted', 'stack-skip' => $line->allowed === null])>{{ $line->allowed !== null ? money_text($line->allowed) : '—' }}</td>
                                                @endif
                                                <td data-label="{{ __('Students') }}" class="px-4 py-2 text-right tabular-nums text-ink-muted">{{ $line->students }}</td>
                                                <td class="stack-skip whitespace-nowrap px-4 py-2 text-xs {{ $lineStates[$line->state][0] }}">
                                                    {{ $lineStates[$line->state][1] }} {{ $by }}
                                                    @if ($line->varies)
                                                        <span class="block font-normal text-amber-700">{{ __('more than one amount in this class') }}</span>
                                                    @endif
                                                </td>
                                                @can('compliance.manage')
                                                    <td data-label="{{ __('Counts as') }}" class="px-4 py-2">
                                                        <input type="hidden" name="mappings[{{ $i }}][level]" value="{{ $line->level }}">
                                                        <input type="hidden" name="mappings[{{ $i }}][category]" value="{{ $line->category }}">
                                                        <select name="mappings[{{ $i }}][target]" class="w-44 rounded border border-rule-strong bg-surface px-2 py-1 text-xs">
                                                            <option value="">{{ __('match by name') }}</option>
                                                            @foreach ($regulation->feeItems as $item)
                                                                <option value="{{ $item->id }}" @selected($line->item_id === $item->id)>{{ $item->label() }}</option>
                                                            @endforeach
                                                            <option value="ignore" @selected($line->state === 'ignored')>{{ __('outside this rule') }}</option>
                                                        </select>
                                                    </td>
                                                @endcan
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            @can('compliance.manage')
                                <button type="submit" class="mt-3 rounded border border-rule-strong px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">{{ __('Save matching') }}</button>
                            @endcan
                        </form>
                    @endif
                </x-card>
        </div>
    @endif

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="min-w-0 space-y-6 lg:col-span-2">

            @if ($regulation->check_type !== \App\Models\Regulation::FEE_SCHEDULE)
                <x-card :title="__('Confirmed by a person')" :subtitle="__('The system cannot measure this rule, so someone has to confirm it.')">
                    @if ($result->attestation)
                        <p class="text-sm text-ink">{{ $result->attestation->note }}</p>
                        <p class="mt-1 text-xs text-ink-muted">
                            {{ __(':name, :date. Valid until :until.', [
                                'name' => $result->attestation->attester?->name ?? __('someone'),
                                'date' => local_time($result->attestation->created_at, 'j F Y'),
                                'until' => $result->attestation->valid_until->translatedFormat('j F Y'),
                            ]) }}
                        </p>
                    @else
                        <p class="text-sm text-ink-muted">{{ __('Nobody has confirmed this yet.') }}</p>
                    @endif

                    @can('compliance.follow_up')
                        <form method="POST" action="{{ route('body.compliance.attest', [$regulation->id, $institution]) }}" class="mt-4 grid gap-3 border-t border-rule pt-4 sm:grid-cols-2">
                            @csrf
                            <x-field name="outcome" :label="__('What did you find?')" required>
                                <x-select name="outcome" :options="['complies' => __('It is being followed'), 'breach' => __('It is not being followed')]" />
                            </x-field>
                            <x-field name="valid_until" :label="__('Valid until')" required>
                                <x-input name="valid_until" type="date" required />
                            </x-field>
                            <x-field name="note" :label="__('How do you know?')" required class="sm:col-span-2">
                                <x-input name="note" required :placeholder="__('e.g. Visited on 12 November and saw the minutes')" />
                            </x-field>
                            <div><button type="submit" class="rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white hover:opacity-90">{{ __('Record') }}</button></div>
                        </form>
                    @endcan
                </x-card>
            @endif

            <x-card :title="__('Follow-up')" id="follow-up" class="scroll-mt-20">
                @forelse ($cases as $case)
                    @php
                        $isOpen = $case->status === \App\Models\ComplianceCase::OPEN;
                        $isMine = $case->assigned_to === auth()->id();
                    @endphp
                    <div class="mb-3 rounded border border-rule px-3 py-2 text-sm">
                        <p class="text-ink">{{ $case->note }}</p>
                        <p class="mt-1 text-xs {{ $case->isOverdue() ? 'font-medium text-rose-700' : 'text-ink-muted' }}">
                            {{ $isOpen && $isMine ? __('Given to you') : __('With :name', ['name' => $case->assignee?->name ?? __('nobody yet')]) }}
                            @if ($case->due_on) · {{ __('due :date', ['date' => $case->due_on->translatedFormat('j F Y')]) }} @endif
                            @if ($case->isOverdue()) · {{ __('overdue') }} @endif
                        </p>
                        <p class="mt-0.5 text-xs text-ink-muted">{{ __('Opened by :name on :date', ['name' => $case->opener?->name ?? __('someone'), 'date' => local_time($case->created_at, 'j F Y')]) }}</p>
                        @foreach ($case->historyLines() as $line)
                            <p class="mt-0.5 text-xs text-ink-muted">{{ $line }}</p>
                        @endforeach
                        @if (! $isOpen)
                            <p class="mt-1 text-xs text-emerald-700">{{ __('Closed :date: :outcome', ['date' => local_time($case->closed_at, 'j F Y'), 'outcome' => $case->outcome]) }}@if ($case->closer) ({{ $case->closer->name }})@endif</p>
                        @else
                            {{-- Whoever records follow-ups, or the person it was given to. --}}
                            @if ($isMine || auth()->user()->can('compliance.follow_up'))
                                <form method="POST" action="{{ route('body.compliance.cases.close', [$regulation->id, $institution, $case]) }}" class="mt-2 flex flex-wrap gap-2">
                                    @csrf
                                    <input type="text" name="outcome" required minlength="5" maxlength="2000" aria-label="{{ __('How did it end?') }}" placeholder="{{ __('How did it end?') }}" class="min-w-56 flex-1 rounded border border-rule-strong px-2 py-1 text-xs">
                                    <button type="submit" class="rounded border border-rule-strong px-2.5 py-1 text-xs font-medium hover:bg-surface-sunk">{{ __('Close') }}</button>
                                </form>
                                @error('outcome')<p class="mt-1 text-xs font-medium text-rose-700">{{ $message }}</p>@enderror
                            @endif
                            @can('compliance.follow_up')
                                <details class="mt-2 text-xs">
                                    <summary class="cursor-pointer text-ink-soft hover:underline">{{ __('Give it to someone else, or change its date') }}</summary>
                                    <form method="POST" action="{{ route('body.compliance.cases.change', [$regulation->id, $institution, $case]) }}" class="mt-2 grid gap-2 sm:grid-cols-2">
                                        @csrf
                                        <label class="block">{{ __('Give it to') }}
                                            <select name="assigned_to" class="mt-0.5 w-full rounded border border-rule-strong bg-surface px-2 py-1.5 text-sm">
                                                <option value="">{{ __('nobody yet') }}</option>
                                                @if ($case->assignee && ! $people->contains('id', $case->assigned_to))
                                                    <option value="{{ $case->assigned_to }}" selected>{{ __(':name (can no longer open this page)', ['name' => $case->assignee->name]) }}</option>
                                                @endif
                                                @foreach ($people as $person)
                                                    <option value="{{ $person->id }}" @selected($person->id === $case->assigned_to)>{{ $person->name }}</option>
                                                @endforeach
                                            </select>
                                        </label>
                                        <label class="block">{{ __('Due') }}
                                            <input type="date" name="due_on" value="{{ $case->due_on?->format('Y-m-d') }}" class="mt-0.5 w-full rounded border border-rule-strong bg-surface px-2 py-1.5 text-sm">
                                        </label>
                                        <label class="block sm:col-span-2">{{ __('Why? (kept with the follow-up)') }}
                                            <input type="text" name="why" maxlength="500" class="mt-0.5 w-full rounded border border-rule-strong bg-surface px-2 py-1.5 text-sm">
                                        </label>
                                        <div><button type="submit" class="rounded border border-rule-strong px-2.5 py-1 font-medium hover:bg-surface-sunk">{{ __('Save the change') }}</button></div>
                                    </form>
                                </details>
                            @endcan
                        @endif
                    </div>
                @empty
                    <p class="mb-3 text-sm text-ink-muted">{{ $onlyHisOwn ? __('No follow-up has been given to you.') : __('No follow-up yet.') }}</p>
                @endforelse
                @if ($errors->change->any())
                    <p class="mb-3 text-xs font-medium text-rose-700">{{ __('The follow-up was not changed.') }} {{ $errors->change->first() }}</p>
                @endif

                @can('compliance.follow_up')
                    <form method="POST" action="{{ route('body.compliance.cases.open', [$regulation->id, $institution]) }}" class="grid gap-3 border-t border-rule pt-4 sm:grid-cols-2">
                        @csrf
                        <x-field name="note" :label="__('What needs doing?')" required class="sm:col-span-2">
                            <x-input name="note" required />
                        </x-field>
                        <x-field name="assigned_to" :label="__('Give it to')" :hint="__('Only people who can open this page are listed. The console shows it to them until it is closed.')">
                            <x-select name="assigned_to" :placeholder="__('nobody yet')" :options="$people->pluck('name', 'id')->all()" />
                        </x-field>
                        <x-field name="due_on" :label="__('Due')">
                            <x-input name="due_on" type="date" />
                        </x-field>
                        <div><button type="submit" class="rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white hover:opacity-90">{{ __('Open follow-up') }}</button></div>
                    </form>
                @endcan
            </x-card>
        </div>

        <div class="min-w-0 space-y-6">
            <x-card :title="__('Waiver')" :subtitle="__('An approved exception, with a reason and an end date.')">
                @if ($result->waiver)
                    <p class="text-sm text-ink">{{ $result->waiver->reason }}</p>
                    <p class="mt-1 text-xs text-ink-muted">
                        {{ __('Granted by :name, until :date.', ['name' => $result->waiver->grantor?->name ?? __('someone'), 'date' => $result->waiver->expires_on->translatedFormat('j F Y')]) }}
                    </p>
                    @can('compliance.waive')
                        <form method="POST" action="{{ route('body.compliance.waiver.revoke', [$regulation->id, $institution, $result->waiver]) }}" class="mt-3" data-confirm="{{ __('End this waiver now?') }}">
                            @csrf
                            <button type="submit" class="text-xs font-medium text-rose-600 hover:underline">{{ __('End this waiver') }}</button>
                        </form>
                    @endcan
                @else
                    @can('compliance.waive')
                        <form method="POST" action="{{ route('body.compliance.waiver', [$regulation->id, $institution]) }}" class="space-y-3">
                            @csrf
                            <x-field name="reason" :label="__('Why?')" required>
                                <x-input name="reason" required />
                            </x-field>
                            <x-field name="expires_on" :label="__('Until')" required>
                                <x-input name="expires_on" type="date" required />
                            </x-field>
                            <button type="submit" class="rounded border border-rule-strong px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">{{ __('Grant waiver') }}</button>
                        </form>
                    @else
                        <p class="text-sm text-ink-muted">{{ __('None.') }}</p>
                    @endcan
                @endif
            </x-card>

            @can('institution.view')
                <a href="{{ route('body.institutions.show', $institution) }}" class="block text-sm text-ink-soft underline-offset-2 hover:underline">{{ __('See this :one\'s figures', institution_words()) }}</a>
            @endcan
        </div>
    </div>

@endsection
