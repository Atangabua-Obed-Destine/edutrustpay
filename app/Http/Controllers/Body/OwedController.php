<?php

namespace App\Http\Controllers\Body;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Institution;
use App\Services\ConsolidationService;
use App\Support\Excel\Workbook;
use App\Support\Figure;
use App\Support\FigureAggregate;
use App\Support\InstitutionFilter;
use App\Support\PartMonths;
use App\Support\Sector;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * What is owed, a row for each school: to it by age, by it, what its staff
 * were paid in the month, and the tax and social insurance it had not yet paid
 * over. All of it is in the monthly reports already; read one school at a time
 * it never showed which of forty was in trouble.
 */
class OwedController extends Controller
{
    public function index(Request $request, ConsolidationService $consolidation)
    {
        return view('body.owed', $this->build($request, $consolidation));
    }

    /** The same table as a workbook, for the same month and the same schools. */
    public function export(Request $request, ConsolidationService $consolidation): StreamedResponse
    {
        ['period' => $period, 'filter' => $filter, 'rows' => $rows, 'totals' => $totals, 'counted' => $counted, 'parts' => $parts] = $this->build($request, $consolidation);
        $words = institution_words();
        $title = __('What is owed');
        $columns = [
            'receivables_total' => __('Owed to it, in all'), 'fees_owed' => __('Of which fees for this school year'), 'receivables_0_30' => __('Owed to it, up to 30 days'), 'receivables_31_60' => __('Owed to it, 31 to 60 days'),
            'receivables_61_90' => __('Owed to it, 61 to 90 days'), 'receivables_90_plus' => __('Owed to it, over 90 days'),
            'payables_total' => __('Owed by it, in all'), 'payables_0_30' => __('Owed by it, up to 30 days'), 'payables_31_60' => __('Owed by it, 31 to 60 days'),
            'payables_61_90' => __('Owed by it, 61 to 90 days'), 'payables_90_plus' => __('Owed by it, over 90 days'),
            'staff_cost' => __('Staff pay in the month'), 'statutory_liabilities' => __('Tax and social insurance not yet paid over'),
        ];
        $cell = fn (Figure $figure) => $figure->hasValue() ? Workbook::num($figure->money()->value()) : ['v' => $figure->label(), 'muted' => true];
        $subtitle = __('At the end of :month', ['month' => period_text($period)]).($filter->isOn() ? ' · '.$filter->label() : '').' · '.__('Amounts in :currency.', ['currency' => config('platform.currency')]);

        AuditLog::log('owed.exported', null, null, null, array_filter(['period' => $period, 'only' => $filter->label()]));

        $book = new Workbook($title.' · '.period_text($period), $title);
        $book->about($title, __('What each :one was owed, what it owed, its staff pay and the taxes it had not yet paid over.', $words), [
            __('At the end of') => period_text($period),
            __('Only') => $filter->label(),
            __('Sent at least one of these') => __(':count of :total :many', institution_words_of($counted, $words) + ['count' => $rows->where('sends', true)->count(), 'total' => $counted]),
            __('Only in part') => $parts->text(),
        ], [
            __('A figure that did not arrive says so. It is not nought, and it is in no total.'),
            __('"How many it covers", at the foot, says how many :many each total adds up.', $words),
            __('What is owed in all comes from the books of :a_one, and can hold fees of earlier years and other debts. The fees for this school year come from its fee records, so the two can differ. When the difference is large, ask the :one what makes it up.', $words),
            __('Staff pay counts what went through payroll. Salaries recorded as ordinary spending are not in it.'),
        ], [$title => __('One row for each :one.', $words)]);

        $s = $book->sheet($title);
        $s->heading($title, $subtitle, count($columns) + 1);
        $s->header([__(':One', $words), ...array_values($columns)], 60);
        foreach ($rows as $row) {
            $s->row([$row->institution->name, ...array_map(fn ($column) => $cell($row->{$column}), array_keys($columns))]);
        }
        $s->row([__('Total'), ...array_map(fn ($column) => $totals[$column]->hasFigures() ? Workbook::num($totals[$column]->total()->value()) : null, array_keys($columns))], 'total');
        $s->row([__('How many it covers'), ...array_map(fn ($column) => __(':n of :total', ['n' => $totals[$column]->coveredCount(), 'total' => $totals[$column]->total_sources()]), array_keys($columns))], 'note');
        $s->widths([38, ...array_fill(0, count($columns), 15)]);
        $s->finish(1);

        return $book->download(Workbook::filename($title, (string) $filter->label(), $period));
    }

    /** @return array{period: string, filter: InstitutionFilter, rows: \Illuminate\Support\Collection<int, object>, totals: array<string, FigureAggregate>, counted: int, parts: PartMonths} */
    private function build(Request $request, ConsolidationService $consolidation): array
    {
        abort_if(Sector::isHealth() || Sector::isBusiness(), 404);

        $period = (string) $request->query('period', '');
        $period = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) ? $period : \App\Support\ReportingState::lastFinishedMonth();

        $everyone = Institution::query()->reporting()->active()->with('capabilities')->orderBy('name')->get();
        $filter = InstitutionFilter::from($request, $everyone);
        $institutions = $filter->apply($everyone);
        $owed = $consolidation->owed($institutions, $period);

        $rows = collect($owed['rows']);

        return ['period' => $period, 'filter' => $filter, 'rows' => $rows, 'totals' => $owed['totals'],
            // Of those with a figure here.
            'parts' => PartMonths::among($institutions, $owed['reports']->whereIn('institution_id', $rows->where('sends', true)->pluck('institution.id'))),
            // One still being set up, with nothing sent, is not waited for.
            'counted' => $rows->reject(fn ($row) => $row->receivables_total->state() === Figure::SETTING_UP)->count()];
    }
}
