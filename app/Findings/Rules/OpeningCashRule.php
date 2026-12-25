<?php

namespace App\Findings\Rules;

use App\Findings\FindingDraft;
use App\Findings\Rule;
use App\Findings\RuleContext;
use App\Models\PeriodReport;
use App\Support\InstitutionType;
use Carbon\Carbon;
use EdutrustPay\Contract\Capability;
use EdutrustPay\Contract\Money;

/**
 * A month opens with other cash than the month before it closed with.
 *
 * Inside one month the contract already checks opening + movement = closing.
 * From one month to the next nothing did, and PAXHI's September opened with
 * 14 million more than its August had closed with, on two pages nobody reads
 * side by side.
 *
 * The usual cause is harmless and worth fixing: entries were added to a month
 * at the school after it was last sent, so the console holds an old copy of it.
 * The question therefore asks for the one sent longer ago, usually the earlier
 * month, and OpeningCashCheck closes it when the two agree.
 *
 * Schools only: a hospital's cash is followed by its till counts.
 */
class OpeningCashRule implements Rule
{
    public function code(): string
    {
        return 'opening_cash_gap';
    }

    public function stage(): string
    {
        return self::STAGE_REPORT;
    }

    public function evaluate(RuleContext $context): ?FindingDraft
    {
        $report = $context->report;

        if (! $report || ! InstitutionType::isSchool($context->institution->type)) {
            return null;
        }

        $previous = $context->previous();
        $gap = self::gap($previous, $report, (string) $context->setting('min_gap', '1'));

        if ($gap === null) {
            return null;
        }

        return new FindingDraft(
            rule: $this->code(),
            // A figure on this console is out of date until the month is sent again.
            severity: 'high',
            title: __('Cash does not carry over from one month to the next'),
            explanation: self::sentence($previous, $report, $gap).' '.self::advice($context->institution->name, $previous, $report),
            figures: [
                'closing_before' => $previous->cash_closing,
                'opening' => $report->cash_opening,
                'gap' => $gap->value(),
            ],
            period: $report->period,
        );
    }

    /**
     * How far apart the two amounts are, or null when they agree or when one of
     * them was not sent: a missing amount is never a difference.
     */
    public static function gap(?PeriodReport $previous, ?PeriodReport $report, string $least = '1'): ?Money
    {
        if (! self::comparable($previous, $report)) {
            return null;
        }

        $gap = Money::of($report->cash_opening)->subtract(Money::of($previous->cash_closing));

        return abs((float) $gap->value()) >= max(0.01, (float) $least) ? $gap : null;
    }

    /** Were both amounts sent, for two months that follow each other? */
    public static function comparable(?PeriodReport $previous, ?PeriodReport $report): bool
    {
        return $previous && $report
            && $previous->period === self::monthBefore($report->period)
            && $previous->declares(Capability::LEDGER) && $report->declares(Capability::LEDGER)
            && $previous->cash_closing !== null && $report->cash_opening !== null;
    }

    public static function monthBefore(string $period): string
    {
        return Carbon::createFromFormat('!Y-m', $period)->subMonthNoOverflow()->format('Y-m');
    }

    /** Both amounts and the gap, for the question and for the month's own page. */
    public static function sentence(PeriodReport $previous, PeriodReport $report, Money $gap): string
    {
        return __(':month starts with :opening in cash, but :before ended with :closing: :gap :direction.', [
            'month' => period_text($report->period),
            'opening' => money_text($report->cash_opening),
            'before' => period_text($previous->period),
            'closing' => money_text($previous->cash_closing),
            'gap' => money_text(abs((float) $gap->value())),
            'direction' => $gap->isNegative() ? __('less') : __('more'),
        ]);
    }

    /** Which month to ask for: the one sent longer ago is the one that may be out of date. */
    public static function advice(string $name, PeriodReport $previous, PeriodReport $report): string
    {
        if ($previous->generated_at->greaterThan($report->generated_at)) {
            return __(':name last sent :before on :date, after :month, which came on :month_date. So the copy of :month here may be the old one. Ask the school to send :month again. If the two amounts still differ after that, ask what the difference is.', [
                'name' => $name,
                'before' => period_text($previous->period),
                'date' => local_time($previous->generated_at, 'j F Y'),
                'month' => period_text($report->period),
                'month_date' => local_time($report->generated_at, 'j F Y'),
            ]);
        }

        return __('Most often the books of :before were changed after :name last sent that month, on :date. Ask the school to send :before again. If the two amounts still differ after that, ask what the difference is.', [
            'before' => period_text($previous->period),
            'name' => $name,
            'date' => local_time($previous->generated_at, 'j F Y'),
        ]);
    }
}
