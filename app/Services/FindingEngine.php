<?php

namespace App\Services;

use App\Findings\ChangedMonth;
use App\Findings\FindingDraft;
use App\Findings\Rule;
use App\Findings\RuleContext;
use App\Models\AuditLog;
use App\Models\Finding;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Models\SyncEvent;
use App\Support\EventText;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Runs the controls and turns what they say into Findings.
 *
 * Rules stay pure — a report in, a draft out — and every decision about
 * persistence lives here, so there is one place to reason about the question
 * that actually matters:
 *
 *   WHEN IS SOMETHING A NEW FINDING, AND WHEN IS IT THE SAME ONE STILL TRUE?
 *
 * Getting that wrong in either direction ruins the feature. Raise a fresh
 * finding every night and the console fills with duplicates until nobody reads
 * it. Never raise a second one and a condition that recurs months later hides
 * behind a note somebody wrote in March.
 *
 * The answer here is (institution, period, rule): the same control firing about
 * the same month is one finding, and its occurrence count and last_seen_at
 * advance. The same control about a DIFFERENT month is a new finding, because it
 * is a new fact about a different set of figures.
 *
 * An ANSWER is about the figures the person saw. The same facts seen again never
 * reopen it. A later version of the month that really changes them does: the
 * question is asked again with the new figures, and the earlier answer is kept
 * beside it (findings.earlier_answers).
 */
class FindingEngine
{
    /** How an answered question about a month tells that its facts changed. */
    private const FACTS = [
        // The answer explains the difference. Both months can move and leave it as it was.
        'opening_cash_gap' => ['gap'],
        // The money of the whole daybook, day by day.
        'daybook_changed' => ['money_hash'],
    ];

    /**
     * Questions about how much or how many: [the figure, how many times as much
     * it must become to be asked again]. A month still running is sent again
     * most nights with figures a little different; asking again each time would
     * overwrite a person's answer with noise.
     */
    private const ASK_AGAIN_FROM = [
        'backdated_entries' => ['backdated_entries', 1.25],
        'unposted_backlog' => ['unposted_count', 1.25],
        'unbalanced_ledger' => ['difference', 1.25],
        'collection_gap' => ['shortfall', 1.25],
        'cash_share_high' => ['cash_share', 1.25],
        'cash_shortfall' => ['shortfall_value', 1.25],
        'expired_stock' => ['expired_value', 1.25],
        'insurer_arrears' => ['over_90_days', 1.25],
        'voided_receipts' => ['voided_value', 1.25],
        'essential_stockout' => ['drugs_out', 1.25],
        'after_hours_files' => ['after_hours_files', 1.25],
        'caesarean_rate' => ['caesareans', 1.25],
        'notifiable_disease' => ['notifiable_cases', 1.25],
        // Every further death is a new question.
        'maternal_death' => ['maternal_deaths', 1.0001],
    ];

    /**
     * Of those, the ones about something with a name. What was answered about
     * cholera says nothing of measles, however few the cases.
     */
    private const ASK_AGAIN_FOR_ANOTHER = ['notifiable_disease' => 'diseases', 'essential_stockout' => 'drugs'];

    /**
     * Questions worded from the figures of one month alone: [rule => the figure it
     * was asked for]. Those already open can be told in new words from the very
     * version they were asked about (tellAgain()).
     */
    private const TOLD_FROM_ONE_MONTH = [
        \App\Findings\Rules\CollectionGapRule::class => 'collection_rate',
        \App\Findings\Rules\CashShareHighRule::class => 'cash_share',
        \App\Findings\Rules\BackdatedEntriesRule::class => 'backdated_entries',
        \App\Findings\Rules\VoidedReceiptsRule::class => 'voided_value',
        \App\Findings\Rules\CaesareanRateRule::class => 'caesareans',
        \App\Findings\Rules\MaternalDeathRule::class => 'maternal_deaths',
        // Their words stay; the names of the diseases and the drugs come into the figures.
        \App\Findings\Rules\NotifiableDiseaseRule::class => 'notifiable_cases',
        \App\Findings\Rules\EssentialStockoutRule::class => 'drugs_out',
    ];

