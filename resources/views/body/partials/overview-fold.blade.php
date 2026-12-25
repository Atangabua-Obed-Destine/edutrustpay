{{--
    Opens the folded list of schools under a section's totals. The page closes it with </details>.
    On paper it stays as it is on the screen: the tables of all 42 schools took eight sheets of fifteen.
--}}
<details class="mt-3">
    <summary class="no-print mb-2 cursor-pointer text-sm font-medium text-ink-soft hover:text-ink">{{ __('Show each of the :count :many', ['count' => $institutions->count(), 'many' => $overview->many]) }}</summary>
