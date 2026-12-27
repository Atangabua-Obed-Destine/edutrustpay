@extends('layouts.console')

@section('title', $school->called())
@section('subtitle', __('Licence of this school'))

@php
    use App\Models\LicenceSale;
    use App\Support\Licence\LicenceCode;
    $parts = \App\Models\LicenceItem::partNames();
    $select = 'w-full rounded border border-rule-strong bg-surface px-3 py-2 text-sm text-ink';
    $primaryOnly = $school->primaryOnly();
    $free = $school->exists && ! $school->institution_id;
    $endings = [3 => __('the whole year, to 31 August'), 1 => __('to 31 December only'), 2 => __('to 31 March only')];
@endphp

@section('content')
<x-breadcrumb :items="[__('Licences') => route('admin.licences.index'), $school->called() => null]" />

<div class="grid gap-6 lg:grid-cols-3">
<div class="space-y-6 lg:col-span-2">

    @if (! $book)
        <x-card :title="__('This school has no list of codes yet')">
            <p class="text-sm text-ink-soft">{{ __('The list holds the codes of a hundred years for this school alone. It is made once, and loaded once on the school\'s computer: at installation, or through the tunnel.') }}</p>
        </x-card>
    @else
    <x-card :title="__('Give a code')" :subtitle="$school->institution_id ? __('Check the number of pupils first: its last report, a photo of its Licence page, or the tunnel.') : __('Check the number of pupils first: ask for a photo of its Licence page.')">
        <form method="POST" action="{{ route('admin.licences.sell', $school) }}" id="sell" class="grid gap-4 sm:grid-cols-2">@csrf
            <x-field name="year" :label="__('School year that begins in')"><x-input name="year" type="number" :min="$book->first_year" :max="$book->lastYear()" required :value="$year" /></x-field>
            <x-field name="part" :label="__('Opens')">
                <select name="part" id="part" class="{{ $select }}">@foreach ($endings as $p => $says)<option value="{{ $p }}" @selected((int) old('part', 3) === $p)>{{ $says }}</option>@endforeach</select>
            </x-field>
            <x-field name="pupils_primary" :label="__('Nursery and primary pupils')" :hint="__(':price FCFA each', ['price' => money_text($rates['nursery_primary'])])">
                <x-input name="pupils_primary" type="number" min="0" required :value="$primaryOnly ? $count?->pupils ?? 0 : 0" data-price="{{ $rates['nursery_primary'] }}" /></x-field>
            <x-field name="pupils_secondary" :label="__('Secondary students')" :hint="__(':price FCFA each', ['price' => money_text($rates['secondary'])])">
                <x-input name="pupils_secondary" type="number" min="0" required :value="$primaryOnly ? 0 : $count?->pupils ?? 0" data-price="{{ $rates['secondary'] }}" /></x-field>

            @if ($items->isNotEmpty())
            <fieldset class="sm:col-span-2">
                <legend class="text-sm font-medium text-ink-soft">{{ __('With it') }}</legend>
                <div class="mt-1 grid gap-2 sm:grid-cols-2">
                @foreach ($items as $item)
                    <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="items[]" value="{{ $item->id }}" data-item="{{ $item->price }}" @if ($item->per_pupil) data-each="1" @endif
                        @checked(in_array($item->id, (array) old('items', []))) class="mt-0.5 rounded border-rule-strong">
                        <span>{{ $item->name }} <span class="text-ink-muted">{{ money_text($item->price) }} {{ $item->per_pupil ? __('FCFA each pupil') : 'FCFA' }}</span></span></label>
                @endforeach
                </div>
            </fieldset>
            @endif

            <x-field name="amount" :label="__('Amount agreed, FCFA')" :hint="__('Worked out from the lines above. Change it for a discount, or to charge only what is added.')"><x-input name="amount" type="number" min="0" /></x-field>
            <x-field name="paid" :label="__('Amount received, FCFA')" required><x-input name="paid" type="number" min="0" required /></x-field>
            <x-field name="paid_on" :label="__('Received on')"><x-input name="paid_on" type="date" :value="local_today()->toDateString()" /></x-field>
            <x-field name="note" :label="__('Note')" :hint="__('How it was paid, the receipt number.')"><x-input name="note" maxlength="191" /></x-field>
            <div class="sm:col-span-2"><button class="rounded bg-accent px-4 py-2 text-sm font-semibold text-white">{{ __('Make the code') }}</button></div>
        </form>
    </x-card>
    @endif

    @foreach ($sales as $sale)
        @php
            $codes = $book ? $sale->codes($book) : [];
            $text = __('EduTrust licence of :school.', ['school' => $school->called()])."\n".collect($codes)->map(fn ($c) => $c['says'].":\n".$c['code'])->implode("\n")."\n".__('Enter it in EduTrust: System Settings, Licence.');
        @endphp
        <x-card id="sale-{{ $sale->id }}" class="{{ session('sale') === $sale->id ? 'border-2 border-emerald-500' : '' }}">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    @foreach ($codes as $c)
                        <p class="text-sm text-ink-soft">{{ $c['says'] }}</p>
                        <p class="mb-2 font-mono text-base font-semibold text-ink">{{ $c['code'] }}</p>
                    @endforeach
                </div>
                <p class="text-xs text-ink-muted">{{ local_time($sale->created_at, 'j F Y, H:i') }}@if ($sale->maker)<br>{{ $sale->maker->name }}@endif</p>
            </div>
            <pre id="say-{{ $sale->id }}" class="sr-only" aria-hidden="true">{{ $text }}</pre>
            <div class="flex flex-wrap items-center gap-3">
                <button type="button" data-copy="#say-{{ $sale->id }}" class="rounded border border-rule-strong px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">{{ __('Copy the message') }}</button>
                <a href="https://wa.me/{{ $school->whatsapp() }}?text={{ rawurlencode($text) }}" target="_blank" rel="noopener" class="rounded border border-rule-strong px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">{{ __('Send on WhatsApp') }}</a>
            </div>
            @if ($sale->year)
            <details class="mt-4 border-t border-rule pt-3">
                <summary class="cursor-pointer text-sm text-ink-soft">{{ __(':amount FCFA agreed, :paid received', ['amount' => money_text($sale->amount), 'paid' => money_text($sale->paid)]) }}@if ($sale->paid < $sale->amount)
                    <span class="font-semibold text-amber-700">· {{ __(':left still to pay', ['left' => money_text($sale->amount - $sale->paid)]) }}</span>@endif</summary>
                <ul class="mt-2 text-sm text-ink-muted">@foreach ((array) $sale->lines as $line)<li>{{ $line['name'] }}: {{ $line['n'] }} × {{ money_text($line['price']) }} = {{ money_text($line['n'] * $line['price']) }}</li>@endforeach</ul>
                <form method="POST" action="{{ route('admin.licences.payment', [$school, $sale]) }}" class="mt-3 flex flex-wrap items-end gap-3">@csrf @method('PUT')
                    @foreach (['amount' => [__('Agreed'), 'number', $sale->amount], 'paid' => [__('Received'), 'number', $sale->paid], 'paid_on' => [__('Last received on'), 'date', $sale->paid_on?->toDateString()], 'note' => [__('Note'), 'text', $sale->note]] as $box => [$says, $type, $value])
                        <div><label class="block text-xs text-ink-muted" for="{{ $box.$sale->id }}">{{ $says }}</label><input id="{{ $box.$sale->id }}" name="{{ $box }}" type="{{ $type }}" value="{{ $value }}" class="mt-1 {{ $select }}"></div>
                    @endforeach
                    <button class="rounded border border-rule-strong px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">{{ __('Save') }}</button>
                </form>
            </details>
            @endif
        </x-card>
    @endforeach
