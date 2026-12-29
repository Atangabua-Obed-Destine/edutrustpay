<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** Somebody an owner's warehouse buys from. Read through App\Services\Warehouse\Owner. */
class Supplier extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::creating(fn (self $s) => $s->uuid ??= (string) Str::uuid());
        static::saving(fn (self $s) => $s->name_key = self::key((string) $s->name));
    }

    /** One supplier, however it is typed: capitals, accents and signs make no other one. */
    public static function key(string $name): string
    {
        return mb_substr(Str::squish(preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($name)))) ?: Str::lower(Str::squish($name)), 0, 191);
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function purchases()
    {
        return $this->hasMany(Purchase::class);
    }
}
