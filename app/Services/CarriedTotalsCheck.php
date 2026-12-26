<?php

namespace App\Services;

use App\Findings\CarriedTotals;
use App\Findings\ChangedMonth;
use App\Findings\RuleContext;
use App\Findings\Rules\CarriedTotalsRule;
use App\Findings\Rules\FinalRestatedRule;
use App\Models\Finding;
use App\Models\Institution;
use App\Models\PeriodReport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Asks once about totals that changed in many closed months together.
 *
 * FinalRestatedRule looks at one month. A payment recorded late, with a date in
 * January, changes what was collected in January and in every month since: that
 * can only be seen over the months together. So whenever a closed month is sent
 * again, all of the school's closed months are looked at, the first first:
 *
 *   its own books changed as well         asked as a refiled month, as ever
 *   only carried totals changed           asked once, under the first such month
 *   the same change is told by a refiled
 *   month before it                       not asked again
 *   the first month arrives after others  the question moves to it
 *
 * What moved in a month and not in the one before it is a step of its own, and
 * every step is told: by the question about that month, or in the one question
 * about carried totals. So no change is lost behind another one.
 *
 * What a person answered counts for every month as it had arrived by then: a
 * second late payment is told from there, under the month it starts in, and so
 * is a month that came after the answer.
 */
class CarriedTotalsCheck
{
    public const RULE = 'carried_totals';

    private const CHANGED = 'final_restated';

    private const TOTALS = ['collected', 'cash_share', 'cash_opening', 'cash_closing'];

    public function __construct(private FindingEngine $engine) {}

    /**
     * After a month arrived, or its daybook. What a month received itself is told
     * from the month before it, so one that comes late can say something new
     * about the closed months after it.
     */
    public function around(PeriodReport $report): void
    {
        $sentAgain = PeriodReport::withoutBodyScope()
            ->where('institution_id', $report->institution_id)->where('period', '>=', $report->period)->where('status', 'final')
            ->select('period')->groupBy('period')->havingRaw('COUNT(*) > 1')->exists();

        if ($sentAgain && $institution = Institution::withoutBodyScope()->find($report->institution_id)) {
            $this->look($institution);
        }
    }

    /** Every school that was ever asked about a changed month, answered or not. For the migration that brought this in. */
    public function all(): void
    {
        Institution::withoutBodyScope()
            ->whereIn('id', Finding::withoutBodyScope()->whereIn('rule', [self::CHANGED, self::RULE])->select('institution_id'))
            ->orderBy('id')->get()
            ->each(fn (Institution $institution) => $this->look($institution));
    }

