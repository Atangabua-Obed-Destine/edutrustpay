{{-- The example form a secretariat may start from. Never presented as anybody's official form. --}}
<form method="POST" action="{{ route('body.indicators.starter') }}">
    @csrf
    <input type="hidden" name="set" value="schools-example">
    <button class="rounded border border-rule-strong {{ ($small ?? false) ? 'px-3 py-1.5' : 'px-4 py-2' }} text-sm text-ink-soft hover:bg-surface-sunk">{{ __('Start from an example form') }}</button>
</form>
