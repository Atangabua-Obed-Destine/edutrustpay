<?php

namespace App\Http\Controllers\Body;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Institution;
use App\Services\ConsolidationService;
use App\Support\BodyContext;
use App\Support\Excel\Workbook;
use App\Support\Figure;
use App\Support\InstitutionFilter;
use App\Support\MonthRange;
use App\Support\PartMonths;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The consolidated statement, in OHADA shape, on screen, as PDF and for Excel:
 * one month, or the start of a year up to that month; every institution, or
 * one deanery or type of them. All three say the same.
 */
class ConsolidationController extends Controller
{
    public function show(Request $request, ConsolidationService $consolidation)
    {
        $data = $this->build($request, $consolidation);

        return view('body.consolidation', $data);
    }

    /**
     * Export in the shape the auditors already use (brief §10).
     *
     * The coverage statement travels INTO the PDF. A statement that leaves the
     * console loses every hyperlink and every tooltip that might have explained
     * a gap, so if coverage were only rendered on screen the exported version
     * would be the most authoritative-looking and least honest artefact the
     * platform produces.
     */
    public function export(Request $request, ConsolidationService $consolidation)
    {
        $data = $this->build($request, $consolidation);
        $this->record($data);

        return Pdf::loadView('body.consolidation-pdf', $data)
            ->setPaper('a4')
            ->download(sprintf('consolidated-%s-%s.pdf', $data['body']?->slug ?? 'body', $data['months'][0] === $data['period'] ? $data['period'] : $data['months'][0].'-to-'.$data['period']));
    }

    /** The same statement as a workbook. */
    public function excel(Request $request, ConsolidationService $consolidation): StreamedResponse
    {
        $data = $this->build($request, $consolidation);
        $this->record($data);

        ['position' => $position, 'filter' => $filter, 'span' => $span, 'ranged' => $ranged, 'classNames' => $classNames] = $data;
        $words = institution_words();
        $title = __('All :many together', ['many' => $words['many']]);
        $cell = fn (Figure $figure) => $figure->hasValue() ? Workbook::num($figure->money()->value()) : ['v' => $figure->label(), 'muted' => true];
        $total = fn ($aggregate) => $aggregate->hasFigures() ? Workbook::num($aggregate->total()->value()) : ['v' => __('no figures yet'), 'muted' => true];
        $subtitle = $span.($filter->isOn() ? ' · '.$filter->label() : '').' · '.__('Amounts in :currency.', ['currency' => config('platform.currency')]);

        $book = new Workbook($title.' · '.$span, $title);
        $book->about($title, __('Income and spending added up by account class, from the monthly reports.'), [
            __('Months') => $span,
            __('Only') => $filter->label(),
            __('Covers') => $position['income']->coverageStatement(),
            __('Only in part') => $data['parts']->text(),
            __('Months missing') => $data['gaps']->isEmpty() ? null : trans_choice('{1}One :one in the totals did not send every month.|[2,*]:count :many in the totals did not send every month.', $data['gaps']->count(), $words + ['count' => $data['gaps']->count()]),
        ], [
            __('A :one whose figure is missing is left out of the total and named on the last sheet, never counted as nought.', $words),
            __('"How many it covers", under the total, says how many :many each total adds up.', $words),
            __(':Many may book the same kind of money under different classes, so compare them by class with care.', $words),
            $ranged ? __('Cash is as it stood at the end of :month. Income and spending are added up over the months.', ['month' => period_text($data['period'])]) : __('Cash is as it stood at the end of the month.'),
        ], [
            __('By account class') => __('Income and spending, with how many :many each class covers.', $words),
            __('By :one', $words) => __('One row for each :one.', $words),
            __('Not in the totals') => __('Who is left out, and why.'),
        ]);

        $s = $book->sheet(__('By account class'));
        $s->heading($title, $subtitle, 3);
        $s->header([__('Account class'), __('Amount'), __(':Many', $words)]);
        foreach ([['income', __('Income')], ['expenditure', __('Spending')]] as [$section, $heading]) {
            $s->row([$heading], 'section');
            foreach ($data[$section] as $group => $aggregate) {
                $s->row([class_label((string) $group, $classNames[$group] ?? null), $total($aggregate), $aggregate->coveredCount()]);
            }
            $s->row([__('Total'), $total($position[$section]), $position[$section]->coveredCount()], 'total');
        }
        $s->gap();
        foreach ([['surplus', __('Income less spending')], ['cash_closing', __('Cash at the end of :month', ['month' => period_text($data['period'])])]] as [$key, $label]) {
            $s->row([$label, $total($position[$key]), $position[$key]->coveredCount()], 'total');
        }
        $s->widths([58, 18, 12]);
        $s->finish(1, filter: false, portrait: true);

        $s = $book->sheet(__('By :one', $words));
        $s->heading(__('By :one', $words), $subtitle, 7);
        $s->header([__(':One', $words), __('Income'), __('Spending'), __('Income less spending'), __('Cash at the end'), __('Months counted'), __('Months missing')]);
        foreach ($position['rows'] as $row) {
            $s->row([
                $row->institution->name, $cell($row->income), $cell($row->expenditure), $cell($row->surplus), $cell($row->cash_closing),
                $ranged ? $row->months_sent : ($row->income->hasValue() ? 1 : 0),
                $ranged ? implode(', ', array_map('period_text', $row->missing_months)) : '',
            ]);
        }
        $added = [$position['income'], $position['expenditure'], $position['surplus'], $position['cash_closing']];
        $s->row([__('Total'), ...array_map($total, $added)], 'total');
        $s->row([__('How many it covers'), ...array_map(fn ($aggregate) => __(':n of :total', ['n' => $aggregate->coveredCount(), 'total' => $aggregate->total_sources()]), $added)], 'note');
        $s->widths([40, 17, 17, 17, 17, 10, 44]);
        $s->finish(1);

        $s = $book->sheet(__('Not in the totals'));
        $s->heading(__('Not in the totals'), $subtitle, 2);
        $s->header([__(':One', $words), __('Why')]);
        foreach ($data['leftOut'] as $reason => $names) {
            foreach ($names as $name) {
                $s->row([$name, $reason]);
            }
        }
        foreach ($data['gaps'] as $row) {
            $s->row([$row->institution->name, __('In the totals, without :months', ['months' => implode(', ', array_map('period_text', $row->missing_months))])]);
        }
        foreach ($data['parts']->all() as $part) {
            $s->row([$part->institution->name, __('In the totals, with :month only in part, sent on :date', ['month' => period_text($part->period), 'date' => $part->date])]);
        }
        $s->widths([44, 60]);
        $s->finish(1);

        return $book->download(Workbook::filename($title, (string) $filter->label(), $data['months'][0] === $data['period'] ? '' : $data['months'][0], $data['period']));
    }

