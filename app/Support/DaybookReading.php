<?php

namespace App\Support;

/**
 * What a daybook line does to a school's money in and money out, said once for
 * every page that adds lines up.
 *
 * Two things a plain sum by direction gets wrong for a school:
 *
 * - A correction is a line the other way. A salary payment that was reversed
 *   comes as money in, and a cancelled receipt as a fee going out (or as a
 *   negative one). Added up as they stand they swell both sides: here they are
 *   taken off what they correct.
 * - Money that is neither earned nor spent. A loan received, a transfer
 *   between the school's own accounts, an opening balance: the school files
 *   them as "other", and counting them made a loan look like income. They are
 *   kept apart. Two kinds of "other" are not that: a supplier's bill, which is
 *   spending, and what the bank charged or paid, which is spending or income.
 *
 * The line itself is never changed: the daybook page shows it as it was sent.
 * A health facility's daybook uses "other" for salaries as well, so it is read
 * as it stands.
 */
final class DaybookReading
{
    public const IN = 'in';

    public const OUT = 'out';

    /** Neither income nor spending. */
    public const APART = 'apart';

    /** Which part of a school's system an "other" line came from, for grouping in SQL. */
    public const SOURCE = "CASE WHEN kind = 'other' AND source_id LIKE 'supplier%' THEN 'supplier' WHEN kind = 'other' AND source_id LIKE 'bank_reconciliation%' THEN 'bank' ELSE '' END";

    private const GOES_OUT = ['expense', 'payroll', 'refund', 'remittance'];

    /**
     * @param  string|null  $source  what SOURCE gives for the line
     * @return array{side: string, kind: string, sign: int} which side it belongs to, what it is there, and whether it adds or takes off
     */
    public static function of(string $kind, string $direction, ?string $source, bool $school = true): array
    {
        if (! $school) {
            return ['side' => $direction === self::IN ? self::IN : self::OUT, 'kind' => $kind, 'sign' => 1];
        }

        if ($kind === 'other') {
            $kind = match ($source) {
                'supplier' => 'expense',
                'bank' => $direction === self::IN ? 'income' : 'expense',
                default => 'other',
            };
        }

        if ($kind === 'other') {
            return ['side' => self::APART, 'kind' => 'other', 'sign' => 1];
        }

        $side = in_array($kind, self::GOES_OUT, true) ? self::OUT : self::IN;

        return ['side' => $side, 'kind' => $kind, 'sign' => $direction === $side ? 1 : -1];
    }

    /**
     * Is this heading for salaries? Some schools pay part of their staff as an
     * ordinary expense, and the only sign of it is what they called the line.
     * Social insurance and tax headings are left out: they are not pay.
     */
    public static function namesSalaries(string $heading): bool
    {
        return preg_match('/\b(salar(y|ies)|salaires?|wages?|staff pay|charges de personnel)\b/iu', $heading) === 1;
    }
}
