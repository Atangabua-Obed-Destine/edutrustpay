<?php

namespace App\Services;

use App\Findings\ChangedMonth;
use App\Findings\FindingDraft;
use App\Findings\MonthChanges;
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
 * Without accounting entries in the report, spending dated back, or a receipt
 * taken out as another one of the same amount comes in, shows in the daybook
 * alone: the report stays the same and nobody was asked. With entries, a change
 * of them is asked about by FinalRestatedRule, and this asks only about money
 * that came into the daybook, or left it, while they stayed as they were.
 *
 * Told from the daybook that stood when the month was closed, or thirty days
 * after its end where that is earlier or it never was, or from the one last
 * answered for, to the one that stands now. Only money counts: another wording,
 * reference or name of who paid is no change, and neither is a heading that got
 * a name the school had never used.
 */
class DaybookCheck
{
    public const RULE = 'daybook_changed';

    /** The lines named one by one; more than these are only counted. */
    private const NAMED = 6;

    /** So many hours after the report at most, its daybook is made. */
    private const SAME_NIGHT = 3;

    /** @var array<int, Collection<string, int>>  filing => its money */
    private array $read = [];

    /** @var array<int, array<string, string>>  school => direction and heading => when a daybook first had it */
    private array $firstUse = [];

    public function __construct(private FindingEngine $engine) {}

    public function look(Institution $institution, string $period): ?Finding
    {
        $config = (array) config('findings.rules.'.self::RULE, []);
        $of = fn ($query) => $query->where('institution_id', $institution->id)->where('period', $period);
        $filings = $of(DaybookFiling::withoutBodyScope())->orderBy('sequence')->get();
        $this->read = [];

        if (($config['enabled'] ?? true) === false || $filings->count() < 2) {
            return null;
        }

        // Without the payloads: a month still running may have been sent every night.
        $reports = $of(PeriodReport::withoutBodyScope())->orderBy('sequence')->get(['id', 'sequence', 'status', 'generated_at', 'received_at', 'processed_at', 'ledger_hash']);
        $question = $of(Finding::withoutBodyScope()->where('rule', self::RULE))->first();
        $closed = $reports->firstWhere('status', 'final');
        $late = $this->endOf($period)->addDays((int) ($config['late_after_days'] ?? 30));
        // Changed long after it ended and closed the same night: it was changed late all the same.
        $settled = $closed !== null && $this->at($closed)->lessThan($late) ? $closed : null;
        $now = $filings->last();
        $start = $this->answered($question, $filings) ?? $this->withTheClosing($filings, $reports, $settled, $this->first($filings, $reports, $period, $settled, $late));
        $since = $this->toldAlready($filings, $reports, $this->entriesTell($filings, $reports, $start));

        // Asked about and not answered: whatever happened since, that change is part of it.
        if ($question?->isOpen() && ($asked = $filings->firstWhere('sequence', $question->figures['previous_daybook'] ?? 0))) {
            $since = $asked->sequence < $since->sequence ? $asked : $since;
        }

        if ($now->sequence <= $since->sequence) {
            return null;
        }

        [$was, $is, $renamed] = $this->compare($since, $now);
        $back = $was->all() === $is->all();
        $moved = ! $back && $this->withoutHeadings($was) === $this->withoutHeadings($is);

        // As it was, and nobody was asked in between: nothing to explain.
        if ($back && ! $question?->isOpen()) {
            return null;
        }

        [$stood, $report] = $this->reportsThenAndNow($reports, $filings, $since, $settled === null ? $late : $this->at($settled));
        $waited = $settled !== null && $this->mayHaveWaitedSinceTheClosing($filings, $settled, $since, $now);

        $draft = $this->draft($institution, $period, $since, $now, $was, $is, (object) [
            'back' => $back,
            'renamed' => $renamed,
            'moved' => $moved,
            'closed' => $closed !== null && $this->changedSince($closed, $filings, $since, $now),
            'updated' => $this->explainedByUpdate($institution, $filings->whereBetween('sequence', [$since->sequence, $now->sequence])),
            'waited' => $waited,
            'unsent' => ! $moved && ! $waited && $this->mayBeTheRestOfTheMonth($since, $period, $was, $is),
            // What it says since the closing: this may be from before that.
            'report' => $waited ? '' : $this->whatTheReportSays($stood, $report),
        ]);

        // Asked already, about these two: told in the words of today, and not counted again.
        if ($question?->isOpen() && [$question->figures['previous_daybook'] ?? 0, $question->figures['new_daybook'] ?? 0] === [$since->sequence, $now->sequence]) {
            $this->engine->reword($question, $draft);

            return $question->refresh();
        }

        return $this->engine->raise($institution, $draft, $report);
    }

