@props([
    'links' => [],
    'institution',
    'period' => null,
])

{{--
    Where the console stops and the institution's own books begin.

    This platform receives a signed monthly summary and each school's daybook
    lines, and nothing else. So for any other detail the drill-down chain ends here
    and hands over rather than pretending to go deeper.

    The BROWSER follows these links, not the server: the console makes no
    request, holds no credential for the far end, and needs no way in. That is
    the same promise the settings screen makes to each bursar — outbound only,
    nothing reaches in — and it is why the person clicking has to sign in at the
    other end under their own name.
--}}

@if (! empty($links))
    <section class="no-print">
        <div class="rounded border border-rule bg-surface">
            <header class="border-b border-rule px-4 py-3">
                <h2 class="font-serif text-base leading-tight text-ink">
                    {{ __('In the :one\'s own system (needs a login there)', institution_words_for($institution->type ?? null)) }}
                </h2>
                <p class="mt-0.5 text-xs text-ink-muted">
                    {{ __('These open :institution\'s own system in a new tab, for the detail behind these figures. You sign in there under your own name, with the access the :one gave you. If the figures there disagree with the ones above, the :one\'s own records are right.', institution_words_for($institution->type ?? null) +  [
                        'institution' => $institution->name,
                    ]) }}
                </p>
            </header>

            <div class="grid gap-px bg-rule sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($links as $link)
                    <a href="{{ $link->url }}" target="_blank" rel="noopener noreferrer"
                       class="group bg-surface px-4 py-3 transition hover:bg-surface-sunk">
                        <span class="flex items-center gap-1.5 text-sm font-medium text-accent group-hover:underline">
                            {{ $link->label }}
                            {{-- The arrow says "this leaves the console" before
                                 the click, not after. --}}
                            <svg viewBox="0 0 12 12" width="11" height="11" fill="none" stroke="currentColor"
                                 stroke-width="1.5" aria-hidden="true" class="shrink-0">
                                <path d="M4.5 2.5h5v5M9.5 2.5 3 9" stroke-linecap="round" stroke-linejoin="round" />
                            </svg>
                        </span>
                        <span class="mt-0.5 block text-xs leading-snug text-ink-muted">{{ $link->blurb }}</span>
                    </a>
                @endforeach
                {{-- Blank cells to finish the last row, so the grid lines do not
                     show through as a grey block. --}}
                @for ($i = 0; $i < (2 - count($links) % 2) % 2; $i++)
                    <span class="hidden bg-surface sm:block lg:hidden" aria-hidden="true"></span>
                @endfor
                @for ($i = 0; $i < (3 - count($links) % 3) % 3; $i++)
                    <span class="hidden bg-surface lg:block" aria-hidden="true"></span>
                @endfor
            </div>

            @if ($period)
                <p class="border-t border-rule px-4 py-2 text-[11px] text-ink-muted">
                    {{ __('Where the :one\'s system allows it, a link opens on :period. If the figures there disagree with the ones above, the :one\'s own books are right, and the :one should send the month again.', institution_words_for($institution->type ?? null) +  ['period' => period_text($period)]) }}
                </p>
            @endif
        </div>
    </section>
@elseif (($institution->system ?? 'none') === 'none')
    {{-- No system at all: its figures are typed in here, so there is nowhere to go. --}}
    <section class="no-print rounded border border-dashed border-rule-strong bg-surface px-4 py-3">
        <p class="text-sm text-ink-soft">{{ __(':institution has no computer system of its own', ['institution' => $institution->name]) }}</p>
        <p class="mt-0.5 text-xs text-ink-muted">{{ __('Its figures are typed in on this console, so the detail behind them is in its paper registers.') }}</p>
    </section>
@elseif ($institution->endpoint === null)
    {{-- Say why there is nothing here, rather than showing nothing. --}}
    <section class="no-print rounded border border-dashed border-rule-strong bg-surface px-4 py-3">
        <p class="text-sm text-ink-soft">{{ __('No link to :institution\'s own system yet', ['institution' => $institution->name]) }}</p>
        <p class="mt-0.5 text-xs text-ink-muted">
            {{ __('Its address in that system has not been recorded. An administrator adds it on the institution\'s settings (Address of its system); the link then simply opens in your browser, and nothing is fetched from here.') }}
        </p>
    </section>
@endif
