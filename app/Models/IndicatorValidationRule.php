<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

/**
 * A DHIS2-style validation rule: one indicator compared with another in the
 * same month, such as "Malaria tests positive" at most "Malaria tests done".
 * Checked on every submission; a breach is a figure to ask about, not proof.
 */
class IndicatorValidationRule extends Model
{
    use Auditable;

    public const OPERATORS = ['<=' => 'at most', '<' => 'less than', '=' => 'equal to', '>=' => 'at least', '>' => 'more than'];

    protected $fillable = ['indicator_dataset_id', 'left_indicator_id', 'operator', 'right_indicator_id', 'description_en', 'description_fr', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function left()
    {
        return $this->belongsTo(Indicator::class, 'left_indicator_id');
    }

    public function right()
    {
        return $this->belongsTo(Indicator::class, 'right_indicator_id');
    }

    /** Whether two values satisfy the rule. A missing value cannot break it. */
    public function holds(?string $left, ?string $right): ?bool
    {
        if ($left === null || $right === null) {
            return null;
        }

        $c = bccomp($left, $right, 6);

        return match ($this->operator) {
            '<=' => $c <= 0,
            '<' => $c < 0,
            '=' => $c === 0,
            '>=' => $c >= 0,
            '>' => $c > 0,
            default => null,
        };
    }

    /** The rule in words: "Malaria tests positive at most Malaria tests done". */
    public function sentence(): string
    {
        $own = app()->getLocale() === 'fr' ? $this->description_fr : $this->description_en;

        return $own ?: __(':left :op :right', [
            'left' => $this->left?->name(),
            'op' => __(self::OPERATORS[$this->operator] ?? $this->operator),
            'right' => $this->right?->name(),
        ]);
    }
}