</div>

<div class="space-y-6">
    <x-card :title="__('How it stands')">
        <dl class="space-y-2 text-sm">
            <div class="flex justify-between gap-3"><dt class="text-ink-muted">{{ __('Open until') }}</dt><dd class="text-right font-medium">{{ $standing['until']?->translatedFormat('j F Y') ?? __('no code yet') }}</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-ink-muted">{{ __('Pupils paid for') }}</dt><dd class="text-right font-medium">{{ $standing['size'] === null ? '—' : ($standing['size'] === 0 ? __('any') : $standing['size']) }}</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-ink-muted">{{ __('Still to pay') }}</dt><dd class="text-right font-medium">{{ money_text($standing['owed']) }} FCFA</dd></div>
        </dl>
        <div class="mt-3 border-t border-rule pt-3 text-sm">
            @if ($count)
                <p>{{ __('Its last report, :month: :n pupils.', ['month' => period_text($count->period), 'n' => $count->pupils]) }}</p>
                @if ($count->classes)<details class="mt-1"><summary class="cursor-pointer text-xs text-ink-soft">{{ __('By class') }}</summary><ul class="mt-1 text-xs text-ink-muted">@foreach ($count->classes as $c)<li>{{ $c['name'] }}: {{ $c['pupils'] }}</li>@endforeach</ul></details>@endif
            @else
                <p class="text-ink-muted">{{ $school->institution_id ? __('It has sent no report with its pupils.') : __('It is independent and sends no reports. Ask for a photo of its Licence page.') }}</p>
            @endif
        </div>
    </x-card>

    @if ($book)
    <x-card id="photo" :title="__('Check a photo')" :subtitle="__('Type what the photo of its Licence page shows. The letters only fit the figures EduTrust printed.')">
        @if ($photo !== null)
            <p role="status" class="mb-3 rounded px-3 py-2 text-sm font-semibold {{ $photo ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700' }}">{{ $photo ? __('The figures are those EduTrust printed.') : __('The letters do not fit these figures. Type them again; if they still do not fit, the page was changed.') }}</p>
        @endif
        <form method="GET" action="{{ route('admin.licences.show', $school) }}#photo" class="grid grid-cols-2 gap-3">
            @foreach (['day' => [__('Date'), 'date', local_today()->toDateString()], 'p' => [__('Nursery / Primary'), 'number', 0], 's' => [__('Secondary'), 'number', 0], 'u' => [__('Not in a class yet'), 'number', 0], 'letters' => [__('Check letters'), 'text', '']] as $box => [$says, $type, $value])
                <div><label class="block text-xs text-ink-muted" for="ph-{{ $box }}">{{ $says }}</label><input id="ph-{{ $box }}" name="{{ $box }}" type="{{ $type }}" value="{{ request($box, $value) }}" required class="mt-1 {{ $select }}"></div>
            @endforeach
            <div class="flex items-end"><button class="rounded border border-rule-strong px-3 py-2 text-sm font-medium hover:bg-surface-sunk">{{ __('Check') }}</button></div>
        </form>
    </x-card>
    @endif

    <x-card :title="__('Its list of codes')" :subtitle="$book ? __('Years :from to :to. Loaded once on the school\'s Licence page.', ['from' => LicenceSale::yearName($book->first_year), 'to' => LicenceSale::yearName($book->lastYear())]) : null">
        @if ($book && $hasKey)
            <a href="{{ route('admin.licences.file', $school) }}" class="mb-4 inline-block rounded bg-accent px-3 py-1.5 text-sm font-semibold text-white">{{ __('Download its file') }}</a>
        @elseif (! $hasKey)
            <p class="mb-4 text-sm text-amber-700">{{ __('Make the signing key first, on the Licences page.') }}</p>
        @endif
        <form method="POST" action="{{ route('admin.licences.book', $school) }}" class="space-y-3">@csrf @method('PUT')
            <x-field name="rate_primary" :label="__('Its own price, nursery and primary')" :hint="__('Empty: the price of everybody.')"><x-input name="rate_primary" type="number" min="0" :value="$book?->rate_primary" /></x-field>
            <x-field name="rate_secondary" :label="__('Its own price, secondary')"><x-input name="rate_secondary" type="number" min="0" :value="$book?->rate_secondary" /></x-field>
            <fieldset><legend class="text-sm font-medium text-ink-soft">{{ __('Parts it pays for apart') }}</legend>
                <p class="mb-1 text-xs text-ink-muted">{{ __('Ticked: read only until a code for it is entered. Not ticked: part of every licence.') }}</p>
                @foreach ($parts as $code => $name)<label class="flex items-center gap-2 text-sm"><input type="checkbox" name="apart[]" value="{{ $code }}" @checked(in_array($code, (array) old('apart', $book?->apart ?? []), true)) class="rounded border-rule-strong">{{ $name }}</label>@endforeach
            </fieldset>
            <button class="rounded border border-rule-strong px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">{{ $book ? __('Save') : __('Make its list') }}</button>
        </form>
    </x-card>

    @if ($free)
    <x-card id="details" :title="__('The school')">
        <form method="POST" action="{{ route('admin.licences.schools.update', $school) }}" class="space-y-3">@csrf @method('PUT')
            @include('admin.licences._school')
            <button class="rounded border border-rule-strong px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">{{ __('Save') }}</button>
        </form>
        @if ($sales->isEmpty())
        <form method="POST" action="{{ route('admin.licences.schools.remove', $school) }}" class="mt-4 border-t border-rule pt-3"
              data-confirm="{{ __('Take :name off the list? Its list of codes goes with it.', ['name' => $school->called()]) }}" data-confirm-danger data-confirm-ok="{{ __('Take it off') }}">@csrf @method('DELETE')
            <button class="text-sm font-medium text-rose-600 hover:underline">{{ __('Added by mistake: take it off the list') }}</button>
        </form>
        @endif
    </x-card>
    @endif

    @if ($enrolled->isNotEmpty() || ($school->institution_id && $school->uuid !== $school->institution?->uuid))
    <x-card :title="__('Enrolled under a body?')">
        <p class="mb-3 text-sm text-ink-soft">{{ __('If this school was enrolled since, choose it here. Its codes stay the same, and its reports then say how many pupils it has.') }}</p>
        <form method="POST" action="{{ route('admin.licences.schools.join', $school) }}" class="space-y-3">@csrf @method('PUT')
            <x-field name="institution" :label="__('It is')">
                <select name="institution" id="institution" class="{{ $select }}"><option value="">{{ __('independent') }}</option>
                    @foreach ($enrolled as $one)<option value="{{ $one->uuid }}" @selected($one->id === $school->institution_id)>{{ $one->name }}, {{ $one->body?->name }}</option>@endforeach</select>
            </x-field>
            <button class="rounded border border-rule-strong px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">{{ __('Save') }}</button>
        </form>
    </x-card>
    @endif

    @if ($book)
    <x-card :title="__('The computer had a wrong date')">
        <p class="mb-3 text-sm text-ink-soft">{{ __('EduTrust remembers the latest day it has seen. If the clock once ran ahead, the school puts it right and enters this code.') }}</p>
        <form method="POST" action="{{ route('admin.licences.clock', $school) }}">@csrf<button class="rounded border border-rule-strong px-3 py-1.5 text-sm font-medium hover:bg-surface-sunk">{{ __('Give a clock code') }}</button></form>
    </x-card>
    @endif
</div>
</div>

<script>
    // The amount follows the pupils and the items until somebody types another.
    (function () {
        const form = document.getElementById('sell');
        if (!form) return;
        const amount = form.elements.amount;
        let own = amount.value !== '';
        const work = function () {
            if (own) return;
            const n = (box) => Math.max(0, parseInt(form.elements[box].value, 10) || 0);
            const all = n('pupils_primary') + n('pupils_secondary');
            let sum = n('pupils_primary') * form.elements.pupils_primary.dataset.price + n('pupils_secondary') * form.elements.pupils_secondary.dataset.price;
            form.querySelectorAll('[data-item]:checked').forEach((i) => { sum += i.dataset.item * (i.dataset.each ? all : 1); });
            amount.value = sum;
        };
        form.addEventListener('input', function (e) { if (e.target === amount) { own = amount.value !== ''; } work(); });
        work();
    })();
</script>
@endsection
