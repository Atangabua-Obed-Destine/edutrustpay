<?php

namespace App\Models;

use App\Models\Scopes\BodyScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** A count of a warehouse: open while people type what they find, closed once the books were put right by it. */
class WarehouseCount extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['closed_at' => 'datetime', 'result' => 'array'];
    }

    protected static function booted(): void
    {
        static::creating(fn (self $c) => $c->uuid ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function lines()
    {
        return $this->hasMany(WarehouseCountLine::class);
    }

    public function institution()
    {
        return $this->belongsTo(Institution::class)->withoutGlobalScope(BodyScope::class);
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }
}
