<?php

namespace App\Support\Licence;

/**
 * The codes that open a school year in EduTrust.
 *
 * A code is worked out from the school's own secret and what it opens, so a
 * hundred years of them exist from the first day without being kept anywhere:
 *
 *   Y|2026|3|350     the year 2026/2027, whole, up to 350 pupils
 *   I|2026|whatsapp  one part sold apart, for that year
 *   C|0              accepts the date of the school's computer again
 *
 * The school's computer reads them with App\Support\Licence\Code and Book in
 * edutrustshsm. The two sides must stay alike: LicenceCodesTest here and
 * LicenceTest there hold them to the same example.
 */
final class LicenceCode
{
    /** No I, L, O or U: a code is read out over the telephone. */
    public const LETTERS = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public const FIRST_LINE = 'EDUTRUST-LICENCE-1';

    /** How long the list of a school is. */
    public const YEARS = 101;

    /** How far a code goes into its year: to 31 December, to 31 March, to 31 August. */
    public const PARTS = [1, 2, 3];

    public const CLOCKS = 20;

    /** The parts of EduTrust that can be sold apart (config/licence.php there). */
    public const ITEMS = ['whatsapp', 'boarding', 'payroll', 'parents', 'admissions'];

    /** Up to how many pupils; 0 is any number. By fifty to a thousand, by a hundred to three thousand. */
    public static function sizes(): array
    {
        return [...range(50, 1000, 50), ...range(1100, 3000, 100), 0];
    }

    /** The smallest size that holds this many. */
    public static function sizeFor(int $pupils): int
    {
        foreach (self::sizes() as $size) {
            if ($size >= $pupils) {
                return $size;
            }
        }

        return 0;
    }

    public static function year(int $year, int $part, int $size): string
    {
        return "Y|{$year}|{$part}|{$size}";
    }

    public static function item(int $year, string $item): string
    {
        return "I|{$year}|{$item}";
    }

    public static function clock(int $n): string
    {
        return "C|{$n}";
    }

    /** Eighty bits, as sixteen characters. */
    public static function make(string $secret, string $opens): string
    {
        $bits = '';
        foreach (str_split(substr(hash_hmac('sha256', $opens, $secret, true), 0, 10)) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        return implode('', array_map(fn (string $five) => self::LETTERS[bindec($five)], str_split($bits, 5)));
    }

    public static function show(string $code): string
    {
        return implode('-', str_split($code, 4));
    }

    /**
     * The file a school loads once: which school, how the list is laid out,
     * and the print of every code, signed.
     *
     * @param  array{school: string, name: string, first: int, rates: array<string, int>, apart: list<string>}  $about
     */
    public static function list(string $secret, array $about, \OpenSSLAsymmetricKey $key): string
    {
        $head = $about + ['years' => self::YEARS, 'parts' => self::PARTS, 'sizes' => self::sizes(), 'items' => self::ITEMS, 'clocks' => self::CLOCKS,
            'word' => self::word($secret), 'made' => local_today()->toDateString()];

        $prints = '';
        $add = function (string $opens) use (&$prints, $secret, $about) {
            $prints .= substr(hash('sha256', $about['school'].'|'.self::make($secret, $opens), true), 0, 10);
        };
        $years = range($head['first'], $head['first'] + self::YEARS - 1);
        foreach ($years as $year) {
            foreach (self::PARTS as $part) {
                foreach (self::sizes() as $size) {
                    $add(self::year($year, $part, $size));
                }
            }
        }
        foreach ($years as $year) {
            foreach (self::ITEMS as $item) {
                $add(self::item($year, $item));
            }
        }
        foreach (range(0, self::CLOCKS - 1) as $n) {
            $add(self::clock($n));
        }

        $signed = base64_encode((string) json_encode($head, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))."\n".base64_encode($prints);
        if (! openssl_sign($signed, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('The list could not be signed.');
        }

        return self::FIRST_LINE."\n".$signed."\n".base64_encode($signature)."\n";
    }

    /** What the check letters of a school's licence page are made with. */
    public static function word(string $secret): string
    {
        return substr(hash_hmac('sha256', 'photo', $secret), 0, 32);
    }

    /** The check letters under the figures of the school's licence page, from the same figures. */
    public static function seal(string $word, string $day, int $primary, int $secondary, int $unplaced): string
    {
        $raw = hash_hmac('sha256', implode('|', [$day, $primary, $secondary, $unplaced]), $word, true);

        return implode('', array_map(fn (string $byte) => self::LETTERS[ord($byte) % 32], str_split(substr($raw, 0, 6))));
    }
}
