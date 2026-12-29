<?php

namespace App\Services\Warehouse;

use Illuminate\Support\Str;

/** When two product names are the same name, as the shops' own system reads them. */
final class Names
{
    /** Capitals, accents and signs make no other name. */
    public static function plain(?string $name): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii((string) $name))));
    }

    /** Nothing but its capitals, accents or signs changed. */
    public static function equal(?string $a, ?string $b): bool
    {
        return self::plain($a) === self::plain($b);
    }

    /**
     * Two shops write a name a little differently. The same rule as the shops'
     * system (Trade\Moves::sameName), so that what this console calls one
     * product is not asked about there, and the other way round.
     *
     * Nearly the same letters is not enough: "6 places" and "8 places", "grey"
     * and "beige" are two products. When each name has a word the other has
     * nothing like, a person is asked; a word more on one side only is no
     * difference. Numbers must be equal, and "500mg" is two words.
     */
    public static function alike(?string $a, ?string $b): bool
    {
        $words = fn (?string $s) => trim((string) preg_replace('/(?<=\d)(?=[a-z])|(?<=[a-z])(?=\d)/', ' ', self::plain($s)));
        $a = $words($a);
        $b = $words($b);
        if ($a === $b || $a === '' || $b === '') {
            return true;
        }
        similar_text($a, $b, $percent);

        return $percent >= 70 && (! self::left(explode(' ', $a), explode(' ', $b)) || ! self::left(explode(' ', $b), explode(' ', $a)));
    }

    /**
     * Has the first name a word that the second has nothing like?
     *
     * @param  list<string>  $from
     * @param  list<string>  $in
     */
    private static function left(array $from, array $in): bool
    {
        foreach ($from as $word) {
            foreach ($in as $k => $other) {
                similar_text($word, $other, $percent);
                if ($word === $other || (! is_numeric($word) && ! is_numeric($other) && $word[0] === $other[0] && $percent >= 70)) {
                    unset($in[$k]);

                    continue 2;
                }
            }

            return true;
        }

        return false;
    }

    /** How much two names say the same, in any order of their words: 0 to 100. */
    public static function likeness(?string $a, ?string $b): int
    {
        $a = self::plain($a);
        $b = self::plain($b);
        if ($a === '' || $b === '') {
            return 0;
        }
        if ($a === $b) {
            return 100;
        }
        $sorted = function (string $s): string {
            $w = explode(' ', $s);
            sort($w);

            return implode(' ', $w);
        };
        similar_text($a, $b, $asWritten);
        similar_text($sorted($a), $sorted($b), $inAnyOrder);

        return (int) min(99, round(max($asWritten, $inAnyOrder)));
    }
}