    /**
     * @return array<string, mixed>
     */
    private function build(Request $request, ConsolidationService $consolidation): array
    {
        $period = (string) $request->query('period', '');

        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            $period = \App\Support\ReportingState::lastFinishedMonth();
        }

        $everyone = Institution::query()->reporting()->active()->with(['capabilities', 'body'])->orderBy('name')->get();
        $filter = InstitutionFilter::from($request, $everyone);
        $institutions = $filter->apply($everyone);
        Institution::readForAll($institutions);

        $starts = $this->yearStarts($institutions, $period);
        $from = $request->query('from');
        $from = is_string($from) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $from)
            && $from < $period && $from >= Carbon::createFromFormat('!Y-m', $period)->subMonthsNoOverflow(11)->format('Y-m') ? $from : $period;
        $months = MonthRange::custom($from, $period)->months();
        // A month still to come is not asked for: the range stops at this month.
        $months = $months === [] || end($months) !== $period ? [$period] : $months;
        $ranged = count($months) > 1;

        $position = $ranged ? $consolidation->statement($institutions, $months) : $consolidation->position($institutions, $period);
        $quiet = collect($consolidation->notReporting($institutions))->keyBy(fn ($row) => $row->institution->id);

        // Those with nothing to add are named once, with the coverage. More
        // than a handful of rows saying only "doesn't send this" hide the rest.
        $settingUp = fn ($row) => $row->income->state() === Figure::SETTING_UP;
        [$listed, $unlisted] = collect($position['rows'])->partition(fn ($row) => $row->income->hasValue() || $row->expenditure->hasValue());
        if ($unlisted->count() <= 5) {
            [$listed, $unlisted] = [collect($position['rows']), collect()];
        }

        return [
            'body' => BodyContext::currentBody(),
            'period' => $period,
            'months' => $months,
            'ranged' => $ranged,
            'from' => $months[0],
            'starts' => $starts,
            'span' => MonthRange::spanOf($months[0], $period),
            'filter' => $filter,
            'generatedAt' => now(),
            'institutions' => $institutions,
            'position' => $position,
            'listed' => $listed,
            'unlisted' => $unlisted->reject($settingUp)->count(),
            'counted' => collect($position['rows'])->reject($settingUp)->count(),
            'income' => $ranged ? $position['groups']['income'] : $consolidation->byOhadaGroup($institutions, $period, 'income'),
            'expenditure' => $ranged ? $position['groups']['expenditure'] : $consolidation->byOhadaGroup($institutions, $period, 'expenditure'),
            'leftOut' => $this->leftOut($position['income'], $quiet),
            // Of those in the totals: a report without income and spending adds nothing here.
            'parts' => PartMonths::among($institutions, $position['reports']->filter(fn ($report) => $report->declares(\EdutrustPay\Contract\Capability::LEDGER))),
            'gaps' => $ranged ? collect($position['rows'])->filter(fn ($row) => $row->missing_months !== [])->values() : collect(),
            'classNames' => $this->classNames($institutions),
        ];
    }

    /**
     * Who is not in the totals, by reason, each named once. A school that has
     * gone quiet says since when beside its name: that is who to ring.
     *
     * @param  Collection<int, object>  $quiet  by institution id
     * @return array<string, list<string>>
     */
    private function leftOut($aggregate, Collection $quiet): array
    {
        return collect($aggregate->missing())->groupBy('reason')->map(fn ($set) => $set->map(function ($missing) use ($quiet) {
            $row = $quiet->get((int) $missing->key);

            return $missing->name.match (true) {
                $row === null => '',
                $row->never_reported => ' ('.__('has never sent anything').')',
                default => ' ('.__('no report for :days days', ['days' => $row->days_silent]).')',
            };
        })->all())->all() + $aggregate->settingUpByReason();
    }

    /**
     * The months a year can be counted from, up to the month shown: the body's
     * year and each year its institutions keep, with how many keep it.
     *
     * @return array<string, string> month => what to call it
     */
    private function yearStarts(Collection $institutions, string $period): array
    {
        $words = institution_words();
        $kept = $institutions->countBy(fn (Institution $institution) => $institution->fiscalYearStartMonth());
        $body = BodyContext::currentBody();
        $bodyStart = (int) ($body?->fiscal_year_start_month ?: 1);
        $starts = [];

        foreach ($kept->keys()->push($bodyStart)->unique() as $month) {
            $start = Carbon::createFromFormat('!Y-m', $period)->month((int) $month);
            if ($start->format('Y-m') > $period) {
                $start->subYear();
            }
            if ($start->format('Y-m') === $period) {
                continue;
            }

            $count = $kept->get($month, 0);
            $whose = array_filter([
                $count > 0 ? $count.' '.($count === 1 ? $words['one'] : $words['many']) : null,
                (int) $month === $bodyStart ? ($body?->name ?? platform_name()) : null,
            ]);
            $starts[$start->format('Y-m')] = __(':span, the year of :whose', [
                'span' => MonthRange::spanOf($start->format('Y-m'), $period),
                'whose' => implode(' '.__('and of').' ', $whose),
            ]);
        }

        ksort($starts);

        return $starts;
    }

    private function record(array $data): void
    {
        AuditLog::log('consolidation.exported', null, null, null, array_filter([
            'period' => $data['period'],
            'from' => $data['ranged'] ? $data['from'] : null,
            'only' => $data['filter']->label(),
            'covered' => $data['position']['income']->coveredCount(),
            'total' => $data['position']['income']->total_sources(),
        ], fn ($value) => $value !== null));
    }

    /**
     * Each group's names across the schools, as the schools word them. Schools
     * name their own books, so one class may read differently at two schools;
     * every distinct name is kept rather than one chosen for them.
     *
     * @return array<string, string>
     */
    private function classNames($institutions): array
    {
        $names = [];

        foreach ($institutions as $institution) {
            foreach ($institution->accountClassNames() as $group => $name) {
                $names[$group][mb_strtolower($name)] ??= $name;
            }
        }

        return array_map(fn (array $distinct) => implode(' / ', $distinct), $names);
    }
}
