<?php

namespace App\Models;

use App\Support\Licence\LicenceCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** What a school was given and what it paid. The codes themselves are worked out again when they are shown. */
class LicenceSale extends Model
{
    protected $fillable = ['licence_school_id', 'opens', 'year', 'part', 'size', 'pupils_primary', 'pupils_secondary', 'lines', 'amount', 'paid', 'paid_on', 'note', 'made_by'];

    protected function casts(): array
    {
        return ['opens' => 'array', 'lines' => 'array', 'year' => 'integer', 'part' => 'integer', 'size' => 'integer', 'amount' => 'integer', 'paid' => 'integer', 'paid_on' => 'date'];
    }

    public function maker()
    {
        return $this->belongsTo(User::class, 'made_by');
    }

    /** The school year today belongs to: June is already the next one, as in EduTrust. */
    public static function yearNow(): int
    {
        return local_today()->month >= 6 ? local_today()->year : local_today()->year - 1;
    }

    public static function yearName(int $year): string
    {
        return $year.'/'.($year + 1);
    }

    public static function ends(int $year, int $part): Carbon
    {
        return match ($part) {
            1 => Carbon::create($year, 12, 31), 2 => Carbon::create($year + 1, 3, 31), default => Carbon::create($year + 1, 8, 31)
        };
    }

    /** @return list<array{code: string, says: string}> */
    public function codes(LicenceBook $book): array
    {
        $secret = $book->secret();

        return array_map(fn (string $opens) => ['code' => LicenceCode::show(LicenceCode::make($secret, $opens)), 'says' => self::says($opens)], $this->opens);
    }

    public static function says(string $opens): string
    {
        $o = explode('|', $opens);

        return match ($o[0]) {
            'Y' => __(':year until :date, for :pupils', ['year' => self::yearName((int) $o[1]), 'date' => self::ends((int) $o[1], (int) $o[2])->translatedFormat('j F Y'),
                'pupils' => $o[3] === '0' ? __('any number of pupils') : __('up to :count pupils', ['count' => $o[3]])]),
            'I' => __(':item for :year', ['item' => LicenceItem::partNames()[$o[2]] ?? $o[2], 'year' => self::yearName((int) $o[1])]),
            default => __('Accepts the date of the computer again'),
        };
    }
}