    /** @param  Collection<int, DaybookFiling>  $filings */
    private function answered(?Finding $question, Collection $filings): ?DaybookFiling
    {
        $figures = $question === null ? null : ($question->isOpen() ? (collect($question->earlier_answers)->last()['figures'] ?? null) : $question->figures);

        return $figures === null ? null : $filings->firstWhere('sequence', $figures['new_daybook'] ?? 0);
    }

    /**
     * The one that stood when the month was closed, or when it was thirty days
     * old, whichever came first: from then on another amount is a change.
     *
     * A daybook goes again only when a line of it changed. So where a report made
     * after the month came by then, the last daybook sent still stood, also one
     * made before a last day on which nothing was received or spent. Where none
     * came, the school was not heard: one made while the month still ran says
     * nothing, the rest of it had not happened yet, and where daybooks began to
     * come later, the first is where it starts.
     *
     * @param  Collection<int, DaybookFiling>  $filings
     * @param  Collection<int, PeriodReport>  $reports
     */
    private function first(Collection $filings, Collection $reports, string $period, ?PeriodReport $closed, Carbon $late): DaybookFiling
    {
        $ended = $this->endOf($period);
        $stood = $closed !== null ? $this->ofThatNight($filings, $closed) : $filings->filter(fn (DaybookFiling $filing) => $this->at($filing)->lessThanOrEqualTo($late))->last();
        $heard = $closed !== null || $reports->contains(fn (PeriodReport $report) => $this->at($report)->betweenExcluded($ended, $late));
        $whole = $filings->filter(fn (DaybookFiling $filing) => $this->at($filing)->greaterThan($ended));

        return $stood !== null && ($heard || $this->at($stood)->greaterThan($ended)) ? $stood : $whole->first() ?? $filings->last();
    }

    /**
     * Where the report carries accounting entries, what changed together with
     * them is asked about there. Here it goes on from the daybook of that night.
     *
     * @param  Collection<int, DaybookFiling>  $filings
     * @param  Collection<int, PeriodReport>  $reports
     */
    private function entriesTell(Collection $filings, Collection $reports, DaybookFiling $since): DaybookFiling
    {
        $entries = fn (PeriodReport $report) => $report->processed_at !== null ? $report->ledger_hash : $this->whole($report)->ledger_hash;
        $now = $reports->isEmpty() ? null : $entries($reports->last());

        if ($now === null) {
            return $since;
        }

        $from = $reports->reverse()->takeUntil(fn (PeriodReport $report) => $entries($report) !== $now)->last();
        $told = $this->ofThatNight($filings, $from);

        return $told !== null && $told->sequence > $since->sequence ? $told : $since;
    }

    /**
     * The daybook made after this report from the same books, or the one from
     * before when no line had changed.
     *
     * @param  Collection<int, DaybookFiling>  $filings
     */
    private function ofThatNight(Collection $filings, PeriodReport $report): ?DaybookFiling
    {
        [$before, $after] = $filings->partition(fn (DaybookFiling $filing) => $this->at($filing)->lessThan($this->at($report)));
        $next = $after->first();

        return $next !== null && $this->at($next)->lessThanOrEqualTo($this->at($report)->addHours(self::SAME_NIGHT)) ? $next : $before->last();
    }

