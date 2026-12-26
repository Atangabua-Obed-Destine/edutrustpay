{{--
    Disease alerts and essential drugs out, for a month: on the health overview
    and the dashboard. A month nobody sent is a dash, never a green zero, and a
    month only some sent says how many it comes from. Medicines come in a part
    of their own, so they are counted on their own.

    Expects $health (HealthOverviewService::build), $alertsUrl and $stockUrl.
--}}
@php
    $drugPlaces = $health->stockouts->pluck('institution.id')->unique()->count();
    // "No notifiable disease reported, from 1 of 3 facilities.": how much of the service the sentence speaks for.
    $covers = fn (string $sentence, int $sent) => $sent < $health->expected
        ? trans_choice('{1}:what, from :n of :all facility|[2,*]:what, from :n of :all facilities', $health->expected, ['what' => rtrim($sentence, '.'), 'n' => $sent, 'all' => $health->expected])
        : $sentence;
    $none = fn (int $sent) => trans_choice('{1}from :n of :all facility|[2,*]from :n of :all facilities', $health->expected, ['n' => $sent, 'all' => $health->expected]);
    $tone = fn ($rows, int $sent) => $rows->isNotEmpty() ? 'red' : ($sent === $health->expected ? 'green' : 'slate');
@endphp
<x-kpi :label="__('Disease alerts')" :value="$health->reported ? (string) $health->alerts->count() : null" icon="bug" :tone="$tone($health->alerts, $health->reported)" :href="$alertsUrl"
       :sub="$health->reported ? $covers($health->alerts->isEmpty() ? __('No notifiable disease reported.') : $health->alerts->pluck('disease')->unique()->implode(', '), $health->reported) : $none(0)" :alert="$health->alerts->isNotEmpty()" />
<x-kpi :label="__('Essential drugs out')" :value="$health->stock_reported ? (string) $health->stockouts->count() : null" icon="pill" :tone="$tone($health->stockouts, $health->stock_reported)" :href="$stockUrl"
       :sub="$health->stock_reported ? $covers($health->stockouts->isEmpty() ? __('Nothing out of stock.') : trans_choice('{1}At 1 facility|[2,*]At :count facilities', $drugPlaces, ['count' => $drugPlaces]), $health->stock_reported) : $none(0)" :alert="$health->stockouts->isNotEmpty()" />
