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

    protected $fillable = ['body_id', 'code', 'name_en', 'name_fr', 'period_type', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function indicators()
    {
        return $this->hasMany(Indicator::class)->orderBy('sort_order')->orderBy('code');
    }

    public function assignments()
    {
        return $this->hasMany(IndicatorDatasetAssignment::class);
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
     * a body above it.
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
            ->orderBy('name')
            ->get();
    }
}
