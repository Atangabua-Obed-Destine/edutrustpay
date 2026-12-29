<?php

namespace App\Http\Controllers\Body;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\DaybookFiling;
use App\Models\DaybookLine;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Services\DaybookAnalysisService;
use App\Support\BodyContext;
use App\Support\DaybookReading;
use App\Support\Excel\Workbook;
use App\Support\InstitutionFilter;
use App\Support\InstitutionType;
use App\Support\MonthRange;
use EdutrustPay\Contract\Capability;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reading a school's daybook, and comparing schools by theirs.
 *
 * The school page has its own permission because its lines name people, and every
 * read is written to the audit log. The comparison shows no names, so it can be
 * given to people who should not read individual lines.
 */
class DaybookController extends Controller
{
    public function show(Request $request, Institution $institution)
    {
        $filings = DaybookFiling::query()
            ->where('institution_id', $institution->id)
            ->where('is_current', true)
            ->orderByDesc('period')
            ->get();

        $period = $this->month($request->query('period')) ?? $filings->first()?->period ?? \App\Support\ReportingState::lastFinishedMonth();
        $filing = $filings->firstWhere('period', $period);

        $filters = [
            'q' => trim((string) $request->query('q', '')),
            'direction' => in_array($request->query('direction'), ['in', 'out'], true) ? $request->query('direction') : '',
            'kind' => array_key_exists((string) $request->query('kind'), DaybookLine::KINDS) ? (string) $request->query('kind') : '',
            'method' => array_key_exists((string) $request->query('method'), DaybookLine::METHODS) ? (string) $request->query('method') : '',
        ];

        $lines = null;
        $totals = null;

        if ($filing) {
            $query = DaybookLine::query()->where('daybook_filing_id', $filing->id)
                ->when($filters['direction'], fn ($q, $v) => $q->where('direction', $v))
                ->when($filters['kind'], fn ($q, $v) => $q->where('kind', $v))
                ->when($filters['method'], fn ($q, $v) => $q->where('method', $v))
                ->when($filters['q'], function ($q, $v) {
                    $like = '%'.addcslashes($v, '%_\\').'%';
                    $q->where(fn ($inner) => $inner->where('description', 'like', $like)
                        ->orWhere('party', 'like', $like)
                        ->orWhere('ref', 'like', $like)
                        ->orWhere('heading', 'like', $like));
                });

            $totals = (clone $query)
                ->selectRaw("COUNT(*) as entries,
                    COALESCE(SUM(CASE WHEN direction = 'in' THEN amount END), 0) as money_in,
                    COALESCE(SUM(CASE WHEN direction = 'out' THEN amount END), 0) as money_out")
                ->toBase()
                ->first();

            $lines = $query->orderBy('line_date')->orderBy('id')->paginate(50)->withQueryString();
        }

        AuditLog::log('daybook.viewed', Institution::class, $institution->id, null, [
            'period' => $period,
            'search' => $filters['q'] ?: null,
        ]);

        $againstReport = $filing ? $this->againstReport($institution, $filing) : null;
        $lineNotes = $filing ? $this->lineNotes($institution, $filing) : [];

        return view('body.daybook.show', compact('institution', 'filings', 'period', 'filing', 'filters', 'lines', 'totals', 'againstReport', 'lineNotes'));
    }

    /**
     * The daybook against the month's report: money in less money out here, and
     * the change in cash there. The two come from different parts of a school's
     * system, and what one leaves out is worth knowing before either is relied
     * on. Whole month, whatever filter is on. Schools only: a health facility's
     * report counts its cash another way.
     *
     * Which was sent first is given too: what was booked between the two is in
     * the later one only, and then the older one is what to ask for again.
     *
     * @return object{state: string, daybook?: float, report?: float, difference?: float, report_sent?: \DateTimeInterface, daybook_sent?: \DateTimeInterface, older?: ?string}|null
     */
    private function againstReport(Institution $institution, DaybookFiling $filing): ?object
    {
        if (! InstitutionType::isSchool($institution->type)) {
            return null;
        }

        $report = PeriodReport::query()->where('institution_id', $institution->id)
            ->where('period', $filing->period)->where('is_current', true)->first();

        if (! $report) {
            return (object) ['state' => 'no_report'];
        }

        if (! $report->declares(Capability::LEDGER) || $report->cash_movement === null) {
            return (object) ['state' => 'no_cash'];
        }

        $daybook = (float) $filing->money_in - (float) $filing->money_out;
        $difference = (float) $report->cash_movement - $daybook;
        // The day each was made, which every page calls "sent". A system sends both within minutes: neither is then the older.
        [$reportSent, $daybookSent] = [$report->generated_at, $filing->generated_at];
        $apart = abs($reportSent->diffInMinutes($daybookSent)) >= 60;

        return (object) [
            // Under one franc is rounding, not money.
            'state' => abs($difference) < 1 ? 'agree' : 'differ',
            'daybook' => $daybook,
            'report' => (float) $report->cash_movement,
            'difference' => $difference,
            'report_sent' => $reportSent,
            'daybook_sent' => $daybookSent,
            'older' => ! $apart ? null : ($reportSent->lessThan($daybookSent) ? 'report' : 'daybook'),
        ];
    }

    /**
     * What makes the totals of this page differ from Compare schools, which
     * takes a reversal off what it reversed and keeps loans apart.
     *
     * @return list<string>
     */
    private function lineNotes(Institution $institution, DaybookFiling $filing): array
    {
        if (! InstitutionType::isSchool($institution->type)) {
            return [];
        }

        $sides = DaybookLine::query()->where('daybook_filing_id', $filing->id)
            ->selectRaw('kind, direction, '.DaybookReading::SOURCE.' as source')
            ->groupBy('kind', 'direction', 'source')->toBase()->get()
            ->map(fn ($l) => DaybookReading::of($l->kind, $l->direction, $l->source));

        return array_values(array_filter([
            $sides->contains(fn ($r) => $r['sign'] < 0) ? __('A payment that was reversed is a line of its own the other way: a salary payment taken back is counted in money in here.') : null,
            $sides->contains(fn ($r) => $r['side'] === DaybookReading::APART) ? __('Loans, money moved between accounts and opening balances are counted here too, though they are neither income nor spending.') : null,
        ]));
    }

    public function compare(Request $request, DaybookAnalysisService $analysis)
    {
        return view('body.daybook.compare', $this->comparison($request, $analysis));
    }

    /** The comparison as a workbook: the same schools, months and heading as the page. */
    public function compareXlsx(Request $request, DaybookAnalysisService $analysis): StreamedResponse
    {
        $data = $this->comparison($request, $analysis);
        ['range' => $range, 'filter' => $filter, 'comparison' => $comparison, 'heading' => $heading] = $data;
        $words = institution_words();
        $rows = collect($comparison['rows']);
        $sent = $rows->filter(fn ($row) => $row->has_data);

        AuditLog::log('daybook_comparison.exported', null, null, null, array_filter([
            'from' => $range->from, 'to' => $range->to, 'only' => $filter->label(), 'heading' => $heading?->heading,
        ]));

        $title = __('Compare :many', ['many' => $words['many']]);
        $num = fn ($money) => Workbook::num($money->value());
        $share = fn ($value) => $value === null ? ['v' => __('cannot be worked out'), 'muted' => true] : Workbook::share($value / 100);
        $notSent = ['v' => __('not sent'), 'muted' => true];
        // Nothing sent and nothing expected yet: not one that failed to send.
        $settingUp = ['v' => __('still being set up'), 'muted' => true];
        $waitedFor = $rows->mapWithKeys(fn ($row) => [$row->institution->id => $row->institution->counts($row->has_data)]);
        $asked = $waitedFor->filter()->count();
        $currency = __('Amounts in :currency.', ['currency' => config('platform.currency')]);
        $subtitle = $range->span().($filter->isOn() ? ' · '.$filter->label() : '');

        $book = new Workbook($title.' · '.$range->span(), $title);
        $book->about($title, __('Money in and money out from the daybooks, side by side.'), [
            __('Months') => $range->span(),
            __('Only') => $filter->label(),
            __('Daybooks') => __(':count of :total :many sent at least one of these months.', institution_words_of($asked, $words) + ['count' => $sent->count(), 'total' => $asked]),
            __('Only in part') => $data['parts']->text(),
        ], array_values(array_filter([
            __('Look at "Months sent" first: :many that sent fewer months have smaller totals for that reason alone.', $words),
            __('A payment that was reversed, or a receipt that was cancelled, is taken off what it corrected.'),
            $sent->contains(fn ($row) => $row->apart !== []) ? __('Loans, money moved between accounts and opening balances are on their own sheet and in no other figure.') : null,
            $sent->contains(fn ($row) => ! $row->outside_payroll->isZero()) ? __('"Staff pay outside payroll" is what was recorded under a heading that names salaries or wages.') : null,
            __('"not sent" is not a nought: nothing arrived for that month.'),
        ])), array_filter([
            __('Side by side') => __('One row for each :one.', $words),
            __('Neither income nor spending') => $sent->contains(fn ($row) => $row->apart !== []) ? __('Loans, transfers and the like, by heading.') : null,
            __('One heading') => $heading?->heading,
            __('Month by month') => __('Money in and money out for each month.'),
        ]));

        $s = $book->sheet(__('Side by side'));
        $s->heading($title, $subtitle.' · '.$currency, 13);
        $isHealth = \App\Support\Sector::isHealth(); // A hospital has no fees: its patients pay.
        $s->header([__(':One', $words), __('Months sent'), __('Of'), __('Money in'), __('Money out'), __('In less out'), $isHealth ? __('Paid by patients') : __('Fees'), __('Staff pay through payroll'), __('Staff pay outside payroll'), __('Other spending'), $isHealth ? __('Income from patients') : __('Income from fees'), __('Spending on staff pay'), __('Money in taken as cash')], 45);
        foreach ($rows as $row) {
            if (! $row->has_data) {
                $s->row($waitedFor[$row->institution->id] ? [$row->institution->name, 0, $row->months_total, $notSent] : [$row->institution->name, null, null, $settingUp]);

                continue;
            }
            $s->row([
                $row->institution->name, $row->months_sent, $row->months_total,
                $num($row->money_in), $num($row->money_out), $num($row->difference), $row->knows_fees ? $num($row->fees) : ['v' => __('not shown apart'), 'muted' => true],
                $row->knows_staff_pay ? $num($row->payroll) : ['v' => __('not shown in the daybook'), 'muted' => true],
                $row->knows_staff_pay ? $num($row->outside_payroll) : null,
                $num($row->other_spending),
                $share($row->fee_share), $share($row->staff_share), $share($row->cash_share),
            ]);
        }
        if ($totals = $comparison['totals']) {
            $s->row([$totals->complete && $totals->setting_up === 0 ? __('Total, every :one', $words) : __('Total for :covered of :total :many', institution_words_of($totals->of, $words) + ['covered' => $totals->covered, 'total' => $totals->of]), '', '', $num($totals->money_in), $num($totals->money_out), $num($totals->difference), $totals->knows_fees ? $num($totals->fees) : '', '', '', $num($totals->other_spending)], 'total');
            if (! $totals->complete) {
                $s->row([__('Sent every month: :n of :total', ['n' => $totals->sent_every_month, 'total' => $totals->of])], 'note');
            }
        }
        $s->widths([36, 9, 6, 16, 16, 16, 16, 16, 16, 16, 12, 12, 12]);
        $s->finish(1);

        if ($sent->contains(fn ($row) => $row->apart !== [])) {
            $s = $book->sheet(__('Neither income nor spending'));
            $s->heading(__('Money that is neither income nor spending'), $subtitle.' · '.$currency, 4);
            $s->header([__(':One', $words), __('Heading'), __('Came in'), __('Went out')]);
            foreach ($sent as $row) {
                foreach ($row->apart as $item) {
                    $s->row([$row->institution->name, $item->heading, $num($item->in), $num($item->out)]);
                }
            }
            $s->widths([36, 44, 16, 16]);
            $s->finish(1);
        }

        if ($heading) {
            $sides = $heading->sides ?: ['in'];
            $sideNames = ['in' => __('Money in'), 'out' => __('Money out')];
            $months = $heading->months;
            $s = $book->sheet(__('One heading'));
            $s->heading($heading->heading, $subtitle.' · '.$currency, count($months) + 3);
            $s->header([__(':One', $words), '', ...array_map('period_text', $months), __('Together')], 45);
            foreach ($sides as $side) {
                foreach ($heading->rows as $row) {
                    $s->row([$row->institution->name, $sideNames[$side], ...array_map(fn ($m) => $row->cells[$m] ? $num($row->cells[$m]->{$side}) : $notSent, $months), $num($row->{$side})]);
                }
                $s->row([__('Total of what was sent'), $sideNames[$side], ...array_map(fn ($m) => $heading->totals->cells[$m] ? $num($heading->totals->cells[$m]->{$side}) : null, $months), $num($heading->totals->{$side})], 'total');
            }
            $s->widths([36, 12, ...array_fill(0, count($months) + 1, 14)]);
            $s->finish(2, filter: false);
        }

        $months = $comparison['months'];
        $s = $book->sheet(__('Month by month'));
        $s->heading(__('Month by month'), $subtitle.' · '.$currency, count($months) + 2);
        $s->header([__(':One', $words), '', ...array_map('period_text', $months)], 45);
        foreach ($comparison['monthly'] as $line) {
            foreach (['in' => __('Money in'), 'out' => __('Money out')] as $side => $label) {
                $s->row([$line->institution->name, $label, ...array_map(fn ($m) => $line->cells[$m] ? $num($line->cells[$m]->{$side}) : ($waitedFor[$line->institution->id] ?? true ? $notSent : $settingUp), $months)]);
            }
        }
        $s->widths([36, 12, ...array_fill(0, count($months), 14)]);
        $s->finish(2);

        return $book->download(Workbook::filename($title, (string) $filter->label(), $range->from, $range->to));
    }

    /** @return array<string, mixed> what the page and its workbook both show */
    private function comparison(Request $request, DaybookAnalysisService $analysis): array
    {
        $yearStart = BodyContext::currentBody()?->fiscal_year_start_month;
        $range = MonthRange::fromRequest($request, 'last_6', $yearStart);
        [$from, $to] = [$range->from, $range->to];

        $institutions = Institution::query()->reporting()->active()->orderBy('name')->get();
        $filter = InstitutionFilter::from($request, $institutions);
        $institutions = $filter->apply($institutions);

        $comparison = $analysis->compare($institutions, $from, $to);

        // Only a heading that is in these daybooks, never one typed into the address.
        $heading = $request->query('heading');
        $heading = is_string($heading) ? $analysis::named($comparison['headings'], $heading) : null;
        $heading = $heading !== null ? $analysis->heading($institutions, $from, $to, $heading) : null;

        return [
            'from' => $from,
            'to' => $to,
            'range' => $range,
            'yearStart' => $yearStart,
            'filter' => $filter,
            'comparison' => $comparison,
            'parts' => \App\Support\PartMonths::among($institutions, $comparison['filings']),
            'heading' => $heading,
            'budgetSheets' => \App\Models\BudgetSheet::query()->where('period', $to)->where('is_current', true)
                ->whereIn('institution_id', $institutions->pluck('id'))->get()->keyBy('institution_id'),
        ];
    }

    private function month(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) ? $value : null;
    }
}
