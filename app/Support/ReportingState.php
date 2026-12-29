<?php

namespace App\Support;

use App\Models\Institution;
use App\Models\PeriodReport;
use Illuminate\Database\Eloquent\Collection as Models;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Is it sending its monthly reports? One answer, in words, for every page.
 *
 * Judged on the REPORTS that arrived, never on check-ins. A school's computer
 * says "still here" every day even when its reports stopped in August, and the
 * console used to show such a school in green as up to date. So green means one
 * thing: the last finished month is in, and none before it is missing. When its
 * computer was last in touch is a line of its own, because it tells the reader
 * whether to ask about the computer or about the reports.
 *
 * In the first days of a month the month just finished is due, not late.
 *
 * Every page reads this object and keeps no rule of its own: the list of
 * schools, a school's page, the Overview (forMonth), the bubble, the set-up
 * checklist (nightlyJobMonth) and the question about silence
 * (Institution::isSilent). So all of them say the same of the same school on
 * the same day.
 *
 * A shop of a business body sends days, not monthly reports, and is judged by
 * BusinessService; here it keeps the plain "have we heard anything" reading.
 */
final class ReportingState
{
    /** Up to this day of the month, the month just finished is due and not late. */
    public const GRACE_DAYS = 5;

    /** How far back a missing month is still named. */
    public const MONTHS_BACK = 12;

    /** Heard from within so many days: its computer is on and connected. */
    public const IN_TOUCH_DAYS = 7;

    public const OFF = 'off';

    public const NOT_LIVE = 'not_live';

    public const NEVER = 'never';

    public const LATE = 'late';

    public const DUE = 'due';

    public const UP_TO_DATE = 'up_to_date';

    // Of one month alone (forMonth), beside OFF, NOT_LIVE, NEVER and DUE.
    public const RECEIVED = 'received';

    public const PART = 'part';

    public const MISSING = 'missing';

    public const RUNNING = 'running';

    public const BEFORE = 'before';

    /** It sends days and no monthly report, so a month says nothing about it. */
    public const NO_MONTHS = 'no_months';

    /** An owner's warehouse, kept in this console: nothing is ever expected of it. */
    public const KEPT_HERE = 'kept_here';

    /** @var Collection<string, string> period => when it arrived */
    private Collection $received;

    /** @var array<string, true> the months that are closed in its own system, as it sent them last */
    private array $closed = [];

    /** The first month it is expected to send, or null when none is known yet. */
    private ?string $first = null;

    /** @var list<string> the months the call is about: those missing, and one sent only in part */
    private array $callAbout = [];

    /** The last month that should be in by now is not in, or only in part: what the silence is judged on. */
    private bool $behind = false;

    private bool $sendsMonths = true;

    /**
     * @param  string  $tone  good, warn, bad or muted
     * @param  string  $text  a few words for a list: "October and November 2026 not received"
     * @param  string  $sentence  the same as a sentence for the institution's own page
     * @param  list<string>  $missing  finished months, no longer in the days of grace, that did not arrive
     * @param  string|null  $due  the month just finished, not in yet and still in the days of grace
     * @param  string|null  $last  the latest finished month that arrived
     * @param  string|null  $note  something to know beside the state, quietly
     */
    private function __construct(
        public readonly string $key,
        public readonly string $tone,
        public readonly string $text,
        public readonly string $sentence,
        public readonly array $missing = [],
        public readonly ?string $due = null,
        public readonly ?string $last = null,
        public readonly ?string $note = null,
        public readonly ?Carbon $inTouchAt = null,
    ) {}

    public static function of(Institution $institution): self
    {
        return self::forMany(collect([$institution]))[$institution->id];
    }

    /**
     * For a list: one query, however many institutions.
     *
     * @param  Collection<int, Institution>  $institutions
     * @return Collection<int, self> keyed by institution id
     */
    public static function forMany(Collection $institutions): Collection
    {
        // Its limit of days may be set on the body: once for all of them.
        (new Models($institutions->all()))->loadMissing('body');

        $received = PeriodReport::withoutBodyScope()
            ->whereIn('institution_id', $institutions->pluck('id'))
            ->where('is_current', true)
            ->toBase()
            ->get(['institution_id', 'period', 'received_at', 'status'])
            ->groupBy('institution_id');

        return $institutions->mapWithKeys(function (Institution $i) use ($received) {
            $rows = $received->get($i->id, collect());

            return [$i->id => self::judge($i, $rows->pluck('received_at', 'period'), array_fill_keys($rows->where('status', 'final')->pluck('period')->all(), true))];
        });
    }

