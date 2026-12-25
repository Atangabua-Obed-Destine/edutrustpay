@props(['groups', 'summary' => null])

{{--
    Names gathered by reason, folded away: with thirty of them the list used to
    push the figures off the page. $groups is reason => list of names. Paper
    cannot be clicked, so they are opened for printing.
--}}
@php $groups = array_filter(is_array($groups) ? $groups : $groups->all(), fn ($names) => count($names) > 0); @endphp
@if ($groups)
    <details data-print-open {{ $attributes->merge(['class' => 'mt-1 text-xs text-ink-muted']) }}>
        <summary class="cursor-pointer underline-offset-2 hover:underline">{{ $summary ?? __('Which ones') }}</summary>
        <dl class="mt-1 space-y-1">
            @foreach ($groups as $reason => $names)
                <div>
                    <dt class="inline font-medium text-ink-soft">{{ \Illuminate\Support\Str::ucfirst($reason) }} ({{ count($names) }}):</dt>
                    <dd class="inline">{{ implode(', ', is_array($names) ? $names : $names->all()) }}</dd>
                </div>
            @endforeach
        </dl>
    </details>
    <x-print-open />
@endif
