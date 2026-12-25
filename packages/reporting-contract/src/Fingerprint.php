<?php

declare(strict_types=1);

namespace EdutrustPay\Contract;

/**
 * Whether a month's books have changed since it was last filed.
 *
 * Comparing raw bytes cannot answer that: generated_at differs on every build.
 * Ageing, fees billed and charged and the audit count are left out on purpose. They are
 * snapshots of the system today, so they move whenever a student pays or someone
 * signs in, and including them would refile every old month daily. The contract
 * version and capability list only say how the report was written, not what it says.
 *
 * What remains is what the month itself contains: its status, its ledger totals
 * and hash, payroll and operational figures.
 */
final class Fingerprint
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public static function of(array $payload): string
    {
        unset(
            $payload['generated_at'],
            $payload['sequence'],
            $payload['contract_version'],
            $payload['capabilities'],
            $payload['operational']['fees_charged'],
            // What was billed, and the share of it collected, move for the same
            // reason as the fee position below: a bursary granted or a fine for
            // late payment is written onto the fee itself, whatever month it was
            // billed in. Counting them made a closed month look changed when a
            // school gave a discount. An open month is refiled when they change.
            $payload['operational']['expected_fees'],
            $payload['operational']['collection_rate'],
            // Who is on the staff and how many students each class holds are read
            // from the institution's records as they stand today. Counting them would
            // refile every closed month the day either first appears, and again
            // whenever someone corrects a post, and each refile of a closed month
            // raises a finding.
            $payload['operational']['students'],
            $payload['operational']['staff'],
            // The fee position is worked out from fee and payment records whose
            // amounts are edited in place (a discount granted, a fine waived), so
            // a closed month's figure can drift with no new money involved.
            // Refiling a closed month for that would raise a finding each time;
            // an open month is refiled when it changes.
            $payload['operational']['fees'],
            // Stock on hand and what insurers still owe are read as they stand
            // when the report is built, like receivables: they move every day
            // with no change to the month's own figures.
            $payload['operational']['pharmacy'],
            // A coordinator adding an indicator, or a catalogue changing, must not
            // make every closed month look changed and raise a finding each time.
            // An open month is refiled when its indicators change; a closed one
            // when the values confirmed for it change (since 1.9, below).
            $payload['operational']['indicators'],
            // The days of a month (since 1.10) are compared on their own, below:
            // a closed month must not be filed again only because the system
            // learned to send its days, which would raise a finding for every
            // month closed before the upgrade.
            $payload['operational']['daily'],
            $payload['financial']['insurance'],
            // A school naming or renaming its account groups is not a change to
            // its figures. Counting it would refile every closed month the day
            // the names first appear, and each refile of a closed month raises
            // a finding.
            $payload['financial']['group_names'],
            $payload['financial']['receivables'],
            $payload['financial']['payables'],
            $payload['integrity']['audit_events']
        );

        // A part that held nothing but what was left out above is the same as a
        // part that was never sent: a school that stops sending what it is owed,
        // and sends nothing else about money, has not changed its month.
        foreach (['operational', 'financial', 'integrity'] as $block) {
            if (($payload[$block] ?? null) === []) {
                unset($payload[$block]);
            }
        }

        return hash('sha256', Canonical::encode($payload));
    }

    public static function ofJson(string $json): string
    {
        return self::of(Canonical::decode($json));
    }

    /**
     * Should this month be filed again?
     *
     * Yes if its books changed. Also yes if it is still open and the fees it
     * charges changed, because the body compares the latest fees with its rules
     * and would otherwise judge a school on what it used to charge. A closed month
     * is not reopened for that: its books did not change, and the next month's
     * report carries the new fees anyway.
     *
     * The school's names for its account groups follow the same rule: an open
     * month carries a new name across, a closed month is left alone.
     *
     * Since 1.9, a closed month is filed again when the indicator values sent
     * for it change: a data set it now carries that it did not, or one whose
     * values differ. The catalogue version is not compared, and a data set it
     * no longer carries is no change (unassigning one withdraws nothing). So
     * a closed month must carry the values as they were confirmed for it,
     * frozen, never worked out again from today's catalogue or records: then
     * they change only when someone corrects and confirms the month again.
     *
     * Since 1.10, an open month is filed again when its days change, which is
     * every day as another one ends. A closed month is not filed again for its
     * days alone: a day that changed changes the month's own figures too.
     *
     * @param  string  $filedJson  the report as it was last delivered
     * @param  array<string, mixed>  $payload  the report as it stands now
     */
    public static function needsRefiling(string $filedJson, array $payload): bool
    {
        $filed = Canonical::decode($filedJson);
        $current = Canonical::decode(Canonical::encode($payload));

        if (self::of($filed) !== self::of($current)) {
            return true;
        }

        if (($filed['status'] ?? null) === 'final') {
            return self::indicatorsChanged($filed, $current);
        }

        foreach ([['operational', 'expected_fees'], ['operational', 'collection_rate'], ['operational', 'fees_charged'], ['financial', 'group_names'], ['operational', 'students'], ['operational', 'staff'], ['operational', 'fees'], ['operational', 'pharmacy'], ['financial', 'insurance'], ['operational', 'indicators'], ['operational', 'daily']] as [$block, $key]) {
            if (json_encode($filed[$block][$key] ?? null) !== json_encode($current[$block][$key] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a data set's indicator values changed: one carried now and not
     * before, or carried both times with different values.
     *
     * @param  array<string, mixed>  $filed
     * @param  array<string, mixed>  $current
     */
    private static function indicatorsChanged(array $filed, array $current): bool
    {
        $was = $filed['operational']['indicators']['datasets'] ?? [];

        foreach ($current['operational']['indicators']['datasets'] ?? [] as $code => $dataset) {
            if (! array_key_exists($code, $was) || json_encode($was[$code]) !== json_encode($dataset)) {
                return true;
            }
        }

        return false;
    }
}
