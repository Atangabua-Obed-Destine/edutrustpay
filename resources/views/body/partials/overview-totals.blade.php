{{--
    The totals of a money section on their own, above the folded list of
    schools. $items: label => object with text, has and cover (how many schools
    it covers, when it is not all of them), as the Overview's $total() gives.
--}}
<dl class="grid grid-cols-2 gap-px overflow-hidden rounded border border-rule bg-rule sm:grid-cols-4">
    @foreach ($items as $label => $item)
        <div class="min-w-0 bg-surface px-4 py-2.5">
            <dt class="text-xs text-ink-muted">{{ $label }}</dt>
            <dd class="mt-0.5 font-semibold tabular-nums {{ $item->has ? 'text-ink' : 'text-sm font-normal italic text-ink-muted' }}">{{ $item->text }}
                @if ($item->cover)<span class="block text-xs font-normal text-amber-800">{{ $item->cover }}</span>@endif
            </dd>
        </div>
    @endforeach
</dl>
