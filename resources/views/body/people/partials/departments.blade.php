{{-- Departments and how many staff each has, over all the schools that named it so. $departments, $words --}}
<div class="grid gap-x-10 rounded border border-rule bg-surface px-4 py-2 text-sm md:grid-cols-2">
    @foreach ($departments as $d)
        <p class="flex items-baseline justify-between gap-4 border-b border-rule py-1">
            <span class="{{ $d->name === null ? 'italic text-ink-muted' : 'text-ink' }}">{{ $d->name ?? __('not recorded') }}</span>
            <span class="whitespace-nowrap tabular-nums"><span class="font-medium text-ink">{{ count_text($d->staff) }}</span> <span class="text-xs text-ink-muted">{{ trans_choice('{1}in 1 :one|[2,*]in :count :many', $d->schools, $words + ['count' => $d->schools]) }}</span></span>
        </p>
    @endforeach
</div>
