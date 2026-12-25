<?php

namespace App\Services;

use App\Models\DaybookFiling;
use App\Models\DaybookLine;
use App\Models\Institution;
use App\Support\DaybookReading;
use App\Support\InstitutionType;
use EdutrustPay\Contract\Capability;
use EdutrustPay\Contract\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Compares schools using their daybooks. Totals only: no line and no name leaves
 * this class, so the comparison can be shown to people who cannot read the lines.
 *
 * Missing is not zero. A month a school has not sent is counted as not sent and
 * stated beside its totals, because six months against four is not a comparison.
 * Percentages are used where schools differ in size, and each is null when there
 * is nothing to take a share of, rather than a misleading 0%.
 *
 * What a line does to money in and money out is decided in one place, for every
 * figure here: DaybookReading.
 */
class DaybookAnalysisService
{
    /**
     * @param  Collection<int, Institution>  $institutions
     * @return array{months: array<int, string>, rows: array<int, object>, totals: ?object, monthly: array<int, object>, headings: Collection<string, int>, filings: Collection<int, DaybookFiling>}
     */
    public function compare(Collection $institutions, string $from, string $to): array
    {
        $months = $this->months($from, $to);
        $filings = $this->filings($institutions, $from, $to);

        $amounts = DaybookLine::query()
            ->whereIn('daybook_filing_id', $filings->pluck('id'))
            ->selectRaw('institution_id, kind, direction, method, heading, '.DaybookReading::SOURCE.' as source, SUM(amount) as total, COUNT(*) as lines_count')
            ->groupBy('institution_id', 'kind', 'direction', 'method', 'heading', 'source')
            ->toBase()
            ->get();

        // "REGISTRATION FEES" and "Registration Fees" are one heading, and stand under the spelling most lines use.
        $spelling = $this->spellings($amounts);
        $amounts = $amounts->each(fn ($line) => $line->heading = $spelling[self::headingKey($line->heading)])->groupBy('institution_id');

        $perSchool = $filings->groupBy('institution_id');
        $rows = $institutions->map(fn (Institution $institution) => $this->row(
            $institution,
            $perSchool->get($institution->id, collect()),
            $this->read($amounts->get($institution->id, collect()), $institution),
            count($months)
        ))->values()->all();

        return [
            'months' => $months,
            'rows' => $rows,
            'totals' => $this->totals($rows, count($months)),
            'monthly' => $this->monthly($months, $institutions, $filings),
            'filings' => $filings,
            // The schools' own headings, and how many schools use each.
            'headings' => $amounts
                ->flatMap(fn (Collection $set) => $set->pluck('heading')->filter(fn ($h) => trim((string) $h) !== '')->unique()->values())
                ->countBy()
                ->sortKeys(SORT_NATURAL | SORT_FLAG_CASE),
        ];
    }

    /**
     * One heading, as the schools name it, by school and month: what came in
     * and what went out under it, whatever capitals and spaces each uses. A month a school did not send is null, and a
     * month it sent with nothing under the heading is zero. Schools that never
     * use the heading are counted, not listed: another name is not a nought.
     *
     * @param  Collection<int, Institution>  $institutions
     * @return object{heading: string, months: list<string>, rows: Collection<int, object>, totals: object, sides: list<string>, without: int, incomplete: bool}
     */
    public function heading(Collection $institutions, string $from, string $to, string $heading): object
    {
        $months = $this->months($from, $to);
        $filings = $this->filings($institutions, $from, $to);
        $sent = $filings->groupBy('institution_id');

        $asWritten = DaybookLine::query()->whereIn('daybook_filing_id', $filings->pluck('id'))->distinct()->toBase()->pluck('heading')
            ->filter(fn ($name) => self::headingKey($name) === self::headingKey($heading));

        $found = DaybookLine::query()
            ->whereIn('daybook_filing_id', $filings->pluck('id'))
            ->whereIn('heading', $asWritten)
            ->selectRaw('institution_id, daybook_filing_id, kind, direction, '.DaybookReading::SOURCE.' as source, SUM(amount) as total')
            ->groupBy('institution_id', 'daybook_filing_id', 'kind', 'direction', 'source')
            ->toBase()
            ->get()
            ->groupBy('institution_id');

        $rows = $institutions->filter(fn (Institution $i) => $found->has($i->id))->map(function (Institution $institution) use ($found, $sent, $months) {
            $lines = $this->read($found[$institution->id], $institution)->groupBy('daybook_filing_id');
            $cells = [];

            foreach ($months as $month) {
                $filing = $sent[$institution->id]->firstWhere('period', $month);
                $cells[$month] = $filing === null ? null : $this->bothWays($lines->get($filing->id, collect()));
            }

            $got = array_filter($cells);

            return (object) [
                'institution' => $institution,
                'cells' => $cells,
                'in' => Money::sum(array_column($got, 'in')),
                'out' => Money::sum(array_column($got, 'out')),
                'months_sent' => count($got),
            ];
        })->values();

        $byMonth = [];
        foreach ($months as $month) {
            $cells = $rows->map(fn ($row) => $row->cells[$month])->filter();
            $byMonth[$month] = $cells->isEmpty() ? null : (object) ['in' => Money::sum($cells->pluck('in')->all()), 'out' => Money::sum($cells->pluck('out')->all())];
        }

        $totals = (object) ['cells' => $byMonth, 'in' => Money::sum($rows->pluck('in')->all()), 'out' => Money::sum($rows->pluck('out')->all())];

        return (object) [
            'heading' => $heading,
            'months' => $months,
            'rows' => $rows,
            'totals' => $totals,
            // Most headings are one way only; both are shown when a school uses one both ways.
            'sides' => array_values(array_filter(['in', 'out'], fn (string $side) => $rows->contains(fn ($row) => ! $row->{$side}->isZero()))),
            'without' => $institutions->filter(fn (Institution $i) => $sent->has($i->id) && ! $found->has($i->id))->count(),
            'incomplete' => $rows->contains(fn ($row) => $row->months_sent < count($months)),
        ];
    }

