<?php

namespace App\Findings;

use App\Models\PeriodReport;
use EdutrustPay\Contract\Capability;

/**
 * What differs between two versions of a month, figure by figure, in sentences.
 *
 * A question that says that a month changed and not what cannot be answered. So
 * every figure that makes a month count as changed (Fingerprint) is named here.
 * Those that move by themselves, such as what is still owed, are not: they are
 * no reason for the question.
 */
final class MonthChanges
{
    public const MONEY = 'money';

    public const COUNT = 'count';

    public const SHARE = 'share';

    /** The patient figures named one by one; more than these are only said to have changed as well. */
    private const PATIENT_FIGURES = 4;

    /**
     * Column of the report => what it is, and how it is written.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function figures(): array
    {
        return [
            'collected' => [__('Fees collected so far'), self::MONEY],
            'cash_share' => [__('The share of fees paid in cash'), self::SHARE],
            'enrolment' => [__('The number of students'), self::COUNT],
            'staff_cost' => [__('Staff pay'), self::MONEY],
            'statutory_liabilities' => [__('Tax and social insurance on staff pay'), self::MONEY],
            'budgeted' => [__('The budget'), self::MONEY],
            'budget_actual' => [__('Spending against the budget'), self::MONEY],
            'bank_statement_closing' => [__('The balance on the bank statement'), self::MONEY],
            'bank_ledger_closing' => [__('The bank balance in the books'), self::MONEY],
        ] + self::books();
    }

    /** The same for every figure a question can name, with those of a health facility's patients and till. */
    public static function named(): array
    {
        return self::figures() + array_map(fn (array $figure) => [$figure[2], $figure[3]], self::patientFigures());
    }

    /** Said only when the result is the same: otherwise they move with it. */
    private const MOVE_WITH_THE_RESULT = ['cash_movement', 'cash_closing', 'total_debits', 'journal_entry_count'];

    private static function books(): array
    {
        return [
            'cash_opening' => [__('The cash the month starts with'), self::MONEY],
            'cash_movement' => [__('The change in cash'), self::MONEY],
            'cash_closing' => [__('The cash the month ends with'), self::MONEY],
            'total_debits' => [__('The total of its entries'), self::MONEY],
            'journal_entry_count' => [__('The number of entries'), self::COUNT],
            'unposted_count' => [__('The number of entries not posted yet'), self::COUNT],
            'reversals' => [__('The number of entries reversed'), self::COUNT],
            'backdated_entries' => [__('The number of entries added after the month ended'), self::COUNT],
        ];
    }

    /**
     * @param  list<string>|null  $only  these figures alone
     * @return array<string, object{text: string, before: ?string, after: ?string}>
     */
    public static function between(PeriodReport $before, PeriodReport $after, ?array $only = null): array
    {
        $figures = $only ? array_intersect_key(self::figures(), array_flip($only)) : self::figures();

        // The result moved, or only one of the two gives it: that is told by itself.
        if (! $only && (string) $before->surplus_deficit !== (string) $after->surplus_deficit) {
            $figures = array_diff_key($figures, array_flip(self::cashMovedByItself($before, $after) ? array_diff(self::MOVE_WITH_THE_RESULT, ['cash_movement']) : self::MOVE_WITH_THE_RESULT));
        }

        $changes = [];

        foreach ($figures as $column => [$what, $as]) {
            if ($change = self::change($what, $as, $before->{$column}, $after->{$column})) {
                $changes[$column] = $change;
            }
        }

        return $only ? $changes : $changes + self::patients($before, $after);
    }

    /** An advance taken out of the cash box is in no result: an amount of its own beside it is named. */
    private static function cashMovedByItself(PeriodReport $before, PeriodReport $after): bool
    {
        if (in_array(null, [$before->cash_movement, $after->cash_movement, $before->surplus_deficit, $after->surplus_deficit], true)) {
            return false;
        }

        $by = fn (string $figure) => round((float) $after->{$figure} - (float) $before->{$figure}, 2);

        return ! in_array($by('cash_movement'), [0.0, $by('surplus_deficit')], true);
    }

