<?php

declare(strict_types=1);

namespace EdutrustPay\Contract;

/**
 * The short number on a delivery note, "MAC-Q65" (contract 1.12). It is worked
 * out from the move and its two ends, the same on both sides, so that a shop
 * without Internet can type it from the paper and later know the move by it.
 *
 * Five characters come from the id of the move; the sixth is a check over them
 * and over who sends to whom: one wrong character is always seen, two changed
 * places or the paper of another shop nearly always.
 */
final class MoveCode
{
    /** No 0 O 1 I L U: they are misread on paper. */
    public const ALPHABET = '23456789ABCDEFGHJKMNPQRSTVWXYZ';

    private const WEIGHTS = [1, 7, 11, 13, 17];

    public static function of(string $id, string $fromRef, string $toRef): string
    {
        $n = (int) hexdec(substr(sha1(strtolower($id)), 0, 12));
        $digits = [];
        foreach (self::WEIGHTS as $_) {
            $digits[] = $n % 30;
            $n = intdiv($n, 30);
        }
        $digits[] = self::check($digits, $fromRef, $toRef);
        $text = implode('', array_map(fn (int $d) => self::ALPHABET[$d], $digits));

        return substr($text, 0, 3).'-'.substr($text, 3);
    }

    /** Could this number, typed from a paper, be of a move between these two? */
    public static function fits(string $code, string $fromRef, string $toRef): bool
    {
        $text = str_replace(['-', ' '], '', strtoupper(trim($code)));
        if (strlen($text) !== 6 || strspn($text, self::ALPHABET) !== 6) {
            return false;
        }
        $digits = array_map(fn (string $c) => (int) strpos(self::ALPHABET, $c), str_split($text));
        $check = array_pop($digits);

        return $check === self::check($digits, $fromRef, $toRef);
    }

    /**
     * @param  array<int, int>  $digits
     */
    private static function check(array $digits, string $fromRef, string $toRef): int
    {
        $sum = (int) hexdec(substr(sha1(strtolower($fromRef.'>'.$toRef)), 0, 8)) % 30;
        foreach ($digits as $i => $d) {
            $sum += $d * self::WEIGHTS[$i];
        }

        return $sum % 30;
    }
}
