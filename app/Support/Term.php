<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * The stretch of the year "this term" means on the Visits and calls page.
 *
 * The console holds no school calendar, so the terms are taken by whole
 * months: September to December, January to March, April to August. The page
 * always prints the dates, so nobody has to know the rule. Health facilities
 * have no terms: for them it is the quarter.
 */
final class Term
{
    private function __construct(
        public readonly string $name,
        public readonly Carbon $from,
        public readonly Carbon $to,
    ) {}

    public static function current(bool $schools = true, ?Carbon $today = null): self
    {
        $today = ($today ?? now())->copy();
        $month = $today->month;

        [$name, $first, $last] = match (true) {
            ! $schools => [__('this quarter'), intdiv($month - 1, 3) * 3 + 1, intdiv($month - 1, 3) * 3 + 3],
            $month >= 9 => [__('this term'), 9, 12],
            $month <= 3 => [__('this term'), 1, 3],
            default => [__('this term'), 4, 8],
        };

        return new self(
            $name,
            Carbon::create($today->year, $first, 1)->startOfDay(),
            Carbon::create($today->year, $last, 1)->endOfMonth()->startOfDay(),
        );
    }

    /** "1 September to 31 December 2026" */
    public function dates(): string
    {
        return __(':from to :to', ['from' => $this->from->translatedFormat('j F'), 'to' => $this->to->translatedFormat('j F Y')]);
    }
}
