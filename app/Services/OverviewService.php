<?php

namespace App\Services;

use App\Models\Finding;
use App\Models\Institution;
use App\Support\FigureAggregate;
use App\Support\ReportingState;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Turns the console's figures into what the landing page has to say first: how
 * are my schools, in words, and one row per school.
 *
 * It computes nothing new. Everything comes from the same reports, rules and
 * findings the rest of the console uses, so this page cannot disagree with them.
 * A school that sent nothing is said to have sent nothing, and never reads as fine.
 */
class OverviewService
{
    /** Set while building: why a money figure is empty when no report has arrived at all. */
    private ?string $noReportsYet = null;

    /** The person reads for one school only: the rules are set for it, not by him. */
    private bool $oneSchool = false;

    /** How many open questions about money are kept from him (Finding::hiddenOpenCount). */
    private int $hidden = 0;

    /** On the Overview a list longer than this folds what needs nothing. */
    public const FOLD_ABOVE = 8;

    /**
     * @param  Collection<int, Institution>  $institutions
     * @param  array<string, mixed>  $position  from ConsolidationService::position()
     * @param  array<string, mixed>  $collections  from ConsolidationService::collections()
     * @param  array<string, mixed>|null  $compliance  from ComplianceService::board(), null if not permitted
     * @param  Collection<int, object>  $findingGroups  from Finding::grouped()
     * @param  Collection<int, ReportingState>|null  $states  by institution id, when the page has them already
     */
    public function build(
        Collection $institutions,
        string $period,
        array $position,
        array $collections,
        ?array $compliance,
        Collection $findingGroups,
        ?Collection $states = null
    ): object {
        $money = collect($collections['rows'])->keyBy(fn ($row) => $row->institution->id);
        $states ??= ReportingState::forMany($institutions);
        $boards = collect($compliance['rows'] ?? [])->keyBy(fn ($row) => $row->institution->id);
        $issues = $findingGroups->groupBy(fn ($group) => $group->latest->institution_id);
        $this->oneSchool = auth()->user()?->institution_id !== null;
        $hidden = Finding::hiddenOpenCounts($institutions->pluck('id'));
        $this->hidden = (int) $hidden->sum();

        $rows = $institutions->map(fn (Institution $institution) => (object) [
            'institution' => $institution,
            'report' => $this->reportState($institution, $period, $states->get($institution->id)),
            'rules' => $compliance === null ? null : $this->ruleState($boards->get($institution->id)),
            'issues' => $this->issueState($issues->get($institution->id, collect()), $hidden->get($institution->id, 0)),
            'collected' => $money->get($institution->id)?->collected,
            'owed' => $money->get($institution->id)?->receivables,
        ])->values();

        [$attention, $others] = $rows->partition(fn ($row) => $this->attentionRank($row) !== null);

        $areSchools = $institutions->every(fn (Institution $i) => \App\Support\InstitutionType::isSchool($i->type));
        $areHealth = $institutions->isNotEmpty() && $institutions->every(fn (Institution $i) => $i->type === \EdutrustPay\Contract\Capability::HEALTH_TYPE);
        $one = $areSchools ? __(':one', institution_words()) : ($areHealth ? __('health facility') : __('institution'));
        $many = $areSchools ? __(':many', institution_words()) : ($areHealth ? __('health facilities') : __('institutions'));
        $hasSchools = $institutions->contains(fn (Institution $i) => \App\Support\InstitutionType::isSchool($i->type));
        $health = $institutions->filter(fn (Institution $i) => $i->type === \EdutrustPay\Contract\Capability::HEALTH_TYPE)
            ->map(fn (Institution $i) => \App\Support\HealthPosition::fromReport($position['reports']->get($i->id)));

        $this->noReportsYet = $position['reports']->isEmpty()
            ? __('No reports for :month yet.', ['month' => period_text($period)])
            : null;

        // The money is given, not assumed: "See the money" (finance.view).
        $money = (bool) auth()->user()?->can('finance.view');
        $hasSchools = $hasSchools && $money;

        $reportHeadline = $this->reportHeadline($rows, $period, $one, $many);
        $ruleHeadline = $compliance === null ? null : $this->ruleHeadline($rows, $compliance, $one, $many);
        $issueHeadline = $this->issueHeadline($findingGroups);

        return (object) [
            'one' => $one,
            'many' => $many,
            'rows' => $rows,
            // Those to act on first, the most pressing on top; the rest can be folded away.
            'attention' => $attention->sortBy(fn ($row) => $this->attentionRank($row))->values(),
            'others' => $others->values(),
            'questions' => $this->questions($findingGroups),
            'hidden' => $this->hidden,
            'oneSchool' => $this->oneSchool,
            'headlines' => array_values(array_filter([$reportHeadline, $ruleHeadline, $issueHeadline])),
            'tiles' => $rows->isEmpty() ? [] : array_values(array_filter([
                $this->reportTile($rows, $period, $reportHeadline),
                $compliance === null ? null : $this->ruleTile($rows, $compliance, $ruleHeadline),
                $this->issueTile($findingGroups),
                $hasSchools ? $this->moneyTile(__('Fees collected so far'), $collections['collected'], $one, $many, '#fees') : null,
                // Over 90 days is aged from the books; beside fees owed from the
                // year's fee records it could read larger than what is owed.
                $hasSchools ? $this->moneyTile(__('Fees owed'), $collections['receivables'], $one, $many, '#fees',
                    collect($collections['rows'])->contains('basis', 'year') ? null : ($collections['ageing']['90_plus'] ?? null)) : null,
                $health->isNotEmpty() ? $this->patientsTile($health, $period) : null,
                $health->isNotEmpty() && $money ? $this->insurersTile($health) : null,
                ! $money ? null : $this->moneyTile(__('Income less spending, :month', ['month' => period_text($period)]), $position['surplus'], $one, $many,
                    auth()->user()?->can('consolidation.view') ? route('body.consolidation', ['period' => $period]) : '#money'),
            ])),
        ];
    }

