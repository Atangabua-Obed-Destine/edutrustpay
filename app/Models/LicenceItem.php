<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Something sold beside the pupils: a part of EduTrust, a training, a visit. */
class LicenceItem extends Model
{
    protected $fillable = ['name', 'part', 'price', 'per_pupil', 'is_active'];

    protected function casts(): array
    {
        return ['price' => 'integer', 'per_pupil' => 'boolean', 'is_active' => 'boolean'];
    }

    /** What every school pays for one pupil and one year, unless its own page says otherwise. */
    public static function rates(): array
    {
        $kept = DB::table('platform_settings')->whereIn('key', ['licence_rate_primary', 'licence_rate_secondary'])->pluck('value', 'key');

        return ['nursery_primary' => (int) ($kept['licence_rate_primary'] ?? 500), 'secondary' => (int) ($kept['licence_rate_secondary'] ?? 1000)];
    }

    public static function setRates(int $primary, int $secondary): void
    {
        foreach (['licence_rate_primary' => $primary, 'licence_rate_secondary' => $secondary] as $key => $value) {
            DB::table('platform_settings')->updateOrInsert(['key' => $key], ['value' => (string) $value, 'updated_at' => now()]);
        }
    }

    /** @return array<string, string> */
    public static function partNames(): array
    {
        return ['whatsapp' => __('WhatsApp messages'), 'boarding' => __('Boarding'), 'payroll' => __('Payroll'), 'parents' => __('Parent portal'), 'admissions' => __('Online admissions')];
    }
}