    /** Is there something to call it about: a month missing, or nothing ever sent? */
    public function needsACall(): bool
    {
        return $this->key === self::LATE || $this->key === self::NEVER;
    }

    /**
     * Is the last month that should be in by now missing, or in only in part?
     * With too many days gone by without a report, that is silence.
     */
    public function isBehind(): bool
    {
        return $this->behind;
    }

    /**
     * One month of it, for a page that shows a month.
     *
     * The text is for a column that names the month; the sentence names it.
     *
     * @return object{key: string, tone: string, text: string, sentence: string}
     */
    public function forMonth(string $period): object
    {
        $say = fn (string $key, string $tone, string $text, ?string $sentence = null) => (object) ['key' => $key, 'tone' => $tone, 'text' => $text, 'sentence' => $sentence ?? $text];
        $words = ['month' => period_text($period)];

        // The same whatever the month.
        if (in_array($this->key, [self::OFF, self::NOT_LIVE, self::KEPT_HERE], true)) {
            return $say($this->key, $this->tone, Str::ucfirst($this->text));
        }

        $before = $this->first !== null && $period < $this->first;
        $notYet = __('Not expected: its first month here is :month', ['month' => $this->first === null ? '' : period_text($this->first)]);

        // The same words whatever the month, and yet it owes only the months that are over and not before its start.
        if ($this->key === self::NEVER) {
            return match (true) {
                $this->sendsMonths && $period > self::lastFinishedMonth() => $say(self::RUNNING, $this->tone, Str::ucfirst($this->text), __(':month is not due yet', $words)),
                $this->sendsMonths && $before => $say(self::BEFORE, $this->tone, Str::ucfirst($this->text), $notYet),
                default => $say(self::NEVER, $this->tone, Str::ucfirst($this->text)),
            };
        }

        $arrived = $this->received->get($period);
        $on = $arrived ? local_time(Carbon::parse($arrived), 'j F Y') : null;

        if ($arrived && ($period <= self::lastFinishedMonth() ? $before || $this->isWhole($period) : ! $this->sendsMonths)) {
            return $say(self::RECEIVED, 'good', __('Received :date', ['date' => $on]), __(':month received on :date', $words + ['date' => $on]));
        }

        if (! $this->sendsMonths) {
            return $say(self::NO_MONTHS, $this->tone, Str::ucfirst($this->text));
        }

        // A month still running has no report to miss, and what came of it is not the whole.
        if ($period > self::lastFinishedMonth()) {
            return $say(self::RUNNING, 'muted', $arrived ? __('Still running, last sent on :date', ['date' => $on]) : __('Not due yet'),
                $arrived ? __(':month is still running, last sent on :date', $words + ['date' => $on]) : __(':month is not due yet', $words));
        }

        if ($period === $this->due) {
            $until = ['date' => self::dueBy()];

            return $say(self::DUE, 'muted', __('Due by :date', $until), __(':month is due by :date', $words + $until));
        }

        if ($arrived) {
            $words['date'] = local_time(Carbon::parse($arrived), 'j F');

            return $say(self::PART, $this->behind ? $this->tone : 'warn', __('Only in part, sent on :date', $words), __(':month only in part, sent on :date', $words));
        }

        if ($before) {
            return $say(self::BEFORE, 'muted', $notYet);
        }

        return $say(self::MISSING, $this->tone === 'bad' ? 'bad' : 'warn', __('Not received'), __(':months not received', ['months' => $words['month']]));
    }

    /**
     * Is this month what is missing, and no other to name: none before it, and
     * none that came only in part? One that never sent anything owes it when it
     * is not from before its start.
     */
    public function owesOnly(string $period): bool
    {
        return $this->key === self::NEVER
            ? $this->first === null || $this->first <= $period
            : $this->missing === [$period] && $this->callAbout === [$period];
    }

    /** Is the call about this very month, so that what needsACall() says covers it? */
    public function callIsAbout(string $period): bool
    {
        return in_array($period, $this->callAbout, true);
    }

    /**
     * The month that shows whether its nightly job works: the last that should
     * be in, or the one just finished when that is in already and nothing
     * before it is missing. Never a month before its first.
     */
    public function nightlyJobMonth(): string
    {
        $finished = self::lastFinishedMonth();
        $due = self::lastDueMonth();

        return $this->isWhole($finished) && ! in_array($due, $this->missing, true) ? $finished : max($due, $this->sendsMonths && $this->key !== self::NOT_LIVE ? (string) $this->first : '');
    }

