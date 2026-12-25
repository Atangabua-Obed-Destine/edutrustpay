@extends('layouts.console')

@section('title', __('AI assistant'))
@section('subtitle', __('The services that answer "Ask about your body" in every body\'s activity bubble.'))

@section('content')
<form method="POST" action="{{ route('admin.ai.save') }}" autocomplete="off" class="max-w-4xl space-y-5">
    @csrf

    <x-card :title="__('On or off, and how much')">
        <label class="flex items-center gap-2 text-sm font-semibold text-ink">
            <input type="hidden" name="enabled" value="0">
            <input type="checkbox" name="enabled" value="1" id="ai_enabled" @checked($s['enabled']) class="rounded border-rule-strong">
            {{ __('The AI assistant is on for every body (a body can have it switched off on its page)') }}
        </label>

        <div class="mt-4 grid gap-4 sm:grid-cols-3">
            <x-field name="per_user_daily" :label="__('Questions a day per person')">
                <x-input name="per_user_daily" type="number" min="1" max="500" :value="$s['per_user_daily']" />
            </x-field>
            <x-field name="per_body_daily" :label="__('Questions a day per body')">
                <x-input name="per_body_daily" type="number" min="5" max="10000" :value="$s['per_body_daily']" />
            </x-field>
            <x-field name="first" :label="__('Try first')">
                <select name="first" id="first" class="w-full rounded border border-rule-strong bg-surface px-3 py-2 text-sm text-ink">
                    @foreach ($s['providers'] as $p)
                        <option value="{{ $p['name'] }}" @selected($loop->first)>{{ $p['label'] }}</option>
                    @endforeach
                </select>
            </x-field>
        </div>

        <p class="mt-4 rounded-lg bg-surface-sunk px-3 py-2.5 text-sm text-ink-soft">
            {!! \App\Support\Icon::svg('shield-check', 'mr-1 inline h-4 w-4 align-[-3px]') !!}
            {{ __('What is sent to the service: the body\'s name, its institutions\' names, whether each has reported, the findings to look into, the rules followed or broken, the health statistics in the health panel, and the money only for people allowed to see it; then the question and the page it is asked from. Never sent: the names of people (staff, patients, pupils) or daybook lines.') }}
        </p>
    </x-card>

    <x-card :title="__('Services')" :subtitle="__('Tried in order: when the first cannot answer (busy, out of quota), the next one does.')">
        <div class="space-y-4">
            @foreach ($s['providers'] as $p)
                <div class="rounded-xl border border-rule p-4" id="ai_prov_{{ $p['name'] }}">
                    <div class="flex items-center justify-between gap-3">
                        <h3 class="text-[15px] font-semibold text-ink">{{ $p['label'] }}</h3>
                        <button type="button" class="etp-btn" data-ai-test="{{ $p['name'] }}" @disabled($p['key'] === '')>{{ __('Test') }}</button>
                    </div>
                    <label class="mt-2 flex items-center gap-2 text-sm text-ink-soft">
                        <input type="hidden" name="{{ $p['name'] }}_enabled" value="0">
                        <input type="checkbox" name="{{ $p['name'] }}_enabled" value="1" @checked($p['enabled']) class="rounded border-rule-strong">
                        {{ __('Use this service') }}
                    </label>
                    <div class="mt-3 grid gap-4 sm:grid-cols-3">
                        <x-field :name="$p['name'].'_model'" :label="__('Model')">
                            <x-input :name="$p['name'].'_model'" :value="$p['model']" spellcheck="false" />
                        </x-field>
                        <x-field :name="$p['name'].'_key'" :label="__('API key')" class="sm:col-span-2"
                                 :hint="($p['key'] === '' ? __('No key yet.') : __('A key is saved (:hint). Type a new one to replace it.', ['hint' => $p['key_hint']])).' '.($p['name'] === 'gemini'
                                    ? __('From Google AI Studio (aistudio.google.com › Get API key). The free tier works; when Google is busy the assistant tries a lighter model, then the next service.')
                                    : __('From console.x.ai (API keys). Used when Gemini cannot answer.'))">
                            {{-- Never echoed back, not even after a failed save. --}}
                            <input type="password" name="{{ $p['name'] }}_key" id="{{ $p['name'] }}_key" value="" autocomplete="new-password" spellcheck="false"
                                   placeholder="{{ $p['key'] === '' ? __('No key yet.') : $p['key_hint'] }}"
                                   class="w-full rounded border border-rule-strong bg-surface px-3 py-2 text-sm text-ink focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent">
                            @if ($p['key'] !== '')
                                <label class="mt-1.5 flex items-center gap-2 text-xs text-ink-muted">
                                    <input type="checkbox" name="{{ $p['name'] }}_key_clear" value="1" class="rounded border-rule-strong"> {{ __('Remove the saved key') }}
                                </label>
                            @endif
                        </x-field>
                    </div>
                    <p class="mt-2 text-sm" id="ai_res_{{ $p['name'] }}" role="status"></p>
                </div>
            @endforeach
        </div>

        <div class="mt-4">
            <button type="submit" class="rounded bg-accent px-4 py-2 text-sm font-semibold text-white hover:opacity-90">{{ __('Save') }}</button>
        </div>
    </x-card>