    /**
     * Who sent the month, by itself: for the health Overview, whose other parts
     * are its own. The same rows, count and sentence as on the schools' one.
     *
     * @param  Collection<int, Institution>  $institutions
     * @param  Collection<int, ReportingState>|null  $states
     * @return object{rows: Collection, expected: int, received: int, toCall: Collection, due: int, headline: ?object}
     */
    public function reporting(Collection $institutions, string $period, string $one, string $many, ?Collection $states = null): object
    {
        $states ??= ReportingState::forMany($institutions);
        $rows = $institutions->map(fn (Institution $institution) => (object) [
            'institution' => $institution,
            'report' => $this->reportState($institution, $period, $states->get($institution->id)),
        ])->values();
        $expected = $rows->filter(fn ($row) => $this->isExpected($row));

        return (object) [
            'rows' => $rows,
            'expected' => $expected->count(),
            'received' => $expected->filter(fn ($row) => $row->report->key === ReportingState::RECEIVED)->count(),
            'toCall' => $rows->filter(fn ($row) => $row->report->call)->sortBy(fn ($row) => $row->report->tone === 'bad' ? 0 : 1)->values(),
            // Still in the first days of the month: asked for, and not late.
            'due' => $expected->filter(fn ($row) => $row->report->key === ReportingState::DUE)->count(),
            'headline' => $this->reportHeadline($rows, $period, $one, $many),
        ];
    }

    /*
     * The key figures across the top of the Overview.
     *
     * Each says what it is, the figure, and in words what it covers. A money
     * total that leaves a school out says so beside the figure, never in a
     * footnote: "From 1 of 2 schools only" (brief section 7.4).
     */

    private function reportTile(Collection $rows, string $period, ?object $headline): object
    {
        $expected = $rows->filter(fn ($row) => $this->isExpected($row));
        $received = $expected->filter(fn ($row) => $row->report->key === ReportingState::RECEIVED)->count();

        return $this->tile(
            __('Reports for :month', ['month' => period_text($period)]),
            $expected->isEmpty() ? __('not due') : __(':received of :total', ['received' => $received, 'total' => $expected->count()]),
            $headline?->tone ?? 'muted',
            $headline?->text,
            '#schools'
        );
    }