    /**
     * Is a month in, and all of it? Sent after it ended, or closed in its own
     * system before that, or its computer has been in touch since the end: then
     * a change would have been sent.
     */
    public function isWhole(string $period): bool
    {
        return self::whole($period, $this->received, $this->inTouchAt, $this->closed);
    }

    /**
     * Was something sent before its month was over, and nothing heard since?
     * For a daybook or a budget sheet, which arrive beside the monthly report.
     * What a school sent of a month that it then closed is whole.
     */
    public function isCutShort(string $period, Carbon $arrived): bool
    {
        return $period <= self::lastFinishedMonth() && ! self::whole($period, collect([$period => $arrived->toDateTimeString()]), $this->inTouchAt, $this->closed);
    }

    /** Is its computer on and connected, as far as the console can tell? */
    public function inTouch(): bool
    {
        return $this->inTouchAt !== null && $this->inTouchAt->diffInDays(now()) <= self::IN_TOUCH_DAYS;
    }

    /** "Its computer was last in touch on 12 November 2026, 06:00", or null when it never was. */
    public function inTouchText(): ?string
    {
        return $this->inTouchAt === null ? null : __('Its computer was last in touch on :when.', ['when' => local_time($this->inTouchAt)]);
    }

    /** The month that finished last, by the clock in Cameroon. */
    public static function lastFinishedMonth(): string
    {
        return self::today()->startOfMonth()->subMonth()->format('Y-m');
    }

    /** The latest month that should be in by now: the one before, during the days of grace. */
    public static function lastDueMonth(): string
    {
        return self::inGrace()
            ? self::today()->startOfMonth()->subMonths(2)->format('Y-m')
            : self::lastFinishedMonth();
    }

    public static function inGrace(): bool
    {
        return self::today()->day <= self::GRACE_DAYS;
    }

    /** The last day of the days of grace: "5 January". */
    public static function dueBy(): string
    {
        return self::today()->startOfMonth()->addDays(self::GRACE_DAYS - 1)->translatedFormat('j F');
    }

    /** The moment a month ends, by the clock in Cameroon. */
    public static function endOf(string $period): Carbon
    {
        return Carbon::createFromFormat('!Y-m', $period, config('platform.timezone'))->endOfMonth();
    }

    private static function today(): Carbon
    {
        return Carbon::instance(now())->setTimezone(config('platform.timezone'));
    }

    /**
     * Months as a reader says them: "November 2026", "October and November
     * 2026", "August to November 2026", "June, October and November 2026".
     *
     * @param  iterable<string>  $periods
     */
    public static function months(iterable $periods): string
    {
        $periods = collect($periods)->unique()->sort()->values();

        // Runs of three months or more read as a span.
        $runs = [];
        foreach ($periods as $period) {
            $open = count($runs) - 1;
            if ($open >= 0 && self::after(end($runs[$open])) === $period) {
                $runs[$open][] = $period;
            } else {
                $runs[] = [$period];
            }
        }

        $parts = [];
        foreach ($runs as $run) {
            if (count($run) >= 3) {
                $parts[] = [$run[0], end($run)];
            } else {
                foreach ($run as $period) {
                    $parts[] = [$period];
                }
            }
        }

        // A year is said once for the months it covers, after the last of them.
        $words = [];
        foreach ($parts as $i => $part) {
            $last = end($part);
            $next = $parts[$i + 1] ?? null;
            $year = substr($last, 0, 4);
            $sayYear = $next === null || substr($next[0], 0, 4) !== $year || substr(end($next), 0, 4) !== $year || substr($part[0], 0, 4) !== $year;
            $name = fn (string $p, bool $full) => $full ? period_text($p) : Carbon::createFromFormat('!Y-m', $p)->translatedFormat('F');
            $words[] = count($part) === 1
                ? $name($last, $sayYear)
                : __(':from to :to', ['from' => $name($part[0], substr($part[0], 0, 4) !== $year), 'to' => $name($last, $sayYear)]);
        }

        if (count($words) < 2) {
            return $words[0] ?? '';
        }

        $final = array_pop($words);

        return __(':these and :last', ['these' => implode(', ', $words), 'last' => $final]);
    }

