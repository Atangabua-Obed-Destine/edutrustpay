<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The days a page covers, picked like MonthRange: ready ranges ("Yesterday",
 * "Last 7 days", "Last week") and days of one's own. Institutions send a day
 * once it has ended (contract 1.10), so a ready range ends yesterday: today
 * would be empty until tomorrow morning and read as a day with no patients.
 *
 * In the address: ?range=last_7, or ?range=custom&from=2026-11-01&to=2026-11-15.
 */
final class DayRange
{
    public const MAX_DAYS = 366;

    /** What the picker's own-range fields are. */
    public const INPUT = 'date';

    private function __construct(
        public readonly string $key,
        public readonly string $from,
        public readonly string $to,
    ) {}

    /** @return list<string> every day from $from to $to, oldest first */
    public function days(): array
    {
        $days = [];
        for ($at = self::day($this->from); $at->format('Y-m-d') <= $this->to; $at->addDay()) {
            $days[] = $at->format('Y-m-d');
        }

        return $days;
    }

    public function count(): int
    {
        return count($this->days());
    }

    /** @return list<string> the months the days fall in, YYYY-MM */
    public function months(): array
    {
        return array_values(array_unique(array_map(fn ($d) => substr($d, 0, 7), $this->days())));
    }

    public function query(): array
    {
        return $this->key === 'custom' ? ['range' => 'custom', 'from' => $this->from, 'to' => $this->to] : ['range' => $this->key];
    }

    public function label(?int $unused = null): string
    {
        return self::presets()[$this->key]['label'] ?? $this->span();
    }

    public function span(): string
    {
        return self::spanOf($this->from, $this->to);
    }

    public function length(): string
    {
        return trans_choice('{1}1 day|[2,*]:count days', $this->count(), ['count' => $this->count()]);
    }

    public static function spanOf(string $from, string $to): string
    {
        return $from === $to ? self::text($from) : self::text($from).' – '.self::text($to);
    }

    /** "Thu 3 Dec – Wed 9 Dec": for the picker's list. */
    public static function shortSpanOf(string $from, string $to): string
    {
        return $from === $to ? self::short($from) : self::short($from).' – '.self::short($to);
    }

    /** "Thursday 3 December 2026" */
    public static function text(string $day): string
    {
        return ucfirst(self::day($day)->translatedFormat('l j F Y'));
    }

    /** "Thu 3 Dec": for a column or an axis. */
    public static function short(string $day): string
    {
        return self::day($day)->translatedFormat('D j M');
    }

    public static function limitText(): string
    {
        return __('Up to :n days at a time.', ['n' => self::MAX_DAYS]);
    }

    public static function fromRequest(Request $request, string $default = 'last_7'): self
    {
        $presets = self::presets();
        $key = (string) $request->query('range', '');

        if (isset($presets[$key])) {
            return new self($key, $presets[$key]['from'], $presets[$key]['to']);
        }

        $from = self::valid($request->query('from'));
        $to = self::valid($request->query('to'));
        if ($from || $to) {
            return self::custom($from ?? $to, $to ?? $from);
        }

        $preset = $presets[$default] ?? $presets['last_7'];

        return new self($default, $preset['from'], $preset['to']);
    }

    /** How the days can be shown: one by one, a week (Monday to Sunday) or a month at a time. */
    public const GROUPS = ['day', 'week', 'month'];

    /** The grouping that reads best for this many days, when none is asked for. */
    public function defaultGroup(): string
    {
        return $this->count() <= 31 ? 'day' : ($this->count() <= 120 ? 'week' : 'month');
    }

    /**
     * The days in groups: each with a key, a short label, and its days.
     *
     * @return list<array{key: string, label: string, days: list<string>}>
     */
    public function groups(string $by): array
    {
        $groups = [];
        foreach ($this->days() as $day) {
            $at = self::day($day);
            [$key, $label] = match ($by) {
                'week' => [$at->copy()->startOfWeek(Carbon::MONDAY)->format('Y-m-d'), __('Week of :day', ['day' => $at->copy()->startOfWeek(Carbon::MONDAY)->translatedFormat('j M')])],
                'month' => [$at->format('Y-m'), $at->translatedFormat('M Y')],
                default => [$day, self::short($day)],
            };
            $groups[$key] ??= ['key' => $key, 'label' => $label, 'days' => []];
            $groups[$key]['days'][] = $day;
        }

        return array_values($groups);
    }

    /** A ready range by its name, "last_7" say. */
    public static function preset(string $key): self
    {
        $preset = self::presets()[$key];

        return new self($key, $preset['from'], $preset['to']);
    }

    public static function custom(string $from, string $to): self
    {
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $to = min($to, local_today()->format('Y-m-d'));
        $from = min($from, $to);
        $earliest = self::day($to)->subDays(self::MAX_DAYS - 1)->format('Y-m-d');

        return new self('custom', max($from, $earliest), $to);
    }

    /**
     * The ready ranges, ending yesterday. "This week" and "This month" run to
     * yesterday too; on a Monday or the 1st they hold only that day, which
     * has not ended, and the page says so.
     *
     * @return array<string, array{label: string, from: string, to: string}>
     */
    public static function presets(?int $unused = null): array
    {
        $today = local_today();
        $yesterday = $today->copy()->subDay();
        $y = $yesterday->format('Y-m-d');
        $back = fn (int $n) => $yesterday->copy()->subDays($n - 1)->format('Y-m-d');
        $monday = $today->copy()->startOfWeek(Carbon::MONDAY);
        $first = $today->copy()->startOfMonth();
        $lastMonth = $today->copy()->startOfMonth()->subMonthNoOverflow();

        return [
            'yesterday' => ['label' => __('Yesterday'), 'from' => $y, 'to' => $y],
            'last_7' => ['label' => __('Last 7 days'), 'from' => $back(7), 'to' => $y],
            'this_week' => ['label' => __('This week so far'), 'from' => $monday->format('Y-m-d'), 'to' => max($monday->format('Y-m-d'), $y)],
            'last_week' => ['label' => __('Last week'), 'from' => $monday->copy()->subWeek()->format('Y-m-d'), 'to' => $monday->copy()->subDay()->format('Y-m-d')],
            'last_14' => ['label' => __('Last 14 days'), 'from' => $back(14), 'to' => $y],
            'this_month' => ['label' => __('This month so far'), 'from' => $first->format('Y-m-d'), 'to' => max($first->format('Y-m-d'), $y)],
            'last_30' => ['label' => __('Last 30 days'), 'from' => $back(30), 'to' => $y],
            'last_month' => ['label' => __('Last month'), 'from' => $lastMonth->format('Y-m-d'), 'to' => $lastMonth->copy()->endOfMonth()->format('Y-m-d')],
            'last_90' => ['label' => __('Last 3 months'), 'from' => $back(91), 'to' => $y],
            'this_year' => ['label' => __('This year so far'), 'from' => $today->format('Y').'-01-01', 'to' => max($today->format('Y').'-01-01', $y)],
            'last_365' => ['label' => __('Last 12 months'), 'from' => $back(365), 'to' => $y],
        ];
    }

    private static function valid(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1) {
            return null;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : null;
    }

    private static function day(string $day): Carbon
    {
        return Carbon::createFromFormat('!Y-m-d', $day);
    }
}
