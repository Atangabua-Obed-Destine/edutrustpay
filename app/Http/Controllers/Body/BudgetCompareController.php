<?php

namespace App\Http\Controllers\Body;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BudgetSheet;
use App\Models\Institution;
use App\Services\BudgetDaybookCheck;
use App\Support\Excel\Workbook;
use App\Support\InstitutionFilter;
use App\Support\PartMonths;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Every school's budget for the year, compared on its totals.
 *
 * Each school keeps its own budget in its own system, line by line, and its
 * budget page here shows that sheet as the bursar reads it. This page sets the
 * schools side by side on the totals only: income, spending and capital, each
 * budgeted against what has come in or gone out so far, and how much of each
 * school's own budget year has passed. Lines are never matched across schools:
 * their budgets are their own.
 *
 * A school with no budget sheet for the month says so, and a total that leaves
 * it out says whose budgets it holds.
 */
class BudgetCompareController extends Controller
{
    public function __construct(private BudgetDaybookCheck $check) {}

    public function index(Request $request)
    {
        return view('body.budgets.compare', $this->build($request));
    }

    /** The same table as a workbook, for the same month and the same schools. */
    public function export(Request $request): StreamedResponse
    {
        ['period' => $period, 'filter' => $filter, 'rows' => $rows, 'totals' => $totals, 'counted' => $counted, 'daybooks' => $daybooks, 'parts' => $parts] = $this->build($request);
        $words = institution_words();
        $title = __('Budgets compared');
        $subtitle = __('To the end of :month', ['month' => period_text($period)]).($filter->isOn() ? ' · '.$filter->label() : '').' · '.__('Amounts in :currency.', ['currency' => config('platform.currency')]);
        $share = fn (int|float|null $value) => $value === null ? ['v' => __('nothing budgeted'), 'muted' => true] : Workbook::share($value / 100);

        AuditLog::log('budgets_compared.exported', null, null, null, array_filter(['period' => $period, 'only' => $filter->label()]));

        $book = new Workbook($title.' · '.period_text($period), $title);
        $book->about($title, __('Each :one\'s budget for the year on its totals, against what has come in and gone out so far.', $words), [
            __('Up to') => __('the end of :month', ['month' => period_text($period)]),
            __('Only') => $filter->label(),
            __('Budget sheets') => __(':count of :total :many sent one for this month.', institution_words_of($counted, $words) + ['count' => $totals?->covered ?? 0, 'total' => $counted]),
            __('Only in part') => $parts->text(),
        ], [
            __('Compare "used" with "Year gone": 60% used is fine with 70% of the year gone, worrying with 30% gone.'),
            __('"So far" runs from the start of each :one\'s own budget year.', $words),
            __('The total covers only the :many that sent a budget sheet for the month.', $words),
            ...($daybooks->checked ? [__('"So far" adds up the lines of each budget. Money booked to none of them is not in it: the sheet "Against the daybook" gives what the daybook of the same months shows.')] : []),
            ...($daybooks->explains ? [__('Some budget sheets also give what is neither income nor spending, such as a loan or a bill that is paid later. Those are checked as a whole, in the last three columns of "Against the daybook".')] : []),
        ], [__('Budgets') => __('One row for each :one.', $words)] + ($daybooks->checked ? [__('Against the daybook') => __('Income and spending so far by the budget sheet and by the daybook of the same months.')] : []));

        $s = $book->sheet(__('Budgets'));
        $s->heading($title, $subtitle, 14);
        $s->header([
            __(':One', $words), __('Budget year'), __('Year gone'),
            __('Income budgeted'), __('Income so far'), __('Income received'),
            __('Spending budgeted'), __('Spending so far'), __('Spending used'),
            __('Capital budgeted'), __('Capital so far'), __('Capital used'),
            __('Planned result'), __('Result so far'),
        ], 45);
        foreach ($rows as $row) {
            if (! $row->sheet) {
                $s->row([$row->institution->name, ['v' => __('no budget sheet for this month'), 'muted' => true]]);

                continue;
            }
            $cells = [$row->institution->name, $row->sheet->budget_title, Workbook::share($row->year_gone / 100)];
            foreach (['income', 'spending', 'capital'] as $part) {
                array_push($cells, Workbook::num($row->{$part}['budget']), Workbook::num($row->{$part}['to_date']), $share($row->{$part}['share']));
            }
            $s->row([...$cells, Workbook::num($row->planned), Workbook::num($row->so_far)]);
        }
        if ($totals) {
            $cells = [$totals->covered === $totals->of ? __('Total') : __('Total for :covered of :total :many', institution_words_of($totals->of, $words) + ['covered' => $totals->covered, 'total' => $totals->of]), '', ''];
            foreach (['income', 'spending', 'capital'] as $part) {
                array_push($cells, Workbook::num($totals->{$part}['budget']), Workbook::num($totals->{$part}['to_date']), null);
            }
            $s->row([...$cells, Workbook::num($totals->planned), Workbook::num($totals->so_far)], 'total');
        }
        $s->widths([38, 26, 9, 16, 16, 10, 16, 16, 10, 16, 16, 10, 16, 16]);
        $s->finish(1);

        if ($daybooks->checked) {
            $s = $book->sheet(__('Against the daybook'));
            // A sheet that explains the difference itself is checked as a whole, in columns of its own.
            $whole = $rows->contains(fn ($row) => ($row->daybook ?? null)?->whole !== null);
            $s->heading(__('The budget sheet against the daybook of the same months'), $subtitle, $whole ? 10 : 7);
            $s->header([__(':One', $words), __('Income by the budget lines'), __('Received by the daybook'), __('Daybook less budget lines'), __('Spending and capital by the budget lines'), __('Spent by the daybook'), __('Daybook less budget lines'),
                ...($whole ? [__('Income less everything else on the budget sheet'), __('Money in less money out by the daybook'), __('Daybook less budget sheet')] : [])], 45);
            foreach ($rows as $row) {
                if (! ($row->daybook ?? null)) {
                    continue;
                }
                if ($row->daybook->state === BudgetDaybookCheck::UNKNOWN) {
                    $s->row([$row->institution->name, ['v' => __('the daybook of these months is not complete'), 'muted' => true]]);

                    continue;
                }
                $s->row([$row->institution->name, ...collect([$row->daybook->income, $row->daybook->spending, ...($whole ? [$row->daybook->whole] : [])])->flatMap(fn ($side) => $side === null ? [null, null, null] : [
                    Workbook::num($side->lines), Workbook::num($side->daybook), $side->differs ? Workbook::num($side->difference) : 0,
                ])]);
            }
            $s->widths([38, 18, 18, 18, 18, 18, 18, ...($whole ? [18, 18, 18] : [])]);
            $s->finish(1);
        }

        return $book->download(Workbook::filename($title, (string) $filter->label(), $period));
    }

