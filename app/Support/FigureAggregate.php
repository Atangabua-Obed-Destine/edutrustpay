<?php

namespace App\Support;

use EdutrustPay\Contract\Money;

/**
 * A consolidated total, and an honest account of what it covers.
 *
 * "Consolidated across 7 of 9 institutions. 2 not reporting."
 *
 * The coverage statement is not a caption someone remembered to add next to the
 * number — it is produced by the same act that produced the number, and cannot
 * be obtained separately. A total that quietly omitted two institutions while
 * looking complete is the failure mode this whole platform exists to prevent
 * (brief §3: "a beautiful consolidated statement that faithfully reports a
 * consistent lie is a failure").
 */
final class FigureAggregate
{
    private Money $total;

    /** @var list<string> names of the sources that are in the total */
    private array $covered;

    /** @var list<object{key: string, name: string, reason: string, state: string}> */
    private array $missing;

    private bool $anyStale;

    /**
     * @param  list<string>  $covered
     * @param  list<object{key: string, name: string, reason: string, state: string}>  $missing
     */
    private function __construct(Money $total, array $covered, array $missing, bool $anyStale)
    {
        $this->total = $total;
        $this->covered = $covered;
        $this->missing = $missing;
        $this->anyStale = $anyStale;
    }

    /**
     * Each figure is known by its key. Give institutions their id as the key
     * and their names apart: two schools can carry the same name, and keyed by
     * name the second silently replaced the first in every total.
     *
     * @param  array<int|string, Figure>  $figures  keyed by something unique to each source
     * @param  array<int|string, string>  $names  what to call each source; its key when not given
     */
    public static function of(array $figures, array $names = []): self
    {
        $amounts = [];
        $covered = [];
        $missing = [];
        $anyStale = false;

        foreach ($figures as $key => $figure) {
            $name = (string) ($names[$key] ?? $key);

            if ($figure->hasValue()) {
                $amounts[] = $figure->money();
                $covered[] = $name;

                if ($figure->isStale()) {
                    $anyStale = true;
                }

                continue;
            }

            // Not summed. Recorded, so the number can never quietly pretend
            // these were zero.
            $missing[] = (object) ['key' => (string) $key, 'name' => $name, 'reason' => $figure->label(), 'state' => $figure->state()];
        }

        return new self(Money::sum($amounts), $covered, $missing, $anyStale);
    }

    public function total(): Money
    {
        return $this->total;
    }

    /**
     * The total for display, or the fact that there is no total.
     *
     * With nothing reported the arithmetic still yields 0, and printing it put
     * "0 XAF" on the dashboard for a month no institution had filed: the exact
     * confusion of missing with zero this class exists to prevent. Handled here
     * rather than in each template so a new card cannot get it wrong.
     */
    public function formatted(): string
    {
        if ($this->covered === []) {
            return __('no figures yet');
        }

        return number_format((float) $this->total->value(), 0, '.', ' ');
    }

    public function hasFigures(): bool
    {
        return $this->covered !== [];
    }

    public function coveredCount(): int
    {
        return count($this->covered);
    }

    public function missingCount(): int
    {
        return count($this->missing);
    }

    public function total_sources(): int
    {
        return $this->coveredCount() + $this->missingCount();
    }

    /** @return array<int, string> */
    public function coveredLabels(): array
    {
        return $this->covered;
    }

    /**
     * Who is left out, and why, by name. Where two share a name use missing().
     *
     * @return array<string, string>
     */
    public function missingLabels(): array
    {
        return array_column($this->missing, 'reason', 'name');
    }

    /** @return list<object{key: string, name: string, reason: string, state: string}> */
    public function missing(): array
    {
        return $this->missing;
    }

    /**
     * Who is left out, gathered by reason, for a list that names each once.
     *
     * @return array<string, list<string>> reason => names
     */
    public function missingByReason(): array
    {
        return collect($this->missing)->groupBy('reason')->map(fn ($set) => $set->pluck('name')->all())->all();
    }

    public function isComplete(): bool
    {
        return $this->missing === [];
    }

    public function hasStale(): bool
    {
        return $this->anyStale;
    }

    /**
     * Is this total safe to present as a headline figure without qualification?
     *
     * Only when nothing is missing and nothing is stale. Anywhere this returns
     * false, the console must show the coverage statement beside the number.
     */
    public function isUnqualified(): bool
    {
        return $this->isComplete() && ! $this->anyStale;
    }

    /**
     * The sentence that goes next to the number.
     */
    public function coverageStatement(): string
    {
        $total = $this->total_sources();

        if ($total === 0) {
            return __('No :many to add up.', institution_words());
        }

        if ($this->isComplete()) {
            return trans_choice(
                '{1}From the one :one.|[2,*]Added up from all :count :many.',
                $total,
                institution_words() + ['count' => $total]
            );
        }

        // How many are left out and why. Their names go in a list under it, once.
        $why = collect($this->missing)->countBy('state')->map(fn (int $count, string $state) => match ($state) {
            Figure::NOT_CAPABLE => trans_choice('{1}1 does not send this|[2,*]:count do not send this', $count, ['count' => $count]),
            Figure::NOT_APPLICABLE => trans_choice('{1}it does not apply to 1|[2,*]it does not apply to :count', $count, ['count' => $count]),
            default => trans_choice('{1}1 sent no report|[2,*]:count sent no report', $count, ['count' => $count]),
        })->sortKeys()->implode(', ');

        return __('Added up from :covered of :total :many: :why.', institution_words() + [
            'covered' => $this->coveredCount(),
            'total' => $total,
            'why' => $why,
        ]);
    }
}