    /**
     * Did this daybook go with that report? The same night, or later as the first
     * thing heard from the school since: one that did not get through is made
     * anew every night until it does.
     */
    private function wentWith(DaybookFiling $filing, PeriodReport $report): bool
    {
        if ($this->at($filing)->lessThan($this->at($report))) {
            return false;
        }

        $received = fn (DaybookFiling|PeriodReport $sent) => ($sent->received_at ?? $sent->generated_at)->copy();
        $quiet = [$received($report)->addHours(self::SAME_NIGHT), $received($filing)->subHours(self::SAME_NIGHT)];
        $heard = fn ($query) => $query->where('institution_id', $filing->institution_id)->where('received_at', '>', $quiet[0])->where('received_at', '<', $quiet[1])->exists();

        return $this->at($filing)->lessThanOrEqualTo($this->at($report)->addHours(self::SAME_NIGHT))
            || $quiet[0]->greaterThanOrEqualTo($quiet[1])
            || (! $heard(PeriodReport::withoutBodyScope()) && ! $heard(DaybookFiling::withoutBodyScope()));
    }

    /**
     * No daybook came with the closing, and the next one brings what the report
     * of the closing had already: it was in the books by then.
     *
     * @param  Collection<int, DaybookFiling>  $filings
     * @param  Collection<int, PeriodReport>  $reports
     */
    private function withTheClosing(Collection $filings, Collection $reports, ?PeriodReport $closed, DaybookFiling $since): DaybookFiling
    {
        $next = $filings->firstWhere('sequence', '>', $since->sequence);
        $beside = $closed === null ? null : $reports->filter(fn (PeriodReport $report) => $report->sequence < $closed->sequence && $this->at($report)->lessThanOrEqualTo($this->at($since)->addHours(self::SAME_NIGHT)))->last();

        if ($next === null || $beside === null || $this->at($since)->greaterThanOrEqualTo($this->at($closed))) {
            return $since;
        }

        [$before, $after] = [$this->whole($beside), $this->whole($closed)];
        $by = fn (string $figure) => $before->{$figure} === null || $after->{$figure} === null ? 0 : (int) round((float) $after->{$figure} - (float) $before->{$figure});

        return $this->isPartOf($since, $next, $by('collected'), $by('surplus_deficit')) && $this->wentWith($next, $closed) ? $next : $since;
    }

    /**
     * Goes on over what is not to be asked about here: the same money sent again,
     * and what the question about the report told, now or when it was answered.
     *
     * @param  Collection<int, DaybookFiling>  $filings
     * @param  Collection<int, PeriodReport>  $reports
     */
    private function toldAlready(Collection $filings, Collection $reports, DaybookFiling $since): DaybookFiling
    {
        $asked = $filings->last()->sequence <= $since->sequence ? null
            : Finding::withoutBodyScope()->where('institution_id', $since->institution_id)->where('period', $since->period)->where('rule', 'final_restated')->first();
        $since = $this->overTheSame($filings, $since);

        foreach ($asked === null ? [] : [...array_column((array) $asked->earlier_answers, 'figures'), (array) $asked->figures] as $told) {
            $by = fn (string $before, string $after) => isset($told[$before], $told[$after]) ? (int) round((float) $told[$after] - (float) $told[$before]) : 0;
            [$fees, $result] = [$by('collected_before', 'collected_after'), $by('previous_surplus', 'new_surplus')];

            if ($fees === 0 && $result === 0) {
                continue;
            }

            $of = $reports->whereBetween('sequence', [($told['previous_sequence'] ?? 0) + 1, $told['new_sequence'] ?? 0]);
            $last = $filings->where('sequence', '>', $since->sequence)->last(fn (DaybookFiling $filing) => $this->isPartOf($since, $filing, $fees, $result)
                && $of->contains(fn (PeriodReport $report) => $this->wentWith($filing, $report)));
            $since = $this->overTheSame($filings, $last ?? $since);
        }

        return $since;
    }