    private function ruleTile(Collection $rows, array $compliance, object $headline): object
    {
        $label = $this->oneSchool ? __('Following the rules') : __('Following your rules');

        if ($compliance['regulations']->isEmpty()) {
            return $this->tile($label, $compliance['notChecked']->isEmpty() ? __('no rules set') : __('none in force'), 'muted', $headline->text, $headline->href);
        }

        // A school none of the rules apply to is neither following nor breaking them.
        $judged = $rows->filter(fn ($row) => $row->rules && ($row->rules->broken + $row->rules->unknown + $row->rules->complies) > 0);
        $following = $judged->filter(fn ($row) => $row->rules->broken === 0 && $row->rules->unknown === 0)->count();

        return $this->tile(
            $label,
            __(':following of :total', ['following' => $following, 'total' => $judged->count()]),
            $headline->tone,
            $headline->text,
            $headline->href
        );
    }

    private function issueTile(Collection $findingGroups): object
    {
        $count = $findingGroups->count();
        $urgent = $findingGroups->filter(fn ($group) => $this->isUrgent($group))->count();
        $waiting = $findingGroups->filter(fn ($group) => $group->waiting)->count();

        $tile = $this->tile(
            __('To look into'),
            (string) $count,
            // Hidden questions are open questions: never a tick over them.
            $urgent > 0 ? 'warn' : ($count > 0 || $this->hidden > 0 ? 'muted' : 'good'),
            implode(' ', array_filter([
                match (true) {
                    $count === 0 => $this->hidden > 0 ? null : __('Nothing at the moment.'),
                    $urgent > 0 => trans_choice('{1}1 needs action.|[2,*]:count need action.', $urgent, ['count' => $urgent]),
                    default => __('None needs action now.'),
                },
                $waiting > 0 ? trans_choice('{1}1 is asked and waiting for a reply.|[2,*]:count are asked and waiting for a reply.', $waiting, ['count' => $waiting]) : null,
            ])) ?: null,
            auth()->user()?->can('finding.view') ? route('body.findings.index') : '#look-into'
        );
        $tile->caveat = $this->hiddenText();

        return $tile;
    }

    /** What is kept from this person, by its number only, or null when nothing is. */
    private function hiddenText(): ?string
    {
        return $this->hidden === 0 ? null : trans_choice('{1}1 question about money is open. Your role does not show it.|[2,*]:count questions about money are open. Your role does not show them.', $this->hidden, ['count' => $this->hidden]);
    }

    /**
     * Does this question still call for action? One already put to somebody
     * waits, until the day the reply was expected has passed.
     */
    private function isUrgent(object $group): bool
    {
        return in_array($group->severity, ['critical', 'high'], true) && (! $group->waiting || $group->overdue);
    }

    /**
     * How pressing a school is, 0 first, or null when nothing about it calls
     * for action: no month missing or only in part, no rule broken, no
     * question needing action.
     */
    private function attentionRank(object $row): ?int
    {
        return match (true) {
            $row->report->tone === 'bad' => 0,
            $row->report->call => 1,
            ($row->rules?->broken ?? 0) > 0 => 2,
            $row->issues->urgent > 0 => 3,
            default => null,
        };
    }

    /**
     * The questions as the Overview lists them: one line for each kind, with
     * how many schools it is open at, the most serious and the most common
     * first. Twenty-six lines saying the same of twenty-six schools bury the
     * one that says something else.
     *
     * @return Collection<int, object{rule: string, label: string, groups: Collection, severity: string, waiting: int, overdue: int}>
     */
    private function questions(Collection $findingGroups): Collection
    {
        $rank = array_flip(Finding::SEVERITIES);

        return $findingGroups
            ->groupBy(fn ($group) => $group->latest->rule)
            ->map(function (Collection $groups, string $rule) use ($rank) {
                // What was already asked does not make the line look urgent.
                $fresh = $groups->reject(fn ($group) => $group->waiting && ! $group->overdue);

                return (object) [
                    'rule' => $rule,
                    'label' => $groups->first()->latest->kindLabel(),
                    'groups' => $groups->values(),
                    'severity' => ($fresh->isEmpty() ? $groups : $fresh)->sortBy(fn ($group) => $rank[$group->severity] ?? 9)->first()->severity,
                    'waiting' => $groups->filter(fn ($group) => $group->waiting)->count(),
                    'overdue' => $groups->filter(fn ($group) => $group->overdue)->count(),
                ];
            })
            ->sortBy(fn ($line) => sprintf('%d|%d|%05d', $line->waiting === $line->groups->count() && $line->overdue === 0 ? 1 : 0, $rank[$line->severity] ?? 9, 99999 - $line->groups->count()))
            ->values();
    }

