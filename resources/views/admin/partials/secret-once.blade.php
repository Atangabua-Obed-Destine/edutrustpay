@php
    $secret = session('secret');
    $for = \App\Models\Institution::query()->where('uuid', $secret['ref'] ?? '')->first();
    // The whole body, not the deanery: that is whose console it reports to.
    $shop = $for?->type === \App\Support\InstitutionType::BUSINESS;
    $whose = $for ? \App\Models\Body::withoutGlobalScopes()->whereKey($for->body->pathIds()[0] ?? $for->body_id)->value('name') : null;
@endphp

{{--
    The one moment this secret exists in readable form anywhere in the platform.

    Styled to be impossible to scroll past, because it genuinely cannot be
    recovered: there is no "show secret" button anywhere, by design. An operator
    who closes this page without copying it must issue a new credential.

    It is also the sheet that goes to whoever sets the system up, so it does not
    stop at the test: it says what else has to be done, and prints by itself.
--}}
<div id="etp-handover" class="mb-6 overflow-hidden rounded border-2 border-amber-400 bg-amber-50">
    <div class="border-b border-amber-300 px-4 py-2">
        <p class="text-sm font-bold text-amber-900">
            {{ __('Copy this secret now. It cannot be shown again.') }}
        </p>
    </div>

    <div class="space-y-3 p-4">
        @if ($for)
            <p class="text-base font-semibold text-amber-950">{{ __('Connecting :name to the console of :body', ['name' => $for->name, 'body' => $whose]) }}</p>
        @endif

        <p class="text-sm text-amber-900">{{ __('Give these four values and the steps below to whoever sets up its system.') }}</p>

        <div>
            <p class="text-xs uppercase tracking-wide text-amber-800">{{ __('Console address') }}</p>
            <code class="mt-0.5 block break-all rounded bg-surface px-3 py-2 font-mono text-sm">{{ rtrim(config('app.url'), '/') }}</code>
        </div>

        <div>
            <p class="text-xs uppercase tracking-wide text-amber-800">{{ $shop ? __('Shop reference') : __('Institution reference') }}</p>
            <code class="mt-0.5 block break-all rounded bg-surface px-3 py-2 font-mono text-sm">{{ $secret['ref'] ?? '' }}</code>
        </div>

        <div>
            <p class="text-xs uppercase tracking-wide text-amber-800">{{ __('Key id') }}</p>
            <code class="mt-0.5 block break-all rounded bg-surface px-3 py-2 font-mono text-sm">{{ $secret['key_id'] }}</code>
        </div>

        <div>
            <p class="text-xs uppercase tracking-wide text-amber-800">{{ __('Secret') }}</p>
            <code id="etp-secret" class="mt-0.5 block break-all rounded bg-surface px-3 py-2 font-mono text-sm">{{ $secret['secret'] }}</code>
        </div>

        <div class="no-print flex flex-wrap items-center gap-2">
            <button type="button" data-copy="#etp-secret"
                    class="rounded bg-amber-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-amber-700">
                {{ __('Copy secret') }}
            </button>
            <button type="button" id="etp-handover-print"
                    class="rounded border border-amber-600 px-3 py-1.5 text-sm font-semibold text-amber-900 hover:bg-amber-100">
                {{ __('Print this sheet') }}
            </button>
        </div>
        <p class="text-xs text-amber-900">
            {{ $shop ? __('Give it to the branch over a channel you trust. Whoever has it can send figures in its name. Destroy a printed copy once the values are entered.') : __('Give it to the institution over a channel you trust. Whoever has it can send reports in its name. Destroy a printed copy once the values are entered.') }}
        </p>

        @if ($for)
            <div class="rounded border border-amber-200 bg-surface p-4">
                <h2 class="mb-3 text-sm font-semibold text-ink">{{ __('What to do, in this order') }}</h2>
                @include('admin.partials.handover-steps', ['institution' => $for])
            </div>
        @endif
    </div>
</div>

{{-- "Print this sheet" prints the sheet alone: everything beside it on the page is left out, so no empty pages follow. --}}
<style>
    @media print {
        .etp-not-the-sheet { display: none !important; }
        #etp-handover { margin: 0; border-width: 1px; }
        #etp-handover li { break-inside: avoid; }
    }
</style>
<script>
    document.getElementById('etp-handover-print').addEventListener('click', function () {
        const beside = [];
        for (let at = document.getElementById('etp-handover'); at !== document.body; at = at.parentElement) {
            beside.push(...[...at.parentElement.children].filter((other) => other !== at));
        }
        beside.forEach((other) => other.classList.add('etp-not-the-sheet'));
        window.print();
        beside.forEach((other) => other.classList.remove('etp-not-the-sheet'));
    });
</script>
