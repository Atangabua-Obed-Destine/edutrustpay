<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * The change since last month under a health figure, for x-kpi. It is shown
 * only when both months come from the same facilities; otherwise it says why
 * not. Small counts change by a few, never by a share ("▼ 2", not "▼ 67%").
 */
final class HealthDelta
{
    /**
     * @param  list<array{period: string, value: ?float, from: int}>  $trend  a year, oldest first
     * @param  'up'|'down'|null  $good  which way is better
     * @return array{pct: ?float, diff?: int, note: string, good: ?string}|null
     */
    public static function of(array $trend, ?string $good = null): ?array
    {
        $short = fn (string $m) => Carbon::createFromFormat('Y-m-d', $m.'-01')->translatedFormat('M');
        $now = end($trend);
        $before = $trend[count($trend) - 2] ?? null;
        $vs = $before ? __('vs :month', ['month' => $short($before['period'])]) : '';

        if (! $before || $before['value'] === null) {
            return ['pct' => null, 'note' => $before ? __(':month not reported', ['month' => $short($before['period'])]) : '', 'good' => $good];
        }
        if ($now === false || $now['value'] === null) {
            return null;
        }
        if ($now['from'] !== $before['from']) {
            return ['pct' => null, 'note' => trans_choice('{1}not compared: :a facility, then :b|[0,*]not compared: :a facilities, then :b', $before['from'], ['a' => $before['from'], 'b' => $now['from']]), 'good' => $good];
        }
        if ($before['value'] < 20) {
            return ['pct' => null, 'diff' => (int) ($now['value'] - $before['value']), 'note' => $vs, 'good' => $good];
        }

        return ['pct' => ($now['value'] - $before['value']) / $before['value'] * 100, 'note' => $vs, 'good' => $good];
    }
}
