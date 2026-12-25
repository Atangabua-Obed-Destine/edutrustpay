<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBody;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * One person on one school's staff list for one month, copied out of its
 * current report by HeadcountService: number, name, department and post, never
 * pay. Names people, so every page that reads this sits behind staff.view.
 */
class StaffMember extends Model
{
    use BelongsToBody;

    protected $fillable = [
        'body_id', 'institution_id', 'period_report_id', 'period',
        'number', 'name', 'department', 'designation', 'name_key', 'number_key',
    ];

    /** Written before a name and never part of it when two are compared. */
    private const TITLES = ['mr', 'mrs', 'ms', 'miss', 'mme', 'mlle', 'dr', 'prof', 'rev', 'fr', 'sr', 'bro', 'sir', 'madam'];

    public function institution()
    {
        return $this->belongsTo(Institution::class);
    }

    /**
     * A name as it is compared: "Rev. TCHANA Élise" and "Elise Tchana" are one.
     * Capitals, accents, titles and the order of the words are left aside,
     * because two systems rarely write a person the same way.
     */
    public static function nameKey(string $name): string
    {
        $words = self::words($name);
        $kept = array_values(array_diff($words, self::TITLES)) ?: $words;
        sort($kept, SORT_STRING);

        // A name in another alphabet leaves nothing in plain letters: keep it as written.
        return mb_substr($kept ? implode(' ', $kept) : Str::lower(trim($name)), 0, 160);
    }

    /** A staff number as it is compared: letters and digits only. Too short to mean anything gives null. */
    public static function numberKey(?string $number): ?string
    {
        $key = Str::upper((string) preg_replace('/[^A-Za-z0-9]+/', '', Str::ascii((string) $number)));

        return strlen($key) >= 4 ? substr($key, 0, 120) : null;
    }

    /** @return list<string> the words of a text in plain small letters */
    public static function words(string $text): array
    {
        return array_values(array_filter(preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii($text))) ?: [], fn ($w) => $w !== ''));
    }

    /** One word alone ("Paul") is too little to compare two people by. */
    public static function comparable(string $nameKey): bool
    {
        return str_contains($nameKey, ' ');
    }
}
