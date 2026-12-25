@props(['filter'])

{{--
    One deanery, or one type of school, instead of all of them.
    See App\Support\InstitutionFilter. Shows nothing when there is nothing to
    choose between. The rest of the address (the month, say) is kept.
--}}
@if ($filter->offers())
    @php $keep = collect(request()->query())->except(['part', 'kind', 'page'])->filter(fn ($v) => is_scalar($v)); @endphp
    <form method="GET" action="{{ url()->current() }}" {{ $attributes->merge(['class' => 'no-print mb-4 flex flex-wrap items-center gap-2 text-sm']) }}>
        @foreach ($keep as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <span class="text-ink-muted">{{ __('Show') }}</span>
        @if ($filter->parts()->isNotEmpty())
            <select name="part" aria-label="{{ __('Which part') }}" onchange="this.form.submit()" class="max-w-full rounded border border-rule-strong bg-surface px-2 py-1.5 text-sm text-ink">
                <option value="">{{ __('every part') }}</option>
                @foreach ($filter->parts() as $id => $name)
                    <option value="{{ $id }}" @selected($filter->part() === (int) $id)>{{ $name }}</option>
                @endforeach
            </select>
        @endif
        @if ($filter->kinds()->isNotEmpty())
            <select name="kind" aria-label="{{ __('Which type') }}" onchange="this.form.submit()" class="max-w-full rounded border border-rule-strong bg-surface px-2 py-1.5 text-sm text-ink">
                <option value="">{{ __('every type') }}</option>
                @foreach ($filter->kinds() as $type => $name)
                    <option value="{{ $type }}" @selected($filter->kind() === $type)>{{ $name }}</option>
                @endforeach
            </select>
        @endif
        <noscript><button type="submit" class="rounded border border-rule-strong px-3 py-1.5">{{ __('Show') }}</button></noscript>
        @if ($filter->isOn())
            <a href="{{ url()->current().($keep->isEmpty() ? '' : '?'.http_build_query($keep->all())) }}" class="text-ink-soft underline underline-offset-2 hover:text-ink">{{ __('Show all :count', ['count' => $filter->total()]) }}</a>
        @endif
    </form>
    @if ($filter->isOn())
        <p class="mb-4 text-sm font-medium text-ink">{{ __('Only :what. Every figure and total on this page covers these alone.', ['what' => $filter->inWords()]) }}</p>
    @endif
@endif
