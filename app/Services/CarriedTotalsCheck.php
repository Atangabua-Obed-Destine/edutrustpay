<?php

namespace App\Services;

use App\Findings\ChangedMonth;
use App\Findings\RuleContext;
use App\Findings\Rules\CarriedTotalsRule;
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
 * again, all of the school's closed months are looked at:
 *
 *   its own books changed as well         asked as a refiled month, as ever
 *   only carried totals changed           asked once, under the first such month
 *   the same change is told by a refiled
 *   month before it                       not asked again
 *   the first month arrives after others  the question moves to it
 *
 * What a person answered counts for every month as it stood then: a second late
 * payment is told from there, under the month it starts in.
 */
class CarriedTotalsCheck
{
    public const RULE = 'carried_totals';

    private const CHANGED = 'final_restated';

    private const TOTALS = ['collected', 'cash_share', 'cash_opening', 'cash_closing'];

    public function __construct(private FindingEngine $engine) {}

    /** After a month arrived, or its daybook. */
    public function around(PeriodReport $report): void
    {
        $closedBefore = $report->is_current && $report->status === 'final' && PeriodReport::withoutBodyScope()
            ->where('institution_id', $report->institution_id)->where('period', $report->period)
            ->where('sequence', '<', $report->sequence)->where('status', 'final')->exists();

        if ($closedBefore && $institution = Institution::withoutBodyScope()->find($report->institution_id)) {
            $this->look($institution);
        }
    }

    /** Every school with an open question about a changed month. For the migration that brought this in. */
    public function all(): void
    {
        Institution::withoutBodyScope()
            ->whereIn('id', Finding::withoutBodyScope()->open()->whereIn('rule', [self::CHANGED, self::RULE])->select('institution_id'))
            ->orderBy('id')->get()
            ->each(fn (Institution $institution) => $this->look($institution));
    }