    /** Which version or limit, not what the month says: a change here is no change of fact. */
    private const NOT_A_FACT = ['previous_sequence', 'new_sequence', 'days_between', 'threshold', 'threshold_days', 'minimum_rate'];

    /**
     * Rules that run when a report arrives.
     *
     * @var array<int, class-string<Rule>>
     */
    private const REPORT_RULES = [
        \App\Findings\Rules\FinalRestatedRule::class,
        \App\Findings\Rules\UnbalancedLedgerRule::class,
        \App\Findings\Rules\BackdatedEntriesRule::class,
        \App\Findings\Rules\UnpostedBacklogRule::class,
        \App\Findings\Rules\CollectionGapRule::class,
        \App\Findings\Rules\CashShareHighRule::class,
        \App\Findings\Rules\OpeningCashRule::class,
        // Health facilities (contract 1.5). Each says nothing about a school.
        \App\Findings\Rules\NotifiableDiseaseRule::class,
        \App\Findings\Rules\MaternalDeathRule::class,
        \App\Findings\Rules\CashShortfallRule::class,
        \App\Findings\Rules\EssentialStockoutRule::class,
        \App\Findings\Rules\ExpiredStockRule::class,
        \App\Findings\Rules\InsurerArrearsRule::class,
        \App\Findings\Rules\VoidedReceiptsRule::class,
        \App\Findings\Rules\CaesareanRateRule::class,
        \App\Findings\Rules\AfterHoursFilesRule::class,
    ];

    /**
     * Rules that run on a schedule, about what has NOT arrived.
     *
     * @var array<int, class-string<Rule>>
     */
    private const SWEEP_RULES = [
        \App\Findings\Rules\NotReportingRule::class,
    ];

    /**
     * Evaluate every report-stage rule against a newly processed report.
     *
     * @param  array<int, class-string<Rule>>|null  $rules  only these, for a month whose neighbour changed
     * @return Collection<int, Finding>
     */
    public function evaluateReport(PeriodReport $report, ?array $rules = null): Collection
    {
        $institution = $report->institution
            ?? Institution::withoutBodyScope()->find($report->institution_id);

        if (! $institution) {
            return collect();
        }

        /*
         * Not the version that stands: an older one that came late, or one with a
         * later one behind it that is still to be read. The questions are about the
         * figures that stand. But whether the month changed can show only now, so
         * that is looked at again for the last version that was read.
         */
        if (! $report->is_current) {
            $read = PeriodReport::withoutBodyScope()
                ->where('institution_id', $report->institution_id)->where('period', $report->period)
                ->where(fn ($q) => $q->whereNotNull('processed_at')->orWhere('id', $report->id))->orderByDesc('sequence')->first();

            return $read ? $this->run(array_intersect([\App\Findings\Rules\FinalRestatedRule::class], $rules ?? self::REPORT_RULES), $institution, $read, collect(), again: true) : collect();
        }

        $history = PeriodReport::withoutBodyScope()
            ->where('institution_id', $institution->id)
            ->where('is_current', true)
            ->where('period', '<', $report->period)
            ->orderByDesc('period')
            ->limit(6)
            ->get();

        return $this->run($rules ?? self::REPORT_RULES, $institution, $report, $history);
    }

    /**
     * Evaluate the time-based rules across every active institution.
     *
     * @return Collection<int, Finding>
     */
    public function sweep(): Collection
    {
        $found = collect();

        Institution::withoutBodyScope()
            ->with('body')
            ->where('is_active', true)
            ->chunkById(100, function (Collection $institutions) use ($found) {
                foreach ($institutions as $institution) {
                    $found->push(...$this->run(self::SWEEP_RULES, $institution, null, collect()));

                    $this->clearRecoveredSilence($institution);
                }
            });

        // One switched off with the question still open: it is no longer expected to send.
        Institution::withoutBodyScope()
            ->with('body')
            ->where('is_active', false)
            ->whereIn('id', Finding::withoutBodyScope()->open()->where('rule', 'not_reporting')->select('institution_id'))
            ->get()
            ->each(fn (Institution $institution) => $this->clearRecoveredSilence($institution));

        return $found;
    }