    /**
     * @param  Collection<string, string>  $received  period => when it arrived
     * @param  array<string, true>  $closed  the months it sent as closed
     */
    private static function judge(Institution $i, Collection $received, array $closed): self
    {
        $touch = $i->inTouchAt();
        $first = $received->keys()->min();

        if ($i->live_from !== null) {
            $first = max((string) $first, $i->live_from->format('Y-m'));
        }

        $missing = $received->isEmpty() ? [] : self::missingMonths((string) $first, $received);
        // The last month that came, of those that should be in by now, came only
        // in part: it was sent while it ran, and then nothing more was heard. One
        // before it cannot be in part: what came later shows that it was whole.
        $judged = self::lastDueMonth();
        $from = self::firstNamed((string) $first);
        $lastIn = $received->keys()->filter(fn ($p) => $p >= $from && $p <= $judged)->max();
        $part = $lastIn !== null && ! self::whole($lastIn, $received, $touch, $closed) ? $lastIn : null;

        $state = self::decide($i, $received, $closed, $touch, $first, $missing, $part);
        $state->received = $received;
        $state->closed = $closed;
        $state->first = $first;
        $state->sendsMonths = $i->reportsMonthly();
        $state->callAbout = $state->needsACall() ? array_values(array_filter([...$missing, $part])) : [];
        $state->behind = $received->isEmpty() || $part !== null || in_array($judged, $missing, true);

        return $state;
    }

    /**
     * @param  Collection<string, string>  $received
     * @param  array<string, true>  $closed
     * @param  list<string>  $missing
     */
    private static function decide(Institution $i, Collection $received, array $closed, ?Carbon $touch, ?string $first, array $missing, ?string $part): self
    {
        $one = institution_words_for($i->type);

        if ($i->is_active === false) {
            return new self(self::OFF, 'muted', __('switched off'), __('Switched off: it is not expected to send reports.'), inTouchAt: $touch);
        }

        if (! $i->isLive()) {
            $date = $i->live_from->translatedFormat('j F Y');

            return new self(self::NOT_LIVE, 'muted', __('being migrated, not checked until :date', ['date' => $date]),
                __('Being migrated, not checked until :date.', ['date' => $date]), inTouchAt: $touch);
        }

        if (! $i->reportsMonthly()) {
            return self::judgeShop($i, $touch);
        }

        $pastItsLimit = $i->isPastItsLimit();

        if ($received->isEmpty()) {
            $since = $i->expectedSince();

            return new self(self::NEVER, $pastItsLimit ? 'bad' : 'warn', __('has not sent anything yet'),
                $since === null
                    ? __('It has not sent anything yet.')
                    : ($i->live_from !== null && $since->isSameDay($i->live_from)
                        ? __('It has not sent anything yet. It is expected to send since :date.', ['date' => $since->translatedFormat('j F Y')])
                        : __('It has not sent anything yet. It was added here on :date.', ['date' => local_time($since, 'j F Y')])),
                inTouchAt: $touch);
        }

        $finished = $received->keys()->filter(fn ($p) => $p <= self::lastFinishedMonth())->sort()->values();
        $last = $finished->last();
        $sent = fn (string $month, string $format = 'j F') => ['month' => period_text($month), 'date' => local_time(Carbon::parse($received[$month]), $format)];

        // The month just finished is due, and not late, during the days of grace.
        // A month before its first one is never asked for.
        $due = self::inGrace() && self::lastFinishedMonth() >= $first && ! self::whole(self::lastFinishedMonth(), $received, $touch, $closed) ? self::lastFinishedMonth() : null;
        $judged = self::inGrace() ? self::lastDueMonth() : self::lastFinishedMonth();
        $tone = $pastItsLimit && ($part !== null || in_array($judged, $missing, true)) ? 'bad' : 'warn';

        if ($missing !== []) {
            $months = self::months($missing);
            // The latest that came is named only when all of it came.
            $lastWhole = $finished->last(fn ($p) => self::whole($p, $received, $touch, $closed));

            return new self(self::LATE, $tone, __(':months not received', ['months' => $months]).($part === null ? '' : '; '.__(':month only in part', $sent($part))),
                implode(' ', array_filter([
                    trans_choice('{1}:months has not arrived.|[2,*]:months have not arrived.', count($missing), ['months' => $months]),
                    $lastWhole !== null ? __('The latest finished month received is :month.', ['month' => period_text($lastWhole)]) : null,
                    $part !== null ? __(':month was sent on :date, before the month ended, and the end of it is missing.', $sent($part)) : null,
                    $due !== null ? __(':month is due by :date.', ['month' => period_text($due), 'date' => self::dueBy()]) : null,
                ])),
                $missing, $due, $last, inTouchAt: $touch);
        }

        if ($part !== null) {
            // Sent while the month ran, then silence: the rest of the month is not in it.
            return new self(self::LATE, $tone, __(':month only in part, sent on :date', $sent($part)),
                __(':month was sent on :date, before the month ended, and nothing has come since. The end of the month is missing.', $sent($part)),
                [], $due, $last, inTouchAt: $touch);
        }

        $shown = $due === null ? self::lastFinishedMonth() : $judged;
        $note = $received->has($shown) && Carbon::parse($received[$shown])->lessThan(self::endOf($shown))
            ? (isset($closed[$shown])
                ? __(':month was closed in its system before the month ended, and sent on :date.', $sent($shown))
                : __(':month was last sent on :date, before the month ended. Its computer has been in touch since and has sent no change.', $sent($shown)))
            : null;

        if ($due !== null) {
            $words = ['month' => period_text($due), 'date' => self::dueBy()];

            return new self(self::DUE, 'muted', __(':month is due by :date', $words),
                __(':month is due. The :one has until :date to send it.', $words + $one), [], $due, $last, $note, $touch);
        }

        if (! $received->has($shown)) {
            // The first month asked for is still running: nothing has been missed.
            $words = ['month' => period_text($first)];

            return new self(self::DUE, 'muted', __(':month, its first month, is still running', $words),
                __('Its first month here, :month, has not finished yet.', $words), inTouchAt: $touch);
        }

        return new self(self::UP_TO_DATE, 'good', __('up to date'), __('Up to date: :month has arrived, and no month before it is missing.', ['month' => period_text($shown)]),
            [], null, $last, $note, $touch);
    }