    public function look(Institution $institution): void
    {
        if (in_array(false, [config('findings.rules.'.self::RULE.'.enabled', true), config('findings.rules.'.self::CHANGED.'.enabled', true)], true)) {
            return;
        }

        // Without the payloads: a school may hold years of months, each sent many times.
        $months = PeriodReport::withoutBodyScope()
            ->where('institution_id', $institution->id)
            ->orderBy('period')->orderBy('sequence')
            ->get(['id', 'institution_id', 'body_id', 'period', 'sequence', 'status', 'generated_at', 'received_at', ...self::TOTALS])
            ->groupBy('period');
        $questions = Finding::withoutBodyScope()->where('institution_id', $institution->id)->whereIn('rule', [self::CHANGED, self::RULE])->get();
        $changed = $questions->where('rule', self::CHANGED)->keyBy('period');
        $carried = $questions->where('rule', self::RULE)->keyBy('period');
        $answers = $this->answers($questions);

        $follow = collect();
        $under = [];
        $answered = [];

        foreach ($months as $period => $versions) {
            $report = $versions->last();

            // Closed once, or closed with the same totals each time.
            if ($report->status !== 'final' || $versions->where('status', 'final')->unique(fn ($v) => $this->totals($v))->count() < 2) {
                continue;
            }

            [$since, $answer] = $this->since($changed->get($period), $versions, $period, $answers, $months);

            // Still open as a refiled month, though the very change was answered under another.
            if ($answer !== null && $changed->get($period)?->isOpen() && $this->totals($since) === $this->totals($report)
                && ChangedMonth::onlyCarried(ChangedMonth::since($changed->get($period), $this->whole($report)), $this->whole($report))) {
                $answered[$period] = $answer;
            }

            if ($since === null || $this->totals($since) === $this->totals($report) || ! ChangedMonth::onlyCarried($this->whole($since), $this->whole($report))) {
                continue;
            }

            $shift = $this->shift($since, $report);
            // Does the question about an older month, whose own books changed, tell this very change?
            $teller = $changed->filter(fn (Finding $q) => $q->isOpen() && $q->period < $period && ! $follow->has($q->period) && ! isset($under[$q->period]))
                ->first(fn (Finding $q) => $this->isSameShift($this->told($months, $q->period, (array) $q->figures, last: true), $shift));

            $teller ? $under[$period] = $teller->period : $follow->put($period, (object) ['since' => $since, 'report' => $report, 'shift' => $shift]);
        }

        $first = $follow->keys()->first();
        // Asked already, and nobody answered: it stays where it is unless an older month turns out to have changed.
        $asked = $carried->filter(fn (Finding $q) => $q->isOpen() && ! isset($under[$q->period]) && ! ($changed->get($q->period)?->isOpen() && ! $follow->has($q->period)))->keys()->sort()->first();
        $at = min(array_filter([$first, $asked])  ?: [null]);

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
                $question->rule === self::CHANGED && isset($answered[$question->period]) => $this->close($question, $answered[$question->period], answered: true),
                // A refiled month is asked about as ever.
                $question->rule === self::CHANGED => null,
                (bool) $changed->get($question->period)?->isOpen() => $this->close($question, $question->period, itself: true),
                default => $this->close($question, $at),
            };
        }
    }

    /**
     * @param  Collection<string, object{since: PeriodReport, report: PeriodReport, shift: array}>  $follow
     */
    private function ask(Institution $institution, string $at, Collection $follow, Collection $months, Collection $changed, Collection $carried): void
    {
        // As it was again, while later months are not: those are told of.
        $month = $follow->get($at) ?? $follow->first() ?? (object) ['since' => $months[$at]->last(), 'report' => $months[$at]->last(), 'shift' => null];
        $since = $this->whole($month->since);
        $report = $since->is($month->report) ? $since : ChangedMonth::firstLike($since, $this->whole($month->report));
        $later = $follow->filter(fn ($m, $period) => $period > $month->report->period);
        $question = $carried->get($at);

        // Asked as a refiled month before the console could tell: the same question, in other words.
        if ($question === null && $changed->get($at)?->isOpen()) {
            $question = $changed->pull($at);
            $question->forceFill(['rule' => self::RULE])->saveQuietly();
        }

        // Changed back: told from the version it was asked about.
        if ($month->shift === null && isset($question->figures['previous_sequence'])) {
            $since = $this->whole($months[$at]->firstWhere('sequence', $question->figures['previous_sequence']) ?? $month->since);
        }

        $further = [];
        $before = $month->shift;
        foreach ($later as $period => $one) {
            if ($one->shift['money'] !== $before['money']) {
                $further[$period] = number_format($one->shift['money'], 2, '.', '');
            }
            $before = $one->shift;
        }

        $draft = (new CarriedTotalsRule($later->count(), $further, $month->report->period === $at ? null : $at))
            ->evaluate(new RuleContext($institution, $report, collect(), since: $since, asked: $question));

        $told = $question?->isOpen() ? [$question->title, $question->explanation, $question->figures] : null;

        if ($told != [$draft->title, $draft->explanation, $draft->figures]) {
            $this->engine->raise($institution, $draft, $this->whole($months[$at]->last()));
        }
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
            $stood = ChangedMonth::standing($versions, $answer->at);

            if ($stood === null || $stood->sequence <= $since->sequence || $this->totals($stood) === $this->totals($since)) {
                continue;
            }

            $covers = $answer->rule === self::RULE
                || ($answer->period < $period && $this->isSameShift($this->told($months, $answer->period, $answer->figures), $this->shift($since, $stood)));

            if ($covers && ChangedMonth::onlyCarried($this->whole($since), $this->whole($stood))) {
                $since = $stood;
                $under = $answer->period;
            }
        }

        return [$since, $under];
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

            return $given->filter(fn ($one) => $one[0] !== null)
                ->map(fn ($one) => (object) ['period' => $q->period, 'rule' => $q->rule, 'at' => Carbon::parse($one[0]), 'figures' => (array) $one[1]]);
        })->sortBy(fn ($answer) => $answer->at->getTimestamp())->values();
    }

    /** The change a question told of, from its two versions; up to the one that stands now if asked. */
    private function told(Collection $months, string $period, array $figures, bool $last = false): ?array
    {
        $versions = $months->get($period, collect());
        $before = $versions->firstWhere('sequence', $figures['previous_sequence'] ?? 0);
        $after = $last ? $versions->last() : $versions->firstWhere('sequence', $figures['new_sequence'] ?? 0);

        return $before && $after ? $this->shift($before, $after) : null;
    }

    /** @return array{collected: float, cash: float, share: bool, money: float} */
    private function shift(PeriodReport $before, PeriodReport $after): array
    {
        $by = fn (string $column) => $before->{$column} === null || $after->{$column} === null ? 0.0 : round((float) $after->{$column} - (float) $before->{$column}, 2);
        $collected = $by('collected');
        // What it ends with: the month after it starts with that.
        $cash = $by('cash_closing');

        return ['collected' => $collected, 'cash' => $cash, 'share' => $before->cash_share !== $after->cash_share, 'money' => $collected ?: $cash];
    }

    private function isSameShift(?array $told, array $shift): bool
    {
        return $told !== null && $told['collected'] === $shift['collected'] && $told['cash'] === $shift['cash']
            && ($shift['money'] != 0.0 || ($told['share'] && $shift['share']));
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

    /** Nobody decided this, so nobody is named. */
    private function close(Finding $question, string $under, bool $itself = false, bool $answered = false): void
    {
        $words = ['month' => period_text($question->period), 'first' => period_text($under), 'today' => local_time(now(), 'j F Y')];

        $question->forceFill(Finding::closedByTheConsole(match (true) {
            $itself => __('The books of :month itself changed as well, so it is asked about as a changed month. Closed by the console on :today, not by a person.', $words),
            $answered => __('Nothing in the books of :month itself changed, only totals that count everything from the beginning. That change was answered under :first. Closed by the console on :today, not by a person.', $words),
            default => __('Nothing in the books of :month itself changed, only totals that count everything from the beginning. That change is asked about once, under :first. Closed by the console on :today, not by a person.', $words),
        }) + [
                'figures' => (array) $question->figures + ['asked_under' => $under],
            ])->save();
    }
}