    /** Put a question on record that was not worked out from a report (DaybookCheck), by the same way as every other. */
    public function raise(Institution $institution, FindingDraft $draft, ?PeriodReport $report): Finding
    {
        return $this->record($institution, $draft, $report, (array) config('findings.rules.'.$draft->rule, []));
    }

    /**
     * The same open question, in the words of today: what else came since can
     * make one of its sentences untrue. Not noticed once more, and left alone
     * when somebody is answering it at this very moment.
     */
    public function reword(Finding $question, FindingDraft $draft): void
    {
        if ($question->title !== $draft->title || $question->explanation !== $draft->explanation) {
            $question->whileOpen(fn (Finding $held) => $this->word($held, $draft, (array) config('findings.rules.'.$draft->rule, [])));
        }
    }

    /**
     * Look at every question about a changed month again, against the version
     * that stands now. For the migration that brought this in: one answered for
     * figures that changed since is asked again, and one still open tells the
     * whole change, not the last step of it. From then on both happen as a month
     * arrives. Doing it twice changes nothing.
     *
     * @return int  how many answered questions were asked again
     */
    public function askAgainWhereChangedSinceTheAnswer(): int
    {
        $asked = 0;

        foreach (Finding::withoutBodyScope()->where('rule', 'final_restated')->whereNotNull('period')->orderBy('id')->pluck('id') as $id) {
            $finding = Finding::withoutBodyScope()->find($id);
            $answered = ! $finding->isOpen();

            $report = PeriodReport::withoutBodyScope()->with('institution')
                ->where('institution_id', $finding->institution_id)->where('period', $finding->period)->where('is_current', true)->first();

            if ($report?->institution) {
                $this->run([\App\Findings\Rules\FinalRestatedRule::class], $report->institution, $report, collect());
                $asked += $answered && $finding->refresh()->isOpen() ? 1 : 0;
            }
        }

        return $asked;
    }

    /**
     * Tell the questions still open in the words of today: a changed month, with
     * its days, and those that give a share. For a migration: the figures are
     * those each was asked for, so whom was asked, when it was noticed and how
     * often stay as they are.
     *
     * @return int  how many read otherwise now
     */
    public function tellAgain(): int
    {
        $told = 0;
        $rule = new \App\Findings\Rules\FinalRestatedRule;
        $config = (array) config('findings.rules.'.$rule->code(), []);

        foreach ($this->openAbout($rule) as $question) {
            $report = PeriodReport::withoutBodyScope()->with('institution')
                ->where('institution_id', $question->institution_id)->where('period', $question->period)->where('is_current', true)->first();
            $since = $report?->institution ? ChangedMonth::since($question, $report) : null;

            $told += $this->word($question, $since ? $rule->evaluate(new RuleContext($report->institution, $report, collect(), $config, $since, $question)) : null, $config);
        }

        foreach (self::TOLD_FROM_ONE_MONTH as $class => $figure) {
            $rule = new $class;
            $config = (array) config('findings.rules.'.$rule->code(), []);

            foreach ($this->openAbout($rule) as $question) {
                $draft = $this->draftOfItsFigures($question, $rule, $config, $figure);

                // Of other figures than it was asked for: left as it is.
                if ($draft !== null) {
                    $told += $this->word($question, $draft, $config);
                }
            }
        }

        return $told;
    }