    /**
     * @param  Collection<string, string>  $received
     * @param  array<string, true>  $closed
     */
    private static function whole(string $month, Collection $received, ?Carbon $touch, array $closed): bool
    {
        return $received->has($month)
            && (isset($closed[$month])
                || Carbon::parse($received[$month])->greaterThanOrEqualTo(self::endOf($month))
                || ($touch !== null && $touch->greaterThanOrEqualTo(self::endOf($month))));
    }

    /**
     * Finished months that should be in and are not, oldest first: from the
     * first month it ever sent (or the month it went live), at most a year back.
     *
     * @param  Collection<string, string>  $received
     * @return list<string>
     */
    private static function missingMonths(string $first, Collection $received): array
    {
        $to = self::lastDueMonth();
        $missing = [];

        for ($at = self::firstNamed($first); $at <= $to; $at = self::after($at)) {
            if (! $received->has($at)) {
                $missing[] = $at;
            }
        }

        return $missing;
    }

    /** The first month that is still named when something of it is missing. */
    private static function firstNamed(string $first): string
    {
        return max($first, Carbon::createFromFormat('!Y-m', self::lastDueMonth())->subMonths(self::MONTHS_BACK - 1)->format('Y-m'));
    }

    /** A shop: has anything been heard from it. */
    private static function judgeShop(Institution $i, ?Carbon $touch): self
    {
        if ($i->isWarehouse()) {
            return new self(self::KEPT_HERE, 'muted', __('kept in this console'), __('This warehouse is kept in this console, so it sends nothing.'));
        }

        // Added a short while ago and never heard from: nothing to be green about.
        if ($touch === null && ! $i->isSilent()) {
            return new self(self::NEVER, 'warn', __('has not sent anything yet'), trim(__('It has not sent anything yet.').' '.($i->created_at === null ? '' : __('It was added here on :date.', ['date' => local_time($i->created_at, 'j F Y')]))));
        }

        if (! $i->isSilent()) {
            return new self(self::UP_TO_DATE, 'good', __('up to date'), __('It has been in touch within the last :days days.', ['days' => $i->notReportingDays()]), inTouchAt: $touch);
        }

        $days = $i->daysSilent();

        return new self($days === null ? self::NEVER : self::LATE, 'bad',
            $days === null ? __('never sent anything') : __('quiet for :days days', ['days' => $days]),
            $days === null ? __('It has never sent anything.') : trans_choice('{1}Nothing has come from it for 1 day.|[2,*]Nothing has come from it for :count days.', $days, ['count' => $days]),
            inTouchAt: $touch);
    }

    private static function after(string $period): string
    {
        // Counted by hand: a list of schools asks this several hundred times.
        [$year, $month] = array_map('intval', explode('-', $period));

        return $month === 12 ? sprintf('%04d-01', $year + 1) : sprintf('%04d-%02d', $year, $month + 1);
    }
}
