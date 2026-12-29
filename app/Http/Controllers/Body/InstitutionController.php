<?php

namespace App\Http\Controllers\Body;

use App\Http\Controllers\Controller;
use App\Models\DaybookFiling;
use App\Findings\Rules\OpeningCashRule;
use App\Models\Finding;
use App\Services\ComplianceService;
use App\Models\AuditLog;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Services\AnnualReturnService;
use App\Services\BusinessService;
use App\Services\ConsolidationService;
use App\Services\DrillThroughService;
use App\Services\Warehouse\Owner;
use App\Support\InstitutionFilter;
use App\Support\ReportingState;
use App\Support\InstitutionType;
use App\Support\Sector;
use EdutrustPay\Contract\Capability;
use Illuminate\Http\Request;

/**
 * Drill-down: body -> institution -> month -> OHADA group.
 *
 * A monthly report stops at the OHADA group. Below that the console has the
 * school's daybook lines (Body\DaybookController), and links out to the school's
 * own system for anything else.
 *
 * Three depths, and each answers a different question:
 *
 *   show()   how is this institution doing, and is it still reporting?
 *   monthly() what exactly did it send for this month? Everything in the
 *            return, including the blocks it did NOT send.
 *   annual() how does the year look so far, in the five-column shape the
 *            institution's own bursar already reads?
 */
class InstitutionController extends Controller
{
    public function index(Request $request)
    {
        $institutions = Institution::query()->reporting()->with('capabilities', 'body')->orderBy('name')->get();
        $filter = InstitutionFilter::from($request, $institutions);
        $institutions = $filter->apply($institutions);

        return view('body.institutions.index', [
            'institutions' => $institutions,
            'filter' => $filter,
            // Judged on the reports that arrived, in the same words as each one's own page.
            'states' => ReportingState::forMany($institutions),
        ]);
    }

    public function show(Request $request, Institution $institution, ConsolidationService $consolidation, DrillThroughService $drill)
    {
        // An owner's warehouse has pages of its own; who may not open them reads what it is.
        if ($institution->isWarehouse()) {
            return Owner::current()?->warehousesFor($request->user())->contains('id', $institution->id)
                ? redirect()->route('body.warehouse.home', $institution)
                : view('body.institutions.warehouse', ['institution' => $institution]);
        }

        $requested = (string) $request->query('period', '');
        $period = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $requested)
            ? $requested
            : ($institution->last_period_received ?? ReportingState::lastFinishedMonth());

        $report = $institution->reportFor($period);

        // Who looked at what is part of the evidence in a system whose purpose
        // is oversight (brief §12).
        AuditLog::viewed(Institution::class, $institution->id, ['period' => $period], $institution->body_id);

        // Questions go to those who may see them, here as under To look into.
        $findingGroups = $request->user()->can('finding.view')
            ? Finding::grouped(Finding::query()->open()->where('institution_id', $institution->id)->with('institution')->get())
            : collect();
        $state = ReportingState::of($institution);