    /**
     * What the rule says of the very figures a question was asked for.
     *
     * An older console brought the figures of an open question up to date when the
     * month came again, and left its title and its link to the report as they were.
     * So the figures can be those of the report it is linked to, or of the version
     * that stands now. Null when they are of neither.
     *
     * @param  array<string, mixed>  $config
     */
    private function draftOfItsFigures(Finding $question, Rule $rule, array $config, string $figure): ?FindingDraft
    {
        $institution = Institution::withoutBodyScope()->find($question->institution_id);
        $asked = (array) $question->figures;
        // The rise it was asked for, whatever arrived of the earlier months since (a hair
        // more, so that taking it off and working it out again does not lose it).
        $earlier = isset($asked['rise_from_earlier']) ? collect([(object) ['cash_share' => (float) ($asked['cash_share'] ?? 0) - (float) $asked['rise_from_earlier'] - 0.000001]]) : collect();
        $reports = [
            $question->periodReport()->withoutGlobalScopes()->first(),
            PeriodReport::withoutBodyScope()->where('institution_id', $question->institution_id)->where('period', $question->period)->where('is_current', true)->first(),
        ];

        foreach ($institution ? array_filter($reports) : [] as $report) {
            $draft = $rule->evaluate(new RuleContext($institution, $report, $earlier, $config));

            if ($draft && $this->plain($asked[$figure] ?? null) === $this->plain($draft->figures[$figure] ?? null)) {
                return $draft;
            }
        }

        return null;
    }

    /** @return \Generator<int, Finding> */
    private function openAbout(Rule $rule): \Generator
    {
        foreach (Finding::withoutBodyScope()->open()->where('rule', $rule->code())->whereNotNull('period')->orderBy('id')->pluck('id') as $id) {
            yield Finding::withoutBodyScope()->find($id);
        }
    }

    /**
     * New words for an open question, and nothing else of it.
     *
     * @param  array<string, mixed>  $config
     * @return int  1 when it reads otherwise now
     */
    private function word(Finding $question, ?FindingDraft $draft, array $config): int
    {
        if ($draft === null) {
            return 0;
        }

        $question->forceFill(['severity' => $config['severity'] ?? $draft->severity, 'title' => $draft->title, 'explanation' => $draft->explanation]);

        // The database may give the figures back in another order: that is no change.
        if ($draft->figures != $question->figures) {
            $question->figures = $draft->figures;
        }

        return $question->isDirty() ? (int) $question->saveQuietly() : 0;
    }

    /**
     * @param  array<int, class-string<Rule>>  $rules
     * @param  Collection<int, PeriodReport>  $history
     * @param  bool  $again  an earlier version came late: the same question can read otherwise now
     * @return Collection<int, Finding>
     */
    private function run(array $rules, Institution $institution, ?PeriodReport $report, Collection $history, bool $again = false): Collection
    {
        $raised = collect();

        foreach ($rules as $class) {
            /** @var Rule $rule */
            $rule = new $class();
            $config = (array) config('findings.rules.'.$rule->code(), []);

            // A rule can be switched off entirely. Thresholds are a governance
            // decision and will be argued about; a bursary head who cannot
            // change one without a deployment stops trusting the finding.
            if (($config['enabled'] ?? true) === false) {
                continue;
            }

            $context = new RuleContext($institution, $report, $history, $config);

            // What a changed month is compared with depends on what was asked and answered before.
            if ($report && $rule instanceof \App\Findings\Rules\FinalRestatedRule) {
                $context->asked = $this->existing($institution, $rule->code(), $report->period);
                $context->since = ChangedMonth::since($context->asked, $report);

                if ($context->since === null || (! $again && ChangedMonth::isTold($context->asked, $context->since, $report))) {
                    continue;
                }
            }

            $draft = $rule->evaluate($context);

            if ($draft === null) {
                continue;
            }

            $raised->push($this->record($institution, $draft, $report, $config));
        }

        return $raised;
    }