    public function look(Institution $institution): void
    {
        if (in_array(false, [config('findings.rules.'.self::RULE.'.enabled', false), config('findings.rules.'.self::CHANGED.'.enabled', true)], true)) {
            return;
        }

        // Without the payloads: a school may hold years of months, each sent many times.
        $months = PeriodReport::withoutBodyScope()
            ->where('institution_id', $institution->id)
            ->orderBy('period')->orderBy('sequence')
            ->get(['id', 'institution_id', 'body_id', 'period', 'sequence', 'status', 'contract_version', 'ledger_hash', 'generated_at', 'received_at', ...self::TOTALS])
            ->groupBy('period');
        $questions = Finding::withoutBodyScope()->where('institution_id', $institution->id)->whereIn('rule', [self::CHANGED, self::RULE])->get();
        $changed = $questions->where('rule', self::CHANGED)->keyBy('period');
        $carried = $questions->where('rule', self::RULE)->keyBy('period');
        $answers = $this->answers($questions);

        $follow = collect();
        $under = [];
        $answered = [];
        $last = null; // The closed month before whose totals moved, and the refiled month that tells it.

        foreach ($months as $period => $versions) {
            $report = $versions->last();
            $closed = $report->status === 'final';

            // Closed once, or closed with the same totals each time.
            if ($closed ? $versions->where('status', 'final')->unique(fn ($v) => $this->totals($v))->count() < 2 : ! $changed->get($period)?->isOpen()) {
                continue;
            }

            [$since, $answer] = $this->since($changed->get($period), $versions, $period, $answers, $months);

            if ($since === null) {
                continue;
            }

            if ($this->totals($since) === $this->totals($report)) {
                // Still open, though the very change was answered under another month.
                if ($answer !== null && $this->isAnswered($changed->get($period), $carried->get($period), $since, $report)) {
                    $answered[$period] = $answer;
                }

                continue;
            }

            $shift = CarriedTotals::between($since, $report);
            $itself = $this->ofItsOwn($months, $period, $since, $report);
            // What the month before it that moved tells of the same time; what is left is a step.
            $told = $last === null ? null : $this->toldOf($last, $versions, $months[$last->period], $since, $report);
            $step = match (true) {
                $itself !== null && ! $this->isNothing($itself, $shift, $report) => $itself,
                $told === null => $shift,
                default => $this->isSame($told, $shift, $report) ? null : $shift->less($told),
            };

            // Its own books changed, or cannot be known to be the same: a question of its
            // own, also where that shows only now that the month before it has come.
            if (! $closed || ! ChangedMonth::onlyCarried($this->whole($since), $this->whole($report))) {
                if ($closed && ! $changed->get($period)?->isOpen()) {
                    $changed->put($period, $this->askAsRefiled($institution, $since, $report, $changed->get($period)));
                }

                $last = (object) ['period' => $period, 'since' => $since, 'toldBy' => $step === null ? $last->toldBy : $period];

                continue;
            }

            $toldBy = $step === null ? $last->toldBy : null;
            $toldBy !== null ? $under[$period] = $toldBy : $follow->put($period, (object) [
                'since' => $since, 'report' => $report, 'shift' => $shift, 'step' => $step,
                // Nothing came or went in the month itself, so it did in one before it.
                'before' => $itself !== null && $step !== $itself,
                'restUnder' => $told && $step && $this->isSame($told, $shift->less($step), $report) ? $last->toldBy : null,
            ]);
            $last = (object) ['period' => $period, 'since' => $since, 'toldBy' => $toldBy];
        }

        $first = $follow->keys()->first();
        // Asked already, and nobody answered: it stays where it is unless an older month turns out to have changed.
        $asked = $carried->filter(fn (Finding $q) => $q->isOpen() && ! isset($under[$q->period]) && ! isset($answered[$q->period])
            && ! ($changed->get($q->period)?->isOpen() && ! $follow->has($q->period)))->keys()->sort()->first();
        $at = min(array_filter([$first, $asked]) ?: [null]);

        if ($at !== null) {
            $this->ask($institution, $at, $follow, $months, $changed, $carried);
        }

        foreach ($questions->filter(fn (Finding $q) => $q->isOpen()) as $question) {
            $follows = $follow->has($question->period) || isset($under[$question->period]);

            if ($follows && $question->isWaiting() && ! ($question->rule === self::RULE && $question->period === $at)) {
                $this->passOnAsked($question, isset($under[$question->period]) ? self::CHANGED : self::RULE, $under[$question->period] ?? $at);
            }

            match (true) {
                $question->rule === self::RULE && $question->period === $at => null,
                $follows => $this->close($question, $under[$question->period] ?? $at),
                isset($answered[$question->period]) => $this->close($question, $answered[$question->period], 'answered'),
                // A refiled month is asked about as ever.
                $question->rule === self::CHANGED => null,
                (bool) $changed->get($question->period)?->isOpen() => $this->close($question, $question->period, 'itself'),
                default => $this->close($question, $at, 'back'),
            };
        }
    }

    /** By the rule for one month, as if it had just arrived; from the version found here where the rule alone would let it pass. */
    private function askAsRefiled(Institution $institution, PeriodReport $since, PeriodReport $report, ?Finding $question): ?Finding
    {
        $report = $this->whole($report);
        $this->engine->evaluateReport($report, [FinalRestatedRule::class]);
        $asked = fn () => Finding::withoutBodyScope()->where(['institution_id' => $institution->id, 'rule' => self::CHANGED, 'period' => $report->period])->first();

        if (! $asked()?->isOpen() && $draft = (new FinalRestatedRule)->evaluate(new RuleContext($institution, $report, collect(), since: $this->whole($since), asked: $question))) {
            $this->engine->raise($institution, $draft, $report);
        }

        return $asked();
    }