    /**
     * Patients seen across the health facilities, with what needs attention
     * first: a notifiable disease or a maternal death.
     *
     * @param  Collection<int, \App\Support\HealthPosition|null>  $health
     */
    private function patientsTile(Collection $health, string $period): object
    {
        $sent = $health->filter(fn ($h) => $h?->activity);

        if ($sent->isEmpty()) {
            return $this->tile(__('Outpatient visits, :month', ['month' => period_text($period)]), null, 'muted', $this->noReportsYet ?? __('No health facility sends its patient figures yet.'), '#health');
        }

        $diseases = $sent->flatMap(fn ($h) => array_column($h->notifiable(), 'disease'))->unique()->values();
        $maternal = $sent->sum(fn ($h) => $h->count('maternal_deaths'));

        $hint = match (true) {
            $diseases->isNotEmpty() => __('Notifiable: :diseases.', ['diseases' => $diseases->implode(', ')]),
            $maternal > 0 => trans_choice('{1}One maternal death.|[2,*]:count maternal deaths.', $maternal, ['count' => $maternal]),
            default => __(':admissions admitted.', ['admissions' => count_text((int) $sent->sum(fn ($h) => $h->count('admissions')))]),
        };

        $tile = $this->tile(__('Outpatient visits, :month', ['month' => period_text($period)]), count_text((int) $sent->sum(fn ($h) => $h->outpatients())), $diseases->isNotEmpty() || $maternal > 0 ? 'bad' : null, $hint, '#health');
        $tile->caveat = $sent->count() < $health->count() ? trans_choice('{1}From :covered of :total facility only.|[2,*]From :covered of :total facilities only.', $health->count(), ['covered' => $sent->count(), 'total' => $health->count()]) : null;

        return $tile;
    }

    /**
     * What insurers owe the health facilities, with the part over 90 days.
     *
     * @param  Collection<int, \App\Support\HealthPosition|null>  $health
     */
    private function insurersTile(Collection $health): object
    {
        $totals = $health->map(fn ($h) => $h?->insuranceTotals())->filter();

        if ($totals->isEmpty()) {
            return $this->tile(__('Owed by insurers'), null, 'muted', __('No health facility sends its insurance claims yet.'), '#health');
        }

        $owed = \EdutrustPay\Contract\Money::sum($totals->pluck('outstanding')->all());
        $old = \EdutrustPay\Contract\Money::sum($totals->pluck('over_90')->all());

        $tile = $this->tile(__('Owed by insurers'), money_text($owed->value()), null, $old->isZero() ? null : __(':amount of it for over 90 days.', ['amount' => money_text($old->value())]), '#health');
        $tile->unit = config('platform.currency');
        $tile->caveat = $totals->count() < $health->count() ? trans_choice('{1}From :covered of :total facility only.|[2,*]From :covered of :total facilities only.', $health->count(), ['covered' => $totals->count(), 'total' => $health->count()]) : null;

        return $tile;
    }

