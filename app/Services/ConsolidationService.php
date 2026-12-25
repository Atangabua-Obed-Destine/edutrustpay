<?php

namespace App\Services;

use App\Models\Institution;
use App\Models\PeriodReport;
use App\Support\Figure;
use App\Support\FigureAggregate;
use App\Support\ReportingState;
use EdutrustPay\Contract\Capability;
use EdutrustPay\Contract\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Assembles the body's consolidated position out of what institutions have
 * actually sent.
 *
 * The organising idea is that this service never returns a bare number. Every
 * figure comes back as a Figure — which knows whether it is real, stale, absent
 * or inapplicable — and every total comes back as a FigureAggregate, which
 * carries its own coverage. A caller therefore cannot render a consolidated
 * total without also having in hand the fact that it covers 7 of 9 institutions.
 *
 * That is deliberate, and it is the difference between this and a reporting
 * tool: the console's job is not to display numbers, it is to make discrepancies
 * impossible to miss (brief §3).
 */
class ConsolidationService
{
    private int $staleDays;

    public function __construct()
    {
        $this->staleDays = (int) config('findings.stale_after_days', 45);
    }

    /**
     * WHO HAS NOT REPORTED — the most valuable widget on the platform (brief §10).
     *
     * Judged on reports, never on check-ins (Institution::isSilent). Ordered by
     * how long since the last report, longest first, with
     * never-reported institutions at the top: an institution that was enrolled
     * and has never once pushed is a failed onboarding, not a lapse, and it
     * needs a different conversation.
     *
     * @param  Collection<int, Institution>  $institutions
     * @param  Collection<int, ReportingState>|null  $states  by id, when the page has them already
     * @return array<int, object>
     */
    public function notReporting(Collection $institutions, ?Collection $states = null): array
    {
        $states ??= ReportingState::forMany($institutions);

        return $institutions
            ->map(function (Institution $institution) use ($states) {
                $days = $institution->daysSilent();
                $threshold = $institution->notReportingDays();

                return (object) [
                    'institution' => $institution,
                    'days_silent' => $days,
                    'never_reported' => $days === null,
                    'threshold' => $threshold,
                    'last_period' => $institution->last_period_received,
                    'overdue' => $institution->isSilent($states->get($institution->id)),
                    // Its computer checks in and no report comes, whether it once
                    // sent some or never did. That is a different problem from a
                    // machine that has stopped.
                    'alive_but_silent' => $institution->checksInWithoutReporting(),
                ];
            })
            ->filter(fn ($row) => $row->overdue)
            ->sortByDesc(fn ($row) => $row->never_reported ? PHP_INT_MAX : $row->days_silent)
            ->values()
            ->all();
    }

    /**
     * The consolidated position for one calendar month.
     *
     * @param  Collection<int, Institution>  $institutions
     * @return array{
     *     period: string,
     *     income: FigureAggregate, expenditure: FigureAggregate,
     *     surplus: FigureAggregate, cash_closing: FigureAggregate,
     *     reports: Collection<int, PeriodReport>,
     *     rows: array<int, object>
     * }
     */
    public function position(Collection $institutions, string $period): array
    {
        $reports = $this->reportsFor($institutions, $period);

        $income = [];
        $expenditure = [];
        $surplus = [];
        $cash = [];
        $rows = [];

        foreach ($institutions as $institution) {
            $report = $reports->get($institution->id);
            // By id: two schools may share a name, and both must count.
            $id = $institution->id;

            $groupIncome = $this->groupAggregate($institution, $report, 'income');
            $groupExpenditure = $this->groupAggregate($institution, $report, 'expenditure');

            $income[$id] = $groupIncome;
            $expenditure[$id] = $groupExpenditure;
            $surplus[$id] = $this->figure($institution, $report, 'surplus_deficit', Capability::LEDGER);
            $cash[$id] = $this->figure($institution, $report, 'cash_closing', Capability::LEDGER);

            $rows[] = (object) [
                'institution' => $institution,
                'report' => $report,
                'income' => $groupIncome,
                'expenditure' => $groupExpenditure,
                'surplus' => $surplus[$id],
                'cash_closing' => $cash[$id],
                'balanced' => $report ? $this->isBalanced($report) : null,
            ];
        }

        $names = $this->names($institutions);

        return [
            'period' => $period,
            'income' => Figure::sum($income, $names),
            'expenditure' => Figure::sum($expenditure, $names),
            'surplus' => Figure::sum($surplus, $names),
            'cash_closing' => Figure::sum($cash, $names),
            'reports' => $reports,
            'rows' => $rows,
        ];
    }

