<?php

namespace App\Support;

use EdutrustPay\Contract\Capability;

/**
 * The parts of a monthly report, in the words the console uses for them.
 *
 * The contract names them for machines (ledger, receivables, bank_recon). These
 * are the names "What schools send" and a school's setup page both show, kept
 * here so the two pages cannot call the same thing by different names.
 */
final class CapabilityText
{
    /**
     * @return array<string, array{0: string, 1: string}> name and one-line description, by capability
     */
    public static function names(): array
    {
        // On a schools page nothing is said of patients; the operator's pages have no panel and say both.
        $schools = BodyContext::isActive() && Sector::isSchools();
        $owed = match (true) {
            BodyContext::isActive() && Sector::isHealth() => __('What patients, insurers and others owe, by how long they have owed it.'),
            BodyContext::isActive() && Sector::isBusiness() => __('What customers owe, by how long they have owed it.'),
            default => __('Mostly unpaid fees, by how long they have been owed.'),
        };

        return [
            Capability::LEDGER => [__('Income and spending'), __('Money in and out, by account class, with cash at the start and end of the month.')],
            Capability::RECEIVABLES => [__('Owed to it'), $owed],
            Capability::PAYABLES => [__('What it owes'), __('To suppliers and staff, by how long.')],
            Capability::ENROLMENT => [__('Students and fees collected'), __('Student numbers, fees billed and collected, and how much came in as cash.')],
            Capability::FEES_CHARGED => [__('Fees charged'), __('Each fee per class. Your fee rules are checked against this.')],
            Capability::PAYROLL => [__('Staff pay'), __('What went through payroll, and what is owed for tax and social insurance.')],
            Capability::BUDGET => [__('Budget total'), __('A single budget figure in the report. Most :many send the budget sheet instead.', institution_words())],
            Capability::BANK_RECON => [__('Bank statement check'), __('The books against the bank\'s own statement.')],
            Capability::INTEGRITY => [__('How the books were kept'), __('Counts of entries, late entries, reversals and unfinished entries.')],
            Capability::STUDENTS => [__('Students per class'), __('How many students it has in the session, class by class. No student is named.')],
            Capability::STAFF => [__('Staff'), __('How many staff, by department and post, with the staff list: number, name, department and post. Never pay.')],
            Capability::HEALTH_ACTIVITY => [__('Patients'), __('Outpatient visits, admissions, deaths, beds used, deliveries, the most common diagnoses and notifiable diseases. Counts only; no patient is named.')],
            Capability::PHARMACY => [__('Pharmacy'), __('Stock value, expired stock, stock expiring soon, losses on stock counts, and essential drugs out of stock.')],
            Capability::INSURANCE => [__('Insurance claims'), __('Per insurer: billed, paid and refused in the month, and what is still owed, by how long.')],
            Capability::HEALTH_CONTROLS => [__('Cash and billing controls'), __('Cash counts that came up short, voided receipts, discounts, unpaid emergency bills, and files opened after hours.')],
            Capability::INDICATORS => $schools
                ? [__('Statistics forms'), __('The figures you ask for on your own forms (see Statistics), filled in by the :one\'s system. A form can also be typed in on this console.', institution_words())]
                : [__('Statistics forms'), __('The lines of the statistics forms that the :one\'s own system counts. The rest are typed in, there or on this console.', institution_words())],
            Capability::DAILY => $schools ? [__('Day by day'), __('Each day once it has ended: money in and out.')] : [__('Day by day'), __('Each day once it has ended: money in and out, and for a health facility its patients, notifiable diseases and drugs out of stock. Counts only; no patient is named.')],
            Capability::FEES => [__('Fees for the year'), __('For the school year: what is expected, collected and still owed, class by class and fee by fee, and how many students have paid. No student is named.')],
        ];
    }

    /**
     * What this console cannot show for an institution that does not send a
     * part: one sentence each, by capability, with "daybook" and "budget_sheet"
     * for the two documents that are sent on their own.
     *
     * @return array<string, string>
     */
    public static function without(): array
    {
        return [
            Capability::LEDGER => __('Income, spending, result and cash cannot be shown there, and no total of money includes them.'),
            Capability::RECEIVABLES => __('What others still owe, and for how long, cannot be shown.'),
            Capability::PAYABLES => __('What is owed to suppliers and staff cannot be shown.'),
            Capability::ENROLMENT => __('The number of students, the fees billed and collected, and how much came in as cash cannot be shown.'),
            Capability::FEES_CHARGED => __('Your fee rules cannot be checked there.'),
            Capability::PAYROLL => __('Staff pay, and the tax and social insurance owed on it, cannot be shown.'),
            Capability::BUDGET => __('Nothing is lost where the budget sheet arrives: that says more than this single figure.'),
            Capability::BANK_RECON => __('Whether the books agree with the bank cannot be shown.'),
            Capability::INTEGRITY => __('Late, reversed and unfinished entries in the books cannot be shown.'),
            Capability::STUDENTS => __('How many students each class has cannot be shown.'),
            Capability::STAFF => __('How many staff there are, and who they are, cannot be shown.'),
            Capability::FEES => __('What is still owed in fees for the year, class by class, and how many students have paid cannot be shown.'),
            Capability::HEALTH_ACTIVITY => __('Visits, admissions, births, deaths and diagnoses cannot be shown, and a disease to report there raises no alert.'),
            Capability::PHARMACY => __('Drug stock, what expired and which essential drugs ran out cannot be shown.'),
            Capability::INSURANCE => __('What insurers owe, and what they refused, cannot be shown.'),
            Capability::HEALTH_CONTROLS => __('Cash shortfalls, voided receipts and discounts there cannot be shown.'),
            Capability::INDICATORS => __('Statistics do not arrive by themselves from there. They stay empty until somebody types them in here.'),
            Capability::DAILY => __('What happened there on a single day cannot be shown, only the whole month.'),
            'daybook' => __('Single payments and receipts cannot be read, and the spending cannot be compared with that of others.'),
            'budget_sheet' => __('The budget for the year cannot be set against what was spent.'),
        ];
    }

    public static function name(string $capability): string
    {
        return self::names()[$capability][0] ?? ucfirst(str_replace('_', ' ', $capability));
    }

    public static function description(string $capability): ?string
    {
        return self::names()[$capability][1] ?? null;
    }
}