    private function moneyTile(string $label, $aggregate, string $one, string $many, string $href, $over90 = null): object
    {
        if (! $aggregate->hasFigures()) {
            return $this->tile($label, null, 'muted', $this->noReportsYet ?? __('No :one sends this yet.', ['one' => $one]), $href);
        }

        $hint = null;

        if ($over90 !== null && $over90->hasFigures() && ! $over90->total()->isZero()) {
            $hint = $over90->isComplete()
                ? __(':amount of it owed for over 90 days.', ['amount' => $over90->formatted()])
                : __(':amount owed for over 90 days, from :covered of :total :many.', [
                    'amount' => $over90->formatted(), 'covered' => $over90->coveredCount(), 'total' => $over90->total_sources(), 'many' => $over90->total_sources() === 1 ? $one : $many,
                ]);
        }

        $tile = $this->tile($label, $aggregate->formatted(), null, $hint, $href);
        $tile->unit = config('platform.currency');
        $tile->caveat = $aggregate->isComplete()
            ? null
            : __('From :covered of :total :many only.', ['covered' => $aggregate->coveredCount(), 'total' => $aggregate->total_sources(), 'many' => $aggregate->total_sources() === 1 ? $one : $many]);

        return $tile;
    }

    /**
     * @param  string|null  $tone  good, warn, bad or muted for a state; null for a plain amount
     */
    private function tile(string $label, ?string $value, ?string $tone, ?string $hint, ?string $href): object
    {
        return (object) ['label' => $label, 'value' => $value, 'tone' => $tone, 'hint' => $hint, 'href' => $href, 'unit' => null, 'caveat' => null];
    }

    /**
     * The chosen month at one school, and what it must be called about.
     *
     * Both come from ReportingState, as on All schools and on its own page. A
     * month missing elsewhere is said first, in the same words as there: the
     * one shown having arrived does not make up for it.
     *
     * @return object{key: string, tone: string, text: string, note: ?string, call: bool, other: bool}
     */
    private function reportState(Institution $institution, string $period, ReportingState $state): object
    {
        $month = $state->forMonth($period);
        $row = [
            'key' => $month->key, 'tone' => $month->tone, 'text' => $month->text, 'note' => null,
            'call' => $state->needsACall() || in_array($month->key, [ReportingState::MISSING, ReportingState::PART], true),
            // Something else than the month shown is missing.
            'other' => $state->needsACall() && $state->key !== ReportingState::NEVER && ! $state->callIsAbout($period),
        ];

        if ($state->key === ReportingState::LATE && $month->key !== ReportingState::NO_MONTHS) {
            $row = ['tone' => $state->tone, 'text' => Str::ucfirst($state->text), 'note' => $row['other'] && $month->key !== ReportingState::BEFORE ? $month->sentence : null] + $row;
        } elseif ($state->key === ReportingState::NEVER && $institution->checksInWithoutReporting()) {
            $row['note'] = __('Connected, but no report has been sent.');
        }

        return (object) $row;
    }

    /** Is this school one of those that owe the month shown? One still running is owed by nobody. */
    private function isExpected(object $row): bool
    {
        return ! in_array($row->report->key, [ReportingState::OFF, ReportingState::NOT_LIVE, ReportingState::RUNNING, ReportingState::BEFORE, ReportingState::NO_MONTHS], true);
    }

    private function ruleState(?object $board): object
    {
        $states = collect($board?->cells ?? [])->filter()->map(fn ($cell) => $cell->state)->countBy();
        $broken = $states->get(ComplianceService::BREACH, 0);
        $unknown = $states->get(ComplianceService::UNKNOWN, 0);
        $complies = $states->get(ComplianceService::COMPLIES, 0);
        $waived = $states->get(ComplianceService::WAIVED, 0);

        $parts = array_filter([
            $broken ? trans_choice('{1}1 rule broken|[2,*]:count rules broken', $broken, ['count' => $broken]) : null,
            $unknown ? trans_choice('{1}1 cannot be checked|[2,*]:count cannot be checked', $unknown, ['count' => $unknown]) : null,
            $waived ? trans_choice('{1}1 waived|[2,*]:count waived', $waived, ['count' => $waived]) : null,
        ]);

        if ($parts === [] && $complies === 0) {
            return (object) ['tone' => 'muted', 'text' => __('No rules apply'), 'broken' => 0, 'unknown' => 0, 'complies' => 0];
        }

        return (object) [
            'tone' => $broken ? 'bad' : ($unknown ? 'warn' : 'good'),
            'text' => $parts === [] ? __('All followed') : implode(', ', $parts),
            'broken' => $broken,
            'unknown' => $unknown,
            'complies' => $complies,
        ];
    }

