<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBody;
use App\Models\Scopes\BodyScope;
use Carbon\CarbonImmutable;
use EdutrustPay\Contract\Move;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Goods asked of, or sent to, another shop of the same owner (contract 1.11
 * "move"), or ordered by the owner himself, here (1.12). The console keeps it
 * and passes it on; it never changes either shop's stock. One end may be the
 * owner's warehouse, which people run here: its steps, and its stock, are
 * App\Services\Warehouse\Dispatch. The history keeps every step as it came.
 */
class BranchMove extends Model
{
    use BelongsToBody;

    /** Received after the warehouse had taken it back, and less of it was there to take off again than was sent. */
    public const LATE_SHORT = 'late_short';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return [
            'lines' => 'array',
            'ordered_lines' => 'array',
            'by' => 'array',
            'history' => 'array',
            'from_place' => 'array',
            'to_place' => 'array',
            'unsettled' => 'boolean',
            'asked_at' => 'datetime',
            'sent_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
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

    /** Ordered by the owner on the console, and not asked for or sent by one of the two places (1.12). */
    public function isOwnersOrder(): bool
    {
        return $this->origin === Move::OWNER;
    }

    /** Not answered yet, so the owner may still take his order back. */
    public function ownerMayWithdraw(): bool
    {
        return Move::ownerMayWithdraw(['state' => $this->state, 'origin' => $this->origin]);
    }

    /** The moment of the last step that brought it to this state, by the clock of the place that said so. */
    public function stepAt(string $state): ?CarbonImmutable
    {
        $step = collect((array) $this->history)->where('state', $state)->last();

        try {
            return empty($step['at']) ? null : CarbonImmutable::parse($step['at']);
        } catch (\Throwable) {
            // An hour that does not exist, stored before it was refused.
            return null;
        }
    }

    /** Was it withdrawn when the goods had already left? They are on their way all the same. */
    public function leftBeforeWithdrawn(): bool
    {
        $states = array_column((array) $this->history, 'state');
        $withdrawn = array_search(Move::CANCELLED, $states, true);

        return $withdrawn !== false && in_array(Move::SENT, array_slice($states, $withdrawn + 1), true);
    }

    /** Had it left before it was cancelled? Then its goods may still arrive somewhere. */
    public function wasSentBefore(): bool
    {
        return in_array(Move::SENT, array_column((array) $this->history, 'state'), true);
    }

    /**
     * What the owner ordered and did not get sent, once it was answered:
     * product => [name, ordered, sent].
     *
     * @return array<string, array{name: string, ordered: float, sent: float}>
     */
    public function sentLess(): array
    {
        if (! $this->isOwnersOrder() || ! in_array($this->state, [Move::SENT, Move::RECEIVED], true)) {
            return [];
        }

        // By the product; else by the code of the one it was ordered for: each end writes its own.
        $code = fn (array $l) => isset($l['product_id']) ? 'p:'.$l['product_id'] : strtolower((string) ($l['to_sku'] ?? $l['sku']));
        $sent = [];
        foreach ((array) $this->lines as $l) {
            $sent[$code($l)] = ($sent[$code($l)] ?? 0) + (float) $l['qty'];
        }
        $out = [];
        foreach ((array) $this->ordered_lines as $l) {
            $key = $code($l);
            if ((float) $l['qty'] > ($sent[$key] ?? 0)) {
                $out[$key] = ['name' => $l['name'], 'ordered' => (float) $l['qty'], 'sent' => $sent[$key] ?? 0.0];
            }
        }

        return $out;
    }

    /** Lines of which less arrived than was sent, and the rest did not come back with the van either. */
    public function shortLines(): array
    {
        return array_values(array_filter((array) $this->lines, fn ($l) => \App\Services\Warehouse\Lines::missing($l) > 0));
    }

    /** Its lines in the codes of the place they go to ('to') or leave ('from'), for a page and for the signed answers. */
    public function linesFor(string $end): array
    {
        return array_map(fn (array $l) => \App\Services\Warehouse\Lines::forEnd($l, $end === 'from'), array_values((array) $this->lines));
    }

    /**
     * The move as one of its two ends reads it, in its own product codes.
     *
     * @return array<string, mixed>
     */
    public function toDocument(Institution $reader): array
    {
        return [
            'id' => $this->uuid,
            'kind' => $this->kind,
            'state' => $this->state,
            'origin' => $this->origin,
            'from_ref' => $this->from->uuid,
            'to_ref' => $this->to->uuid,
            'from_place' => $this->from_place,
            'to_place' => $this->to_place,
            'started_by' => $this->started_by_institution_id === $this->from_institution_id ? $this->from->uuid : $this->to->uuid,
            'at' => $this->at,
            'by' => $this->by ?: ['staff_number' => null],
            'note' => $this->note,
            'lines' => $this->linesFor($reader->id === $this->from_institution_id ? 'from' : 'to'),
            'history' => array_values((array) $this->history),
            'updated_at' => $this->updated_at?->utc()->format('Y-m-d\TH:i:s.v\Z'),
        ];
    }
}