    /**
     * Two spellings of a heading that differ only in capitals, spaces or
     * accents are one heading. MySQL compares that way and sqlite does not, so
     * it is settled here: left to the database, the list offered both and each
     * gave the total of the two.
     */
    public static function headingKey(?string $heading): string
    {
        $heading = Str::squish((string) $heading);

        return mb_strtolower(Str::ascii($heading)) ?: mb_strtolower($heading);
    }

    /**
     * The heading of these daybooks that someone asked for, as the page names it.
     *
     * @param  Collection<string, int>  $headings  what compare() gives
     */
    public static function named(Collection $headings, string $asked): ?string
    {
        $name = $headings->keys()->first(fn ($name) => self::headingKey((string) $name) === self::headingKey($asked));

        return $name === null || self::headingKey($asked) === '' ? null : (string) $name;
    }

    /**
     * How each heading is written most often.
     *
     * @param  Collection<int, object>  $amounts  with a heading and how many lines it stands for
     * @return array<string, string>  by headingKey()
     */
    private function spellings(Collection $amounts): array
    {
        $uses = [];
        foreach ($amounts as $line) {
            $name = Str::squish((string) $line->heading);
            $key = self::headingKey($name);
            $uses[$key][$name] = ($uses[$key][$name] ?? 0) + (int) $line->lines_count;
        }

        return array_map(function (array $names) {
            // As many lines each way: the one in small letters, as "Tuition" reads better than "TUITION".
            krsort($names, SORT_STRING);
            arsort($names);

            return (string) array_key_first($names);
        }, $uses);
    }

    /**
     * What came in and went out of each school from a month of its own to one
     * month for all, read as Compare schools reads it: to set beside a budget,
     * whose year opens in another month at another school.
     *
     * @param  Collection<int, Institution>  $institutions
     * @param  array<int, string>  $from  institution id => its first month
     * @return array<int, object{in: Money, out: Money, net: Money, months_sent: int, months_total: int}>  by institution id; net is ALL the money that moved, in less out, loans and transfers with it
     */
    public function since(Collection $institutions, array $from, string $to): array
    {
        if ($from === []) {
            return [];
        }

        $filings = $this->filings($institutions, min($from), $to)->filter(fn (DaybookFiling $f) => $f->period >= $from[$f->institution_id]);
        $sent = $filings->countBy('institution_id');

        $amounts = DaybookLine::query()
            ->whereIn('daybook_filing_id', $filings->pluck('id'))
            ->selectRaw('institution_id, kind, direction, '.DaybookReading::SOURCE.' as source, SUM(amount) as total')
            ->groupBy('institution_id', 'kind', 'direction', 'source')
            ->toBase()
            ->get()
            ->groupBy('institution_id');

        return $institutions->mapWithKeys(function (Institution $institution) use ($amounts, $sent, $from, $to) {
            $lines = $this->read($amounts->get($institution->id, collect()), $institution);
            $all = $this->bothWays($lines);

            return [$institution->id => (object) [
                'in' => $this->sum($lines->where('side', DaybookReading::IN)),
                'out' => $this->sum($lines->where('side', DaybookReading::OUT)),
                'net' => $all->in->subtract($all->out),
                'months_sent' => (int) $sent->get($institution->id, 0),
                'months_total' => count($this->months($from[$institution->id], $to)),
            ]];
        })->all();
    }

