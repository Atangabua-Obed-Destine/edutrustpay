<?php

namespace App\Services;

use App\Findings\ChangedMonth;
use App\Findings\FindingDraft;
use App\Models\DaybookFiling;
use App\Models\DaybookLine;
use App\Models\Finding;
use App\Models\Institution;
use App\Models\PeriodReport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Was money put into, or taken out of, the daybook of a month that is over?
 *
 * Asked only where the report of the month carries no ledger. There, spending
 * dated back, or a receipt taken out as another one of the same amount comes in,
 * shows in the daybook alone: the report stays the same and nobody was asked.
 * With a ledger the entries tell it, and FinalRestatedRule asks.
 *
 * Told from the daybook that stood when the month was closed, or thirty days
 * after its end where it never was, or from the one last answered for, to the one
 * that stands now. Only money counts: another wording, reference or name of who
 * paid is no change.
 */
class DaybookCheck
{
    public const RULE = 'daybook_changed';

    /** The lines named one by one; more than these are only counted. */
    private const NAMED = 6;

    public function __construct(private FindingEngine $engine) {}

    public function look(Institution $institution, string $period): ?Finding
    {
        $config = (array) config('findings.rules.'.self::RULE, []);
        $filings = DaybookFiling::withoutBodyScope()->where('institution_id', $institution->id)->where('period', $period)->orderBy('sequence')->get();
        $report = ChangedMonth::withFigures(PeriodReport::withoutBodyScope()->where('institution_id', $institution->id)->where('period', $period)->orderByDesc('sequence')->first());

        if (($config['enabled'] ?? true) === false || $filings->count() < 2 || $report?->ledger_hash !== null) {
            return null;
        }

        $question = Finding::withoutBodyScope()->where('institution_id', $institution->id)->where('rule', self::RULE)->where('period', $period)->first();
        $closed = PeriodReport::withoutBodyScope()->where('institution_id', $institution->id)->where('period', $period)->where('status', 'final')->orderBy('sequence')->first(['id', 'received_at', 'generated_at']);
        $settled = $this->settled($period, $closed, (int) ($config['late_after_days'] ?? 30));
        $since = $this->answered($question, $filings) ?? $this->first($filings, $period, $settled);
        $now = $filings->last();

        if ($now->sequence <= $since->sequence || $this->at($now)->lessThanOrEqualTo($settled)) {
            return null;
        }

        // Asked already, about these two.
        if ($question?->isOpen() && [$question->figures['previous_daybook'] ?? 0, $question->figures['new_daybook'] ?? 0] === [$since->sequence, $now->sequence]) {
            return $question;
        }

        [$was, $is] = [$this->money($since), $this->money($now)];
        $back = $was->all() === $is->all();

        // As it was, and nobody was asked in between: nothing to explain.
        if ($back && ! $question?->isOpen()) {
            return null;
        }

        return $this->engine->raise($institution, $this->draft($institution, $period, $closed !== null, $since, $now, $was, $is, $back, $this->explainedByUpdate($institution, $filings->whereBetween('sequence', [$since->sequence, $now->sequence]))), $report);
    }

    /** From when on another amount is a change: the night the month was closed, or thirty days after it ended. */
    private function settled(string $period, ?PeriodReport $closed, int $days): Carbon
    {
        $late = Carbon::createFromFormat('!Y-m', $period)->endOfMonth()->addDays($days);

        // The daybook goes after the report, the same night.
        return $closed === null ? $late : ($closed->received_at ?? $closed->generated_at)->copy()->addHours(6);
    }

    /** @param  Collection<int, DaybookFiling>  $filings */
    private function answered(?Finding $question, Collection $filings): ?DaybookFiling
    {
        $figures = $question === null ? null : ($question->isOpen() ? (collect($question->earlier_answers)->last()['figures'] ?? null) : $question->figures);

        return $figures === null ? null : $filings->firstWhere('sequence', $figures['new_daybook'] ?? 0);
    }

    /**
     * The one that stood when the month was settled. One made while the month
     * still ran says nothing, the rest of it had not happened yet; and where
     * daybooks began to come later than that, the first is where it starts.
     *
     * @param  Collection<int, DaybookFiling>  $filings
     */
    private function first(Collection $filings, string $period, Carbon $settled): DaybookFiling
    {
        $ended = Carbon::createFromFormat('!Y-m', $period)->endOfMonth();
        $whole = $filings->filter(fn (DaybookFiling $filing) => $filing->generated_at->greaterThan($ended));

        return $whole->filter(fn (DaybookFiling $filing) => $this->at($filing)->lessThanOrEqualTo($settled))->last() ?? $whole->first() ?? $filings->last();
    }

    private function at(DaybookFiling $filing): Carbon
    {
        return $filing->received_at ?? $filing->generated_at;
    }

    /**
     * The money of a daybook: what each heading took in or paid out on each day,
     * by the way it was paid.
     *
     * @return Collection<string, float>
     */
    private function money(DaybookFiling $filing): Collection
    {
        $by = ['line_date', 'direction', 'kind', 'heading', 'method'];

        return DaybookLine::withoutBodyScope()->where('daybook_filing_id', $filing->id)->toBase()
            ->select($by)->selectRaw('SUM(amount) AS amount')->groupBy($by)->get()
            ->mapWithKeys(fn (object $day) => [json_encode([substr((string) $day->line_date, 0, 10), $day->direction, $day->kind, $day->heading, $day->method]) => round((float) $day->amount, 2)])
            ->reject(fn (float $amount) => $amount === 0.0)
            ->sortKeys();
    }