    /** @return array<string, mixed> what the page and its workbook both show */
    private function build(Request $request): array
    {
        $requested = (string) $request->query('period', '');
        $period = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $requested) ? $requested : \App\Support\ReportingState::lastFinishedMonth();

        $everyone = Institution::query()->reporting()->active()->orderBy('name')->get();
        $filter = InstitutionFilter::from($request, $everyone);
        $institutions = $filter->apply($everyone);

        $sheets = BudgetSheet::query()
            ->where('period', $period)
            ->where('is_current', true)
            ->whereIn('institution_id', $institutions->pluck('id'))
            ->get()
            ->keyBy('institution_id');

        $daybooks = $this->check->of($institutions, $sheets, $period);
        $rows = $institutions->map(fn (Institution $institution) => $this->row($institution, $sheets->get($institution->id), $daybooks[$institution->id] ?? null));
        $sent = $rows->filter(fn ($row) => $row->sheet !== null);
        // One still being set up is expected to send nothing yet.
        $counted = $rows->filter(fn ($row) => $row->institution->counts($row->sheet !== null))->count();

        $sum = fn (string $part, string $column) => $sent->sum(fn ($row) => $row->{$part}[$column]);

        $totals = $sent->isEmpty() ? null : (object) [
            'covered' => $sent->count(),
            'of' => $counted,
            'income' => ['budget' => $sum('income', 'budget'), 'to_date' => $sum('income', 'to_date')],
            'spending' => ['budget' => $sum('spending', 'budget'), 'to_date' => $sum('spending', 'to_date')],
            'capital' => ['budget' => $sum('capital', 'budget'), 'to_date' => $sum('capital', 'to_date')],
            'planned' => $sent->sum('planned'),
            'so_far' => $sent->sum('so_far'),
            'years_differ' => $sent->pluck('sheet.budget_title')->unique()->count() > 1,
        ];