        return view('body.institutions.show', [
            'institution' => $institution,
            'period' => $period,
            'report' => $report,
            'findingGroups' => $findingGroups,
            'state' => $state,
            'headlines' => $this->headlines($request, $institution, $period, $report, $findingGroups, $state),
            'history' => $institution->periodReports()->where('is_current', true)
                ->orderByDesc('period')->limit(18)->get(),
            // Superseded versions are retained and stay visible — that is the
            // difference between restating and overwriting.
            'versions' => $institution->periodReports()->where('period', $period)
                ->orderByDesc('sequence')->get(),
            'income' => $report ? $report->groupTotals('income') : [],
            'expenditure' => $report ? $report->groupTotals('expenditure') : [],
            'trend' => $consolidation->trend($institution, 'surplus_deficit', Capability::LEDGER),
            'events' => $institution->syncEvents()->orderByDesc('id')->limit(6)->get(),
            'notes' => $institution->notes()->with('author')->limit(20)->get(),
            // The month's daybook, to point to when the report has no income and spending.
            'daybook' => $request->user()->can('daybook.view') && $request->user()->can('finance.view')
                ? DaybookFiling::query()->where('institution_id', $institution->id)->where('period', $period)->where('is_current', true)->first()
                : null,
            'drillThrough' => $drill->for($institution, $period),
            // A health facility's year: its patients, births and deaths, month by month.
            'healthTrend' => $institution->type === Capability::HEALTH_TYPE ? $this->healthTrend($institution, $period) : null,
        ]);
    }

    /** @return array<string, list<array{period: string, value: ?float}>> */
    private function healthTrend(Institution $institution, string $period): array
    {
        $service = app(\App\Services\HealthOverviewService::class);
        $months = $service->months($period);
        $positions = $service->positions(collect([$institution]), $months);
        $series = [];

        foreach (['outpatients' => fn ($h) => $h->outpatients(), 'admissions' => fn ($h) => $h->count('admissions'), 'deliveries' => fn ($h) => $h->deliveries(), 'deaths' => fn ($h) => $h->count('deaths')] as $key => $read) {
            $series[$key] = array_map(function ($month) use ($positions, $institution, $read) {
                $h = $positions[$month][$institution->id] ?? null;

                return ['period' => $month, 'value' => $h?->activity ? (float) $read($h) : null];
            }, $months);
        }

        return $series;
    }

    /**
     * What this school's page says first, in words: is it sending, did the month
     * arrive, is it following the rules, and is there anything to ask about.
     *
     * Green is kept for what was seen to be right. A school that sent nothing,
     * or is still moving to its system, has nothing to be green about.
     *
     * @return array<int, object>
     */
    private function headlines(Request $request, Institution $institution, string $period, $report, $findingGroups, ReportingState $state): array
    {
        $line = fn (string $tone, string $text, ?string $href = null) => (object) compact('tone', 'text', 'href');
        $month = period_text($period);
        $lines = [];

        // 1. Is it sending? The months missing come before anything about the month in view.
        if ($state->key !== ReportingState::UP_TO_DATE || $period !== $state->last) {
            $lines[] = $line($state->tone, $state->sentence);
        }

        // 2. The month in view.
        if ($report) {
            $words = ['month' => $month, 'date' => local_time($report->received_at, 'j F Y')];
            $lines[] = $line($state->needsACall() ? 'muted' : 'good', $report->status === 'final'
                ? __('The report for :month arrived on :date. The month is closed.', $words)
                : __('The report for :month arrived on :date. The month is still open, so its figures may still change.', $words));
        } elseif ($period > ReportingState::lastFinishedMonth()) {
            $lines[] = $line('muted', __(':month has not finished, so no report is due yet.', ['month' => $month]));
        } elseif ($state->forMonth($period)->key === ReportingState::BEFORE) {
            $lines[] = $line('muted', $state->forMonth($period)->sentence.'.');
        } elseif (! in_array($state->key, [ReportingState::NOT_LIVE, ReportingState::OFF, ReportingState::NEVER], true) && $period !== $state->due) {
            $lines[] = $line($institution->isSilent($state) ? 'bad' : 'warn', __('No report has arrived for :month. That is missing information, not a month of zeroes.', ['month' => $month]));
        }

        // 3. Its computer, quietly: a check-in is not a report, but it says what to ask about.
        if ($state->note !== null) {
            $lines[] = $line('muted', $state->note);
        }
        if ($state->inTouchText() !== null) {
            $lines[] = $line('muted', $state->needsACall() && $institution->checksInWithoutReporting()
                ? __('Its computer is on and was last in touch on :when, so ask about the reports, not the computer.', ['when' => local_time($state->inTouchAt)])
                : $state->inTouchText());
        } elseif ($state->key === ReportingState::NEVER) {
            $lines[] = $line('muted', __('Its computer has never been in touch either.'));
        }

        // 4. The rules, which are about schools and hospitals: an owner's console has none.
        // One still moving to its system is not checked, and the first line says so.
        if (! Sector::isBusiness() && $request->user()->can('compliance.view') && $state->key !== ReportingState::NOT_LIVE) {
            $lines[] = $this->rulesLine($institution, $line);
        }

        // 5. What to ask about. A shop sends its days, and those are looked at apart.
        $shop = Sector::isBusiness();
        if ($shop && ($points = $this->shopLine($request, $institution, $line))) {
            $lines[] = $points;
        }
        if ($request->user()->can('finding.view')) {
            $hidden = Finding::hiddenOpenCount($institution->id);
            $urgent = $findingGroups->filter(fn ($group) => in_array($group->severity, ['critical', 'high'], true))->count();

            if ($findingGroups->isNotEmpty()) {
                $lines[] = $line($urgent > 0 ? 'warn' : 'muted', trans_choice('{1}1 thing to look into|[2,*]:count things to look into', $findingGroups->count(), ['count' => $findingGroups->count()])
                    .($urgent > 0 ? ', '.__(':count needing action', ['count' => $urgent]) : '').'.');
            } elseif ($shop) {
                // Said above.
            } elseif ($state->last === null && ! $report) {
                $lines[] = $line('muted', __('Nothing can be looked into until it has sent a report.'));
            } elseif ($hidden === 0) {
                $lines[] = $state->needsACall()
                    ? $line('muted', __('No question is open about the months it has sent.'))
                    : $line('good', __('Nothing about it needs looking into.'));
            }

            // Hidden, not absent: say how many, and nothing else about them.
            if ($hidden > 0) {
                $lines[] = $line('muted', trans_choice('{1}1 question about money is open; your role does not show it.|[2,*]:count questions about money are open; your role does not show them.', $hidden, ['count' => $hidden]));
            }
        }

        return $lines;
    }

    /** What the shop's own days say needs a look, with its list to open; null for one that is switched off. */
    private function shopLine(Request $request, Institution $institution, \Closure $line): ?object
    {
        $shops = app(BusinessService::class);
        if (! $shops->shops()->contains('id', $institution->id)) {
            return null;
        }

        $checks = $shops->checksOf($institution, 30, $request->user()->can('finance.view'));
        $urgent = count(array_filter($checks, fn ($c) => $c['level'] === 'high'));
        $link = route('body.business.checks', ['branch' => $institution->uuid]);

        return match (true) {
            $checks !== [] => $line($urgent > 0 ? 'warn' : 'muted', trans_choice('{1}1 thing to look into over the last 30 days|[2,*]:count things to look into over the last 30 days', count($checks), ['count' => count($checks)])
                .($urgent > 0 ? ', '.__(':count needing action', ['count' => $urgent]) : '').'. '.__('See the list.'), $link),
            ! $shops->hasSentSales($institution) => $line('muted', __('It has sent no sales yet, so there is nothing to look at.'), $link),
            // Green is for what was seen to be right: days it did not send were not looked at.
            empty($shops->days(now()->subDays(30)->toDateString())[$institution->id]) => $line('muted', __('It has sent no sales over the last 30 days, so there is nothing to look at.'), $link),
            default => $line('good', __('Nothing about it needs looking into over the last 30 days.'), $link),
        };
    }

    private function rulesLine(Institution $institution, \Closure $line): object
    {
        $cells = collect(app(ComplianceService::class)->board(new \Illuminate\Database\Eloquent\Collection([$institution->loadMissing('body')]))['rows'][0]->cells ?? [])->filter();
        $states = $cells->countBy(fn ($cell) => $cell->state);
        $link = route('body.compliance.index');
        $met = $states->get(ComplianceService::COMPLIES, 0);
        $waived = $states->get(ComplianceService::WAIVED, 0);

        return match (true) {
            $cells->isEmpty() => $line('muted', __('None of your rules applies to this :one yet.', institution_words()), $link),
            $states->get(ComplianceService::BREACH, 0) > 0 => $line('bad', trans_choice('{1}It is breaking 1 of your rules.|[2,*]It is breaking :count of your rules.', $states->get(ComplianceService::BREACH), ['count' => $states->get(ComplianceService::BREACH)]), $link),
            $states->get(ComplianceService::UNKNOWN, 0) > 0 => $line('warn', trans_choice('{1}1 of your rules cannot be checked for it yet.|[2,*]:count of your rules cannot be checked for it yet.', $states->get(ComplianceService::UNKNOWN), ['count' => $states->get(ComplianceService::UNKNOWN)]), $link),
            // Said only when a rule was really met.
            $met > 0 => $line('good', __('It is following your rules, going by what its system records.'), $link),
            $waived > 0 => $line('muted', trans_choice('{1}Your rule is waived for it, so nothing was checked.|[2,*]Your :count rules are waived for it, so nothing was checked.', $waived, ['count' => $waived]), $link),
            default => $line('muted', __('Your rules have not been checked for it yet.'), $link),
        };
    }

    /**
     * One month's return, in full.
     *
     * The overview shows four headline figures. This shows everything that
     * arrived — and, just as importantly, everything that did not: a block the
     * institution cannot yet report is rendered as such rather than omitted, so
     * the gaps are as visible as the figures.
     */
    public function monthly(Request $request, Institution $institution, string $period, DrillThroughService $drill)
    {
        // The route only checks the shape; "2026-13" is not a month.
        abort_unless(preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period), 404);

        $current = $institution->reportFor($period);
        $versions = $institution->periodReports()->where('period', $period)->orderByDesc('sequence')->get();

        // ?version=3 opens the month as it was sent the third time. Every
        // version is kept, and a question about a change needs both sides of it.
        $report = $current;
        if (($asked = $request->query('version')) !== null) {
            $report = is_numeric($asked) ? $versions->firstWhere('sequence', (int) $asked) : null;
            abort_unless($report, 404);
        }

        AuditLog::viewed(Institution::class, $institution->id, array_filter(['period' => $period, 'view' => 'return', 'version' => $report?->is_current ? null : $report?->sequence]), $institution->body_id);

        return view('body.institutions.monthly', [
            'institution' => $institution,
            'period' => $period,
            'report' => $report,
            // The version in use, when an earlier one is on the screen.
            'inUse' => $report && ! $report->is_current ? $current : null,
            'cashGap' => $this->cashGap($institution, $report),
            'history' => $institution->periodReports()->where('is_current', true)
                ->orderByDesc('period')->limit(18)->get(),
            'versions' => $versions,
            'income' => $report ? $report->groupTotals('income') : [],
            'expenditure' => $report ? $report->groupTotals('expenditure') : [],
            'findings' => $institution->findings()->where('period', $period)
                ->bySeverity()->get(),
            'hiddenFindings' => $request->user()->can('finding.view') ? Finding::hiddenInMonth($institution, $period) : 0,
            // Links OUT for the detail this console does not hold. Absent
            // entirely when the institution has no recorded address.
            'drillThrough' => $drill->for($institution, $period),
        ]);
    }

    /**
     * What to say when this month starts with other cash than the last one ended
     * with, or null. Read from the figures now, not from the question about it,
     * so it goes away as soon as the months agree.
     */
    private function cashGap(Institution $institution, ?PeriodReport $report): ?string
    {
        if (! $report?->is_current || ! InstitutionType::isSchool($institution->type) || ! auth()->user()?->can('finance.view')) {
            return null;
        }

        $previous = $institution->reportFor(OpeningCashRule::monthBefore($report->period));
        $gap = OpeningCashRule::gap($previous, $report, (string) config('findings.rules.opening_cash_gap.min_gap', '1'));

        return $gap ? OpeningCashRule::sentence($previous, $report, $gap).' '.OpeningCashRule::advice($institution->name, $previous, $report) : null;
    }

    /**
     * The year to date, in the daybook's own five-column shape.
     */
    public function annual(Request $request, Institution $institution, AnnualReturnService $annual)
    {
        $requested = (string) $request->query('period', '');
        $period = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $requested)
            ? $requested
            : ($institution->last_period_received ?? ReportingState::lastFinishedMonth());

        AuditLog::viewed(Institution::class, $institution->id, ['period' => $period, 'view' => 'annual'], $institution->body_id);

        return view('body.institutions.annual', [
            'institution' => $institution,
            'period' => $period,
            'statement' => $annual->build($institution, $period),
            'annual' => $annual,
            'history' => $institution->periodReports()->where('is_current', true)
                ->orderByDesc('period')->limit(18)->get(),
        ]);
    }
}