    /**
     * @param  Collection<string, object{since: PeriodReport, report: PeriodReport, shift: CarriedTotals, step: ?CarriedTotals, before: bool, restUnder: ?string}>  $follow
     */
    private function ask(Institution $institution, string $at, Collection $follow, Collection $months, Collection $changed, Collection $carried): void
    {
        // As it was again, while later months are not: those are told of.
        $month = $follow->get($at) ?? $follow->first();
        $report = $month->report ?? $months[$at]->last();
        $later = $follow->filter(fn ($m, $period) => $period > $report->period);
        $question = $carried->get($at);

        // Asked as a refiled month before the console could tell: the same question, in other words.
        if ($question === null && $changed->get($at)?->isOpen()) {
            $question = $changed->pull($at);
            $question->forceFill(['rule' => self::RULE])->saveQuietly();
        }

        // Changed back: told from the version it was asked about.
        $since = $this->whole($month->since ?? $months[$at]->firstWhere('sequence', ($question->figures['period'] ?? $at) === $at ? $question->figures['previous_sequence'] ?? 0 : 0) ?? $months[$at]->firstWhere('status', 'final'));
        $report = $since->is($report) ? $since : ChangedMonth::firstLike($since, $this->whole($report));

        // Questions about months that are as they were again, folded into this one: told here, and told for as long as this one is open.
        $back = $carried->filter(fn (Finding $q) => $q->isOpen() && $q->period !== $at && ! $follow->has($q->period) && $this->totals($months[$q->period]->last()) === $this->totals($months[$q->period]->firstWhere('sequence', $q->figures['previous_sequence'] ?? 0) ?? $months[$q->period]->last()))
            ->keys()->merge($question?->isOpen() ? $question->figures['changed_back'] ?? [] : [])->unique()->sort()->values()->all();

        $draft = (new CarriedTotalsRule(
            steps: $month ? collect([$month->report->period => $month])->union($later)->map(fn ($one) => $one->step === null ? null : (object) [
                'fees' => $one->step->fees, 'cash' => $one->step->cash, 'paidOtherwise' => CarriedTotals::about($one->step->paidOtherwise($this->allowed($one->shift, $one->report))),
            ])->filter()->all() : [],
            later: $later->count(),
            before: $month->before ?? false,
            rest: $month?->step ? $month->shift->fees - $month->step->fees : 0,
            restUnder: $month->restUnder ?? null,
            settled: $report->period === $at ? null : $at,
            changedBack: $back,
            // A way of working out that is new accounts for later months as well, or not.
            explained: $later->every(fn ($one) => $one->step === null || $this->isExplained($one->since, $one->report)),
        ))->evaluate(new RuleContext($institution, $report, collect(), since: $since, asked: $question));

        $told = $question?->isOpen() ? [$question->title, $question->explanation, $question->figures] : null;

        if ($told != [$draft->title, $draft->explanation, $draft->figures]) {
            $this->engine->raise($institution, $draft, $this->whole($months[$at]->last()));
        }
    }

    /** Can an update of the school's system account for the whole change? */
    private function isExplained(PeriodReport $since, PeriodReport $report): bool
    {
        return ChangedMonth::wasUpdated($since, $report) && ! ChangedMonth::alsoChangedWithoutUpdate($this->whole($since), $this->whole($report));
    }

