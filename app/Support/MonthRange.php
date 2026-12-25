<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The months a report covers, picked the way PosInnova picks dates: a list of
 * ready ranges ("Last 3 months", "This year", "Last financial year") and a
 * range of one's own. Months, not days: the console holds what each
 * institution reports for a month, so a day or a week has nothing behind it.
 *
 * The month still open is never the end of a ready range: nothing is reported
 * for it until it closes, and a chart ending on an empty month reads as a fall.
 *
 * In the address: ?range=last_6, or ?range=custom&from=2026-01&to=2026-06.
 * An older link's ?period=2026-11 still means "twelve months to November".
 */
final class MonthRange
{
    public const MAX_MONTHS = 36;

    /** What the picker's own-range fields are. */
    public const INPUT = 'month';

    private function __construct(
        public readonly string $key,
        public readonly string $from,
        public readonly string $to,
    ) {}

    /** @return list<string> every month from $from to $to, oldest first */
    public function months(): array
    {
        $months = [];
        for ($at = self::month($this->from); $at->format('Y-m') <= $this->to; $at->addMonthNoOverflow()) {
            $months[] = $at->format('Y-m');
        }

        return $months;
    }

    public function count(): int
    {
        return count($this->months());
    }

    /** The range in an address, to carry it to another page. */
    public function query(): array
    {
        return $this->key === 'custom' ? ['range' => 'custom', 'from' => $this->from, 'to' => $this->to] : ['range' => $this->key];
    }

    /** What the button says: the ready range's name, or the months themselves. */
    public function label(?int $yearStart = null): string
    {
        $preset = self::presets($yearStart)[$this->key] ?? null;

        return $preset ? $preset['label'] : $this->span();
    }

    /** "June 2026 – November 2026", or one month alone. */
    public function span(): string
    {
        return self::spanOf($this->from, $this->to);
    }

    public static function spanOf(string $from, string $to): string
    {
        return $from === $to ? period_text($from) : period_text($from).' – '.period_text($to);
    }

    /** For the picker's list: the same, months being short enough. */
    public static function shortSpanOf(string $from, string $to): string
    {
        return self::spanOf($from, $to);
    }

    public static function limitText(): string
    {
        return __('Up to :n months at a time.', ['n' => self::MAX_MONTHS]);
    }

    /** "12 months", "1 month": for a column or a total covering the range. */
    public function length(): string
    {
        return trans_choice('{1}1 month|[2,*]:count months', $this->count(), ['count' => $this->count()]);
    }

    /**
     * @param  string  $default  the ready range shown when the address names none
     */
    public static function fromRequest(Request $request, string $default = 'last_12', ?int $yearStart = null): self
    {
        $presets = self::presets($yearStart);
        $key = (string) $request->query('range', '');

        if (isset($presets[$key])) {
            return new self($key, $presets[$key]['from'], $presets[$key]['to']);
        }

        $from = self::valid($request->query('from'));
        $to = self::valid($request->query('to'));
        if ($from || $to) {
            return self::custom($from ?? $to, $to ?? $from);
        }

        // An older link: twelve months to the month it names.
        if ($period = self::valid($request->query('period'))) {
            return self::custom(self::month($period)->subMonthsNoOverflow(11)->format('Y-m'), $period);
        }

        $preset = $presets[$default] ?? $presets['last_12'];

        return new self($default, $preset['from'], $preset['to']);
    }

    /** A range of one's own, put the right way round and kept to three years. */
    public static function custom(string $from, string $to): self
    {
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $now = local_today()->format('Y-m');
        $to = min($to, $now);
        $from = min($from, $to);
        $earliest = self::month($to)->subMonthsNoOverflow(self::MAX_MONTHS - 1)->format('Y-m');

        return new self('custom', max($from, $earliest), $to);
    }

    /**
     * The ready ranges, in the order the list shows them. The financial year
     * appears only where it is not the calendar year, or it would say the same
     * thing twice.
     *
     * @return array<string, array{label: string, from: string, to: string}>
     */
    public static function presets(?int $yearStart = null): array
    {
        $today = local_today();
        $last = $today->copy()->startOfMonth()->subMonthNoOverflow();
        $back = fn (int $n) => $last->copy()->subMonthsNoOverflow($n - 1)->format('Y-m');
        $lastMonth = $last->format('Y-m');
        $quarter = $today->copy()->startOfMonth()->firstOfQuarter();

        $presets = [
            'last_month' => ['label' => __('Last month'), 'from' => $lastMonth, 'to' => $lastMonth],
            'last_3' => ['label' => __('Last 3 months'), 'from' => $back(3), 'to' => $lastMonth],
            'last_6' => ['label' => __('Last 6 months'), 'from' => $back(6), 'to' => $lastMonth],
            'this_quarter' => ['label' => __('This quarter so far'), 'from' => $quarter->format('Y-m'), 'to' => max($quarter->format('Y-m'), $lastMonth)],
            'last_quarter' => ['label' => __('Last quarter'), 'from' => $quarter->copy()->subMonthsNoOverflow(3)->format('Y-m'), 'to' => $quarter->copy()->subMonthNoOverflow()->format('Y-m')],
            'last_12' => ['label' => __('Last 12 months'), 'from' => $back(12), 'to' => $lastMonth],
            'this_year' => ['label' => __('This year so far'), 'from' => $today->format('Y').'-01', 'to' => max($today->format('Y').'-01', $lastMonth)],
            'last_year' => ['label' => __('Last year'), 'from' => ($today->year - 1).'-01', 'to' => ($today->year - 1).'-12'],
            'same_last_year' => ['label' => __('Same month last year'), 'from' => $last->copy()->subYear()->format('Y-m'), 'to' => $last->copy()->subYear()->format('Y-m')],
        ];

        if ($yearStart && $yearStart !== 1) {
            $start = $today->copy()->startOfMonth()->month($yearStart);
            if ($start->greaterThan($today)) {
                $start->subYear();
            }
            $presets['this_financial'] = ['label' => __('This financial year so far'), 'from' => $start->format('Y-m'), 'to' => max($start->format('Y-m'), $lastMonth)];
            $presets['last_financial'] = ['label' => __('Last financial year'), 'from' => $start->copy()->subYear()->format('Y-m'), 'to' => $start->copy()->subMonthNoOverflow()->format('Y-m')];
        }

        return $presets;
    }

    private static function valid(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) ? $value : null;
    }

    private static function month(string $period): Carbon
    {
        return Carbon::createFromFormat('!Y-m', $period);
    }
}
