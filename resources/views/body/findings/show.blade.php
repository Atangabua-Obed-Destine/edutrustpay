@extends('layouts.console')

@section('title', $finding->title)
@section('subtitle', $finding->institution->name . ($finding->period ? ' · ' . period_text($finding->period) : ''))

@section('header-actions')
    <x-print-button />
@endsection

@section('content')

    <x-breadcrumb :items="[__('To look into') => route('body.findings.index'), $finding->institution->name => route('body.findings.index', ['institution' => $finding->institution->uuid]), __('This item') => null]" />

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="lg:col-span-2 space-y-6">
            @include('body.partials.finding-row', ['finding' => $finding, 'hideAnswer' => true])

            @include('body.partials.finding-earlier-answers', ['finding' => $finding])

            {{-- The figures behind it. They follow the month while the question is
                 open, and are kept from the moment it is answered: an answer must
                 still be able to show what it was about. --}}
            @if ($finding->figures)
                <div class="rounded border border-rule bg-surface p-4">
                    <h2 class="mb-3 text-sm font-semibold uppercase tracking-wide text-ink-muted">
                        {{ __('The figures behind it') }}
                    </h2>
                    <dl class="grid gap-2 sm:grid-cols-2">
                        @foreach ($finding->figureLines() as $label => $value)
                            {{-- The month by itself, so that each "before" stands beside its "after". --}}
                            <div @class(['min-w-0 rounded border border-rule px-3 py-2', 'sm:col-span-2' => $finding->rule === 'daybook_changed' && $loop->first])>
                                <dt class="text-xs text-ink-muted">{{ $label }}</dt>
                                <dd class="min-w-0 break-words font-medium tabular-nums">{{ $value }}</dd>
                            </div>
                        @endforeach
                    </dl>
                    <p class="mt-3 text-xs text-ink-muted">{{ $finding->figuresNote() }}</p>
                </div>
            @endif

            @if ($finding->periodReport)
                <a href="{{ $finding->period ? route('body.institutions.monthly', [$finding->institution, $finding->period]) : route('body.institutions.show', $finding->institution) }}"
                   class="inline-block text-sm text-ink-soft underline">
                    {{ $finding->rule === 'daybook_changed' ? __('Open the report of this month') : __('Open the report this came from') }}
                </a>
            @endif
            @if ($finding->rule === 'daybook_changed' && auth()->user()->can('daybook.view') && auth()->user()->can('finance.view'))
                <a href="{{ route('body.institutions.daybook', ['institution' => $finding->institution, 'period' => $finding->period]) }}" class="block mt-2 text-sm sm:mt-0 sm:ml-4 sm:inline-block text-ink-soft underline">{{ __('Open the daybook of this month') }}</a>
            @endif
            @if ($finding->rule === 'final_restated' && isset($finding->figures['previous_sequence'], $finding->figures['new_sequence']) && \App\Support\InstitutionType::isSchool($finding->institution->type) && auth()->user()->can('finance.view'))
                <a href="{{ route('body.institutions.versions', ['institution' => $finding->institution, 'period' => $finding->period, 'from' => $finding->figures['previous_sequence'], 'to' => $finding->figures['new_sequence']]) }}"
                   class="block mt-2 text-sm sm:mt-0 sm:ml-4 sm:inline-block text-ink-soft underline">
                    {{ __('See what changed, figure by figure') }}
                </a>
            @endif
        </div>

        <div class="space-y-4">
            {{-- Put to somebody already: whom, when, and by when the reply is expected. --}}
            @if ($finding->isWaiting())
                @php $late = $finding->isReplyOverdue(); @endphp
                <div class="rounded border p-4 {{ $late ? 'border-rose-300 bg-rose-50' : 'border-sky-200 bg-sky-50' }}">
                    <h2 class="text-sm font-semibold text-ink">{{ $late ? __('Asked, and the reply is overdue') : __('Asked, waiting for the reply') }}</h2>
                    <p class="mt-1 text-sm text-ink-soft">{{ $finding->askedLine() }}.</p>
                    @if ($finding->asked_note)
                        <p class="mt-1 text-sm text-ink-soft">{{ $finding->asked_note }}</p>
                    @endif
                    <p class="mt-1 text-xs text-ink-muted">{{ __('Recorded by :name', ['name' => $finding->asker?->name ?? __('someone')]) }}</p>
                </div>
            @endif

            @if ($finding->isOpen())
                @can('finding.resolve')
                    <form method="POST" action="{{ route('body.findings.resolve', $finding) }}"
                          class="space-y-3 rounded border border-rule bg-surface p-4">
                        @csrf
                        @include('body.partials.finding-seen')

                        <h2 class="text-sm font-semibold text-ink">{{ $finding->isWaiting() ? __('Record the reply') : __('Answer this') }}</h2>
                        <p class="text-xs text-ink-muted">{{ __('Once you know what happened, record it here. It stays on record with your name.') }}</p>

                        {{-- No "dismiss". A finding is answered, never made to
                             disappear — and the name of whoever answered it stays. --}}
                        <div>
                            <label for="status" class="block text-sm text-ink-soft">{{ __('Outcome') }}</label>
                            <select name="status" id="status" required
                                    class="mt-1 w-full rounded border border-rule-strong bg-surface py-1.5 text-sm">
                                <option value="{{ \App\Models\Finding::EXPLAINED }}">{{ __('Explained: there is a good reason') }}</option>
                                <option value="{{ \App\Models\Finding::ACCEPTED }}" @selected(old('status') === \App\Models\Finding::ACCEPTED)>{{ __('Accepted: noted, no further action needed') }}</option>
                            </select>
                        </div>

                        <div>
                            <label for="note" class="block text-sm text-ink-soft">{{ __('Explanation') }}</label>
                            <textarea name="note" id="note" rows="5" required minlength="10"
                                      placeholder="{{ __('What did you find out, and who did you speak to?') }}"
                                      class="mt-1 w-full rounded border border-rule-strong bg-surface px-3 py-2 text-sm">{{ old('note') }}</textarea>
                            @error('note')
                                <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                            @enderror
                        </div>

                        @if ($otherMonths->isNotEmpty())
                            <div class="rounded border border-rule bg-surface-sunk/50 px-3 py-2">
                                <label class="flex items-start gap-2 text-sm text-ink">
                                    <input type="checkbox" name="all_months" value="1" class="mt-0.5" @checked(old('all_months') && old('note'))>
                                    <span>{{ __('Use this answer for all :count open months of this question', ['count' => $otherMonths->count() + 1]) }}</span>
                                </label>
                                <details class="mt-1 text-xs text-ink-muted">
                                    <summary class="cursor-pointer">{{ __('See the other months first: their figures may differ') }}</summary>
                                    <ul class="mt-1 space-y-1">
                                        @foreach ($otherMonths as $other)
                                            <li><a href="{{ route('body.findings.show', $other) }}" class="underline underline-offset-2 hover:text-ink">{{ $other->period ? period_text($other->period) : __('no month') }}</a>: {{ $other->title }}</li>
                                        @endforeach
                                    </ul>
                                </details>
                            </div>
                        @endif

                        <button type="submit"
                                class="w-full rounded bg-accent px-3 py-2 text-sm font-semibold text-white hover:opacity-90">
                            {{ __('Record') }}
                        </button>
                    </form>

                    {{-- No answer yet: say whom you asked, so it reads apart from what nobody has raised. --}}
                    <details class="rounded border border-rule bg-surface" @if ($errors->hasAny(['asked_who', 'reply_by', 'asked_note']) || old('asked_who') !== null) open @endif>
                        <summary class="cursor-pointer px-4 py-3 text-sm font-semibold text-ink">{{ $finding->isWaiting() ? __('Asked again, or somebody else') : __('No answer yet? Say whom you asked') }}</summary>
                        <form method="POST" action="{{ route('body.findings.ask', $finding) }}" class="space-y-3 border-t border-rule p-4">
                            @csrf
                            @include('body.partials.finding-seen')
                            <p class="text-xs text-ink-muted">{{ __('The question stays open and moves to "Asked, waiting". If no reply is recorded by that day, the console reminds you.') }}</p>
                            <x-field name="asked_who" :label="__('Whom did you ask?')" required>
                                <x-input name="asked_who" :value="$finding->asked_who ?? $finding->institution->contact_name" required maxlength="191" :placeholder="__('e.g. The bursar, by telephone')" />
                            </x-field>
                            <x-field name="reply_by" :label="__('By when do you expect the reply?')" required>
                                <x-input name="reply_by" type="date" :min="local_today()->format('Y-m-d')" required />
                            </x-field>
                            <x-field name="asked_note" :label="__('Note')">
                                <textarea name="asked_note" id="asked_note" rows="3" maxlength="2000" placeholder="{{ __('What you asked, if you want it on record') }}"
                                          class="w-full rounded border border-rule-strong bg-surface px-3 py-2 text-sm">{{ old('asked_note') }}</textarea>
                            </x-field>
                            @if ($otherMonths->isNotEmpty())
                                <label class="flex items-start gap-2 text-sm text-ink">
                                    <input type="checkbox" name="all_months" value="1" class="mt-0.5" @checked(old('asked_who') === null || old('all_months'))>
                                    <span>{{ __('I asked about all :count open months of this question', ['count' => $otherMonths->count() + 1]) }}</span>
                                </label>
                            @endif
                            <button type="submit" class="rounded border border-rule-strong px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">{{ __('Record that I asked') }}</button>
                        </form>
                    </details>
                @else
                    <p class="rounded border border-rule bg-surface p-4 text-sm text-ink-muted">
                        {{ __('You can read this but not answer it. Answering belongs to the people accountable for the money.') }}
                    </p>
                @endcan
            @else
                <div class="rounded border border-rule bg-surface p-4">
                    <h2 class="text-sm font-semibold text-ink">{{ __(ucfirst($finding->status)) }}</h2>
                    <p class="mt-2 text-sm text-ink-soft">{{ $finding->resolution_note }}</p>
                    <p class="mt-2 text-xs text-ink-muted">
                        {{ $finding->resolver?->name ?? __('the console itself') }} · {{ local_time($finding->resolved_at) }}
                    </p>
                    @if ($still = $finding->silenceGoesOn())
                        <p class="mt-2 text-sm font-medium text-ink">{{ $still }}</p>
                    @endif
                    @if ($finding->asked_at)
                        <p class="mt-1 text-xs text-ink-muted">{{ $finding->askedLine() }}.</p>
                    @endif
                </div>
            @endif
        </div>
    </div>

@endsection