    /** @param  Collection<int, DaybookFiling>  $filings */
    private function overTheSame(Collection $filings, DaybookFiling $since): DaybookFiling
    {
        foreach ($filings->where('sequence', '>', $since->sequence) as $next) {
            if (! $this->same($since, $next)) {
                break;
            }

            $since = $next;
        }

        return $since;
    }

    /**
     * Receipts alone or payments alone, all of them more or all of them less, and
     * by no more than the fees or the result of the report changed the same way.
     * What was taken out behind something put in, in this month or an earlier
     * one, is not told there.
     */
    private function isPartOf(DaybookFiling $before, DaybookFiling $after, int $fees, int $result): bool
    {
        [$was, $is] = $this->compare($before, $after);
        $changes = $this->changes($was, $is);
        $by = $changes->map(fn (object $line) => ($line->after ?? 0) - ($line->before ?? 0));

        if ($changes->isEmpty() || ($by->min() < 0 && $by->max() > 0) || $changes->map(fn (object $line) => json_decode($line->key)[1])->unique()->count() > 1) {
            return false;
        }

        $received = json_decode($changes->first()->key)[1] === 'in';
        $sum = $received ? $by->sum() : -$by->sum();
        $within = fn (int $told) => $told !== 0 && ($told <=> 0) === ($sum <=> 0) && abs($sum) <= abs($told);

        return $within($result) || ($received && $within($fees));
    }

    /**
     * No daybook was made on the night of the closing, and this is the first thing
     * heard from the school since: nobody can tell whether it was entered before.
     *
     * @param  Collection<int, DaybookFiling>  $filings
     */
    private function mayHaveWaitedSinceTheClosing(Collection $filings, PeriodReport $closed, DaybookFiling $since, DaybookFiling $now): bool
    {
        $next = $filings->firstWhere('sequence', '>', $since->sequence);

        return $this->at($since)->lessThan($this->at($closed)) && $this->same($next, $now) && $this->wentWith($next, $closed);
    }

    private function whole(?PeriodReport $report): ?PeriodReport
    {
        return $report === null ? null : ChangedMonth::withFigures(PeriodReport::withoutBodyScope()->find($report->id));
    }

    /**
     * The day it was made: a document can wait for the internet for days, and
     * stood since then.
     */
    private function at(DaybookFiling|PeriodReport $sent): Carbon
    {
        return ($sent->received_at === null ? $sent->generated_at : $sent->generated_at->min($sent->received_at))->copy();
    }

    private function endOf(string $period): Carbon
    {
        return Carbon::createFromFormat('!Y-m', $period)->endOfMonth();
    }

    /**
     * The money of a daybook: what each heading took in or paid out on each day,
     * by the way it was paid, in whole francs as it is written.
     *
     * Added up here and not by the database, for which "Repairs" and "REPAIRS"
     * are one word on the server and two where the tests run.
     *
     * @return Collection<string, int>
     */
    private function money(DaybookFiling $filing): Collection
    {
        return $this->read[$filing->id] ??= DaybookLine::withoutBodyScope()->where('daybook_filing_id', $filing->id)->toBase()
            ->get(['line_date', 'direction', 'heading', 'method', 'amount'])
            ->groupBy(fn (object $line) => json_encode([substr((string) $line->line_date, 0, 10), $line->direction, $line->heading, $line->method]))
            ->map(fn (Collection $lines) => (int) round((float) $lines->sum('amount')))
            ->reject(fn (int $amount) => $amount === 0)
            ->sortKeys();
    }

