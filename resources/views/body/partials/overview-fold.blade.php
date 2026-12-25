{{-- Opens the folded list of schools under a section's totals. The page closes it with </details>. --}}
<details class="mt-3" data-open-on-paper>
    <summary class="mb-2 cursor-pointer text-sm font-medium text-ink-soft hover:text-ink">{{ __('Show each of the :count :many', ['count' => $institutions->count(), 'many' => $overview->many]) }}</summary>
