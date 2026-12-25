<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * How often a statistics form, or one line of it, is filled, and which months
 * that means.
 *
 * Figures are always kept under a month. For a quarter, a term or a school
 * year that month is the LAST month of it, and it stands for the whole of it:
 * "2026-12" on a termly form is September to December 2026.
 *
 * The calendar is one everybody can state: quarters end in March, June,
 * September and December; the three terms and the school year are in
 * config/platform.php (September to December, January to March, April to
 * August; the school year from September to August).
 *
 * A quarter is also known to the reporting contract, so an institution's own
 * system can send it. A term and a year are not: those figures are typed in on
 * this console (see IndicatorService::catalogueFor).
 */
final class FormCalendar
{
    public const MONTHLY = 'monthly';

    public const QUARTERLY = 'quarterly';

    public const TERMLY = 'termly';

    public const YEARLY = 'yearly';

    /** From the most often to the least often. */
    public const ALL = [self::MONTHLY, self::QUARTERLY, self::TERMLY, self::YEARLY];

    /** Known to this console only: no system can be asked for them. */
    public const CONSOLE_ONLY = [self::TERMLY, self::YEARLY];

    /** @return array<string, string> */
    public static function options(): array
    {
        return [
            self::MONTHLY => __('Every month'),
            self::QUARTERLY => __('Every quarter'),
            self::TERMLY => __('Every term'),
            self::YEARLY => __('Every school year'),
        ];
    }

    /**
     * What one line of a form may say for itself: nothing (it is filled each
     * time the form is), or something less often that ends on one of the
     * form's own months.
     *
     * @return array<string, string>
     */
    public static function lineOptions(string $form): array
    {
        $options = self::options();
        $rarer = match ($form) {
            self::MONTHLY => [self::QUARTERLY, self::TERMLY, self::YEARLY],
            self::TERMLY => [self::YEARLY],
            default => [],
        };

        return [self::MONTHLY => $form === self::MONTHLY ? $options[self::MONTHLY] : __('Each time the form is filled')]
            + array_intersect_key($options, array_flip($rarer));
    }

    /** @return list<array{0: int, 1: int}> first and last month of each term, in the order of the school year */
    public static function terms(): array
    {
        return config('platform.school_terms');
    }

    /** The months figures are given for: the last month of each quarter, term or year. */
    private static function lastMonths(string $frequency): array
    {
        return match ($frequency) {
            self::QUARTERLY => [3, 6, 9, 12],
            self::TERMLY => array_column(self::terms(), 1),
            self::YEARLY => [self::terms()[count(self::terms()) - 1][1]],
            default => range(1, 12),
        };
    }

    public static function isDue(string $frequency, string $period): bool
    {
        return in_array((int) substr($period, 5, 2), self::lastMonths($frequency), true);
    }

    /** The month that stands for the quarter, term or year holding a month. */
    public static function periodOf(string $frequency, string $month): string
    {
        $at = Carbon::createFromFormat('!Y-m', $month);
        while (! self::isDue($frequency, $at->format('Y-m'))) {
            $at->addMonthNoOverflow();
        }

        return $at->format('Y-m');
    }

    /** The one before: the last month of the quarter, term or year before this one. */
    public static function before(string $frequency, string $period): string
    {
        $at = Carbon::createFromFormat('!Y-m', $period)->subMonthNoOverflow();
        while (! self::isDue($frequency, $at->format('Y-m'))) {
            $at->subMonthNoOverflow();
        }

        return $at->format('Y-m');
    }

    /** Its first month: a term given under "2026-12" starts in "2026-09". */
    public static function start(string $frequency, string $period): string
    {
        return $frequency === self::MONTHLY
            ? $period
            : Carbon::createFromFormat('!Y-m', self::before($frequency, $period))->addMonthNoOverflow()->format('Y-m');
    }

    /** "November 2026", "October to December 2026", "September 2026 to August 2027". */
    public static function name(string $frequency, string $period): string
    {
        $start = self::start($frequency, $period);
        if ($start === $period || ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            return period_text($period);
        }
        $from = Carbon::createFromFormat('!Y-m', $start);

        return __(':from to :to', [
            'from' => $from->translatedFormat(substr($start, 0, 4) === substr($period, 0, 4) ? 'F' : 'F Y'),
            'to' => period_text($period),
        ]);
    }

    /** Short enough for a column: "Nov 26", "Sep–Dec 26", "2026/27". */
    public static function shortName(string $frequency, string $period): string
    {
        $to = Carbon::createFromFormat('!Y-m', $period);
        $from = Carbon::createFromFormat('!Y-m', self::start($frequency, $period));

        return match ($frequency) {
            self::MONTHLY => $to->translatedFormat('M y'),
            self::YEARLY => $from->format('Y').'/'.$to->format('y'),
            default => $from->translatedFormat('M').'–'.$to->translatedFormat('M y'),
        };
    }

    /** "3 months", "1 term", "2 school years". */
    public static function count(string $frequency, int $n): string
    {
        return trans_choice([
            self::MONTHLY => '{1}1 month|[0,*]:count months',
            self::QUARTERLY => '{1}1 quarter|[0,*]:count quarters',
            self::TERMLY => '{1}1 term|[0,*]:count terms',
            self::YEARLY => '{1}1 school year|[0,*]:count school years',
        ][$frequency] ?? '{1}1 month|[0,*]:count months', $n, ['count' => $n]);
    }

    /** One of them, in a sentence: "for this term". */
    public static function one(string $frequency): string
    {
        return [self::QUARTERLY => __('quarter'), self::TERMLY => __('term'), self::YEARLY => __('school year')][$frequency] ?? __('month');
    }

    /** The calendar, stated for a reader: which months make a term or a year here. */
    public static function rule(string $frequency): string
    {
        $month = fn (int $m) => Carbon::create(2000, $m, 1)->translatedFormat('F');
        $terms = array_map(fn ($t) => __(':from to :to', ['from' => $month($t[0]), 'to' => $month($t[1])]), self::terms());

        return match ($frequency) {
            self::QUARTERLY => __('The quarters are January to March, April to June, July to September, and October to December.'),
            self::TERMLY => __('The terms are :list.', ['list' => self::listed($terms)]),
            self::YEARLY => __('The school year runs from :from to :to.', ['from' => $month(self::terms()[0][0]), 'to' => $month(self::lastMonths(self::YEARLY)[0])]),
            default => '',
        };
    }

    /** For a line filled less often than its form: "every term: filled in December, March and August". */
    public static function lineNote(string $frequency): string
    {
        $months = array_map(fn ($m) => Carbon::create(2000, $m, 1)->translatedFormat('F'), self::lastMonths($frequency));

        return match ($frequency) {
            self::QUARTERLY => __('quarterly: filled in :months', ['months' => self::listed($months)]),
            self::TERMLY => __('every term: filled in :months', ['months' => self::listed($months)]),
            self::YEARLY => __('every school year: filled in :months', ['months' => self::listed($months)]),
            default => '',
        };
    }

    /** One word for a list: "quarterly", "every term". Nothing for a monthly line. */
    public static function word(string $frequency): ?string
    {
        return [self::QUARTERLY => __('quarterly'), self::TERMLY => __('every term'), self::YEARLY => __('every school year')][$frequency] ?? null;
    }

    /** @param  list<string>  $items */
    private static function listed(array $items): string
    {
        $last = array_pop($items);

        return $items === [] ? (string) $last : implode(', ', $items).' '.__('and').' '.$last;
    }
}