    /**
     * Income or expenditure by OHADA group across the body — the comparison that
     * lets a college be read against a clinic, because both arrive as classes.
     *
     * @param  Collection<int, Institution>  $institutions
     * @return array<string, FigureAggregate>  keyed by OHADA group
     */
    public function byOhadaGroup(Collection $institutions, string $period, string $section): array
    {
        $reports = $this->reportsFor($institutions, $period);
        $groups = [];

        foreach ($institutions as $institution) {
            $report = $reports->get($institution->id);
            $totals = $report ? $report->groupTotals($section) : [];

            foreach ($totals as $group => $money) {
                $groups[$group][$institution->id] = Figure::reported($money, $report->generated_at);
            }
        }

        ksort($groups);

        $names = $this->names($institutions);

        return array_map(fn (array $figures) => Figure::sum($figures, $names), $groups);
    }

    /**
     * The same position over several months: each school's income and spending
     * added up for the months it sent, and its cash as it stood at the end.
     *
     * A school that sent some of the months is in the totals with those, and
     * its missing months are named, because a sum over nine months and one
     * over twelve look alike on paper.
     *
     * @param  Collection<int, Institution>  $institutions
     * @param  list<string>  $months  oldest first
     * @return array{
     *     period: string, months: list<string>,
     *     income: FigureAggregate, expenditure: FigureAggregate,
     *     surplus: FigureAggregate, cash_closing: FigureAggregate,
     *     groups: array{income: array<string, FigureAggregate>, expenditure: array<string, FigureAggregate>},
     *     reports: Collection<int, PeriodReport>,
     *     rows: array<int, object>
     * }
     */
    public function statement(Collection $institutions, array $months): array
    {
        $last = end($months);

        // Without the payload: twelve months of forty schools would fill the memory.
        $reports = PeriodReport::query()
            ->with('lines')
            ->select(['id', 'institution_id', 'body_id', 'period', 'sequence', 'status', 'is_current', 'currency', 'capabilities', 'group_names', 'generated_at', 'received_at', 'surplus_deficit', 'cash_closing'])
            ->whereIn('institution_id', $institutions->pluck('id'))
            ->whereIn('period', $months)
            ->where('is_current', true)
            ->get()
            ->each($this->knowingItsInstitution($institutions))
            ->groupBy('institution_id');

        $figures = ['income' => [], 'expenditure' => [], 'surplus' => [], 'cash_closing' => []];
        $groups = ['income' => [], 'expenditure' => []];
        $rows = [];

        foreach ($institutions as $institution) {
            $id = $institution->id;
            $own = $reports->get($id, collect())->keyBy('period');
            $sent = $own->filter(fn (PeriodReport $report) => $report->declares(Capability::LEDGER));

            $none = match (true) {
                $sent->isNotEmpty() => null,
                $own->isEmpty() => $this->noReport($institution),
                default => Figure::notCapable(__(':name does not report a ledger yet.', ['name' => $institution->name])),
            };

            foreach (['income', 'expenditure'] as $section) {
                $sum = Money::zero();
                $byGroup = [];

                foreach ($sent as $report) {
                    foreach ($report->groupTotals($section) as $group => $money) {
                        $sum = $sum->add($money);
                        $byGroup[$group] = isset($byGroup[$group]) ? $byGroup[$group]->add($money) : $money;
                    }
                }

                $figures[$section][$id] = $none ?? Figure::reported($sum, $sent->last()->generated_at);

                foreach ($byGroup as $group => $money) {
                    $groups[$section][$group][$id] = Figure::reported($money, $sent->last()->generated_at);
                }
            }

            $figures['surplus'][$id] = $none ?? Figure::reported(
                $figures['income'][$id]->money()->subtract($figures['expenditure'][$id]->money()),
                $sent->last()->generated_at
            );
            $figures['cash_closing'][$id] = $this->figure($institution, $own->get($last), 'cash_closing', Capability::LEDGER);

            $rows[] = (object) [
                'institution' => $institution,
                'report' => $own->get($last),
                'income' => $figures['income'][$id],
                'expenditure' => $figures['expenditure'][$id],
                'surplus' => $figures['surplus'][$id],
                'cash_closing' => $figures['cash_closing'][$id],
                'balanced' => null,
                'months_sent' => $sent->count(),
                // Only of a school that is in the totals: the others are named as left out.
                'missing_months' => $sent->isEmpty() ? [] : array_values(array_filter($months, fn (string $month) => ! $sent->has($month))),
            ];
        }

        $names = $this->names($institutions);
        $sum = fn (array $set) => Figure::sum($set, $names);
        array_walk($groups, fn (array &$set) => ksort($set));

        return [
            'period' => $last,
            'months' => $months,
            ...array_map($sum, $figures),
            'groups' => array_map(fn (array $set) => array_map($sum, $set), $groups),
            'reports' => $reports->flatten(1),
            'rows' => $rows,
        ];
    }

