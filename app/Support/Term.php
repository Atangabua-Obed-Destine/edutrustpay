<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * The stretch of the year "this term" means on the Visits and calls page.
 *
 * The terms are whole months, the same ones the statistics forms go by: the
 * setting "school_terms" in config/platform.php, read by FormCalendar. The page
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
        $often = $schools ? FormCalendar::TERMLY : FormCalendar::QUARTERLY;
        $last = FormCalendar::periodOf($often, ($today ?? local_today())->format('Y-m'));

        return new self(
            $schools ? __('this term') : __('this quarter'),
            Carbon::createFromFormat('!Y-m', FormCalendar::start($often, $last)),
            Carbon::createFromFormat('!Y-m', $last)->endOfMonth()->startOfDay(),
        );
    }

    /** "1 September to 31 December 2026", with both years where a term runs over the new year. */
    public function dates(): string
    {
        return __(':from to :to', ['from' => $this->from->translatedFormat($this->from->year === $this->to->year ? 'j F' : 'j F Y'), 'to' => $this->to->translatedFormat('j F Y')]);
    }
}
