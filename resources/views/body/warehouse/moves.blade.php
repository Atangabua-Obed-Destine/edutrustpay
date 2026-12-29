@extends('layouts.console')

@section('title', __('Deliveries'))
@section('subtitle', __('Goods between :warehouse and the branches', ['warehouse' => $here->name()]))
@section('header-actions')
    @if ($here->may('send'))<a href="{{ $here->url('send') }}" class="inline-flex items-center gap-1.5 rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white hover:brightness-110">{!! \App\Support\Icon::svg('truck', 'h-4 w-4') !!} {{ __('Send goods') }}</a>@endif
    <a href="{{ $here->url('moves.export', ...$asked) }}" class="inline-flex items-center gap-1.5 rounded border border-rule-strong px-3 py-1.5 text-sm font-semibold text-ink hover:bg-surface-sunk">{!! \App\Support\Icon::svg('download', 'h-4 w-4') !!} Excel</a>
    <x-print-button />
@endsection

@php $tabs = ['all' => __('All'), 'to_answer' => __('To answer'), 'road' => __('On the way'), 'to_receive' => __('To receive'), 'short' => __('Arrived short'), 'closed' => __('Finished')]; @endphp
@section('content')
<section class="rounded-2xl border border-rule bg-surface p-5">
    <div class="no-print flex flex-wrap items-center gap-2 text-sm">
        @foreach ($tabs as $k => $word)<a href="{{ $here->url('moves', ...['show' => $k] + $asked) }}" @class(['rounded-full px-3 py-1 font-semibold ring-1', 'bg-accent text-white ring-accent' => $show === $k, 'bg-surface text-ink-soft ring-rule-strong hover:bg-surface-sunk' => $show !== $k])>{{ $word }}@if (! empty($counts[$k])) ({{ $counts[$k] }})@endif</a>@endforeach
    </div>
    <form method="GET" class="no-print mt-3 flex flex-wrap gap-2 text-sm">
        <input type="hidden" name="show" value="{{ $show }}">
        <select name="branch" aria-label="{{ __('Branch') }}" class="rounded-lg border border-rule-strong bg-surface px-3 py-1.5"><option value="">{{ __('Every branch') }}</option>@foreach ($here->owner->branches() as $b)<option value="{{ $b->uuid }}" @selected(($asked['branch'] ?? '') === $b->uuid)>{{ $here->owner->shortName($b) }}</option>@endforeach</select>
        <input type="search" name="q" value="{{ $asked['q'] ?? '' }}" placeholder="{{ __('Number on the paper, or product') }}" aria-label="{{ __('Find') }}" class="w-64 rounded-lg border border-rule-strong bg-surface px-3 py-1.5">
        <button class="rounded-lg bg-accent px-3 py-1.5 font-semibold text-white">{{ __('Find') }}</button>
    </form>
    <div class="mt-3 overflow-x-auto"><table class="min-w-full text-sm">
        <thead><tr class="border-b border-rule text-left text-xs uppercase tracking-wide text-ink-muted"><th class="py-2 pr-4 font-semibold">{{ __('Number') }}</th><th class="py-2 pr-4 font-semibold">{{ __('Branch') }}</th><th class="py-2 pr-4 font-semibold">{{ __('Goods') }}</th><th class="py-2 pr-4 font-semibold">{{ __('Where it stands') }}</th><th class="py-2 pr-4 font-semibold">{{ __('Since') }}</th></tr></thead>
        <tbody>
        @forelse ($moves as $m)
            @php $from = $m->from_institution_id === $here->warehouse->id; $lines = $m->linesFor($from ? 'from' : 'to'); @endphp
            <tr class="border-b border-rule/60 align-top">
                <td class="whitespace-nowrap py-2 pr-4"><a href="{{ $here->url('moves.show', move: $m) }}" class="font-semibold text-accent hover:underline">{{ \App\Http\Controllers\Body\Warehouse\MoveController::code($m) }}</a></td>
                <td class="py-2 pr-4 font-medium text-ink">{{ $from ? __('to :branch', ['branch' => $here->owner->shortName($m->to)]) : __('from :branch', ['branch' => $here->owner->shortName($m->from)]) }}@if ($from && $m->to_place)<span class="block text-xs font-normal text-ink-muted">{{ $m->to_place['name'] }}</span>@endif</td>
                <td class="min-w-44 py-2 pr-4">@foreach (array_slice($lines, 0, 3) as $l)<span class="block">{{ \App\Services\Warehouse\Num::q($l['qty']) }} × {{ $l['name'] }}</span>@endforeach @if (count($lines) > 3)<span class="text-xs text-ink-muted">{{ __('and :n more', ['n' => count($lines) - 3]) }}</span>@endif</td>
                <td class="py-2 pr-4">@include('body.warehouse.partials.move-state', ['m' => $m])</td>
                <td class="whitespace-nowrap py-2 pr-4 text-ink-soft">{{ local_time($m->updated_at, 'j M Y, H:i') }}</td>
            </tr>
        @empty
            <tr><td colspan="5" class="py-8 text-center text-ink-muted">{{ __('No delivery here.') }}</td></tr>
        @endforelse
        </tbody>
    </table></div>
    <div class="no-print mt-4">{{ $moves->links() }}</div>
</section>
@endsection
