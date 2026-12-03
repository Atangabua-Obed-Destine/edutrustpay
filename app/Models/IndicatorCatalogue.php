<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A catalogue exactly as it was served, kept by its version for ever, so a
 * report is always read against the definitions it was filled with.
 */
class IndicatorCatalogue extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['version', 'content'];

    /** @return list<array<string, mixed>> */
    public function datasets(): array
    {
        return json_decode($this->content, true)['datasets'] ?? [];
    }
}
