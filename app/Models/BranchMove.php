<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBody;
use App\Models\Scopes\BodyScope;
use EdutrustPay\Contract\Move;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Goods asked of, or sent to, another shop of the same owner (contract 1.11
 * "move"). The console keeps it and passes it on; it never changes either
 * shop's stock. The history keeps every step as it came.
 */
class BranchMove extends Model
{
    use BelongsToBody;

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return [
            'lines' => 'array',
            'by' => 'array',
            'history' => 'array',
            'asked_at' => 'datetime',
            'sent_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /** A move belongs to two shops at once: the body scope alone applies. */
    public function getInstitutionColumn(): ?string
    {
        return null;
    }

    /** For a person held to one shop: the moves that shop is one end of. */
    public function narrowToInstitution(Builder $builder, int $institutionId): void
    {
        $builder->where(fn (Builder $q) => $q
            ->where($this->qualifyColumn('from_institution_id'), $institutionId)
            ->orWhere($this->qualifyColumn('to_institution_id'), $institutionId));
    }

    /** Without the body scope: whoever may read the move may read the name at its other end. */
    public function from()
    {
        return $this->belongsTo(Institution::class, 'from_institution_id')->withoutGlobalScope(BodyScope::class);
    }

    public function to()
    {
        return $this->belongsTo(Institution::class, 'to_institution_id')->withoutGlobalScope(BodyScope::class);
    }

    public function isOpen(): bool
    {
        return in_array($this->state, Move::OPEN, true);
    }

    /** What was asked or sent, and what arrived: lines with a smaller received_qty. */
    public function shortLines(): array
    {
        return array_values(array_filter((array) $this->lines, fn ($l) => isset($l['received_qty']) && (float) $l['received_qty'] < (float) $l['qty']));
    }

    /**
     * The move as the shops read it.
     *
     * @return array<string, mixed>
     */
    public function toDocument(): array
    {
        return [
            'id' => $this->uuid,
            'kind' => $this->kind,
            'state' => $this->state,
            'from_ref' => $this->from->uuid,
            'to_ref' => $this->to->uuid,
            'started_by' => $this->started_by_institution_id === $this->from_institution_id ? $this->from->uuid : $this->to->uuid,
            'at' => $this->at,
            'by' => $this->by ?: ['staff_number' => null],
            'note' => $this->note,
            'lines' => array_values((array) $this->lines),
            'history' => array_values((array) $this->history),
            'updated_at' => $this->updated_at?->utc()->format('Y-m-d\TH:i:s.v\Z'),
        ];
    }
}