    /**
     * What is owed, one row for each school: to it in all and by age, the
     * unpaid fees of the school year, by it, what its staff were paid in the
     * month, and the tax and social insurance it had not yet paid over. Each
     * total carries its own coverage, because a school may send one of these
     * and not another.
     *
     * What is owed in all comes from the books, the fees of the year from the
     * fee records, and the Overview adds up the second: both stand here side
     * by side so that neither is quoted for the other.
     *
     * @param  Collection<int, Institution>  $institutions
     * @return array{rows: array<int, object>, totals: array<string, FigureAggregate>, reports: Collection<int, PeriodReport>}
     */
    public function owed(Collection $institutions, string $period): array
    {
        $columns = [];
        foreach (['receivables' => Capability::RECEIVABLES, 'payables' => Capability::PAYABLES] as $prefix => $capability) {
            foreach (['total', '0_30', '31_60', '61_90', '90_plus'] as $part) {
                $columns[$prefix.'_'.$part] = $capability;
            }
        }
        $columns += ['fees_owed' => Capability::FEES, 'staff_cost' => Capability::PAYROLL, 'statutory_liabilities' => Capability::PAYROLL];

        $reports = PeriodReport::query()
            ->select(['id', 'institution_id', 'body_id', 'period', 'sequence', 'capabilities', 'generated_at', 'received_at', ...array_keys($columns)])
            ->whereIn('institution_id', $institutions->pluck('id'))
            ->where('period', $period)
            ->where('is_current', true)
            ->get()
            ->each($this->knowingItsInstitution($institutions))
            ->keyBy('institution_id');

        $figures = array_fill_keys(array_keys($columns), []);
        $rows = [];

        foreach ($institutions as $institution) {
            $row = ['institution' => $institution, 'sends' => false];

            foreach ($columns as $column => $capability) {
                $figure = $figures[$column][$institution->id] = $this->figure($institution, $reports->get($institution->id), $column, $capability);
                $row[$column] = $figure;
                $row['sends'] = $row['sends'] || $figure->hasValue();
            }

            $rows[] = (object) $row;
        }

        $names = $this->names($institutions);

        return ['rows' => $rows, 'totals' => array_map(fn (array $set) => Figure::sum($set, $names), $figures), 'reports' => $reports];
    }

    /**
     * What was collected and what is owed, by age, across the body.
     *
     * Collected is all the money received for fees and kept, also what was paid
     * ahead. How much of the fees is paid is another figure: what is no longer
     * owed of what was expected. A school that sends its fees for the year gives
     * both amounts; one that does not gives the share itself.
     *
     * @param  Collection<int, Institution>  $institutions
     * @return array{
     *     expected: FigureAggregate, collected: FigureAggregate,
     *     receivables: FigureAggregate, ageing: array<string, FigureAggregate>,
     *     rows: array<int, object>
     * }
     */
    public function collections(Collection $institutions, string $period): array
    {
        $reports = $this->reportsFor($institutions, $period);

        $expected = [];
        $collected = [];
        $receivables = [];
        $ageing = ['0_30' => [], '31_60' => [], '61_90' => [], '90_plus' => []];
        $rows = [];

        foreach ($institutions as $institution) {
            $report = $reports->get($institution->id);
            // By id: two schools may share a name, and both must count.
            $id = $institution->id;

            /*
             * A school that sends its fees for the year (contract 1.4) is read
             * from those: expected, collected and still owed for the school year,
             * owed worked out fee by fee from its fee records. One that does not
             * keeps the older figures: billed and collected since it started
             * using its system, and owed from its books. The row says which, so
             * the two are never mistaken for each other.
             */
            $year = $report && $report->declares(Capability::FEES);

            $expected[$id] = $year
                ? $this->figure($institution, $report, 'fees_expected', Capability::FEES)
                : $this->figure($institution, $report, 'expected_fees', Capability::ENROLMENT);
            $collected[$id] = $year
                ? $this->figure($institution, $report, 'fees_collected', Capability::FEES)
                : $this->figure($institution, $report, 'collected', Capability::ENROLMENT);
            $receivables[$id] = $year
                ? $this->figure($institution, $report, 'fees_owed', Capability::FEES)
                : $this->figure($institution, $report, 'receivables_total', Capability::RECEIVABLES);

            foreach (array_keys($ageing) as $bucket) {
                $ageing[$bucket][$id] = $this->figure($institution, $report, 'receivables_'.$bucket, Capability::RECEIVABLES);
            }

            $rows[] = (object) [
                'institution' => $institution,
                'expected' => $expected[$id],
                'collected' => $collected[$id],
                'receivables' => $receivables[$id],
                'owed_over_90' => $ageing['90_plus'][$id],
                'basis' => $year ? 'year' : ($report ? 'running' : null),
                'fee_session' => $year ? $report->fee_session : null,
                'collection_rate' => $year
                    ? self::paidShare($report->fees_expected, $report->fees_owed)
                    : ($report && $report->declares(Capability::ENROLMENT) ? $report->collection_rate : null),
                'cash_share' => $report && $report->declares(Capability::ENROLMENT)
                    ? $report->cash_share
                    : null,
            ];
        }

        $names = $this->names($institutions);

        return [
            'expected' => Figure::sum($expected, $names),
            'collected' => Figure::sum($collected, $names),
            'receivables' => Figure::sum($receivables, $names),
            'ageing' => array_map(fn (array $f) => Figure::sum($f, $names), $ageing),
            'rows' => $rows,
        ];
    }

