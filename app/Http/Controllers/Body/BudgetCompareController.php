<?php

namespace App\Http\Controllers\Body;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BudgetSheet;
use App\Models\Institution;
use App\Support\Excel\Workbook;
use App\Support\InstitutionFilter;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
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
    public function index(Request $request)
    {
        return view('body.budgets.compare', $this->build($request));
    }

    /** The same table as a workbook, for the same month and the same schools. */
    public function export(Request $request): StreamedResponse
    {
        ['period' => $period, 'filter' => $filter, 'rows' => $rows, 'totals' => $totals, 'counted' => $counted] = $this->build($request);
        $words = institution_words();
        $title = __('Budgets compared');
        $subtitle = __('To the end of :month', ['month' => period_text($period)]).($filter->isOn() ? ' · '.$filter->label() : '').' · '.__('Amounts in :currency.', ['currency' => config('platform.currency')]);
        $share = fn (?int $value) => $value === null ? ['v' => __('nothing budgeted'), 'muted' => true] : ['v' => $value / 100, 'fmt' => '0%'];

        AuditLog::log('budgets_compared.exported', null, null, null, array_filter(['period' => $period, 'only' => $filter->label()]));

        $book = new Workbook($title.' · '.period_text($period), $title);
        $book->about($title, __('Each :one\'s budget for the year on its totals, against what has come in and gone out so far.', $words), [
            __('Up to') => __('the end of :month', ['month' => period_text($period)]),
            __('Only') => $filter->label(),
            __('Budget sheets') => __(':count of :total :many sent one for this month.', $words + ['count' => $totals?->covered ?? 0, 'total' => $counted]),
        ], [
            __('Compare "used" with "Year gone": 60% used is fine with 70% of the year gone, worrying with 30% gone.'),
            __('"So far" runs from the start of each :one\'s own budget year.', $words),
            __('The total covers only the :many that sent a budget sheet for the month.', $words),
        ], [__('Budgets') => __('One row for each :one.', $words)]);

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
            $cells = [$row->institution->name, $row->sheet->budget_title, ['v' => $row->year_gone / 100, 'fmt' => '0%']];
            foreach (['income', 'spending', 'capital'] as $part) {
                array_push($cells, Workbook::num($row->{$part}['budget']), Workbook::num($row->{$part}['to_date']), $share($row->{$part}['share']));
            }
            $s->row([...$cells, Workbook::num($row->planned), Workbook::num($row->so_far)]);
        }
        if ($totals) {
            $cells = [$totals->covered === $totals->of ? __('Total') : __('Total for :covered of :total :many', $words + ['covered' => $totals->covered, 'total' => $totals->of]), '', ''];
            foreach (['income', 'spending', 'capital'] as $part) {
                array_push($cells, Workbook::num($totals->{$part}['budget']), Workbook::num($totals->{$part}['to_date']), null);
            }
            $s->row([...$cells, Workbook::num($totals->planned), Workbook::num($totals->so_far)], 'total');
        }
        $s->widths([38, 26, 9, 16, 16, 10, 16, 16, 10, 16, 16, 10, 16, 16]);
        $s->finish(1);

        return $book->download(Workbook::filename($title, (string) $filter->label(), $period));
    }

    /** @return array<string, mixed> what the page and its workbook both show */
    private function build(Request $request): array
    {
        $requested = (string) $request->query('period', '');
        $period = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $requested) ? $requested : \App\Support\ReportingState::lastFinishedMonth();

        $everyone = Institution::query()->active()->orderBy('name')->get();
        $filter = InstitutionFilter::from($request, $everyone);
        $institutions = $filter->apply($everyone);

        $sheets = BudgetSheet::query()
            ->where('period', $period)
            ->where('is_current', true)
            ->whereIn('institution_id', $institutions->pluck('id'))
            ->get()
            ->keyBy('institution_id');

        $rows = $institutions->map(fn (Institution $institution) => $this->row($institution, $sheets->get($institution->id)));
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
            'periodOptions' => collect(range(0, 17))->map(fn (int $i) => Carbon::now()->startOfMonth()->subMonths($i)->format('Y-m'))->all(),
            'rows' => $rows,
            'totals' => $totals,
            'counted' => $counted,
        ];
    }

    private function row(Institution $institution, ?BudgetSheet $sheet): object
    {
        if (! $sheet) {
            return (object) ['institution' => $institution, 'sheet' => null];
        }

        $capital = $sheet->document()['totals']['capital'] ?? ['budget' => 0, 'to_date' => 0];

        $part = fn (float $budget, float $toDate) => [
            'budget' => $budget,
            'to_date' => $toDate,
            'share' => $budget > 0 ? (int) round($toDate / $budget * 100) : null,
        ];

        $income = $part((float) $sheet->income_budget, (float) $sheet->income_to_date);
        $spending = $part((float) $sheet->expenditure_budget, (float) $sheet->expenditure_to_date);
        $capitalPart = $part((float) ($capital['budget'] ?? 0), (float) ($capital['to_date'] ?? 0));
        $yearGone = $sheet->yearGoneShare();

        return (object) [
            'institution' => $institution,
            'sheet' => $sheet,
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