    /**
     * The money of both, the headings of the earlier one by the names they have now.
     *
     * A heading that is gone from the whole month, with one in its place for
     * exactly the same money that the school had never used by then, was given
     * another name. The daybook carries the names of today, so that happens to
     * every month at once. In the place of one it did use, the money was moved.
     *
     * @return array{0: Collection<string, int>, 1: Collection<string, int>, 2: array<string, string>}
     */
    private function compare(DaybookFiling $before, DaybookFiling $after): array
    {
        [$was, $is] = [$this->money($before), $this->money($after)];
        $headings = fn (Collection $money) => $money->groupBy(fn (int $amount, string $key) => json_encode(array_slice(json_decode($key), 1, 2)), true)
            ->map(fn (Collection $lines) => $lines->mapWithKeys(fn (int $amount, string $key) => [json_encode([json_decode($key)[0], json_decode($key)[3]]) => $amount])->sortKeys()->all());
        [$old, $new] = [$headings($was), $headings($is)];
        [$gone, $come] = [$old->diffKeys($new), $new->diffKeys($old)];
        $names = [];

        foreach ($gone as $heading => $lines) {
            $name = $come->search(fn (array $others, string $other) => $others === $lines && json_decode($other)[0] === json_decode($heading)[0] && ! $this->wasInUse($before, ...json_decode($other)), true);

            if ($name !== false) {
                $names[$heading] = json_decode($name)[1];
                $come->forget($name);
            }
        }

        $was = $was->mapWithKeys(function (int $amount, string $key) use ($names) {
            [$date, $direction, $heading, $method] = json_decode($key);

            return [json_encode([$date, $direction, $names[json_encode([$direction, $heading])] ?? $heading, $method]) => $amount];
        })->sortKeys();

        return [$was, $is, collect($names)->mapWithKeys(fn (string $name, string $heading) => [json_decode($heading)[1] => $name])->all()];
    }

    /** Did any daybook of the school, made by then, have money under this very heading? */
    private function wasInUse(DaybookFiling $then, string $direction, string $heading): bool
    {
        // All of a school at once: a new name comes into every month of it, and each is looked at.
        // By their bytes: to the server "repairs" and "Repairs" are one.
        $this->firstUse[$then->institution_id] ??= DaybookLine::withoutBodyScope()->toBase()
            ->join('daybook_filings', 'daybook_filings.id', '=', 'daybook_lines.daybook_filing_id')
            ->where('daybook_lines.institution_id', $then->institution_id)
            ->selectRaw('daybook_lines.direction, HEX(daybook_lines.heading) AS name, MIN(daybook_filings.generated_at) AS first')
            ->groupByRaw('daybook_lines.direction, HEX(daybook_lines.heading)')->get()
            ->mapWithKeys(fn (object $use) => [$use->direction.$use->name => $use->first])->all();
        $first = $this->firstUse[$then->institution_id][$direction.strtoupper(bin2hex($heading))] ?? null;

        return $first !== null && $this->at($then)->greaterThanOrEqualTo(Carbon::parse($first));
    }

    /** @return array<string, int>  the same money whatever it is called: by day, direction and way of payment */
    private function withoutHeadings(Collection $money): array
    {
        return $money->groupBy(function (int $amount, string $key) {
            [$date, $direction, , $method] = json_decode($key);

            return json_encode([$date, $direction, $method]);
        })->map->sum()->reject(fn (int $amount) => $amount === 0)->sortKeys()->all();
    }

    private function same(DaybookFiling $before, DaybookFiling $after): bool
    {
        [$was, $is] = $this->compare($before, $after);

        return $was->all() === $is->all();
    }

    /**
     * Was it changed after the month was closed, or before that?
     *
     * @param  Collection<int, DaybookFiling>  $filings
     */
    private function changedSince(PeriodReport $closed, Collection $filings, DaybookFiling $since, DaybookFiling $now): bool
    {
        $stood = $this->ofThatNight($filings, $closed);

        return $stood === null || $since->sequence >= $stood->sequence || ! $this->same($stood, $now);
    }