</form>

<div class="mt-5 max-w-4xl">
    <x-card :title="__('Usage')">
        <p class="text-sm text-ink">
            {{ __('Today: :n questions (:ok answered)', ['n' => $usage['today'], 'ok' => $usage['today_ok']]) }} ·
            {{ __('This month: :n questions', ['n' => $usage['month']]) }}
        </p>
        <div class="mt-3 grid gap-6 text-sm sm:grid-cols-2">
            <div>
                <p class="font-semibold text-ink">{{ __('Last 30 days, by body') }}</p>
                @forelse ($usage['by_body'] as $r)
                    <p class="text-ink-soft">{{ $r->name ?: '—' }}: {{ $r->n }} ({{ (int) $r->ok }} ✓)</p>
                @empty
                    <p class="text-ink-muted">{{ __('Nothing yet.') }}</p>
                @endforelse
            </div>
            <div>
                <p class="font-semibold text-ink">{{ __('Answered by') }}</p>
                @forelse ($usage['by_provider'] as $r)
                    <p class="text-ink-soft">{{ $r->provider }}: {{ $r->n }} · {{ (int) $r->ms }} ms</p>
                @empty
                    <p class="text-ink-muted">{{ __('Nothing yet.') }}</p>
                @endforelse
                <p class="mt-3 font-semibold text-ink">{{ __('Last errors') }}</p>
                @forelse ($usage['errors'] as $r)
                    <p class="text-xs text-ink-muted">{{ local_time(\Carbon\Carbon::parse($r->created_at)) }} — {{ $r->error }}</p>
                @empty
                    <p class="text-ink-muted">{{ __('Nothing yet.') }}</p>
                @endforelse
            </div>
        </div>
    </x-card>
</div>
@endsection

@push('scripts')
<script>
    document.querySelectorAll('[data-ai-test]').forEach(function (b) {
        b.addEventListener('click', function () {
            var p = b.getAttribute('data-ai-test'), out = document.getElementById('ai_res_' + p), label = b.textContent;
            b.disabled = true; b.textContent = @json(__('Testing…'));
            out.className = 'mt-2 text-sm'; out.textContent = '';
            fetch(@json(route('admin.ai.test')), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                body: JSON.stringify({ provider: p })
            }).then(function (r) { return r.json(); })
              .then(function (r) { out.className = 'mt-2 text-sm ' + (r.ok ? 'text-emerald-700' : 'text-rose-700'); out.textContent = r.msg; })
              .catch(function () { out.className = 'mt-2 text-sm text-rose-700'; out.textContent = @json(__('No connection. Check the internet and try again.')); })
              .finally(function () { b.disabled = false; b.textContent = label; });
        });
    });
</script>
@endpush
