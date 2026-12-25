{{-- What to do at the institution once it has a key (App\Support\HandOver). $institution. --}}
<ol class="space-y-4">
    @foreach (\App\Support\HandOver::steps($institution) as $n => $step)
        <li class="flex gap-3">
            <span class="flex h-6 w-6 flex-none items-center justify-center rounded-full border border-rule-strong text-xs font-bold text-ink" aria-hidden="true">{{ $n + 1 }}</span>
            <div class="min-w-0 flex-1 text-sm">
                <p class="font-semibold text-ink">{{ $step->title }}</p>
                <p class="mt-0.5 text-ink-soft">{{ $step->text }}</p>
                @foreach ($step->commands as [$for, $command])
                    <p class="mt-2 text-xs text-ink-muted">{{ $for }}</p>
                    <code class="mt-0.5 block break-words rounded bg-surface-sunk px-3 py-1.5 font-mono text-xs text-ink">{{ $command }}</code>
                @endforeach
                @if ($step->note)
                    <p class="mt-2 text-xs font-medium text-amber-800">{{ $step->note }}</p>
                @endif
            </div>
        </li>
    @endforeach
</ol>