    private function issueState(Collection $groups, int $hidden = 0): object
    {
        return (object) [
            'count' => $groups->count(),
            'urgent' => $groups->filter(fn ($group) => $this->isUrgent($group))->count(),
            'waiting' => $groups->filter(fn ($group) => $group->waiting)->count(),
            'overdue' => $groups->filter(fn ($group) => $group->overdue)->count(),
            'hidden' => $hidden,
        ];
    }

    private function reportHeadline(Collection $rows, string $period, string $one, string $many): ?object
    {
        if ($rows->isEmpty()) {
            return null;
        }

        $line = $this->monthHeadline($rows, $period, $one, $many);

        // Among the schools listed and not among those counted here.
        $settingUp = $rows->filter(fn ($row) => $row->report->key === ReportingState::NOT_LIVE)->count();

        if ($settingUp > 0 && $settingUp < $rows->count()) {
            $line->text .= ' '.FigureAggregate::settingUpText($settingUp);
        }

        // The month shown may be in, and another one missing.
        $elsewhere = $rows->filter(fn ($row) => $row->report->other);

        if ($elsewhere->isNotEmpty()) {
            $line->text .= ' '.($rows->count() === 1
                ? __('Another month is missing.')
                : trans_choice('{1}At 1 :one another month is missing.|[2,*]At :count :many another month is missing.', $elsewhere->count(), ['count' => $elsewhere->count(), 'one' => $one, 'many' => $many]));
            $line->tone = $line->tone === 'bad' || $elsewhere->contains(fn ($row) => $row->report->tone === 'bad') ? 'bad' : 'warn';
        }

        return $line;
    }

    private function monthHeadline(Collection $rows, string $period, string $one, string $many): object
    {
        $month = period_text($period);
        $expected = $rows->filter(fn ($row) => $this->isExpected($row));
        $missing = $expected->filter(fn ($row) => $row->report->key !== ReportingState::RECEIVED);
        // Every one of them is named in the list of schools; here, the first few.
        $names = $missing->take(6)->map(fn ($row) => $row->institution->name.($row->report->key === ReportingState::PART ? ' ('.__('only in part').')' : ''))->implode(', ')
            .($missing->count() > 6 ? ' '.__('and :count more', ['count' => $missing->count() - 6]) : '');
        $total = $expected->count();

        if ($total === 0) {
            return $this->headline('muted', match (true) {
                $rows->contains(fn ($row) => $row->report->key === ReportingState::RUNNING) => __(':month has not finished, so no report is due yet.', ['month' => $month]),
                $rows->contains(fn ($row) => $row->report->key === ReportingState::BEFORE) => __('No report is expected for :month: it is before their first month here.', ['month' => $month]),
                $rows->contains(fn ($row) => $row->report->key === ReportingState::NOT_LIVE) => __('All your :many are still being migrated, so none is judged yet.', ['many' => $many]),
                default => __('No monthly report is expected from your :many.', ['many' => $many]),
            });
        }

        if ($missing->isEmpty()) {
            return $this->headline('good', match ($total) {
                1 => __(':name sent its report for :month.', ['name' => $expected->first()->institution->name, 'month' => $month]),
                2 => __('Both :many sent their report for :month.', ['many' => $many, 'month' => $month]),
                default => __('All :count :many sent their report for :month.', ['count' => $total, 'many' => $many, 'month' => $month]),
            });
        }

        // In the first days of a month the one just finished is due, and nobody is late with it.
        if ($period === ReportingState::lastFinishedMonth() && ReportingState::inGrace()) {
            $words = ['month' => $month, 'date' => ReportingState::dueBy(), 'received' => $total - $missing->count(), 'total' => $total, 'one' => $one, 'many' => $many];

            return $this->headline('muted', $missing->count() === $total
                ? __('No report has arrived for :month yet. It is due by :date.', $words)
                : __(':received of :total :many sent their report for :month. The others have until :date.', $words));
        }

        $overdue = $missing->contains(fn ($row) => $row->report->tone === 'bad');

        if ($missing->count() === $total) {
            return $this->headline($overdue ? 'bad' : 'warn', $missing->contains(fn ($row) => $row->report->key === ReportingState::PART)
                ? __('No whole report has arrived for :month yet. Still missing: :names.', ['month' => $month, 'names' => $names])
                : __('No report has arrived for :month yet. Still missing: :names.', ['month' => $month, 'names' => $names]));
        }

        return $this->headline($overdue ? 'bad' : 'warn', __(':received of :total :many sent their report for :month. Still missing: :names.', [
            'received' => $total - $missing->count(),
            'total' => $total,
            'many' => $many,
            'month' => $month,
            'names' => $names,
        ]));
    }