    /**
     * The version a month's totals are told from: the one last known to be in
     * order (ChangedMonth), or a later one that an answer about carried totals,
     * or about the month they come from, was given for.
     *
     * @param  Collection<int, PeriodReport>  $versions
     * @param  Collection<int, object{period: string, rule: string, at: Carbon, figures: array}>  $answers
     * @return array{0: ?PeriodReport, 1: ?string}  and the month such an answer was given under
     */
    private function since(?Finding $question, Collection $versions, string $period, Collection $answers, Collection $months): array
    {
        $sequence = ChangedMonth::since($question, $versions->last())?->sequence;
        $since = $sequence === null ? null : $versions->firstWhere('sequence', $sequence);
        $under = null;

        foreach ($since === null ? [] : $answers as $answer) {
            // About this very month, whatever kind of question it was then.
            $told = $answer->period === $period ? $versions->firstWhere('sequence', $answer->figures['new_sequence'] ?? 0) : null;

            if ($told !== null && $told->sequence > $since->sequence) {
                [$since, $under] = [$told, null];
            }

            // One about carried totals told of every month that was here by then.
            $here = $answer->rule === self::RULE ? ChangedMonth::receivedBy($versions, $answer->at) : null;
            // Another told of this change if it is the very same one, also in a month then still on its way.
            $made = $answer->period < $period ? $versions->filter(fn (PeriodReport $v) => $v->generated_at->lessThanOrEqualTo($answer->at))->last() : null;

            foreach (array_filter([$here, $made]) as $stood) {
                if ($stood->sequence <= $since->sequence || $this->totals($stood) === $this->totals($since)) {
                    continue;
                }

                if (($stood === $here || $this->isToldBy($answer, $months, $period, $since, $stood)) && ChangedMonth::onlyCarried($this->whole($since), $this->whole($stood))) {
                    [$since, $under] = [$stood, $answer->period];
                }
            }
        }

        return [$since, $under];
    }

    /** Is the change of a month the one that was answered under an older month, and nothing in the month itself? */
    private function isToldBy(object $answer, Collection $months, string $period, PeriodReport $since, PeriodReport $stood): bool
    {
        $versions = $months->get($answer->period, collect());
        $before = $versions->firstWhere('sequence', $answer->figures['previous_sequence'] ?? 0);
        $after = $versions->firstWhere('sequence', $answer->figures['new_sequence'] ?? 0);
        $shift = CarriedTotals::between($since, $stood);
        $itself = $this->ofItsOwn($months, $period, $since, $stood);

        return $before && $after && $itself !== null && $this->isNothing($itself, $shift, $stood) && $this->isSame(CarriedTotals::between($before, $after), $shift, $stood);
    }

    /** Was all that an open question tells answered under another month? Not one that was answered, changed again and is as it was then. */
    private function isAnswered(?Finding $changed, ?Finding $carried, PeriodReport $since, PeriodReport $report): bool
    {
        if ($carried?->isOpen()) {
            return (int) ($carried->figures['previous_sequence'] ?? 0) < $since->sequence;
        }

        return (bool) $changed?->isOpen() && ChangedMonth::onlyCarried(ChangedMonth::since($changed, $this->whole($report)), $this->whole($report));
    }

    /**
     * What people answered about changed months and carried totals, the first first.
     *
     * @return Collection<int, object{period: string, rule: string, at: Carbon, figures: array}>
     */
    private function answers(Collection $questions): Collection
    {
        return $questions->flatMap(function (Finding $q) {
            $given = collect($q->earlier_answers)->map(fn ($answer) => [$answer['at'] ?? null, $answer['figures'] ?? []]);

            // One closed by the console because it is asked elsewhere was answered by nobody.
            if (! $q->isOpen() && ! isset($q->figures['asked_under'])) {
                $given->push([$q->resolved_at, $q->figures]);
            }

            return $given->filter(fn ($one) => $one[0] !== null)->map(fn ($one) => (object) [
                // The month its figures are of: a question can stay under one that is as it was again.
                'period' => $one[1]['period'] ?? $q->period,
                // As it was when answered. One about a single month, asked before the console
                // could tell, may have become one about carried totals since: it covers that month alone.
                'rule' => isset($one[1]['later_months']) ? self::RULE : self::CHANGED,
                'at' => Carbon::parse($one[0]),
                'figures' => (array) $one[1],
            ]);
        })->sortBy(fn ($answer) => $answer->at->getTimestamp())->values();
    }

