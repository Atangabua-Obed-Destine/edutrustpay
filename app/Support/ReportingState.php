<?php

namespace App\Support;

use App\Models\Institution;
use App\Models\PeriodReport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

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
        $received = PeriodReport::withoutBodyScope()
            ->whereIn('institution_id', $institutions->pluck('id'))
            ->where('is_current', true)
            ->toBase()
            ->get(['institution_id', 'period', 'received_at'])
            ->groupBy('institution_id')
            ->map(fn ($rows) => $rows->pluck('received_at', 'period'));

        return $institutions->mapWithKeys(fn (Institution $i) => [$i->id => self::judge($i, $received->get($i->id, collect()))]);
    }

    /** Is there something to call it about: a month missing, or nothing ever sent? */
    public function needsACall(): bool
    {
        return $this->key === self::LATE || $this->key === self::NEVER;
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

    /** @param  Collection<string, string>  $received  period => when it arrived */
    private static function judge(Institution $i, Collection $received): self
    {
        $touch = $i->inTouchAt();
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

        $finished = $received->keys()->filter(fn ($p) => $p <= self::lastFinishedMonth())->sort()->values();
        $last = $finished->last();

        if ($received->isEmpty()) {
            $since = $i->expectedSince();

            return new self(self::NEVER, $i->isSilent() ? 'bad' : 'warn', __('has not sent anything yet'),
                $since === null
                    ? __('It has not sent anything yet.')
                    : ($i->live_from !== null && $since->isSameDay($i->live_from)
                        ? __('It has not sent anything yet. It is expected to send since :date.', ['date' => $since->translatedFormat('j F Y')])
                        : __('It has not sent anything yet. It was added here on :date.', ['date' => local_time($since, 'j F Y')])),
                inTouchAt: $touch);
        }

        // Sent after the month ended, or its computer has been in touch since the
        // end: then the month is whole, for a change would have been sent.
        $whole = fn (string $month) => $received->has($month)
            && (Carbon::parse($received[$month])->greaterThanOrEqualTo(self::endOf($month))
                || ($touch !== null && $touch->greaterThanOrEqualTo(self::endOf($month))));

        $finishedLast = self::lastFinishedMonth();
        $due = self::inGrace() && ! $whole($finishedLast) ? $finishedLast : null;
        $judged = $due === null ? $finishedLast : self::lastDueMonth();
        $missing = self::missingMonths($i, $received);

        if ($missing !== []) {
            $months = self::months($missing);

            return new self(self::LATE, $i->isSilent() ? 'bad' : 'warn', __(':months not received', ['months' => $months]),
                trim(trans_choice('{1}:months has not arrived.|[2,*]:months have not arrived.', count($missing), ['months' => $months]).' '
                    .($last !== null ? __('The latest finished month received is :month.', ['month' => period_text($last)]) : '')),
                $missing, $due, $last, inTouchAt: $touch);
        }

        if ($received->has($judged) && ! $whole($judged)) {
            // Sent while the month ran, then silence: the rest of the month is not in it.
            $words = ['month' => period_text($judged), 'date' => local_time(Carbon::parse($received[$judged]), 'j F')];

            return new self(self::LATE, $i->isSilent() ? 'bad' : 'warn', __(':month only in part, sent on :date', $words),
                __(':month was sent on :date, before the month ended, and nothing has come since. The end of the month is missing.', $words),
                [], $due, $last, inTouchAt: $touch);
        }

        $note = $received->has($judged) && Carbon::parse($received[$judged])->lessThan(self::endOf($judged))
            ? __(':month was last sent on :date, before the month ended. Its computer has been in touch since and has sent no change.', ['month' => period_text($judged), 'date' => local_time(Carbon::parse($received[$judged]), 'j F')])
            : null;

        if ($due !== null) {
            $until = self::today()->startOfMonth()->addDays(self::GRACE_DAYS - 1)->translatedFormat('j F');

            return new self(self::DUE, 'muted', __(':month is due by :date', ['month' => period_text($due), 'date' => $until]),
                __(':month is due. The :one has until :date to send it.', ['month' => period_text($due), 'date' => $until] + $one), [], $due, $last, $note, $touch);
        }

        if (! $received->has($judged)) {
            // Its first report is for a month still running: nothing has been missed.
            $first = period_text($received->keys()->min());

            return new self(self::DUE, 'muted', __(':month, its first month, is still running', ['month' => $first]),
                __('Its first month here, :month, has not finished yet.', ['month' => $first]), inTouchAt: $touch);
        }

        return new self(self::UP_TO_DATE, 'good', __('up to date'), __('Up to date: :month has arrived, and no month before it is missing.', ['month' => period_text($judged)]),
            [], null, $last, $note, $touch);
    }

    /**
     * Finished months that should be in and are not, oldest first: from the
     * first month it ever sent (or the month it went live), at most a year back.
     *
     * @param  Collection<string, string>  $received
     * @return list<string>
     */
    private static function missingMonths(Institution $i, Collection $received): array
    {
        $first = $received->keys()->min();

        if ($i->live_from !== null) {
            $first = max($first, $i->live_from->format('Y-m'));
        }

        $to = self::lastDueMonth();
        $from = max($first, Carbon::createFromFormat('!Y-m', $to)->subMonths(self::MONTHS_BACK - 1)->format('Y-m'));
        $missing = [];

        for ($at = $from; $at <= $to; $at = self::after($at)) {
            if (! $received->has($at)) {
                $missing[] = $at;
            }
        }

        return $missing;
    }

    /** A shop: has anything been heard from it, as before. */
    private static function judgeShop(Institution $i, ?Carbon $touch): self
    {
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
        return Carbon::createFromFormat('!Y-m', $period)->addMonth()->format('Y-m');
    }
}
