@extends('layouts.console')

@section('title', __('Copy for next year'))
@section('subtitle', $regulation->title)

@section('content')

    <x-breadcrumb :items="[__('Compliance') => route('body.compliance.index'), __('Rules') => route('body.compliance.regulations.index'), __('Copy for next year') => null]" />

    <form method="POST" action="{{ route('body.compliance.regulations.copy', $regulation) }}" class="max-w-2xl space-y-6">
        @csrf

        <x-card :title="__('The rule for the new year')">
            <div class="space-y-4">
                <x-field name="title" :label="__('Title')" required>
                    <x-input name="title" :value="$regulation->nextTitle()" required maxlength="191" />
                </x-field>
                <x-field name="effective_from" :label="__('In force from')" required :hint="__('The present rule ends the day before.')">
                    <x-input name="effective_from" type="date" :value="$regulation->nextStart()->format('Y-m-d')" required />
                </x-field>
            </div>
        </x-card>

        <div class="rounded border border-rule bg-surface px-4 py-3 text-sm text-ink-soft">
            <p class="font-medium text-ink">{{ __('What is copied') }}</p>
            <ul class="mt-1 list-disc space-y-1 pl-5">
                @if ($regulation->check_type === \App\Models\Regulation::FEE_SCHEDULE)
                    <li>{{ trans_choice('{0}No fee line: this rule has none.|{1}Its 1 fee, with its amount. You can change it on the next page.|[2,*]Its :count fees, with their amounts. You can change them on the next page.', $regulation->fee_items_count, ['count' => $regulation->fee_items_count]) }}</li>
                    <li>{{ $matched === 0
                        ? __('No matching: nothing was matched by hand yet.')
                        : trans_choice('{1}The matching done by hand: 1 fee at :schools :many.|[2,*]The matching done by hand: :count fees at :schools :many.', $matched, ['count' => $matched, 'schools' => $matchedAt, 'many' => $matchedAt === 1 ? institution_words()['one'] : institution_words()['many']]) }}</li>
                @else
                    <li>{{ __('Its title, details and the :many it applies to. Each :one has to be confirmed again for the new year.', institution_words()) }}</li>
                @endif
            </ul>
            <p class="mt-2">{{ __('Waivers and follow-ups stay with the present rule.') }}</p>
        </div>

        <div class="flex items-center gap-3">
            <button type="submit" class="rounded bg-accent px-4 py-2 text-sm font-semibold text-white hover:opacity-90">{{ __('Copy for next year') }}</button>
            <a href="{{ route('body.compliance.regulations.index') }}" class="text-sm text-ink-muted hover:underline">{{ __('Cancel') }}</a>
        </div>
    </form>

@endsection
