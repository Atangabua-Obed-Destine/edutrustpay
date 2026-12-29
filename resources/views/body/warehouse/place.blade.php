@extends('layouts.console')

{{--
    A warehouse as a place: added (no $place yet), or its name, town and
    contact changed. No key and no system: it is kept in this console.
--}}

@section('title', $place->exists ? __('Settings of :name', ['name' => $owner->shortName($place)]) : __('Add a warehouse'))
@section('subtitle', $place->exists ? __('Its name, its town and whom to call') : __('Kept in this console: what it buys, holds, sends to the branches and gets back'))

@section('content')
@if ($place->exists)
    <x-breadcrumb :items="[$owner->shortName($place) => route('body.warehouse.home', $place), __('Settings') => null]" />
@endif

<form method="POST" action="{{ $place->exists ? route('body.warehouse.settings.update', $place) : route('body.warehouse.store') }}" class="max-w-3xl space-y-6">
    @csrf
    @if ($place->exists) @method('PUT') @else <input type="hidden" name="id" value="{{ old('id', (string) \Illuminate\Support\Str::uuid()) }}"> @endif

    <section class="rounded-2xl border border-rule bg-surface p-5">
        @unless ($place->exists)
            <ul class="mb-5 space-y-1.5 text-sm text-ink-soft">
                <li>{{ __('It buys goods, sends them to the branches and gets goods back. It never sells to a customer, so it is in no figure of sales.') }}</li>
                <li>{{ __('Your people run it on these pages. There is no other system to install, and no key.') }}</li>
                <li>{{ __('It stays: once it holds stock or owes a supplier, it can be switched off but not taken away.') }}</li>
            </ul>
        @endunless
        <div class="grid gap-4 sm:grid-cols-2">
            <x-field name="name" :label="__('Name')" required :hint="__('For example: :name', ['name' => __(':owner Warehouse', ['owner' => trim(preg_replace('/\s*\(demo\)\s*$/i', '', $owner->root->name))])])">
                <x-input name="name" :value="$place->name" required maxlength="191" autofocus />
            </x-field>
            <x-field name="city" :label="__('Town')"><x-input name="city" :value="$place->city" maxlength="100" /></x-field>
        </div>
    </section>

    <section class="rounded-2xl border border-rule bg-surface p-5">
        <h2 class="text-[17px] font-bold text-ink">{{ __('Whom to call') }}</h2>
        <p class="mt-1 text-sm text-ink-muted">{{ __('Printed on the delivery notes, so that a branch can ask about its goods.') }}</p>
        <div class="mt-4 grid gap-4 sm:grid-cols-3">
            <x-field name="contact_name" :label="__('Name')"><x-input name="contact_name" :value="$place->contact_name" maxlength="191" /></x-field>
            <x-field name="contact_phone" :label="__('Phone')"><x-input name="contact_phone" :value="$place->contact_phone" maxlength="30" /></x-field>
            <x-field name="contact_email" :label="__('Email')"><x-input name="contact_email" type="email" :value="$place->contact_email" maxlength="191" /></x-field>
        </div>
    </section>

    <div class="flex flex-wrap items-center gap-3">
        <button type="submit" class="rounded bg-accent px-4 py-2 text-sm font-semibold text-white hover:opacity-90">{{ $place->exists ? __('Save') : __('Add the warehouse') }}</button>
        <a href="{{ $place->exists ? route('body.warehouse.home', $place) : route('body.dashboard') }}" class="text-sm text-ink-muted hover:underline">{{ __('Cancel') }}</a>
    </div>
</form>
@endsection