    /** What came and went in the month itself from one version to the other. Null when the month before cannot tell. */
    private function ofItsOwn(Collection $months, string $period, PeriodReport $before, PeriodReport $after): ?CarriedTotals
    {
        $earlier = $months->get(ChangedMonth::monthBefore($period), collect());
        $was = CarriedTotals::ofItsOwn($before, $months[$period], $earlier);
        $is = CarriedTotals::ofItsOwn($after, $months[$period], $earlier);

        return $was && $is ? $is->less($was) : null;
    }

    /**
     * How far the last month that moved did so while this one went from one version
     * to the other, as far as that is not answered: that much is told there. Where it
     * was sent again later and this one was not, this one stood beside it as it is: had
     * its total been another by then, it would have been sent as well.
     *
     * @param  object{period: string, since: PeriodReport, toldBy: ?string}  $last
     */
    private function toldOf(object $last, Collection $versions, Collection $itsVersions, PeriodReport $since, PeriodReport $report): CarriedTotals
    {
        $from = CarriedTotals::standingWith($since, $versions, $itsVersions)[0] ?? $last->since;
        $to = collect(CarriedTotals::standingWith($report, $versions, $itsVersions))->last() ?? $itsVersions->last();

        return CarriedTotals::between($from->sequence > $last->since->sequence ? $from : $last->since, $to);
    }

    private function isNothing(CarriedTotals $itself, CarriedTotals $shift, PeriodReport $report): bool
    {
        return $itself->isNothing($this->allowed($shift, $report));
    }

    private function isSame(CarriedTotals $one, CarriedTotals $other, PeriodReport $report): bool
    {
        return $one->less($other)->isNothing($this->allowed($other, $report));
    }

    /** Without a ledger the way of paying is all that tells such a change, so it is taken as it stands. */
    private function allowed(CarriedTotals $shift, PeriodReport $report): int
    {
        return $report->ledger_hash === null ? 0 : $shift->waysNotKnown();
    }

    /** Written the same way from every database, so two versions can be compared. */
    private function totals(PeriodReport $version): string
    {
        return json_encode(array_map(fn (string $column) => $version->{$column}, self::TOTALS));
    }

    /** With its report: the lists above are read without. */
    private function whole(PeriodReport $version): PeriodReport
    {
        return PeriodReport::withoutBodyScope()->findOrFail($version->id);
    }

    /**
     * The school was asked about this month and has not replied yet. The same
     * change is asked about under another month now, so the reply is awaited
     * there, unless somebody was asked there too.
     */
    private function passOnAsked(Finding $question, string $rule, string $to): void
    {
        $kept = Finding::withoutBodyScope()->open()->where(['institution_id' => $question->institution_id, 'rule' => $rule, 'period' => $to])->whereNull('asked_at')->first();

        $kept?->forceFill([
            'asked_note' => trim(__('It was asked about :month, for the same change.', ['month' => period_text($question->period)]).' '.$question->asked_note),
        ] + $question->only(array_keys(Finding::NOBODY_ASKED)))->saveQuietly();
    }

    /**
     * Nobody decided this, so nobody is named.
     *
     * @param  string|null  $under  where it is asked about, or was answered
     * @param  string  $why  'asked' there, 'answered' there, the month 'itself' changed, or it is 'back' as it was
     */
    private function close(Finding $question, ?string $under, string $why = 'asked'): void
    {
        $words = ['month' => period_text($question->period), 'first' => period_text((string) $under), 'today' => local_time(now(), 'j F Y')];

        $question->forceFill(Finding::closedByTheConsole(match ($why) {
            'itself' => __('The books of :month itself changed as well, so it is asked about as a changed month. Closed by the console on :today, not by a person.', $words),
            'answered' => __('Nothing in the books of :month itself changed, only totals that count everything from the beginning. That change was answered under :first. Closed by the console on :today, not by a person.', $words),
            'back' => __('The totals of :month are as they were again. That is told under :first, where other months are asked about. Closed by the console on :today, not by a person.', $words),
            default => __('Nothing in the books of :month itself changed, only totals that count everything from the beginning. That change is asked about once, under :first. Closed by the console on :today, not by a person.', $words),
        }) + [
                'figures' => (array) $question->figures + ['asked_under' => $under ?? $question->period],
            ])->save();
    }
}