    /**
     * The question already on record about this month (or, without one, about this silence).
     *
     * Matched with an explicit whereNull for a period-less rule.
     *
     * MySQL treats NULLs as distinct in a unique index, so the database
     * constraint does NOT stop duplicate `not_reporting` rows — this is the
     * code that has to. Without it the nightly sweep would create a new
     * finding every night for every silent institution.
     */
    private function existing(Institution $institution, string $rule, ?string $period, bool $hold = false): ?Finding
    {
        return Finding::withoutBodyScope()
            ->when($hold, fn ($q) => $q->lockForUpdate())
            ->where('institution_id', $institution->id)
            ->where('rule', $rule)
            ->when($period === null,
                fn ($q) => $q->whereNull('period'),
                fn ($q) => $q->where('period', $period)
            )
            // A second silence is a question of its own, so there can be several.
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function record(Institution $institution, FindingDraft $draft, ?PeriodReport $report, array $config): Finding
    {
        // Held until it is written: somebody may be answering it at this very moment.
        return DB::transaction(fn () => $this->recordHeld($institution, $draft, $report, $config), 3);
    }

    /** @param  array<string, mixed>  $config */
    private function recordHeld(Institution $institution, FindingDraft $draft, ?PeriodReport $report, array $config): Finding
    {
        $existing = $this->existing($institution, $draft->rule, $draft->period, hold: true);

        /*
         * A silence is asked about anew when it is another one (a report came
         * since the answer), and also when nobody answered: the console closed
         * the question because the school was switched off, was being moved or
         * had more days to report, and now it is expected to report again and
         * has not. What a person answered stands for as long as that silence lasts.
         */
        if ($existing && $draft->rule === 'not_reporting' && ! $existing->isOpen()
            && ($existing->wasClosedByTheConsole() || $this->isAnotherSilence($institution, $existing, $draft))) {
            $existing = null;
        }

        $severity = $config['severity'] ?? $draft->severity;

        if ($existing) {
            /*
             * The condition is still true.
             *
             * A finding somebody has already answered is NOT reopened for the
             * same facts. That would overwrite a human decision with a machine's
             * opinion every night, which is the fastest way to teach people to
             * ignore the console. last_seen_at still advances, so the console can
             * show that an answered condition has not gone away. When a later
             * version changed the figures he answered for, it is asked again.
             */
            $seen = ['last_seen_at' => now(), 'occurrences' => $existing->occurrences + 1];
            // The title moves with the text: "No report for 2 days" over a text saying 42 is two answers to one question.
            $facts = [
                'severity' => $severity,
                'title' => $draft->title,
                'explanation' => $draft->explanation,
                'figures' => $draft->figures,
                'period_report_id' => $report?->id ?? $existing->period_report_id,
            ];

            if ($existing->isOpen()) {
                // The school was asked about other figures than these: nobody has asked about them yet.
                $askedOfOthers = $existing->awaiting_reply && $this->factsChanged($existing, $draft, $severity, stillOpen: true);
                $asked = ['asked' => $existing->asked_who, 'asked_at' => $existing->asked_at?->toDateTimeString(), 'reply_by' => $existing->reply_by?->format('Y-m-d'), 'note' => $existing->asked_note];

                $existing->forceFill($seen + $facts + ($askedOfOthers ? Finding::NOBODY_ASKED : []))->saveQuietly();

                if ($askedOfOthers) {
                    AuditLog::log('finding.changed_since_asked', Finding::class, $existing->id, $asked, [
                        'rule' => $existing->rule,
                        'institution_id' => $existing->institution_id,
                        'period' => $existing->period,
                    ], $existing->body_id);
                }
            } elseif ($this->factsChanged($existing, $draft, $severity)) {
                $this->askAgain($existing, $seen + $facts);
            } else {
                $existing->forceFill($seen)->saveQuietly();
            }

            return $existing;
        }

        return Finding::withoutBodyScope()->create([
            'body_id' => $institution->body_id,
            'institution_id' => $institution->id,
            'period' => $draft->period,
            'period_report_id' => $report?->id,
            'rule' => $draft->rule,
            'severity' => $severity,
            'title' => $draft->title,
            // Stored, not generated at render time: a restated period rewrites
            // the figures underneath, and a finding that silently rewords itself
            // afterwards is worthless in an audit.
            'explanation' => $draft->explanation,
            'figures' => $draft->figures,
            'status' => Finding::OPEN,
            'first_detected_at' => now(),
            'last_seen_at' => now(),
            'occurrences' => 1,
        ]);
    }

    /**
     * Did a later version really change what the answer, or what was asked, was about?
     */
    private function factsChanged(Finding $answered, FindingDraft $draft, string $severity, bool $stillOpen = false): bool
    {
        // About silence, not about a month's figures: see isAnotherSilence().
        if ($draft->period === null) {
            return false;
        }

        // Compared with the very version that was answered for (ChangedMonth), so
        // the rule speaks only when the month really differs from it.
        if ($draft->rule === 'final_restated' && ! $stillOpen) {
            return true;
        }

        // Two sets of figures: told in other words they are the same matter, and
        // when either is another, nobody was asked about it, whatever it is called.
        if ($draft->rule === 'final_restated' && isset($answered->figures['new_sequence'])) {
            return ! ChangedMonth::tellsTheSame($answered, $draft);
        }

        $before = (array) $answered->figures;
        $after = $draft->figures;

        // One still open is told again also when only its words are new. What the
        // school was asked about is another matter only when the change is another.
        if ($draft->rule === 'final_restated') {
            unset($before['previous_format'], $before['new_format'], $after['previous_format'], $after['new_format']);

            foreach (['previous_ledger_hash', 'new_ledger_hash'] as $hash) {
                if (! isset($before[$hash], $after[$hash])) {
                    unset($before[$hash], $after[$hash]);
                }
            }
        }

        if (isset(self::ASK_AGAIN_FROM[$draft->rule])) {
            [$figure, $times] = self::ASK_AGAIN_FROM[$draft->rule];
            $was = abs((float) ($before[$figure] ?? 0));
            $is = abs((float) ($after[$figure] ?? 0));

            return ($is > $was && $is >= $was * $times) || $this->namesAnother($answered, $draft);
        }

        $facts = self::FACTS[$draft->rule]
            ?? array_diff(array_unique(array_merge(array_keys($before), array_keys($after))), self::NOT_A_FACT);

        foreach ($facts as $fact) {
            if ($this->plain($before[$fact] ?? null) !== $this->plain($after[$fact] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /** Is there a disease, or a drug, that no answer about this month was about? */
    private function namesAnother(Finding $answered, FindingDraft $draft): bool
    {
        $names = self::ASK_AGAIN_FOR_ANOTHER[$draft->rule] ?? null;

        // Asked before the names were kept: nobody can tell.
        if ($names === null || ! isset($answered->figures[$names])) {
            return false;
        }

        $known = collect((array) $answered->earlier_answers)->flatMap(fn (array $earlier) => $earlier['figures'][$names] ?? [])
            ->merge($answered->figures[$names])->map(fn ($name) => mb_strtolower(trim((string) $name)));

        return collect($draft->figures[$names] ?? [])->contains(fn ($name) => ! $known->contains(mb_strtolower(trim((string) $name))));
    }

    /** "637080.00", 637080 and "637 080" are one amount. */
    private function plain(mixed $value): string
    {
        return is_numeric($value) ? number_format((float) $value, 4, '.', '') : json_encode($value);
    }

    /**
     * Open an answered question again, keeping the answer it had.
     *
     * @param  array<string, mixed>  $facts
     */
    private function askAgain(Finding $finding, array $facts): void
    {
        $answer = [
            'status' => $finding->status,
            'note' => $finding->resolution_note,
            'by' => $finding->resolver?->name,
            'by_id' => $finding->resolved_by,
            'at' => $finding->resolved_at?->toDateTimeString(),
            'asked' => $finding->asked_who,
            // What he was looking at when he answered.
            'title' => $finding->title,
            'explanation' => $finding->explanation,
            'figures' => $finding->figures,
        ];

        $finding->forceFill($facts + [
            'status' => Finding::OPEN,
            'resolved_by' => null,
            'resolved_at' => null,
            'resolution_note' => null,
            'earlier_answers' => array_merge((array) $finding->earlier_answers, [$answer]),
            // Nobody at the school has been asked about the new figures yet.
        ] + Finding::NOBODY_ASKED)->saveQuietly();

        AuditLog::log('finding.asked_again', Finding::class, $finding->id, ['status' => $answer['status'], 'note' => $answer['note']], [
            'rule' => $finding->rule,
            'institution_id' => $finding->institution_id,
            'period' => $finding->period,
        ], $finding->body_id);
    }

    /** Has it sent a report since this silence was answered? A shop: has anything been heard from it? */
    private function isAnotherSilence(Institution $institution, Finding $answered, FindingDraft $draft): bool
    {
        $last = fn (?array $figures) => $institution->reportsMonthly()
            ? ($figures['last_report_at'] ?? null)
            : max($figures['last_report_at'] ?? '', $figures['last_heartbeat_at'] ?? '');

        return $last($answered->figures) !== $last($draft->figures);
    }

    /**
     * An institution that has started reporting again.
     *
     * Answering this one automatically is defensible where it would not be for
     * any other rule: the condition was "no report comes", and a report answers
     * it completely. Leaving it open would mean the console accumulates findings
     * about problems that fixed themselves, which is how a findings list becomes
     * wallpaper.
     *
     * The episode is NOT erased — the finding stays with its dates, its
     * occurrence count and an explicit note saying reporting resumed, and a
     * SyncEvent records the recovery. Nothing is deleted where money is
     * concerned; it is answered, and the answer says who answered it.
     */
    private function clearRecoveredSilence(Institution $institution): void
    {
        if ($institution->isSilent()) {
            return;
        }

        $open = Finding::withoutBodyScope()
            ->where('institution_id', $institution->id)
            ->where('rule', 'not_reporting')
            ->whereNull('period')
            ->open()
            ->orderByDesc('id')
            ->first();

        if (! $open) {
            return;
        }

        $close = fn (string $note) => $open->whileOpen(fn (Finding $held) => $held->forceFill(Finding::closedByTheConsole($note.' '.__('Closed by the console, not by a person.')))->saveQuietly());

        // What it had last sent when the question was raised, and what it has sent now.
        $before = isset($open->figures['last_report_at']) ? Carbon::parse($open->figures['last_report_at']) : null;
        $now = $institution->reportsMonthly() ? $institution->last_report_at : $institution->inTouchAt();

        // No report came: it is not expected to send any more, or the threshold was changed.
        if ($now === null || $now->lessThanOrEqualTo($before ?? $open->first_detected_at)) {
            $close(match (true) {
                $institution->is_active === false => __('It was switched off, so it is not expected to send reports.'),
                ! $institution->isLive() => __('It is being migrated and is not checked until :date.', ['date' => $institution->live_from->translatedFormat('j F Y')]),
                default => __('It is no longer past the number of days after which a question is raised.'),
            });

            return;
        }

        $from = $before ?? $institution->created_at ?? $open->first_detected_at;
        // Whole days: diffInDays() gives a fraction.
        $days = max(1, (int) $from->diffInDays($now));

        $close(trans_choice('{1}A report came on :date, after 1 day without one.|[2,*]A report came on :date, after :count days without one.', $days, ['date' => local_time($now, 'j F Y'), 'count' => $days])
            .' '.($institution->last_period_received ? __('The latest month received is :month.', ['month' => period_text($institution->last_period_received)]) : ''));

        SyncEvent::record(
            $institution->id,
            SyncEvent::RECOVERED,
            $institution->last_period_received,
            EventText::resumed($days)
        );
    }
}
