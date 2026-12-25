<?php

namespace App\Support;

use App\Models\IndicatorDataset;
use Illuminate\Http\Request;

/**
 * What a page about a statistics form covers: a run of months for a monthly
 * form, and for a form filled once a quarter, a term or a school year, one of
 * those or the last few of them.
 *
 * In the address a monthly form keeps ?range=, ?from= and ?to= (or an older
 * link's ?period=), read by MonthRange. The others use ?period= alone: a month
 * of the term wanted ("2026-11" opens September to December 2026), or "last3"
 * for the last three.
 *
 * months() gives the months the figures are kept under, which for a term is
 * its last month (see FormCalendar).
 */
final class FormPeriods
{
    /** @param  list<string>  $months */
    private function __construct(
        public readonly string $frequency,
        private readonly array $months,
        public readonly string $from,
        public readonly string $to,
        private readonly array $query,
        public readonly ?MonthRange $range = null,
        public readonly string $key = '',
    ) {}

    /** How many at once the list offers, by frequency. */
    private const SEVERAL = [
        FormCalendar::QUARTERLY => [4, 8],
        FormCalendar::TERMLY => [3, 6],
        FormCalendar::YEARLY => [2, 5],
    ];

    /**
     * @param  string  $default  the ready range a monthly form opens on; any
     *                           longer than one month opens the others on their last few
     */
    public static function fromRequest(Request $request, IndicatorDataset $dataset, string $default = 'last_month', ?int $yearStart = null): self
    {
        $frequency = $dataset->frequency();

        if ($frequency === FormCalendar::MONTHLY) {
            // One month, as the month button and older links name it, on a page
            // that opens on one month; elsewhere MonthRange reads it as before.
            $period = self::month($request->query('period'));
            $range = ! $request->hasAny(['range', 'from', 'to']) && $default === 'last_month'
                ? MonthRange::custom($period ?? self::lastMonth(), $period ?? self::lastMonth())
                : MonthRange::fromRequest($request, $default, $yearStart);

            return self::ofRange($range);
        }

        $asked = (string) $request->query('period', '');
        if (preg_match('/^last(\d)$/', $asked, $m) && in_array((int) $m[1], self::SEVERAL[$frequency], true)) {
            return self::last($frequency, (int) $m[1]);
        }
        if (($month = self::month($asked)) || $default === 'last_month') {
            return self::one($frequency, $month ?? self::lastMonth());
        }

        return self::last($frequency, max(self::SEVERAL[$frequency]));
    }

    public static function ofRange(MonthRange $range): self
    {
        return new self(FormCalendar::MONTHLY, $range->months(), $range->from, $range->to, $range->query(), $range, $range->key);
    }

    /** The quarter, term or year holding a month. */
    public static function one(string $frequency, string $month): self
    {
        $period = FormCalendar::periodOf($frequency, $month);

        return new self($frequency, [$period], FormCalendar::start($frequency, $period), $period, ['period' => $period], null, $period);
    }

    /** The last few, ending with the one under way. */
    public static function last(string $frequency, int $n): self
    {
        $months = [FormCalendar::periodOf($frequency, self::lastMonth())];
        while (count($months) < $n) {
            array_unshift($months, FormCalendar::before($frequency, $months[0]));
        }

        return new self($frequency, $months, FormCalendar::start($frequency, $months[0]), end($months), ['period' => 'last'.$n], null, 'last'.$n);
    }

    /** @return list<string> */
    public function months(): array
    {
        return $this->months;
    }

    public function count(): int
    {
        return count($this->months);
    }

    public function several(): bool
    {
        return count($this->months) > 1;
    }

    /** "November 2026", "June 2026 – November 2026", "September to December 2026". */
    public function span(): string
    {
        return $this->several()
            ? MonthRange::spanOf($this->from, $this->to)
            : FormCalendar::name($this->frequency, $this->months[0]);
    }

    /** "3 months", "1 term": for a column or a total covering all of it. */
    public function length(): string
    {
        return FormCalendar::count($this->frequency, $this->count());
    }

    /** To carry it to another page about the same form. */
    public function query(): array
    {
        return $this->query;
    }


    /**
     * What the list of terms or years offers: the one under way, those before
     * it, and several at once.
     *
     * @return array{one: array<string, string>, several: array<string, string>}
     */
    public static function choices(string $frequency, ?string $chosen = null, bool $several = false): array
    {
        $one = [];
        $at = FormCalendar::periodOf($frequency, now()->format('Y-m'));
        $keep = [FormCalendar::QUARTERLY => 9, FormCalendar::TERMLY => 9, FormCalendar::YEARLY => 6][$frequency] ?? 12;
        for ($i = 0; $i < $keep; $i++) {
            $one[$at] = FormCalendar::name($frequency, $at).($at > now()->format('Y-m') ? ' · '.__('still open') : '');
            $at = FormCalendar::before($frequency, $at);
        }
        if ($chosen !== null && self::month($chosen) && ! isset($one[$chosen])) {
            $one[$chosen] = FormCalendar::name($frequency, $chosen);
            krsort($one);
        }

        return ['one' => $one, 'several' => $several
            ? collect(self::SEVERAL[$frequency] ?? [])->mapWithKeys(fn ($n) => ['last'.$n => __('The last :count', ['count' => FormCalendar::count($frequency, $n)])])->all()
            : []];
    }

    private static function month(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) ? $value : null;
    }

    private static function lastMonth(): string
    {
        return now()->startOfMonth()->subMonthNoOverflow()->format('Y-m');
    }
}