    private function ruleHeadline(Collection $rows, array $compliance, string $one, string $many): object
    {
        $link = route('body.compliance.index');

        if ($compliance['regulations']->isEmpty()) {
            return $this->headline('muted', match (true) {
                $compliance['notChecked']->isNotEmpty() => __('No rule is in force today, so nothing is being compared.'),
                $this->oneSchool => __('No rule has been set for your :one yet.', ['one' => $one]),
                default => __('You have not set any rules yet, so nothing is being compared.'),
            }, $link);
        }

        $breaking = $rows->filter(fn ($row) => $row->rules->broken > 0)->count();
        $unknown = $rows->filter(fn ($row) => $row->rules->broken === 0 && $row->rules->unknown > 0)->count();

        if ($this->oneSchool) {
            return match (true) {
                $breaking > 0 => $this->headline('bad', trans_choice('{1}Your :one is breaking 1 of the rules set for it.|[2,*]Your :one is breaking :count of the rules set for it.', $rows->sum(fn ($row) => $row->rules->broken), ['count' => $rows->sum(fn ($row) => $row->rules->broken), 'one' => $one]), $link),
                $unknown > 0 => $this->headline('warn', trans_choice('{1}1 rule cannot be checked yet.|[2,*]:count rules cannot be checked yet.', $rows->sum(fn ($row) => $row->rules->unknown), ['count' => $rows->sum(fn ($row) => $row->rules->unknown)]), $link),
                default => $this->headline('good', __('The rules are being followed, going by what its system records.'), $link),
            };
        }

        if ($breaking > 0) {
            $text = $breaking === 1
                ? __('1 :one is breaking one of your rules.', ['one' => $one])
                : __(':count :many are breaking your rules.', ['count' => $breaking, 'many' => $many]);

            if ($unknown > 0) {
                $text .= ' '.__(':count more cannot be checked yet.', ['count' => $unknown]);
            }

            return $this->headline('bad', $text, $link);
        }

        if ($unknown > 0) {
            return $this->headline('warn', $unknown === 1
                ? __('1 :one cannot be checked against your rules yet.', ['one' => $one])
                : __(':count :many cannot be checked against your rules yet.', ['count' => $unknown, 'many' => $many]), $link);
        }

        return $this->headline('good', __('Your rules are being followed, going by what is recorded in each system.'), $link);
    }

    private function issueHeadline(Collection $findingGroups): object
    {
        if ($findingGroups->isEmpty()) {
            return $this->hidden > 0
                ? $this->headline('muted', $this->hiddenText(), '#look-into')
                : $this->headline('good', __('Nothing needs looking into.'));
        }

        $count = $findingGroups->count();
        $urgent = $findingGroups->filter(fn ($group) => $this->isUrgent($group))->count();

        $text = $count === 1 ? __('1 thing to look into') : __(':count things to look into', ['count' => $count]);

        if ($urgent > 0) {
            $text .= ', '.__(':count needing action', ['count' => $urgent]);
        }

        return $this->headline($urgent > 0 ? 'warn' : 'muted', $text.'.', '#look-into');
    }

    private function headline(string $tone, string $text, ?string $href = null): object
    {
        return (object) ['tone' => $tone, 'text' => $text, 'href' => $href];
    }
}
