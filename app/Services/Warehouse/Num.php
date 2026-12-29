<?php

namespace App\Services\Warehouse;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Quantities (three decimals) and amounts (two), exact: what a warehouse holds
 * and owes is never worked out in floating point.
 */
final class Num
{
    /** More than this is a typing mistake, and more than a column holds. */
    private const MAX = '999999999';

    public static function of($v): BigDecimal
    {
        return $v instanceof BigDecimal ? $v : BigDecimal::of(is_float($v) ? number_format($v, 3, '.', '') : ($v === null || $v === '' ? '0' : (string) $v));
    }

    /**
     * What a person typed: "2,5", "1 200", "12.000" is 12. Null when it is not
     * a number at or above zero, or has more decimals than allowed.
     */
    public static function typed($v, int $decimals): ?BigDecimal
    {
        if (! is_string($v) && ! is_int($v) && ! is_float($v)) {
            return null;
        }
        $s = str_replace([' ', "\u{00A0}", "\u{202F}", "'", ','], ['', '', '', '', '.'], trim((string) $v));
        if (preg_match('/^\d{1,12}(\.\d+)?$/', $s) !== 1) {
            return null;
        }
        $n = BigDecimal::of($s)->strippedOfTrailingZeros();

        return $n->getScale() > $decimals || $n->isGreaterThan(self::MAX) ? null : $n->toScale($decimals);
    }

    /** A quantity a person typed, above zero; null when it is not one. */
    public static function qty($v): ?BigDecimal
    {
        $n = self::typed($v, 3);

        return $n !== null && $n->isGreaterThan(0) ? $n : null;
    }

    /** An amount a person typed, zero or more; null when it is not one. */
    public static function money($v): ?BigDecimal
    {
        return self::typed($v, 2);
    }

    public static function cents(BigDecimal $v): BigDecimal
    {
        return $v->toScale(2, RoundingMode::HALF_UP);
    }

    /** A quantity as it is written: "4", "2.5". */
    public static function q($v): string
    {
        $s = (string) self::of($v)->toScale(3, RoundingMode::HALF_UP)->strippedOfTrailingZeros();

        return $s === '-0' ? '0' : $s;
    }

    /** An amount as the contract writes it: "210000.00". */
    public static function m($v): string
    {
        return (string) self::cents(self::of($v));
    }

    /** A cost somebody said, or null when it says nothing: absent, zero and below are not known. */
    public static function cost($v): ?BigDecimal
    {
        if (! $v instanceof BigDecimal && ! is_numeric($v)) {
            return null;
        }
        $n = self::cents(self::of($v));

        return $n->isGreaterThan(0) ? $n : null;
    }

    public static function min(BigDecimal $a, BigDecimal $b): BigDecimal
    {
        return $a->isLessThan($b) ? $a : $b;
    }

    public static function max(BigDecimal $a, BigDecimal $b): BigDecimal
    {
        return $a->isGreaterThan($b) ? $a : $b;
    }
}