    /**
     * Budget versus actual, per institution and for the body.
     *
     * @param  Collection<int, Institution>  $institutions
     * @return array{budgeted: FigureAggregate, actual: FigureAggregate, rows: array<int, object>}
     */
    public function budget(Collection $institutions, string $period): array
    {
        $reports = $this->reportsFor($institutions, $period);

        $budgeted = [];
        $actual = [];
        $rows = [];

        foreach ($institutions as $institution) {
            $report = $reports->get($institution->id);
            // By id: two schools may share a name, and both must count.
            $id = $institution->id;

            $budgeted[$id] = $this->figure($institution, $report, 'budgeted', Capability::BUDGET);
            $actual[$id] = $this->figure($institution, $report, 'budget_actual', Capability::BUDGET);

            $variance = null;

            if ($budgeted[$id]->hasValue() && $actual[$id]->hasValue() && ! $budgeted[$id]->money()->isZero()) {
                $variance = round(
                    ((float) $actual[$id]->money()->value() - (float) $budgeted[$id]->money()->value())
                    / (float) $budgeted[$id]->money()->value() * 100,
                    1
                );
            }

            $rows[] = (object) [
                'institution' => $institution,
                'budgeted' => $budgeted[$id],
                'actual' => $actual[$id],
                'variance_pct' => $variance,
            ];
        }

        $names = $this->names($institutions);

        return ['budgeted' => Figure::sum($budgeted, $names), 'actual' => Figure::sum($actual, $names), 'rows' => $rows];
    }

    /**
     * The capability matrix — institutions down, capabilities across (brief §7.4).
     *
     * Four states, and the distinction between the last two is the point of the
     * whole thing: a gap that will close over time reads differently from one
     * that never will.
     *
     *   reporting      declared and seen arriving
     *   declared       declared but never actually seen — a quieter failure
     *   not_reporting  not declared: cannot report it yet
     *   not_applicable could never apply here (enrolment at a pharmacy)
     *
     * @param  Collection<int, Institution>  $institutions
     * @return array{capabilities: array<int, string>, rows: array<int, object>}
     */
    public function capabilityMatrix(Collection $institutions): array
    {
        $rows = [];

        foreach ($institutions as $institution) {
            $applicable = $institution->applicableCapabilities();
            $declared = $institution->capabilities->keyBy('capability');
            $cells = [];

            foreach (Capability::all() as $capability) {
                if (! in_array($capability, $applicable, true)) {
                    $cells[$capability] = 'not_applicable';

                    continue;
                }

                $row = $declared->get($capability);

                $cells[$capability] = match (true) {
                    $row === null => 'not_reporting',
                    $row->first_seen_at !== null => 'reporting',
                    default => 'declared',
                };
            }

            $rows[] = (object) [
                'institution' => $institution,
                'cells' => $cells,
                'coverage' => count(array_filter($cells, fn ($s) => $s === 'reporting')),
                'applicable' => count($applicable),
            ];
        }

        return ['capabilities' => Capability::all(), 'rows' => $rows];
    }