        return [
            'period' => $period,
            'filter' => $filter,
            'periodOptions' => collect(range(0, 17))->map(fn (int $i) => local_today()->startOfMonth()->subMonths($i)->format('Y-m'))->all(),
            'rows' => $rows,
            'totals' => $totals,
            'counted' => $counted,
            'daybooks' => $this->againstDaybooks($sent),
            'parts' => PartMonths::among($institutions, $sheets),
        ];
    }

    /**
     * The sheets against the daybooks of the same months, for all of them: how
     * many could be checked, which differ, and what is on no line of a budget.
     * Sheets that explain the rest themselves are counted apart (whole).
     *
     * @param  \Illuminate\Support\Collection<int, object>  $sent
     * @return object{checked: int, explains: bool, unknown: list<string>, differ: \Illuminate\Support\Collection<int, object>, by_lines: int, whole: int, income: float, spending: float}
     */
    private function againstDaybooks($sent): object
    {
        $asked = $sent->filter(fn ($row) => $row->daybook !== null);
        $differ = $asked->filter(fn ($row) => $row->daybook->state === BudgetDaybookCheck::DIFFER)->values();
        [$whole, $byLines] = $differ->partition(fn ($row) => $row->daybook->whole !== null);

        return (object) [
            'checked' => $asked->count(),
            'explains' => $asked->contains(fn ($row) => $row->daybook->whole !== null),
            'unknown' => $asked->filter(fn ($row) => $row->daybook->state === BudgetDaybookCheck::UNKNOWN)->map(fn ($row) => $row->institution->name)->values()->all(),
            'differ' => $differ,
            'by_lines' => $byLines->count(),
            'whole' => $whole->count(),
            'income' => $byLines->sum(fn ($row) => $row->daybook->income->difference),
            'spending' => $byLines->sum(fn ($row) => $row->daybook->spending->difference),
        ];
    }

    private function row(Institution $institution, ?BudgetSheet $sheet, ?object $daybook): object
    {
        if (! $sheet) {
            return (object) ['institution' => $institution, 'sheet' => null, 'daybook' => null];
        }

        $capital = $sheet->document()['totals']['capital'] ?? ['budget' => 0, 'to_date' => 0];

        $part = fn (float $budget, float $toDate) => [
            'budget' => $budget,
            'to_date' => $toDate,
            'share' => $budget > 0 ? share_number($toDate / $budget) : null,
        ];

        $income = $part((float) $sheet->income_budget, (float) $sheet->income_to_date);
        $spending = $part((float) $sheet->expenditure_budget, (float) $sheet->expenditure_to_date);
        $capitalPart = $part((float) ($capital['budget'] ?? 0), (float) ($capital['to_date'] ?? 0));
        $yearGone = $sheet->yearGoneShare();

        return (object) [
            'institution' => $institution,
            'sheet' => $sheet,
            'daybook' => $daybook,
            'year_gone' => $yearGone,
            'income' => $income,
            'spending' => $spending,
            'capital' => $capitalPart,
            // Spending well ahead of the year is the one thing worth flagging.
            'spending_ahead' => $spending['share'] !== null && $spending['share'] > $yearGone + 10,
            'income_behind' => $income['share'] !== null && $income['share'] + 10 < $yearGone,
            'planned' => $income['budget'] - $spending['budget'] - $capitalPart['budget'],
            'so_far' => $income['to_date'] - $spending['to_date'] - $capitalPart['to_date'],
        ];
    }
}