    /** @return object{text: string, before: ?string, after: ?string}|null */
    private static function change(string $what, string $as, mixed $before, mixed $after): ?object
    {
        if ($before === null && $after === null || ($before !== null && $after !== null && round((float) $before, 4) === round((float) $after, 4))) {
            return null;
        }

        // "From 99.9% to 99.9%" tells nobody what changed: the decimals the share is sent with, then.
        $decimals = share_decimals($before, $after);
        $words = ['what' => $what, 'before' => self::text($as, $before, $decimals), 'after' => self::text($as, $after, $decimals)];

        return (object) [
            'text' => match (true) {
                $before === null => __(':what was not in the earlier version; it is :after now.', $words),
                $after === null => __(':what was :before and is not sent any more.', $words),
                default => __(':what went from :before to :after.', $words),
            },
            'before' => $before === null ? null : (string) $before,
            'after' => $after === null ? null : (string) $after,
        ];
    }

    public static function text(string $as, mixed $value, int $decimals = 1): string
    {
        return match ($as) {
            self::SHARE => share_number($value, $decimals).'%',
            self::COUNT => count_text((int) $value),
            default => money_text($value),
        };
    }

    /**
     * A health facility's patients and its till, which have no columns.
     *
     * @return array<string, object{text: string, before: ?string, after: ?string}>
     */
    private static function patients(PeriodReport $before, PeriodReport $after): array
    {
        if (! $after->declares(Capability::HEALTH_ACTIVITY) && ! $after->declares(Capability::HEALTH_CONTROLS)) {
            return [];
        }

        $was = $before->decodedPayload()['operational'] ?? [];
        $is = $after->decodedPayload()['operational'] ?? [];
        $changes = [];

        foreach (self::patientFigures() as $key => [$part, $path, $what, $as]) {
            // A part only one of the two carries is said once, below.
            if (isset($was[$part], $is[$part]) && $change = self::change($what, $as, data_get($was[$part], $path), data_get($is[$part], $path))) {
                $changes[$key] = $change;
            }
        }

        $more = count($changes) > self::PATIENT_FIGURES;
        $changes = array_slice($changes, 0, self::PATIENT_FIGURES, true);

        if ($more || ($changes === [] && json_encode([$was['health_activity'] ?? null, $was['health_controls'] ?? null]) !== json_encode([$is['health_activity'] ?? null, $is['health_controls'] ?? null]))) {
            $changes['patients'] = (object) [
                'text' => $more ? __('Other figures of its patients or its till changed as well.') : __('What it sends of its patients, their illnesses or its till changed.'),
                'before' => null, 'after' => null,
            ];
        }

        return $changes;
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string}> */
    private static function patientFigures(): array
    {
        $activity = [
            'outpatients_new' => __('The number of new outpatients'),
            'outpatients_returning' => __('The number of returning outpatients'),
            'consultations' => __('The number of consultations'),
            'admissions' => __('The number of admissions'),
            'discharges' => __('The number of discharges'),
            'deaths' => __('The number of deaths'),
            'maternal_deaths' => __('The number of maternal deaths'),
            'beds' => __('The number of beds'),
            'bed_days' => __('The number of bed-days'),
            'deliveries_normal' => __('The number of normal deliveries'),
            'deliveries_caesarean' => __('The number of caesareans'),
            'referrals_out' => __('The number of patients referred'),
            'emergencies' => __('The number of emergencies'),
            'lab_tests' => __('The number of laboratory tests'),
            'imaging' => __('The number of X-rays and scans'),
        ];
        $till = [
            'cash_shortfalls' => __('The value of cash counts that came up short'),
            'voided_receipts' => __('The value of receipts voided'),
            'discounts' => __('The value of discounts given'),
            'unpaid_emergencies' => __('The value of emergency bills left unpaid'),
        ];

        return collect($activity)->map(fn ($what, $key) => ['health_activity', $key, $what, self::COUNT])
            ->merge(collect($till)->map(fn ($what, $key) => ['health_controls', $key.'.value', $what, self::MONEY]))
            ->put('after_hours_files', ['health_controls', 'after_hours_files', __('The number of files opened after hours'), self::COUNT])
            ->all();
    }
}
