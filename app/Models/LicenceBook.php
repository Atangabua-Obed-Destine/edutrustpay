<?php

namespace App\Models;

use App\Support\Licence\LicenceCode;
use App\Support\Licence\LicenceKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/** One school's list of licence codes: its secret, its prices, the parts it buys apart. */
class LicenceBook extends Model
{
    protected $fillable = ['institution_id', 'secret_ciphertext', 'first_year', 'rate_primary', 'rate_secondary', 'apart', 'made_by'];

    protected $hidden = ['secret_ciphertext'];

    protected function casts(): array
    {
        return ['first_year' => 'integer', 'rate_primary' => 'integer', 'rate_secondary' => 'integer', 'apart' => 'array'];
    }

    public function institution()
    {
        return $this->belongsTo(Institution::class);
    }

    public static function start(Institution $institution, ?int $by): self
    {
        return self::create(['institution_id' => $institution->id, 'secret_ciphertext' => Crypt::encryptString(bin2hex(random_bytes(32))),
            'first_year' => LicenceSale::yearNow() - 1, 'apart' => [], 'made_by' => $by]);
    }

    public function secret(): string
    {
        return Crypt::decryptString($this->secret_ciphertext);
    }

    /** FCFA for one pupil and one year. @return array{nursery_primary: int, secondary: int} */
    public function rates(): array
    {
        $all = LicenceItem::rates();

        return ['nursery_primary' => $this->rate_primary ?? $all['nursery_primary'], 'secondary' => $this->rate_secondary ?? $all['secondary']];
    }

    public function lastYear(): int
    {
        return $this->first_year + LicenceCode::YEARS - 1;
    }

    /** The file the school loads. The same school always gets the same codes. */
    public function file(): string
    {
        return LicenceCode::list($this->secret(), ['school' => $this->institution->uuid, 'name' => $this->institution->name, 'first' => $this->first_year,
            'rates' => $this->rates(), 'apart' => array_values($this->apart ?? [])], LicenceKey::private());
    }
}