    /**
     * An institution's figure across months — a step change is a signal.
     *
     * @return array<int, object>
     */
    public function trend(Institution $institution, string $column, string $capability, int $months = 12): array
    {
        $cursor = local_today()->startOfMonth()->subMonths($months);
        $periods = [];

        for ($i = 0; $i < $months; $i++) {
            $periods[] = $cursor->addMonth()->format('Y-m');
        }

        $reports = $institution->periodReports()
            ->where('is_current', true)
            ->whereIn('period', $periods)
            ->get()
            ->keyBy('period');

        return collect($periods)->map(fn (string $period) => (object) [
            'period' => $period,
            'figure' => $this->figure($institution, $reports->get($period), $column, $capability),
        ])->all();
    }

    // ---------------------------------------------------------------
    // Internals
    // ---------------------------------------------------------------

    /**
     * The single place a stored column becomes a Figure for the console.
     *
     * The order of these checks is the whole rule:
     *   not applicable  -> could never report it
     *   setting up      -> no report, and none is expected before it is live
     *   no report       -> could report it, but this month has not arrived
     *   not capable     -> the report came, but without this capability
     *   stale / reported
     */
    /** How much of what is expected is no longer owed. Null when nothing is expected. */
    private static function paidShare(?string $expected, ?string $owed): ?string
    {
        return $owed !== null && (float) $expected > 0
            ? number_format(((float) $expected - (float) $owed) / (float) $expected, 4, '.', '')
            : null;
    }

    private function figure(Institution $institution, ?PeriodReport $report, string $column, string $capability): Figure
    {
        if (! in_array($capability, $institution->applicableCapabilities(), true)) {
            return Figure::notApplicable();
        }

        if (! $report) {
            return $this->noReport($institution);
        }

        return $report->figure($column, $capability, Carbon::now()->subDays($this->staleDays));
    }

    /** Nothing came for the month: missing, or not expected yet of one still being set up. */
    private function noReport(Institution $institution): Figure
    {
        return $institution->isLive()
            ? Figure::notReported(__(':name has not reported this period.', ['name' => $institution->name]))
            : Figure::settingUp(__(':name is still being set up, until :date.', ['name' => $institution->name, 'date' => $institution->live_from->translatedFormat('j F Y')]));
    }

    /**
     * Income or expenditure total for one institution, summed from its OHADA
     * lines rather than a stored column — the lines are what was actually sent.
     */
    private function groupAggregate(Institution $institution, ?PeriodReport $report, string $section): Figure
    {
        if (! $report) {
            return $this->noReport($institution);
        }

        if (! $report->declares(Capability::LEDGER)) {
            return Figure::notCapable(__(':name does not report a ledger yet.', ['name' => $institution->name]));
        }

        $total = Money::sum(array_values($report->groupTotals($section)));

        return $report->generated_at->lessThan(Carbon::now()->subDays($this->staleDays))
            ? Figure::stale($total, $report->generated_at)
            : Figure::reported($total, $report->generated_at);
    }

    private function isBalanced(PeriodReport $report): ?bool
    {
        if ($report->total_debits === null || $report->total_credits === null) {
            return null;
        }

        return Money::of($report->total_debits)->equals(Money::of($report->total_credits));
    }

    /**
     * What to call each institution in a total's coverage. Never a key.
     *
     * @param  Collection<int, Institution>  $institutions
     * @return array<int, string>  id => name
     */
    private function names(Collection $institutions): array
    {
        return $institutions->pluck('name', 'id')->all();
    }

    /**
     * @param  Collection<int, Institution>  $institutions
     * @return Collection<int, PeriodReport>  keyed by institution id
     */
    private function reportsFor(Collection $institutions, string $period): Collection
    {
        return PeriodReport::query()
            ->with('lines')
            ->whereIn('institution_id', $institutions->pluck('id'))
            ->where('period', $period)
            ->where('is_current', true)
            ->get()
            ->each($this->knowingItsInstitution($institutions))
            ->keyBy('institution_id');
    }

    /**
     * Gives a report the institution the page has already read, so that a
     * figure that did not arrive can name it without asking for it again.
     *
     * @param  Collection<int, Institution>  $institutions
     */
    private function knowingItsInstitution(Collection $institutions): \Closure
    {
        $byId = $institutions->keyBy('id');

        return fn (PeriodReport $report) => $report->setRelation('institution', $byId->get($report->institution_id));
    }
}