    private function filings(Collection $institutions, string $from, string $to): Collection
    {
        return DaybookFiling::query()
            ->whereIn('institution_id', $institutions->pluck('id'))
            ->where('is_current', true)
            ->whereBetween('period', [$from, $to])
            ->get();
    }

    /**
     * The grouped sums, each with the side it belongs to and its signed amount.
     */
    private function read(Collection $amounts, Institution $institution): Collection
    {
        $school = InstitutionType::isSchool($institution->type);

        return $amounts->map(function ($line) use ($school) {
            $reading = DaybookReading::of($line->kind, $line->direction, $line->source, $school);
            $amount = (float) $line->total * $reading['sign'];

            return (object) [
                'side' => $reading['side'],
                'kind' => $reading['kind'],
                'direction' => $line->direction,
                'method' => $line->method ?? null,
                'heading' => (string) ($line->heading ?? ''),
                'amount' => $amount,
                // Taken off something else: reversed, cancelled or negative.
                'taken_off' => $reading['side'] !== DaybookReading::APART && $amount < 0 ? -$amount : 0.0,
                'daybook_filing_id' => $line->daybook_filing_id ?? null,
            ];
        });
    }

    /** What came in and went out, money that is neither income nor spending counted by its direction. */
    private function bothWays(Collection $lines): object
    {
        return (object) [
            'in' => $this->sum($lines->filter(fn ($l) => $l->side === DaybookReading::IN || ($l->side === DaybookReading::APART && $l->direction === 'in'))),
            'out' => $this->sum($lines->filter(fn ($l) => $l->side === DaybookReading::OUT || ($l->side === DaybookReading::APART && $l->direction !== 'in'))),
        ];
    }

    private function sum(Collection $lines): Money
    {
        return Money::sum($lines->map(fn ($l) => Money::of(number_format($l->amount, 2, '.', '')))->values()->all());
    }

    private function row(Institution $institution, Collection $filings, Collection $lines, int $monthCount): object
    {
        $in = $lines->where('side', DaybookReading::IN);
        $out = $lines->where('side', DaybookReading::OUT);
        $apart = $lines->where('side', DaybookReading::APART);

        $moneyIn = $this->sum($in);
        $moneyOut = $this->sum($out);

        // Some schools pay salaries, or part of them, as ordinary expenses. The
        // two parts are kept apart, because payroll alone then reads as if the
        // school paid its staff next to nothing.
        $payroll = $this->sum($out->where('kind', 'payroll'));
        $outside = InstitutionType::isSchool($institution->type)
            ? $this->sum($out->where('kind', 'expense')->filter(fn ($l) => DaybookReading::namesSalaries($l->heading)))
            : Money::zero();
        $hasPayroll = $lines->contains(fn ($l) => $l->kind === 'payroll');
        $staffPay = $payroll->add($outside);
        $knowsStaffPay = $hasPayroll || ! $outside->isZero();
        // A hospital's system may send what patients paid among its other income: unknown, not zero.
        $knowsFees = $institution->type !== Capability::HEALTH_TYPE || $lines->contains(fn ($l) => $l->kind === 'fee');

        return (object) [
            'institution' => $institution,
            'months_sent' => $filings->count(),
            'months_total' => $monthCount,
            'has_data' => $filings->isNotEmpty(),
            'money_in' => $moneyIn,
            'money_out' => $moneyOut,
            'difference' => $moneyIn->subtract($moneyOut),
            'fees' => $this->sum($in->where('kind', 'fee')),
            'knows_fees' => $knowsFees,
            'payroll' => $payroll,
            'outside_payroll' => $outside,
            'staff_pay' => $staffPay,
            'other_spending' => $moneyOut->subtract($staffPay),
            // Neither payroll nor a heading that names salaries: unknown, not zero.
            'knows_staff_pay' => $knowsStaffPay,
            'taken_off' => Money::of(number_format($lines->sum('taken_off'), 2, '.', '')),
            'fee_share' => $knowsFees ? $this->share($this->sum($in->where('kind', 'fee')), $moneyIn) : null,
            'staff_share' => $knowsStaffPay ? $this->share($staffPay, $moneyOut) : null,
            // Only of what has a recorded method, or unrecorded money would read as not cash.
            'cash_share' => $this->share($this->sum($in->where('method', 'cash')), $this->sum($in->whereNotNull('method'))),
            'top_spending' => $this->topSpending($out, $moneyOut),
            'apart' => $apart->groupBy('heading')->map(fn (Collection $set, string $heading) => (object) [
                'heading' => $heading,
                'in' => $this->sum($set->where('direction', 'in')),
                'out' => $this->sum($set->where('direction', '!=', 'in')),
            ])->sortBy('heading')->values()->all(),
        ];
    }

