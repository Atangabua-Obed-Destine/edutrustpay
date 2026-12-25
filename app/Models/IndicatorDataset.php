<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBody;
use Illuminate\Database\Eloquent\Model;

/**
 * A set of indicators a body defines, such as "CHS-MONTHLY" or a project set
 * like "GF-MALARIA". Assigned to a body (every institution beneath it) or to
 * named institutions.
 */
class IndicatorDataset extends Model
{
    use Auditable;
    use BelongsToBody;

    protected $fillable = ['body_id', 'code', 'starter', 'name_en', 'name_fr', 'period_type', 'dhis2_code', 'due_day', 'dhis2_coc_map', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'due_day' => 'integer', 'dhis2_coc_map' => 'array'];
    }

    public function indicators()
    {
        return $this->hasMany(Indicator::class)->orderBy('sort_order')->orderBy('code');
    }

    public function assignments()
    {
        return $this->hasMany(IndicatorDatasetAssignment::class);
    }

    public function validationRules()
    {
        return $this->hasMany(IndicatorValidationRule::class);
    }

    /**
     * The DHIS2 category option combo for one of our cells ("m.lt1"), only as
     * entered in the dataset's map: never guessed. A value with no breakdown
     * takes the map's "default" if given, else none, which DHIS2 reads as its
     * default combo. Null for a cell nobody has mapped.
     */
    public function dhis2Coc(?string $cell): ?string
    {
        $map = $this->dhis2_coc_map ?? [];

        if ($cell === null) {
            return filled($map['default'] ?? null) ? (string) $map['default'] : '';
        }

        return filled($map[$cell] ?? null) ? (string) $map[$cell] : null;
    }

    /** When a month's figures are due: the due day of the following month, end of day. Null while no due day is set. */
    public function deadline(string $period): ?\Illuminate\Support\Carbon
    {
        if (! $this->due_day) {
            return null;
        }

        $next = \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $period.'-01')->addMonthNoOverflow();

        return $next->setDay(min(max(1, (int) $this->due_day), $next->daysInMonth))->endOfDay();
    }

    public function submissions()
    {
        return $this->hasMany(IndicatorSubmission::class);
    }

    /** The name in the reader's language. */
    public function name(): string
    {
        return app()->getLocale() === 'fr' ? $this->name_fr : $this->name_en;
    }

    /**
     * Every active institution this dataset is assigned to, directly or through
     * a body above it. For a person held to one institution, that one alone.
     *
     * @return \Illuminate\Support\Collection<int, Institution>
     */
    public function assignedInstitutions()
    {
        $assignments = $this->assignments()->get();
        $bodyIds = $assignments->pluck('body_id')->filter()->all();
        $institutionIds = $assignments->pluck('institution_id')->filter()->all();

        $subtree = Body::withoutGlobalScopes()->whereIn('id', $bodyIds)->get()
            ->flatMap(fn (Body $b) => Body::withoutGlobalScopes()->where('path', 'like', $b->path.'%')->pluck('id'))
            ->unique()->all();

        return Institution::withoutBodyScope()
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereIn('body_id', $subtree ?: [0])->orWhereIn('id', $institutionIds ?: [0]))
            ->when(auth()->user()?->institution_id, fn ($q, $only) => $q->whereKey($only))
            ->orderBy('name')
            ->get();
    }
}