    /**
     * An updated system can put a payment under another heading, or give the way
     * it was paid. As for reports, that excuses a step only in the days after the
     * first report in the new format, and no other step.
     *
     * @param  Collection<int, DaybookFiling>  $filings
     */
    private function explainedByUpdate(Institution $institution, Collection $filings): bool
    {
        $updates = PeriodReport::withoutBodyScope()->where('institution_id', $institution->id)->toBase()
            ->selectRaw('contract_version, MIN(COALESCE(received_at, generated_at)) AS first')->groupBy('contract_version')->get()
            ->map(fn (object $format) => Carbon::parse($format->first))->sort()->values()->skip(1);
        $before = null;

        foreach ($filings as $filing) {
            if ($before !== null && $this->money($before)->all() !== $this->money($filing)->all()
                && ! $updates->contains(fn (Carbon $first) => $this->at($before)->lessThan($first) && $this->at($filing)->betweenIncluded($first, $first->copy()->addDays(ChangedMonth::DAYS_OF_AN_UPDATE)))) {
                return false;
            }

            $before = $filing;
        }

        return true;
    }

    /**
     * @param  Collection<string, float>  $was
     * @param  Collection<string, float>  $is
     */
    private function draft(Institution $institution, string $period, bool $closed, DaybookFiling $since, DaybookFiling $now, Collection $was, Collection $is, bool $back, bool $updated): FindingDraft
    {
        $words = [
            'name' => $institution->name,
            'period' => period_text($period),
            'old' => $since->sequence,
            'new' => $now->sequence,
            'before' => local_time($since->generated_at, 'j F Y'),
            'again' => local_time($now->generated_at, 'j F Y'),
        ];
        $severity = match (true) {
            $back => 'medium',
            $closed => $updated ? 'high' : 'critical',
            default => $updated ? 'medium' : 'high',
        };

        return new FindingDraft(
            rule: self::RULE,
            severity: $severity,
            title: $closed ? __('The daybook of a closed month was changed') : __('The daybook of an old month was changed'),
            explanation: implode(' ', $back ? [
                __('The money in the daybook of :period changed after :name had sent it, and later came back to what it was.', $words),
                __('Version :new, sent on :again, has the same money as version :old. Ask what happened in between.', $words),
            ] : array_filter([
                __(':name sent the daybook of :period again on :again, as version :new. The money in it is not the same as in version :old of :before.', $words),
                __('Its report for the month has no accounting entries, so only the daybook shows this.'),
                $this->total(__('Money received'), (string) $since->money_in, (string) $now->money_in),
                $this->total(__('Money paid out'), (string) $since->money_out, (string) $now->money_out),
                ...$this->lines($was, $is),
                $updated ? __('Its system was updated in the days before, so some of it may only be written in a new way.') : '',
                match (true) {
                    $updated => __('Ask the :one whether the money was changed as well.', institution_words_for($institution->type)),
                    $closed => __('A closed month should not change, so ask who changed it and why.'),
                    default => __('Late entries can be honest catching up, so ask what was added and why.'),
                },
            ])),
            figures: [
                'period' => $period,
                'previous_daybook' => $since->sequence,
                'new_daybook' => $now->sequence,
                'money_in_before' => (string) $since->money_in,
                'money_in_after' => (string) $now->money_in,
                'money_out_before' => (string) $since->money_out,
                'money_out_after' => (string) $now->money_out,
                'money_hash' => hash('sha256', $is->toJson()),
            ],
            period: $period,
        );
    }

    private function total(string $what, string $before, string $after): string
    {
        return (float) $before === (float) $after ? '' : __(':what went from :before to :after.', ['what' => $what, 'before' => money_text($before), 'after' => money_text($after)]);
    }

    /**
     * What came in, went out or became another amount, the largest first. By day
     * and heading: who paid or was paid is for those who may read the daybook.
     *
     * @param  Collection<string, float>  $was
     * @param  Collection<string, float>  $is
     * @return list<string>
     */
    private function lines(Collection $was, Collection $is): array
    {
        $changes = $was->keys()->merge($is->keys())->unique()
            ->map(fn (string $key) => (object) ['key' => $key, 'before' => $was->get($key), 'after' => $is->get($key)])
            ->filter(fn (object $line) => $line->before !== $line->after)
            ->sortBy([fn (object $a, object $b) => abs(($b->after ?? 0) - ($b->before ?? 0)) <=> abs(($a->after ?? 0) - ($a->before ?? 0)), fn (object $a, object $b) => $a->key <=> $b->key])->values();

        $sentences = $changes->take(self::NAMED)->map(function (object $line) {
            [$date, $direction, , $heading, $method] = json_decode($line->key, true);
            $words = [
                'date' => Carbon::parse($date)->translatedFormat('j F Y'),
                'heading' => $heading,
                'method' => mb_strtolower(__(DaybookLine::METHODS[$method] ?? 'Way of payment not given')),
                'before' => money_text((string) $line->before),
                'after' => money_text((string) $line->after),
            ];

            return match (true) {
                $line->before === null => $direction === 'in' ? __('New: :after received on :date for :heading (:method).', $words) : __('New: :after paid out on :date for :heading (:method).', $words),
                $line->after === null => $direction === 'in' ? __('No longer there: :before received on :date for :heading (:method).', $words) : __('No longer there: :before paid out on :date for :heading (:method).', $words),
                default => $direction === 'in' ? __('Received on :date for :heading (:method): :before before, :after now.', $words) : __('Paid out on :date for :heading (:method): :before before, :after now.', $words),
            };
        })->all();
        $more = $changes->count() - self::NAMED;

        return $more > 0 ? [...$sentences, trans_choice('{1}One more line changed.|[2,*]:count more lines changed.', $more, ['count' => $more])] : $sentences;
    }
}
