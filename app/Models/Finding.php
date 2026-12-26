<?php

namespace App\Models;

use App\Findings\MonthChanges;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBody;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * A control that fired (brief §11).
 *
 * "A control that only writes to a log is not a control." So a Finding has a
 * lifecycle, an owner and an explanation someone without an accounting
 * background can read — not a severity code and a stack of numbers.
 *
 * There is no `dismissed` status on purpose. A finding is answered, never made
 * to disappear: `explained` records that someone gave a reason, `accepted`
 * records that the body saw it and chose to live with it. Both keep the finding
 * and the name of whoever decided. Nothing is deleted where money is concerned.
 */
class Finding extends Model
{
    /**
     * Collapse findings into one entry per institution and control.
     *
     * A control that fires every month produces one finding per month, correctly,
     * since each month can be answered separately. Read as a flat list it buried
     * everything else: 24 near-identical cards pushed the money off the first
     * screen, and a limit of 8 hid the second school entirely.
     *
     * @param  iterable<int, self>  $findings
     * @return \Illuminate\Support\Collection<int, object>
     */
    public static function grouped(iterable $findings): \Illuminate\Support\Collection
    {
        $rank = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];

        return collect($findings)
            ->groupBy(fn (self $f) => $f->institution_id.'|'.$f->rule)
            ->map(function ($group) use ($rank) {
                // Silences have no month and there can be several: the latest first.
                $ordered = $group->sortByDesc(fn (self $f) => $f->period.'|'.str_pad((string) $f->id, 12, '0', STR_PAD_LEFT))->values();
                $open = $ordered->filter(fn (self $f) => $f->isOpen());

                return (object) [
                    'latest' => $ordered->first(),
                    'findings' => $ordered,
                    'severity' => $ordered->sortBy(fn (self $f) => $rank[$f->severity] ?? 9)->first()->severity,
                    // Asked about, all of it: one month nobody has raised yet keeps the question new.
                    'waiting' => $open->isNotEmpty() && $open->every(fn (self $f) => $f->isWaiting()),
                    'overdue' => $open->contains(fn (self $f) => $f->isReplyOverdue()),
                ];
            })
            ->sortBy(fn ($g) => ($rank[$g->severity] ?? 9).'|'.$g->latest->institution?->name)
            ->values();
    }

    use Auditable;
    use BelongsToBody;

    /**
     * Rules about money: the books, cash, fees, insurers and billing. Shown
     * only to those given "See the money" (finance.view), like the rest of it.
     */
    public const MONEY_RULES = [
        'unbalanced_ledger', 'backdated_entries', 'unposted_backlog', 'collection_gap', 'cash_share_high',
        'opening_cash_gap',
        // They say by how much the surplus, or the money in the daybook, moved.
        'final_restated', 'daybook_changed',
        'cash_shortfall', 'expired_stock', 'insurer_arrears', 'voided_receipts', 'after_hours_files',
    ];

    /**
     * How many open questions the person reading may not see, because they are
     * about money and he has no "See the money" (finance.view). Counted the way
     * the pages list them: one for each kind of question at each institution.
     *
     * A page that hides something says so with this number and nothing else, so
     * nobody reads "nothing to look into" about a school that has open questions.
     * Only institutions this person may open are counted, and one that is given
     * narrows it further. 0 for whoever sees the money, and outside a request.
     */
    public static function hiddenOpenCount(?int $institutionId = null): int
    {
        if (! auth()->check() || auth()->user()->can('finance.view')) {
            return 0;
        }

        return static::hiddenOpen()
            ->when($institutionId !== null, fn ($q) => $q->where('institution_id', $institutionId))
            ->toBase()
            ->distinct()
            ->get(['institution_id', 'rule'])
            ->count();
    }

    /**
     * The same for each of these institutions, in one question to the database.
     *
     * @param  iterable<int, int>  $institutionIds
     * @return \Illuminate\Support\Collection<int, int>  institution id => how many; one with none is not in it
     */
    public static function hiddenOpenCounts(iterable $institutionIds): \Illuminate\Support\Collection
    {
        if (! auth()->check() || auth()->user()->can('finance.view')) {
            return collect();
        }

        return static::hiddenOpen()
            ->whereIn('institution_id', collect($institutionIds))
            ->toBase()
            ->distinct()
            ->get(['institution_id', 'rule'])
            ->countBy('institution_id');
    }

    /** The open questions about money at the institutions this person may open. */
    private static function hiddenOpen(): Builder
    {
        return static::withoutBodyScope()
            ->open()
            ->whereIn('rule', self::MONEY_RULES)
            // Institution still goes through the body scope: his body, his school, his panel.
            ->whereIn('institution_id', Institution::query()->select('id'));
    }

    public const OPEN = 'open';

    public const EXPLAINED = 'explained';

    public const ACCEPTED = 'accepted';

    /** Severity, most serious first. Used to order the console's findings list. */
    public const SEVERITIES = ['critical', 'high', 'medium', 'low'];

    protected $fillable = [
        'body_id', 'institution_id', 'period', 'period_report_id',
        'rule', 'severity', 'title', 'explanation', 'figures', 'status',
        'resolved_by', 'resolved_at', 'resolution_note',
        'awaiting_reply', 'asked_who', 'asked_note', 'asked_at', 'asked_by', 'reply_by',
        'first_detected_at', 'last_seen_at', 'occurrences',
    ];

    /** A question just raised has not been put to anybody. */
    protected $attributes = ['awaiting_reply' => false];

    /**
     * The same for one that comes back with other figures: whoever was asked
     * was asked about the earlier ones. The record of who did what keeps it.
     */
    public const NOBODY_ASKED = ['awaiting_reply' => false, 'asked_who' => null, 'asked_note' => null, 'asked_at' => null, 'asked_by' => null, 'reply_by' => null];

    /**
     * What closing a question by itself changes: the figures answered it, so no
     * person is named and no reply is awaited. Whom was asked, and when, stays.
     *
     * @return array<string, mixed>
     */
    public static function closedByTheConsole(string $note): array
    {
        return [
            'status' => self::EXPLAINED,
            'resolved_at' => now(),
            // Deliberately null: no person decided this, and attributing it to
            // one would be a small lie in the audit trail.
            'resolved_by' => null,
            'resolution_note' => $note,
            'awaiting_reply' => false,
            'reply_by' => null,
        ];
    }

    /**
     * Do this to the question if it is open at this very moment. It was read a
     * moment ago, and somebody may have answered it since: what a person wrote is
     * never written over by the console.
     *
     * @param  \Closure(self): mixed  $do
     */
    public function whileOpen(\Closure $do): bool
    {
        return DB::transaction(function () use ($do) {
            $held = self::withoutBodyScope()->lockForUpdate()->find($this->getKey());

            if (! $held?->isOpen()) {
                return false;
            }

            $do($held);

            return true;
        }, 3);
    }

    /** Closed by the console, not answered by a person. */
    public function wasClosedByTheConsole(): bool
    {
        return $this->status === self::EXPLAINED && $this->resolved_by === null;
    }

    /** How many questions about money stay hidden (see hiddenOpenCount) in one month of one institution, for that month's own page. */
    public static function hiddenInMonth(Institution $institution, string $period): int
    {
        return auth()->check() && ! auth()->user()->can('finance.view')
            ? static::withoutBodyScope()->open()->whereIn('rule', self::MONEY_RULES)->where('institution_id', $institution->id)->where('period', $period)->count()
            : 0;
    }

    protected function casts(): array
    {
        return [
            'figures' => 'array',
            // Answers given before a later version changed the figures (FindingEngine::askAgain).
            'earlier_answers' => 'array',
            'resolved_at' => 'datetime',
            'awaiting_reply' => 'boolean',
            'asked_at' => 'datetime',
            'reply_by' => 'date',
            'first_detected_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'occurrences' => 'integer',
        ];
    }

    public function institution()
    {
        return $this->belongsTo(Institution::class);
    }

    public function periodReport()
    {
        return $this->belongsTo(PeriodReport::class);
    }

    public function resolver()
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /** Who recorded that the school was asked. */
    public function asker()
    {
        return $this->belongsTo(User::class, 'asked_by');
    }

    // ---------------------------------------------------------------
    // Scopes
    // ---------------------------------------------------------------

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::OPEN);
    }

    public function scopeUnresolved(Builder $query): Builder
    {
        return $query->whereIn('status', [self::OPEN]);
    }

    /** Asked about, and waiting for the reply. Still open: nothing is explained yet. */
    public function scopeWaiting(Builder $query): Builder
    {
        return $query->where('status', self::OPEN)->where('awaiting_reply', true);
    }

    /** Waiting, and the day the reply was expected has passed. */
    public function scopeReplyOverdue(Builder $query): Builder
    {
        return $this->scopeWaiting($query)->whereDate('reply_by', '<', local_today());
    }

    /**
     * The open questions that need action now, one for each institution and kind
     * however many months it covers, the most serious first: those the Overview
     * counts as needing action. The database groups them, because the bubble
     * asks every half-minute and there can be thousands of months.
     *
     * @return \Illuminate\Support\Collection<int, object{institution_id: int, rule: string, months: int, severity: string, overdue: bool}>
     */
    public static function needingAction(): \Illuminate\Support\Collection
    {
        return static::query()->open()->toBase()
            ->selectRaw("institution_id, rule, COUNT(*) AS months, MIN(CASE severity WHEN 'critical' THEN 0 WHEN 'high' THEN 1 ELSE 2 END) AS worst")
            // One month nobody has raised yet keeps the question new.
            ->selectRaw('MIN(CASE WHEN awaiting_reply = 1 THEN 1 ELSE 0 END) AS asked')
            ->selectRaw('MAX(CASE WHEN awaiting_reply = 1 AND reply_by < ? THEN 1 ELSE 0 END) AS overdue', [local_today()->format('Y-m-d')])
            ->selectRaw('MAX(last_seen_at) AS seen')
            ->groupBy('institution_id', 'rule')
            ->get()
            ->filter(fn ($q) => (int) $q->worst < 2 && (! $q->asked || $q->overdue))
            ->sortBy([['worst', 'asc'], ['seen', 'desc'], ['institution_id', 'asc']])
            ->map(fn ($q) => (object) [
                'institution_id' => (int) $q->institution_id, 'rule' => $q->rule, 'months' => (int) $q->months,
                'severity' => (int) $q->worst === 0 ? 'critical' : 'high', 'overdue' => (bool) $q->overdue,
            ])
            ->values();
    }

    /**
     * The same question about the same institution, in its other months.
     */
    public function scopeSameQuestion(Builder $query, self $finding): Builder
    {
        return $query->where('institution_id', $finding->institution_id)->where('rule', $finding->rule)->whereKeyNot($finding->getKey());
    }

    /**
     * Most serious first.
     *
     * The console orders findings by severity rather than by time because the
     * landing page is ordered by what needs attention, not by what is easy to
     * render (brief §10).
     */
    public function scopeBySeverity(Builder $query): Builder
    {
        /*
         * A CASE expression rather than MySQL's FIELD().
         *
         * FIELD() is MySQL-only: it does not exist in SQLite (which the test
         * suite runs on) or PostgreSQL, and the failure is a hard SQL error on
         * the console's most important page. CASE is standard SQL and says the
         * same thing.
         *
         * The severity list is a class constant rather than user input, so
         * interpolating it is safe; bindings are used anyway so the query plan
         * is cached and nobody has to re-verify that later.
         */
        $cases = [];
        $bindings = [];

        foreach (self::SEVERITIES as $rank => $severity) {
            $cases[] = 'WHEN ? THEN '.$rank;
            $bindings[] = $severity;
        }

        return $query
            ->orderByRaw('CASE severity '.implode(' ', $cases).' ELSE '.count(self::SEVERITIES).' END', $bindings)
            ->orderByDesc('last_seen_at');
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    /** Somebody at the school was asked, and the reply has not been recorded. */
    public function isWaiting(): bool
    {
        return $this->isOpen() && (bool) $this->awaiting_reply;
    }

    public function isReplyOverdue(): bool
    {
        return $this->isWaiting() && $this->reply_by !== null && $this->reply_by->lt(local_today());
    }

    /**
     * For a silence somebody answered and that goes on: how long it is by now.
     * The question keeps the days it had when it was answered, because that is
     * what the answer was about, so the days since are said beside it.
     */
    public function silenceGoesOn(): ?string
    {
        $institution = $this->institution;

        if ($this->rule !== 'not_reporting' || $this->isOpen() || $this->wasClosedByTheConsole() || ! $institution?->is_active || ! $institution->isSilent()) {
            return null;
        }

        $last = $institution->reportsMonthly() ? $institution->last_report_at : $institution->inTouchAt();

        // Something came after the answer: the silence now is another one, with a question of its own.
        if ($last !== null && $this->resolved_at !== null && $last->greaterThan($this->resolved_at)) {
            return null;
        }

        $days = $institution->daysSilent();

        return match (true) {
            $days === null => __('Still nothing has come.'),
            $institution->reportsMonthly() => trans_choice('{1}Still no report: 1 day now.|[2,*]Still no report: :count days now.', max(1, $days), ['count' => max(1, $days)]),
            default => trans_choice('{1}Still nothing heard: 1 day now.|[2,*]Still nothing heard: :count days now.', max(1, $days), ['count' => max(1, $days)]),
        };
    }

    /** Which figures a question shows: those of the last look while it is open, those it was answered for after that. */
    public function figuresNote(): string
    {
        $words = institution_words() + ['date' => local_time($this->isOpen() ? $this->last_seen_at : $this->resolved_at, 'j F Y')];

        return match (true) {
            $this->isOpen() && $this->period === null => __('As they stood when this was last noticed, on :date. Until it is answered, they are brought up to date every night.', $words),
            $this->isOpen() => __('As they stood when this was last noticed, on :date. Until it is answered, they change when the :one sends the month again and the same is noticed.', $words),
            $this->wasClosedByTheConsole() => __('As they stood before this was closed, on :date. They are kept as they were, whatever the :one sends later.', $words),
            default => __('As they stood when this was answered, on :date. They are kept as they were, whatever the :one sends later.', $words),
        };
    }

    /** "Asked on 3 December 2026: Sr Agnes. Reply expected by 10 December 2026", or null if nobody was. */
    public function askedLine(): ?string
    {
        if (! $this->asked_at) {
            return null;
        }

        $words = ['who' => $this->asked_who, 'date' => local_time($this->asked_at, 'j F Y'), 'by' => $this->reply_by?->translatedFormat('j F Y')];

        // Without a day once the console closed the question itself: no reply is expected any more.
        return $this->reply_by
            ? __('Asked on :date: :who. Reply expected by :by', $words)
            : __('Asked on :date: :who', $words);
    }

    /**
     * The kind of question, in words that hold for any school and any month,
     * for a line that covers several: "Fees taken mostly in cash: 26 schools".
     * A kind with no words here yet is called by this question's own title.
     */
    public function kindLabel(): string
    {
        return match ($this->rule) {
            'not_reporting' => __('No report for a long time'),
            'final_restated' => __('A past month was changed after it was sent'),
            'daybook_changed' => __('The daybook of a past month was changed'),
            'unbalanced_ledger' => __('The books do not balance'),
            'backdated_entries' => __('Entries added after the month ended'),
            'unposted_backlog' => __('Entries waiting to be posted to the books'),
            'collection_gap' => __('Fewer fees paid than expected'),
            'cash_share_high' => __('Fees taken mostly in cash'),
            'opening_cash_gap' => __('Cash does not carry over from one month to the next'),
            'notifiable_disease' => __('A notifiable disease'),
            'maternal_death' => __('A maternal death'),
            'cash_shortfall' => __('Cash short at the till'),
            'essential_stockout' => __('Essential drugs out of stock'),
            'expired_stock' => __('Expired stock written off'),
            'insurer_arrears' => __('Insurers owe money for over 90 days'),
            'voided_receipts' => __('Receipts voided'),
            'caesarean_rate' => __('Many deliveries by caesarean'),
            'after_hours_files' => __('Patient files opened after hours'),
            default => (string) $this->title,
        };
    }

    /**
     * What a severity asks of the reader, in words.
     */
    public static function severityLabel(string $severity): string
    {
        return match ($severity) {
            'critical' => __('Act now'),
            'high' => __('Needs action'),
            default => __('Worth a look'),
        };
    }

    /**
     * The figures behind this finding, with names a reader can follow and amounts
     * written as amounts. Internal fingerprints are left out: they mean nothing
     * to a person, and the versions on the school's page show the change.
     *
     * @return array<string, string>
     */
    public function figureLines(): array
    {
        $money = fn ($v) => money_text($v);
        $percent = fn ($v) => share_number((float) $v / ((float) $v <= 1 ? 1 : 100)).'%';
        $share = fn ($v) => share_number($v, share_decimals($this->figures['cash_share_before'] ?? null, $this->figures['cash_share_after'] ?? null)).'%';
        $plain = fn ($v) => is_scalar($v) ? (string) $v : json_encode($v);
        $names = fn ($v) => implode(', ', (array) $v);
        // Questions stored before days were counted whole hold "5.0486111111111".
        $days = fn ($v) => is_numeric($v) ? (string) (int) $v : $plain($v);

        $known = [
            'period' => [__('Month'), fn ($v) => period_text((string) $v)],
            'backdated_entries' => [__('Entries added after the month ended'), $plain],
            'journal_entry_count' => [__('Entries in the month'), $plain],
            'share_percent' => [__('Share of the month\'s entries'), fn ($v) => $v.'%'],
            'reversals' => [__('Entries reversed'), $plain],
            'previous_sequence' => [__('Earlier version'), $plain],
            'new_sequence' => [__('New version'), $plain],
            'previous_daybook' => [__('Earlier version of the daybook'), $plain],
            'new_daybook' => [__('New version of the daybook'), $plain],
            'money_in_before' => [__('Money received, before'), $money],
            'money_in_after' => [__('Money received, after'), $money],
            'money_out_before' => [__('Money paid out, before'), $money],
            'money_out_after' => [__('Money paid out, after'), $money],
            'previous_format' => [__('Report format, before'), $plain],
            'new_format' => [__('Report format, after'), $plain],
            'previous_surplus' => [__('Income less spending, before'), $money],
            'new_surplus' => [__('Income less spending, after'), $money],
            'surplus_movement' => [__('Change'), $money],
            'closing_before' => [__('Cash at the end of the month before'), $money],
            'opening' => [__('Cash at the start of this month'), $money],
            'gap' => [__('Difference between the two'), $money],
            'days_between' => [__('Days between the two'), $days],
            'collected_before' => [__('Fees collected so far, before'), $money],
            'collected_after' => [__('Fees collected so far, after'), $money],
            'cash_share_before' => [__('Share of fees paid in cash, before'), $share],
            'cash_share_after' => [__('Share of fees paid in cash, after'), $share],
            'cash_opening_before' => [__('Cash at the start of the month, before'), $money],
            'cash_opening_after' => [__('Cash at the start of the month, after'), $money],
            'enrolment_before' => [__('Students, before'), $plain],
            'enrolment_after' => [__('Students, after'), $plain],
            'staff_cost_before' => [__('Staff pay, before'), $money],
            'staff_cost_after' => [__('Staff pay, after'), $money],
            'budget_actual_before' => [__('Spending against the budget, before'), $money],
            'budget_actual_after' => [__('Spending against the budget, after'), $money],
            'cash_share' => [__('Taken as physical cash, of the fees whose way of paying is known'), $share],
            'threshold' => [__('Raised above'), $percent],
            'rise_from_earlier' => [__('Rise on earlier months'), $percent],
            'collected' => [__('Collected so far'), $money],
            'enrolment' => [__('Students'), $plain],
            'expected_fees' => [__('Fees billed so far'), $money],
            'shortfall' => [__('Still owed'), $money],
            'collection_rate' => [__('Paid, of the fees billed'), $percent],
            'minimum_rate' => [__('Raised below'), $percent],
            'difference' => [__('Out of balance by'), $money],
            'days_silent' => [__('Days without a report'), $days],
            'threshold_days' => [__('Asked after so many days'), $days],
            'last_period_received' => [__('Latest month received'), fn ($v) => period_text((string) $v)],
            'last_report_at' => [__('Last report arrived'), fn ($v) => local_time(\Illuminate\Support\Carbon::parse($v))],
            'last_heartbeat_at' => [__('Its computer was last in touch'), fn ($v) => local_time(\Illuminate\Support\Carbon::parse($v))],
            'enrolled_at' => [__('Added here on'), fn ($v) => \Illuminate\Support\Carbon::parse($v)->translatedFormat('j F Y')],
            'notifiable_cases' => [__('Cases of notifiable diseases'), $plain],
            'diseases' => [__('Which'), $names],
            'maternal_deaths' => [__('Maternal deaths'), $plain],
            'deliveries' => [__('Deliveries'), $plain],
            'caesareans' => [__('By caesarean'), $plain],
            'shortfall_count' => [__('Cash counts short'), $plain],
            'shortfall_value' => [__('Short by'), $money],
            'drugs_out' => [__('Essential drugs out of stock'), $plain],
            'drugs' => [__('Which'), $names],
            'expired_value' => [__('Expired, written off'), $money],
            'stock_value' => [__('Stock held'), $money],
            'insurers_owe' => [__('Insurers owe'), $money],
            'over_90_days' => [__('Of it, over 90 days'), $money],
            'voided_count' => [__('Receipts voided'), $plain],
            'voided_value' => [__('Worth'), $money],
            'share_of_income' => [__('Share of the month\'s income'), $percent],
            'after_hours_files' => [__('Files opened after hours'), $plain],
            'usual_before' => [__('Usual in earlier months'), $plain],
        ];

        // What changed in a month sent again: named as in the question itself.
        foreach (MonthChanges::named() as $column => [$what, $as]) {
            $text = fn ($v) => MonthChanges::text($as, $v);
            $known += [$column.'_before' => [__(':what, before', ['what' => $what]), $text], $column.'_after' => [__(':what, after', ['what' => $what]), $text]];
        }

        $lines = [];

        // In the order of the list above, "before" beside "after": the database gives them back in one of its own.
        $figures = (array) $this->figures;

        foreach (array_replace(array_intersect_key($known, $figures), $figures) as $key => $value) {
            if (str_ends_with((string) $key, '_hash') || $value === null) {
                continue;
            }

            [$label, $format] = $known[$key] ?? [ucfirst(str_replace('_', ' ', (string) $key)), $plain];
            $lines[$label] = $format($value);
        }

        return $lines;
    }

    /**
     * What a person who reads this question is shown of it, in short. The answer
     * form gives it back, so that figures which came in while somebody was
     * writing are never answered for unseen. The words count too: which disease it
     * is stands only there. A silence is about no figures, and grows by a day each
     * morning: that is no other question.
     */
    public function asSeen(): string
    {
        $figures = (array) $this->figures;
        ksort($figures); // The database may give them back in another order.

        return substr(hash('sha256', json_encode($this->period === null ? [] : [$this->period, $this->title, $this->explanation, $figures])), 0, 16);
    }

    public function severityRank(): int
    {
        $rank = array_search($this->severity, self::SEVERITIES, true);

        return $rank === false ? count(self::SEVERITIES) : $rank;
    }

    /**
     * Record that the school was asked, and by when a reply is expected.
     *
     * The question stays open. Asking again, or asking somebody else, replaces
     * what stands here; the earlier time stays in the record of who did what.
     */
    public function ask(User $user, string $who, \DateTimeInterface $replyBy, ?string $note = null): void
    {
        $before = $this->asked_at ? [
            'asked' => $this->asked_who,
            'asked_at' => $this->asked_at->toDateTimeString(),
            'reply_by' => $this->reply_by?->format('Y-m-d'),
            'note' => $this->asked_note,
        ] : null;

        // Quietly, then logged by name below: a plain "updated" on a question
        // reads as an answer in the record of who did what, and this is not one.
        $this->fill([
            'awaiting_reply' => true,
            'asked_who' => $who,
            'asked_note' => $note,
            'asked_at' => now(),
            'asked_by' => $user->id,
            'reply_by' => $replyBy->format('Y-m-d'),
        ])->saveQuietly();

        AuditLog::log('finding.asked', static::class, $this->id, $before, [
            'rule' => $this->rule,
            'institution_id' => $this->institution_id,
            'period' => $this->period,
            'asked' => $who,
            'reply_by' => $replyBy->format('Y-m-d'),
            'note' => $note,
        ]);
    }

    /**
     * Answer a finding.
     *
     * The note is required by the caller rather than optional here, because an
     * "accepted" with no reason attached is indistinguishable from someone
     * clearing their inbox.
     */
    public function resolve(string $status, User $user, string $note): void
    {
        $this->update([
            'status' => $status,
            'resolved_by' => $user->id,
            'resolved_at' => now(),
            'resolution_note' => $note,
            // Answered: nothing is awaited any more. Whom was asked, and when, stays.
            'awaiting_reply' => false,
        ]);

        AuditLog::log('finding.'.$status, static::class, $this->id, null, [
            'rule' => $this->rule,
            'institution_id' => $this->institution_id,
            'period' => $this->period,
            'note' => $note,
        ]);
    }
}
