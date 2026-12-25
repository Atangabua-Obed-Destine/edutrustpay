<?php

namespace App\Findings\Rules;

use App\Findings\FindingDraft;
use App\Findings\Rule;
use App\Findings\RuleContext;
use App\Models\Institution;
use App\Support\ReportingState;

/**
 * An institution has gone quiet.
 *
 * Brief §4.5: "silence is an alarm", and "which institutions have not reported,
 * and for how long is more valuable than the consolidated total". This is the
 * only control that fires on the ABSENCE of data, which is precisely why it
 * cannot live in the ingest path and needs a scheduled sweep.
 *
 * It counts days since the last REPORT. A computer that checks in every day
 * while its reports stopped is asked about too, in other words: the machine
 * works, so the reports are what to ask about.
 *
 * It is also the one control that automatic reporting does not itself fix. A
 * bursar who stops pushing has not been caught by anything clever; they have
 * been caught by someone noticing nothing arrived.
 */
class NotReportingRule implements Rule
{
    public function code(): string
    {
        return 'not_reporting';
    }

    public function stage(): string
    {
        return self::STAGE_SWEEP;
    }

    public function evaluate(RuleContext $context): ?FindingDraft
    {
        $institution = $context->institution;

        if (! $institution->reportsMonthly()) {
            return $institution->is_active && $institution->isSilent() ? $this->shop($institution) : null;
        }

        $state = ReportingState::of($institution);

        return $institution->is_active && $institution->isSilent($state) ? $this->monthly($institution, $state) : null;
    }

    private function monthly(Institution $institution, ReportingState $state): FindingDraft
    {
        $days = $institution->daysSilent();
        $threshold = $institution->notReportingDays();
        $connected = $institution->checksInWithoutReporting();
        $words = ['name' => $institution->name] + institution_words_for($institution->type);

        $computer = $connected
            ? __('Its computer is on and was last in touch on :when, so ask about the reports, not the computer.', ['when' => local_time($institution->last_heartbeat_at)])
            : $state->inTouchText();

        /*
         * Never reported at all is a different finding from having stopped, and
         * it needs a different conversation: one is a set-up that was never
         * finished, and the other is a change at a place that was working.
         */
        if ($days === null) {
            return new FindingDraft(
                rule: $this->code(),
                severity: 'high',
                title: $connected ? __('Connected, but never sent a report') : __('Never reported'),
                explanation: trim(__(':name was added here on :date and has never sent a monthly report. This usually means that setting it up was not finished, and says nothing about its figures.', $words + ['date' => local_time($institution->created_at, 'j F Y')])
                    .' '.($computer ?? __('Its computer has never been in touch either.'))),
                figures: [
                    'enrolled_at' => local_time($institution->created_at, 'Y-m-d') ?: null,
                    'threshold_days' => $threshold,
                    'last_heartbeat_at' => $institution->last_heartbeat_at?->toDateTimeString(),
                ],
            );
        }

        return new FindingDraft(
            rule: $this->code(),
            // Severity climbs with the silence. A month late is a lapse; three
            // months is a governance question.
            severity: $days > $threshold * 3 ? 'critical' : 'high',
            title: $connected
                ? trans_choice('{1}Connected, but no report for 1 day|[2,*]Connected, but no report for :count days', $days, ['count' => $days])
                : trans_choice('{1}No report for 1 day|[2,*]No report for :count days', $days, ['count' => $days]),
            explanation: trim(__('The last report from :name came on :date. A question is raised when no report has come for more than :threshold days.', $words + [
                'date' => local_time($institution->last_report_at, 'j F Y'),
                'threshold' => $threshold,
            ]).' '.$state->sentence.' '.$computer),
            figures: [
                'days_silent' => $days,
                'threshold_days' => $threshold,
                'last_period_received' => $institution->last_period_received,
                'last_report_at' => $institution->last_report_at?->toDateTimeString(),
                'last_heartbeat_at' => $institution->last_heartbeat_at?->toDateTimeString(),
            ],
        );
    }

    /** A shop sends its days, not a monthly report: asked about when nothing at all is heard. */
    private function shop(Institution $institution): FindingDraft
    {
        $days = $institution->daysSilent();
        $threshold = $institution->notReportingDays();

        if ($days === null) {
            return new FindingDraft(
                rule: $this->code(),
                severity: 'high',
                title: __('Never reported'),
                explanation: __(':name was added here on :date and has never been heard from. This usually means that setting it up was not finished, and says nothing about its figures.', [
                    'name' => $institution->name, 'date' => local_time($institution->created_at, 'j F Y'),
                ]),
                figures: ['enrolled_at' => $institution->created_at?->toDateString(), 'threshold_days' => $threshold],
            );
        }

        return new FindingDraft(
            rule: $this->code(),
            severity: $days > $threshold * 3 ? 'critical' : 'high',
            title: trans_choice('{1}Nothing heard for 1 day|[2,*]Nothing heard for :count days', $days, ['count' => $days]),
            explanation: __('Nothing has come from :name since :date. A question is raised after more than :threshold days.', [
                'name' => $institution->name, 'date' => local_time($institution->inTouchAt(), 'j F Y'), 'threshold' => $threshold,
            ]),
            figures: [
                'days_silent' => $days,
                'threshold_days' => $threshold,
                'last_report_at' => $institution->last_report_at?->toDateTimeString(),
                'last_heartbeat_at' => $institution->last_heartbeat_at?->toDateTimeString(),
            ],
        );
    }
}
