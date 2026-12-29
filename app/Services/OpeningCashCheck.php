<?php

namespace App\Services;

use App\Findings\RuleContext;
use App\Findings\Rules\OpeningCashRule;
use App\Models\Finding;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Support\InstitutionType;
use Illuminate\Support\Carbon;

/**
 * Keeps the question "cash does not carry over" true.
 *
 * The rule looks at the month that has just arrived. But the two amounts it
 * compares belong to two months, and it is usually the EARLIER one that is sent
 * again: the question then sits on a month nothing arrived for. So whenever a
 * month arrives, that month and the one after it are looked at again, and once
 * a night every month is.
 *
 *   the two differ, no question yet     it is asked
 *   they differ by other amounts now    the question is brought up to date
 *   they agree now                      an open question is closed, with a note
 *   closed that way, and differ again   it is opened again, saying so
 *
 * An answer a person wrote stands as long as the difference is the one he
 * answered for. When it becomes another, the question is asked again and his
 * answer is kept beside it (FindingEngine::askAgain).
 */
class OpeningCashCheck
{
    public function __construct(private FindingEngine $engine) {}

    /** The month that arrived, and the one after it. */
    public function around(PeriodReport $report): void
    {
        $institution = Institution::withoutBodyScope()->find($report->institution_id);

        if ($institution) {
            $this->look($institution, [$report->period, Carbon::createFromFormat('!Y-m', $report->period)->addMonthNoOverflow()->format('Y-m')]);
        }
    }

    /**
     * Every active school, every month it sent.
     *
     * @return object{raised: int, closed: int}
     */
    public function all(): object
    {
        $done = (object) ['raised' => 0, 'closed' => 0];

        Institution::withoutBodyScope()->reporting()->where('is_active', true)->with('body')->chunkById(100, function ($institutions) use ($done) {
            foreach ($institutions as $institution) {
                $one = $this->look($institution);
                $done->raised += $one->raised;
                $done->closed += $one->closed;
            }
        });

        return $done;
    }

    /**
     * @param  list<string>|null  $months  only the questions about these months
     * @return object{raised: int, closed: int}
     */
    private function look(Institution $institution, ?array $months = null): object
    {
        $done = (object) ['raised' => 0, 'closed' => 0];
        $config = (array) config('findings.rules.opening_cash_gap', []);

        if (! InstitutionType::isSchool($institution->type) || ($config['enabled'] ?? true) === false) {
            return $done;
        }

        $reports = PeriodReport::withoutBodyScope()
            ->where('institution_id', $institution->id)
            ->where('is_current', true)
            ->when($months, fn ($q) => $q->whereIn('period', [...$months, OpeningCashRule::monthBefore(min($months))]))
            // The signed payload is not needed, and a school may hold years of them.
            ->get(['id', 'institution_id', 'body_id', 'period', 'capabilities', 'cash_opening', 'cash_closing', 'generated_at'])
            ->keyBy('period');

        $questions = Finding::withoutBodyScope()->where('institution_id', $institution->id)->where('rule', 'opening_cash_gap')->get()->keyBy('period');

        foreach ($reports as $period => $report) {
            $previous = $reports->get(OpeningCashRule::monthBefore($period));

            if (($months !== null && ! in_array($period, $months, true)) || ! OpeningCashRule::comparable($previous, $report)) {
                continue;
            }

            $question = $questions->get($period);
            $gap = OpeningCashRule::gap($previous, $report, (string) ($config['min_gap'] ?? '1'));

            if ($gap === null) {
                if ($question?->isOpen()) {
                    $this->close($question, $previous, $report);
                    $done->closed++;
                }

                continue;
            }

            if ($question === null) {
                $this->engine->evaluateReport(PeriodReport::withoutBodyScope()->findOrFail($report->id), [OpeningCashRule::class]);
                $done->raised++;
            } elseif ($question->wasClosedByTheConsole()) {
                $this->reopen($question, $institution, $previous, $report, $config);
                $done->raised++;
            } elseif ($question->isOpen() ? $this->changed($question, $institution, $previous, $report) : (float) ($question->figures['gap'] ?? 0) !== (float) $gap->value()) {
                $this->engine->evaluateReport(PeriodReport::withoutBodyScope()->findOrFail($report->id), [OpeningCashRule::class]);
            }
        }

        return $done;
    }

    private function changed(Finding $question, Institution $institution, PeriodReport $previous, PeriodReport $report): bool
    {
        return (float) ($question->figures['closing_before'] ?? 0) !== (float) $previous->cash_closing
            || (float) ($question->figures['opening'] ?? 0) !== (float) $report->cash_opening
            // One of the two was sent again with the same amounts: the other may be the one to ask for now.
            || ! str_contains((string) $question->explanation, OpeningCashRule::advice($institution->name, $previous, $report));
    }

    /** Nobody decided this, so nobody is named: the figures answered it. */
    private function close(Finding $question, PeriodReport $previous, PeriodReport $report): void
    {
        $question->whileOpen(fn (Finding $held) => $held->forceFill(Finding::closedByTheConsole(__('The two months agree now: :before was sent on :before_date and ends with :amount, and :month, sent on :date, starts with the same. Closed by the console on :today, not by a person.', [
            'before' => period_text($previous->period),
            'before_date' => local_time($previous->generated_at, 'j F Y'),
            'amount' => money_text($previous->cash_closing),
            'month' => period_text($report->period),
            'date' => local_time($report->generated_at, 'j F Y'),
            'today' => local_time(now(), 'j F Y'),
        ])))->save());
    }

    /**
     * It was closed because the months agreed, and they no longer do.
     *
     * @param  array<string, mixed>  $config
     */
    private function reopen(Finding $question, Institution $institution, PeriodReport $previous, PeriodReport $report, array $config): void
    {
        $draft = (new OpeningCashRule)->evaluate(new RuleContext($institution, $report, collect([$previous]), $config));

        $question->update([
            'status' => Finding::OPEN,
            'explanation' => $draft->explanation.' '.__('This question was closed on :date, when the two months agreed. They have been sent again since and no longer do.', ['date' => local_time($question->resolved_at, 'j F Y')]),
            'figures' => $draft->figures,
            'resolved_at' => null,
            'resolution_note' => null,
            'last_seen_at' => now(),
            'occurrences' => $question->occurrences + 1,
            // Nobody at the school has been asked about this difference yet.
        ] + Finding::NOBODY_ASKED);
    }
}