    /**
     * An updated system can put a payment under another heading, or give the way
     * it was paid. As for reports, that excuses a step only in the days after the
     * first report in the new format, and no other step. By the day each was
     * received, because the whole of it can have waited for the internet.
     *
     * @param  Collection<int, DaybookFiling>  $filings
     */
    private function explainedByUpdate(Institution $institution, Collection $filings): bool
    {
        $received = fn (DaybookFiling $filing) => $filing->received_at ?? $filing->generated_at;
        $updates = PeriodReport::withoutBodyScope()->where('institution_id', $institution->id)->toBase()
            ->selectRaw('contract_version, MIN(COALESCE(received_at, generated_at)) AS first')->groupBy('contract_version')->get()
            ->map(fn (object $format) => Carbon::parse($format->first))->sort()->values()->skip(1);
        $before = null;

        foreach ($updates->isEmpty() ? [] : $filings as $filing) {
            if ($before !== null && ! $this->same($before, $filing)
                && ! $updates->contains(fn (Carbon $first) => $received($before)->lessThan($first) && $received($filing)->betweenIncluded($first, $first->copy()->addDays(ChangedMonth::DAYS_OF_AN_UPDATE)))) {
                return false;
            }

            $before = $filing;
        }

        return $updates->isNotEmpty();
    }

    /**
     * Compared with one made before the month was over, and nothing dated before
     * that day is another: it can be the rest of the month, never sent because
     * the daybook could not go while the report did.
     */
    private function mayBeTheRestOfTheMonth(DaybookFiling $since, string $period, Collection $was, Collection $is): bool
    {
        return $this->at($since)->lessThanOrEqualTo($this->endOf($period))
            && $this->changes($was, $is)->every(fn (object $line) => json_decode($line->key)[0] >= local_time($since->generated_at, 'Y-m-d'));
    }

    /**
     * The report that stood beside the earlier daybook, and the one that stands
     * now. The earlier daybook stood until the next was made, which goes a little
     * after a report of its own.
     *
     * @param  Collection<int, PeriodReport>  $reports
     * @param  Collection<int, DaybookFiling>  $filings
     * @return array{0: ?PeriodReport, 1: ?PeriodReport}
     */
    private function reportsThenAndNow(Collection $reports, Collection $filings, DaybookFiling $since, Carbon $settled): array
    {
        $next = $this->at($filings->firstWhere('sequence', '>', $since->sequence))->subHour();
        $until = $this->at($since)->max($settled->max($this->at($since)->addHours(self::SAME_NIGHT))->min($next));

        return [$this->whole($reports->filter(fn (PeriodReport $report) => $this->at($report)->lessThanOrEqualTo($until))->last()), $this->whole($reports->last())];
    }

    /** Whether the reader can find it in the report as well, and is asked there. */
    private function whatTheReportSays(?PeriodReport $stood, ?PeriodReport $now): string
    {
        if ($now === null) {
            return __('No report came for the month, so only the daybook shows this.');
        }

        // The first report came after the daybook: there is nothing to compare it with.
        if ($stood === null) {
            return '';
        }

        if ((string) $stood->surplus_deficit === (string) $now->surplus_deficit && MonthChanges::between($stood, $now) === []) {
            return __('The report of the month did not change with it, so only the daybook shows this.');
        }

        return Finding::withoutBodyScope()->open()->where('institution_id', $now->institution_id)->where('period', $now->period)->where('rule', 'final_restated')->exists()
            ? __('The report of the month changed as well, and has a question of its own.')
            : __('The report of the month changed as well.');
    }