    /**
     * What a school spends most on, under its own headings.
     *
     * @return array<int, object>
     */
    private function topSpending(Collection $out, Money $total): array
    {
        return $out->groupBy('heading')
            ->map(fn (Collection $set, string $heading) => (object) [
                'heading' => $heading,
                'amount' => $amount = $this->sum($set)->value(),
                'share' => $this->share(Money::of($amount), $total),
            ])
            ->filter(fn ($item) => (float) $item->amount > 0)
            ->sortByDesc(fn ($item) => (float) $item->amount)
            ->take(5)
            ->values()
            ->all();
    }

    /**
     * What was sent, added up, and whose it is: how many schools are in it and
     * how many of them sent every month. With forty schools one month is nearly
     * always missing, and no total at all left the sum to be done by hand. One
     * still being set up is not waited for, until it has sent something.
     *
     * @param  array<int, object>  $rows
     */
    private function totals(array $rows, int $monthCount): ?object
    {
        $listed = count($rows);
        $of = count(array_filter($rows, fn ($row) => $row->has_data || $row->institution->isLive()));
        $rows = array_values(array_filter($rows, fn ($row) => $row->has_data));

        if ($listed < 2 || $rows === []) {
            return null;
        }

        $total = fn (string $key) => Money::sum(array_map(fn ($row) => $row->{$key}, $rows));

        $every = count(array_filter($rows, fn ($row) => $row->months_sent >= $monthCount));

        return (object) [
            'covered' => count($rows),
            'of' => $of,
            'sent_every_month' => $every,
            'complete' => $every === $of,
            // Listed, with nothing sent and nothing expected yet.
            'setting_up' => $listed - $of,
            'knows_fees' => collect($rows)->every(fn ($row) => $row->knows_fees),
            'knows_staff_pay' => collect($rows)->every(fn ($row) => $row->knows_staff_pay || $row->money_out->isZero()),
            'money_in' => $total('money_in'),
            'money_out' => $total('money_out'),
            'difference' => $total('difference'),
            'fees' => $total('fees'),
            'staff_pay' => $total('staff_pay'),
            'other_spending' => $total('other_spending'),
        ];
    }

    /**
     * Money in and out per school, month by month, read as the totals are. A
     * cell is null if nothing was sent.
     *
     * @param  array<int, string>  $months
     * @return array<int, object{institution: Institution, cells: array<string, ?object>}>
     */
    private function monthly(array $months, Collection $institutions, Collection $filings): array
    {
        $amounts = DaybookLine::query()
            ->whereIn('daybook_filing_id', $filings->pluck('id'))
            ->selectRaw('daybook_filing_id, kind, direction, '.DaybookReading::SOURCE.' as source, SUM(amount) as total')
            ->groupBy('daybook_filing_id', 'kind', 'direction', 'source')
            ->toBase()
            ->get()
            ->groupBy('daybook_filing_id');

        $perSchool = $filings->groupBy('institution_id');

        return $institutions->map(function (Institution $institution) use ($months, $perSchool, $amounts) {
            $own = $perSchool->get($institution->id, collect())->keyBy('period');
            $cells = [];

            foreach ($months as $month) {
                $filing = $own->get($month);
                $lines = $filing ? $this->read($amounts->get($filing->id, collect()), $institution) : null;
                $cells[$month] = $lines === null ? null : (object) [
                    'in' => $this->sum($lines->where('side', DaybookReading::IN)),
                    'out' => $this->sum($lines->where('side', DaybookReading::OUT)),
                ];
            }

            return (object) ['institution' => $institution, 'cells' => $cells];
        })->values()->all();
    }

    /** Null when there is no whole, or when corrections leave a part that is not a share of it. */
    private function share(Money $part, Money $whole): int|float|null
    {
        if ((float) $whole->value() <= 0) {
            return null;
        }

        $share = (float) $part->value() / (float) $whole->value();

        return $share < 0 || $share > 1 ? null : share_number($share);
    }

    /**
     * @return array<int, string>
     */
    private function months(string $from, string $to): array
    {
        $months = [];
        $cursor = Carbon::createFromFormat('!Y-m', $from);

        while ($cursor->format('Y-m') <= $to) {
            $months[] = $cursor->format('Y-m');
            $cursor->addMonth();
        }

        return $months;
    }
}
