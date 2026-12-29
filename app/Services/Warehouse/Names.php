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
     */
    public static function alike(?string $a, ?string $b): bool
    {
        $a = self::plain($a);
        $b = self::plain($b);
        if ($a === $b || $a === '' || $b === '') {
            return true;
        }
        similar_text($a, $b, $percent);

        return $percent >= 70;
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
