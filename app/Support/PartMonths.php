<?php

namespace App\Support;

use App\Models\Institution;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The months in a total that were sent only in part, in one sentence.
 *
 * A report, daybook or budget sheet sent on the 12th, with nothing heard since,
 * holds twelve days of the month. Its amounts are added up as they came, and
 * every page that adds them up or lists them says so once, in these words, on
 * the page, in its workbook and in its PDF.
 *
 * What counts as "only in part" is ReportingState's answer. A month that is
 * still running is not one of these.
 */
final class PartMonths
{
    /** So many are named in the sentence; the rest are counted. */
    public const NAMED = 8;

    /** @param  list<object{institution: Institution, period: string, date: string}>  $found */
    private function __construct(private array $found = [], private bool $alone = false) {}

    /**
     * @param  Collection<int, Institution>  $institutions  those the page is about
     * @param  iterable<object>  $sent  what they sent: each with its institution_id, period and received_at
     */
    public static function among(Collection $institutions, iterable $sent): self
    {
        $byId = $institutions->keyBy('id');
        $last = ReportingState::lastFinishedMonth();
        $ends = [];

        // Only what came before its month was over can be in part, and that is rare.
        $early = collect($sent)->filter(function ($item) use ($byId, $last, &$ends) {
            return $item->received_at !== null && $item->period <= $last && $byId->has($item->institution_id)
                && Carbon::parse($item->received_at)->lessThan($ends[$item->period] ??= ReportingState::endOf($item->period));
        });

        if ($early->isEmpty()) {
            return new self;
        }

        $states = ReportingState::forMany($byId->only($early->pluck('institution_id')->unique()->all())->values());

        return new self($early
            ->filter(fn ($item) => $states[$item->institution_id]->isCutShort($item->period, Carbon::parse($item->received_at)))
            ->map(fn ($item) => (object) ['institution' => $byId[$item->institution_id], 'period' => $item->period, 'date' => local_time(Carbon::parse($item->received_at), 'j F')])
            ->sortBy(fn ($item) => mb_strtolower($item->institution->name))
            ->values()->all(), $institutions->count() === 1);
    }

    public function isEmpty(): bool
    {
        return $this->found === [];
    }

    /** @return list<object{institution: Institution, period: string, date: string}> */
    public function all(): array
    {
        return $this->found;
    }

    /** The one sentence, or null when every month is whole. */
    public function text(): ?string
    {
        if ($this->found === []) {
            return null;
        }

        $found = collect($this->found);
        $months = $found->pluck('period')->unique();
        $rest = __('What was sent is counted, and the rest of the month is missing.');

        if ($this->alone) {
            return $found->map(fn ($item) => __(':month was sent only in part, on :date.', ['month' => period_text($item->period), 'date' => $item->date]))->implode(' ').' '.$rest;
        }

        $names = $found->take(self::NAMED)->map(fn ($item) => $months->count() === 1
            ? __(':name, on :date', ['name' => $item->institution->name, 'date' => $item->date])
            : __(':name, :month on :date', ['name' => $item->institution->name, 'month' => period_text($item->period), 'date' => $item->date]))->implode('; ')
            .($found->count() > self::NAMED ? '; '.__('and :count more', ['count' => $found->count() - self::NAMED]) : '');
        $count = $found->pluck('institution.id')->unique()->count();
        $words = institution_words() + ['count' => $count, 'names' => $names, 'month' => period_text($months->first())];

        return ($months->count() === 1
            ? trans_choice('{1}1 :one sent :month only in part: :names.|[2,*]:count :many sent :month only in part: :names.', $count, $words)
            : trans_choice('{1}1 :one sent a month only in part: :names.|[2,*]:count :many sent a month only in part: :names.', $count, $words)).' '.$rest;
    }
}
