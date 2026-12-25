{{-- Answers given before a later version changed the figures. Kept with what each was given for. --}}
@if ($finding->earlier_answers)
    <div class="rounded border border-rule bg-surface p-4">
        <h2 class="text-sm font-semibold uppercase tracking-wide text-ink-muted">{{ __('Answered before, then the figures changed') }}</h2>
        <p class="mt-1 text-xs text-ink-muted">{{ __('Other figures were sent after this was answered, so it is asked again. The earlier answer is kept here with the figures it was given for.') }}</p>
        <ul class="mt-3 space-y-3">
            @foreach (array_reverse($finding->earlier_answers) as $answer)
                <li class="rounded border border-rule px-3 py-2 text-sm">
                    <p class="text-xs text-ink-muted">
                        <span class="font-semibold text-ink">{{ ($answer['status'] ?? null) === \App\Models\Finding::ACCEPTED ? __('Accepted') : __('Explained') }}</span>
                        · {{ $answer['by'] ?? __('the console itself') }}@if (! empty($answer['at'])) · {{ local_time(\Illuminate\Support\Carbon::parse($answer['at'])) }}@endif
                        @if (! empty($answer['asked'])) · {{ __('asked: :who', ['who' => $answer['asked']]) }}@endif
                    </p>
                    <p class="mt-1 whitespace-pre-line text-ink-soft">{{ $answer['note'] ?? '' }}</p>
                    <p class="mt-2 border-t border-rule pt-2 text-xs text-ink-muted">{{ __('It was asked like this:') }} {{ $answer['explanation'] ?? '' }}</p>
                </li>
            @endforeach
        </ul>
    </div>
@endif
