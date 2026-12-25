<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Following up a breach: who is on it, by when, and how it ended.
 */
class ComplianceCase extends Model
{
    use Auditable;

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    protected $fillable = [
        'regulation_id', 'institution_id', 'status', 'assigned_to', 'due_on', 'note', 'outcome',
        'opened_by', 'closed_by', 'closed_at', 'history',
    ];

    protected function casts(): array
    {
        return ['due_on' => 'date', 'closed_at' => 'datetime', 'history' => 'array'];
    }

    /** The audit record already holds who had it and when it was due; the list of changes would repeat them. */
    protected function auditExcluded(): array
    {
        return ['updated_at', 'created_at', 'history'];
    }

    /**
     * Give it to somebody else, or move its date. What it was before is kept.
     *
     * @return bool false when nothing was different
     */
    public function change(?User $to, ?\DateTimeInterface $dueOn, User $by, ?string $why = null): bool
    {
        $due = $dueOn?->format('Y-m-d');
        $was = $this->due_on?->format('Y-m-d');

        if ($to?->id === $this->assigned_to && $due === $was) {
            return false;
        }

        return $this->update([
            'assigned_to' => $to?->id,
            'due_on' => $due,
            // Names, not only numbers: the record must still read once an account is gone.
            'history' => array_merge($this->history ?? [], [[
                'at' => now()->toIso8601String(),
                'by' => $by->name,
                'from' => $this->assignee?->name,
                'to' => $to?->name,
                'due_from' => $was,
                'due_to' => $due,
                'why' => $why,
            ]]),
        ]);
    }

    /**
     * The changes in words, oldest first: "3 December 2026, Sr Agnes: given to
     * Mr Fon instead of nobody; due 10 January 2027 instead of 20 November 2026."
     *
     * @return list<string>
     */
    public function historyLines(): array
    {
        $day = fn (?string $date) => $date ? \Illuminate\Support\Carbon::parse($date)->translatedFormat('j F Y') : __('no date');

        return collect($this->history ?? [])->map(function (array $row) use ($day) {
            $parts = array_filter([
                ($row['from'] ?? null) !== ($row['to'] ?? null)
                    ? __('given to :to, was with :from', ['to' => $row['to'] ?? __('nobody'), 'from' => $row['from'] ?? __('nobody')]) : null,
                ($row['due_from'] ?? null) !== ($row['due_to'] ?? null)
                    ? __('due :to, was :from', ['to' => $day($row['due_to'] ?? null), 'from' => $day($row['due_from'] ?? null)]) : null,
            ]);

            return __(':date, :name: :what.', [
                'date' => local_time(\Illuminate\Support\Carbon::parse($row['at']), 'j F Y'),
                'name' => $row['by'] ?? __('someone'),
                'what' => implode('; ', $parts),
            ]).(filled($row['why'] ?? null) ? ' '.$row['why'] : '');
        })->values()->all();
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::OPEN);
    }

    public function isOverdue(): bool
    {
        return $this->status === self::OPEN && $this->due_on && $this->due_on->lt(local_today());
    }

    public function regulation()
    {
        return $this->belongsTo(Regulation::class)->withoutGlobalScopes();
    }

    public function institution()
    {
        return $this->belongsTo(Institution::class)->withoutGlobalScopes();
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function opener()
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function closer()
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