    /**
     * @param  Collection<string, int>  $was
     * @param  Collection<string, int>  $is
     * @param  object{back: bool, renamed: array<string, string>, moved: bool, closed: bool, updated: bool, waited: bool, unsent: bool, report: string}  $seen
     */
    private function draft(Institution $institution, string $period, DaybookFiling $since, DaybookFiling $now, Collection $was, Collection $is, object $seen): FindingDraft
    {
        $words = [
            'name' => $institution->name,
            'period' => period_text($period),
            'old' => $since->sequence,
            'new' => $now->sequence,
            'before' => local_time($since->generated_at, 'j F Y'),
            'again' => local_time($now->generated_at, 'j F Y'),
        ];

        return new FindingDraft(
            rule: self::RULE,
            severity: match (true) {
                $seen->back => 'medium',
                // The same money under another heading.
                $seen->moved => $seen->updated ? 'low' : 'medium',
                $seen->closed => $seen->updated || $seen->waited || $seen->unsent ? 'high' : 'critical',
                default => $seen->updated || $seen->unsent ? 'medium' : 'high',
            },
            title: $seen->closed ? __('The daybook of a closed month was changed') : __('The daybook of an old month was changed'),
            explanation: implode(' ', array_filter($seen->back ? [
                __('The money in the daybook of :period changed after :name had sent it, and later came back to what it was.', $words),
                __('Version :new, sent on :again, has the same money as version :old. Ask what happened in between.', $words),
            ] : [
                $seen->moved
                    ? __(':name sent the daybook of :period again on :again, as version :new. The amounts are the same as in version :old of :before, but some of the money stands under another heading.', $words)
                    : __(':name sent the daybook of :period again on :again, as version :new. The money in it is not the same as in version :old of :before.', $words),
                $seen->report,
                $this->total(__('Money received'), (string) $since->money_in, (string) $now->money_in),
                $this->total(__('Money paid out'), (string) $since->money_out, (string) $now->money_out),
                ...$this->lines($was, $is),
                ...collect($seen->renamed)->take(3)->map(fn (string $new, string $old) => __('What was called “:old” is called “:new” now.', ['old' => $old, 'new' => $new]))->values(),
                $seen->waited ? __('No daybook came on the night the month was closed, and nothing else before the next one, so this can also be money that was entered by then.') : '',
                $seen->unsent ? __('Version :old was made on :before, before the month was over, so this can also be money of its last days that was never sent.', $words) : '',
                $seen->updated ? __('Its system was updated in the days before, so some of it may only be written in a new way.') : '',
                match (true) {
                    $seen->updated => __('Ask the :one whether the money was changed as well.', institution_words_for($institution->type)),
                    $seen->moved => __('Ask why it was moved.'),
                    $seen->waited, $seen->unsent => __('Ask when it was entered, and by whom.'),
                    $seen->closed => __('A closed month should not change, so ask who changed it and why.'),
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
        [$before, $after] = [money_text($before), money_text($after)];

        return $before === $after ? '' : __(':what went from :before to :after.', compact('what', 'before', 'after'));
    }

    /**
     * What came in, went out or became another amount, the largest first.
     *
     * @param  Collection<string, int>  $was
     * @param  Collection<string, int>  $is
     * @return Collection<int, object{key: string, before: ?int, after: ?int}>
     */
    private function changes(Collection $was, Collection $is): Collection
    {
        return $was->keys()->merge($is->keys())->unique()
            ->map(fn (string $key) => (object) ['key' => $key, 'before' => $was->get($key), 'after' => $is->get($key)])
            ->filter(fn (object $line) => $line->before !== $line->after)
            ->sortBy([fn (object $a, object $b) => abs(($b->after ?? 0) - ($b->before ?? 0)) <=> abs(($a->after ?? 0) - ($a->before ?? 0)), fn (object $a, object $b) => $a->key <=> $b->key])->values();
    }

    /**
     * The same in sentences. By day and heading: who paid or was paid is for
     * those who may read the daybook.
     *
     * @return list<string>
     */
    private function lines(Collection $was, Collection $is): array
    {
        $changes = $this->changes($was, $is);
        $sentences = $changes->take(self::NAMED)->map(function (object $line) {
            [$date, $direction, $heading, $method] = json_decode($line->key);
            $words = [
                'date' => Carbon::parse($date)->translatedFormat('j F Y'),
                'heading' => $heading,
                'method' => mb_strtolower(__(DaybookLine::METHODS[$method] ?? 'Way of payment not given')),
                'before' => money_text($line->before),
                'after' => money_text($line->after),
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
