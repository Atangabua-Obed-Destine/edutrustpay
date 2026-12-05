<?php

declare(strict_types=1);

namespace EdutrustPay\Contract;

use EdutrustPay\Contract\Exceptions\CapabilityMismatchException;

/**
 * Validates a decoded contract payload.
 *
 * THE CENTRAL JUDGEMENT: what counts as an error
 * ----------------------------------------------
 * An ERROR means the payload is malformed and cannot be understood — a bad
 * period, an unknown capability, money that is not a decimal string. Errors are
 * rejected at ingest.
 *
 * A WARNING means the payload is well-formed but the figures in it disagree with
 * each other. These are ACCEPTED and stored, then turned into Findings by the
 * console.
 *
 * That distinction is the whole point, and getting it backwards would be a
 * serious mistake. A ledger whose debits do not equal its credits is the single
 * clearest sign that something is wrong with an institution's books — so it must
 * be *received*, not refused. Rejecting it at the door would mean the one report
 * that most needed a human to see it is the one that never arrives, and the
 * institution shows up as "not reporting" instead of "reporting something
 * alarming". Those are very different problems and they get different responses.
 *
 * The same reasoning applies to ageing buckets that do not sum to their total,
 * and to a surplus that does not equal income minus expenditure.
 */
final class Validator
{
    /** @var list<string> */
    private array $errors = [];

    /** @var list<array{code: string, message: string, context: array<string, mixed>}> */
    private array $warnings = [];

    /**
     * Validate a decoded payload.
     *
     * @param  array<string, mixed>  $payload
     * @return array{valid: bool, errors: list<string>, warnings: list<array{code: string, message: string, context: array<string, mixed>}>}
     */
    public function validate(array $payload): array
    {
        $this->errors = [];
        $this->warnings = [];

        // Normalise to wire shape first, so this method validates exactly what
        // will be transmitted rather than whatever in-memory representation the
        // caller happens to hold. It accepts both a freshly built payload (Money
        // objects, stdClass maps) and one decoded from JSON (all strings), and
        // checks the same bytes either way.
        try {
            $payload = Canonical::decode(Canonical::encode($payload));
        } catch (\Throwable $e) {
            // Canonical refuses anything that cannot be encoded reproducibly —
            // a float where money should be, most likely. That is a validation
            // failure, not a crash.
            $this->errors[] = $e->getMessage();

            return $this->result();
        }

        $this->checkEnvelope($payload);

        // Everything below reads the financial blocks, which is only meaningful
        // if the envelope parsed. Bail early rather than emit cascading noise.
        if ($this->errors !== []) {
            return $this->result();
        }

        $this->checkCapabilityCoupling($payload);
        $this->checkFinancial($payload);
        $this->checkOperational($payload);
        $this->checkIntegrity($payload);

        return $this->result();
    }

    /**
     * @return array{valid: bool, errors: list<string>, warnings: list<array{code: string, message: string, context: array<string, mixed>}>}
     */
    private function result(): array
    {
        return [
            'valid' => $this->errors === [],
            'errors' => $this->errors,
            'warnings' => $this->warnings,
        ];
    }

    /**
     * Throw unless declared capabilities and supplied blocks agree exactly.
     *
     * Used by PayloadBuilder on the way out and by the ingest side on the way
     * in, so neither end can produce or accept a payload that conflates "cannot
     * report" with "zero".
     *
     * @param  array<string, mixed>  $payload
     */
    public static function assertCapabilityCoupling(array $payload): void
    {
        $validator = new self();
        $validator->checkCapabilityCoupling($payload);

        if ($validator->errors !== []) {
            throw new CapabilityMismatchException(implode(' ', $validator->errors));
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function checkEnvelope(array $payload): void
    {
        foreach (['contract_version', 'institution_ref', 'period', 'status', 'sequence', 'generated_at', 'currency', 'capabilities'] as $key) {
            if (! array_key_exists($key, $payload)) {
                $this->errors[] = sprintf('Missing required field "%s".', $key);
            }
        }

        if ($this->errors !== []) {
            return;
        }

        if (! is_string($payload['contract_version']) || ! ContractVersion::supports($payload['contract_version'])) {
            $this->errors[] = sprintf(
                'Unsupported contract_version "%s". This server speaks %s.',
                is_string($payload['contract_version']) ? $payload['contract_version'] : gettype($payload['contract_version']),
                implode(', ', ContractVersion::SUPPORTED)
            );
        }

        if (! is_string($payload['period']) || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $payload['period']) !== 1) {
            $this->errors[] = 'Field "period" must be a calendar month "YYYY-MM". The unit is always the calendar month, never a fiscal year.';
        }

        if (! in_array($payload['status'], ['provisional', 'final'], true)) {
            $this->errors[] = 'Field "status" must be "provisional" or "final".';
        }

        if (! is_int($payload['sequence']) || $payload['sequence'] < 1) {
            $this->errors[] = 'Field "sequence" must be an integer of at least 1.';
        }

        if (! is_string($payload['currency']) || preg_match('/^[A-Z]{3}$/', $payload['currency']) !== 1) {
            $this->errors[] = 'Field "currency" must be a 3-letter ISO code.';
        }

        if (! is_string($payload['generated_at']) || strtotime($payload['generated_at']) === false) {
            $this->errors[] = 'Field "generated_at" must be a parseable ISO-8601 timestamp.';
        }

        if (! is_array($payload['capabilities']) || $payload['capabilities'] === []) {
            $this->errors[] = 'Field "capabilities" must be a non-empty list. An institution with nothing to report sends a heartbeat, not an empty report.';

            return;
        }

        foreach ($payload['capabilities'] as $capability) {
            if (! is_string($capability) || ! Capability::isValid($capability)) {
                $this->errors[] = sprintf(
                    'Unknown capability "%s". Known capabilities: %s.',
                    is_string($capability) ? $capability : gettype($capability),
                    implode(', ', Capability::all())
                );
            }
        }

        if (count($payload['capabilities']) !== count(array_unique($payload['capabilities']))) {
            $this->errors[] = 'Field "capabilities" contains duplicates.';
        }
    }

    /**
     * Both directions of the missing-vs-zero rule.
     *
     * @param  array<string, mixed>  $payload
     */
    private function checkCapabilityCoupling(array $payload): void
    {
        $declared = is_array($payload['capabilities'] ?? null) ? $payload['capabilities'] : [];

        foreach (Capability::all() as $capability) {
            $isDeclared = in_array($capability, $declared, true);

            foreach (Capability::blocksFor($capability) as $block) {
                $present = self::hasPath($payload, $block);

                if ($isDeclared && ! $present) {
                    $this->errors[] = sprintf(
                        'Capability "%s" is declared but "%s" is absent. Declaring a capability means '
                        .'the figures are supplied; if the institution cannot report it, omit the capability.',
                        $capability,
                        $block
                    );
                }

                if (! $isDeclared && $present) {
                    $this->errors[] = sprintf(
                        'Block "%s" is present but capability "%s" is not declared. Figures the console '
                        .'cannot attribute to a declared capability are not trustworthy and are refused.',
                        $block,
                        $capability
                    );
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function checkFinancial(array $payload): void
    {
        $financial = $payload['financial'] ?? null;

        if (! is_array($financial)) {
            return;
        }

        foreach (['income_by_group', 'expenditure_by_group'] as $key) {
            if (! isset($financial[$key])) {
                continue;
            }

            foreach ((array) $financial[$key] as $group => $amount) {
                if (preg_match('/^\d{2}$/', (string) $group) !== 1) {
                    $this->errors[] = sprintf('%s is keyed by two-digit OHADA group; got "%s".', $key, (string) $group);
                }

                $this->checkMoneyString($amount, "financial.$key.".(string) $group);
            }
        }

        if (array_key_exists('group_names', $financial)) {
            $this->checkGroupNames($payload, $financial);
        }

        foreach (['surplus_deficit'] as $key) {
            if (isset($financial[$key])) {
                $this->checkMoneyString($financial[$key], "financial.$key");
            }
        }

        if (isset($financial['cash']) && is_array($financial['cash'])) {
            foreach (['opening', 'movement', 'closing'] as $key) {
                $this->checkMoneyString($financial['cash'][$key] ?? null, "financial.cash.$key");
            }

            $this->checkCashContinuity($financial['cash']);
        }

        if (isset($financial['control']) && is_array($financial['control'])) {
            $this->checkControl($financial['control']);
        }

        foreach (['receivables', 'payables'] as $key) {
            if (isset($financial[$key]) && is_array($financial[$key])) {
                $this->checkAgeingBlock($financial[$key], "financial.$key");
            }
        }

        if (isset($financial['budget']) && is_array($financial['budget'])) {
            $this->checkMoneyString($financial['budget']['budgeted'] ?? null, 'financial.budget.budgeted');
            $this->checkMoneyString($financial['budget']['actual'] ?? null, 'financial.budget.actual');
        }

        if (isset($financial['payroll']) && is_array($financial['payroll'])) {
            $this->checkMoneyString($financial['payroll']['staff_cost'] ?? null, 'financial.payroll.staff_cost');
            $this->checkMoneyString($financial['payroll']['statutory_liabilities'] ?? null, 'financial.payroll.statutory_liabilities');
        }

        if (isset($financial['bank_recon']) && is_array($financial['bank_recon'])) {
            foreach (['statement_closing', 'ledger_closing', 'divergence'] as $key) {
                $this->checkMoneyString($financial['bank_recon'][$key] ?? null, "financial.bank_recon.$key");
            }
        }

        $this->checkSurplus($financial);
    }

    /**
     * The school's own names for its account groups. Words only, one per
     * two-digit group.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $financial
     */
    private function checkGroupNames(array $payload, array $financial): void
    {
        $version = is_string($payload['contract_version'] ?? null) ? $payload['contract_version'] : '0';

        if (version_compare($version, ContractVersion::GROUP_NAMES_FROM, '<')) {
            $this->errors[] = sprintf('financial.group_names arrived in contract %s; this report says %s.', ContractVersion::GROUP_NAMES_FROM, $version);

            return;
        }

        if (! in_array(Capability::LEDGER, (array) ($payload['capabilities'] ?? []), true)) {
            $this->errors[] = 'financial.group_names describes the ledger, so capability "ledger" must be declared.';
        }

        if (! is_array($financial['group_names'])) {
            $this->errors[] = 'financial.group_names must be a map of two-digit OHADA group to name.';

            return;
        }

        foreach ($financial['group_names'] as $group => $name) {
            if (preg_match('/^\d{2}$/', (string) $group) !== 1) {
                $this->errors[] = sprintf('financial.group_names is keyed by two-digit OHADA group; got "%s".', (string) $group);

                continue;
            }

            if (! is_string($name) || trim($name) === '' || mb_strlen($name) > PayloadBuilder::GROUP_NAME_MAX) {
                $this->errors[] = sprintf('financial.group_names.%s must be a name of 1 to %d characters.', (string) $group, PayloadBuilder::GROUP_NAME_MAX);
            }
        }
    }

    /**
     * Debits must equal credits — and when they do not, we ACCEPT and warn.
     *
     * @param  array<string, mixed>  $control
     */
    private function checkControl(array $control): void
    {
        foreach (['total_debits', 'total_credits'] as $key) {
            $this->checkMoneyString($control[$key] ?? null, "financial.control.$key");
        }

        foreach (['journal_entry_count', 'unposted_count'] as $key) {
            if (! isset($control[$key]) || ! is_int($control[$key]) || $control[$key] < 0) {
                $this->errors[] = sprintf('financial.control.%s must be a non-negative integer.', $key);
            }
        }

        if ($this->errors !== []) {
            return;
        }

        $debits = Money::of((string) $control['total_debits']);
        $credits = Money::of((string) $control['total_credits']);

        if (! $debits->equals($credits)) {
            $this->warn(
                'unbalanced_ledger',
                sprintf(
                    'The ledger does not balance: debits %s against credits %s, a difference of %s.',
                    $debits->value(),
                    $credits->value(),
                    $debits->subtract($credits)->value()
                ),
                [
                    'total_debits' => $debits->value(),
                    'total_credits' => $credits->value(),
                    'difference' => $debits->subtract($credits)->value(),
                ]
            );
        }

        if ($control['unposted_count'] > 0) {
            $this->warn(
                'unposted_backlog',
                sprintf(
                    '%d journal entries are unposted and therefore excluded from these figures.',
                    $control['unposted_count']
                ),
                ['unposted_count' => $control['unposted_count']]
            );
        }
    }

    /**
     * @param  array<string, mixed>  $cash
     */
    private function checkCashContinuity(array $cash): void
    {
        if ($this->errors !== []) {
            return;
        }

        foreach (['opening', 'movement', 'closing'] as $key) {
            if (! isset($cash[$key]) || ! is_string($cash[$key])) {
                return;
            }
        }

        $opening = Money::of($cash['opening']);
        $movement = Money::of($cash['movement']);
        $closing = Money::of($cash['closing']);

        if (! $opening->add($movement)->equals($closing)) {
            $this->warn(
                'cash_discontinuity',
                sprintf(
                    'Cash does not reconcile: opening %s plus movement %s is %s, but closing is stated as %s.',
                    $opening->value(),
                    $movement->value(),
                    $opening->add($movement)->value(),
                    $closing->value()
                ),
                [
                    'opening' => $opening->value(),
                    'movement' => $movement->value(),
                    'closing' => $closing->value(),
                    'expected_closing' => $opening->add($movement)->value(),
                ]
            );
        }
    }

    /**
     * @param  array<string, mixed>  $block
     */
    private function checkAgeingBlock(array $block, string $label): void
    {
        $this->checkMoneyString($block['total'] ?? null, "$label.total");

        $ageing = $block['ageing'] ?? null;

        if (! is_array($ageing)) {
            $this->errors[] = sprintf('%s.ageing is required and must be an object.', $label);

            return;
        }

        $buckets = ['0_30', '31_60', '61_90', '90_plus'];

        foreach ($buckets as $bucket) {
            $this->checkMoneyString($ageing[$bucket] ?? null, "$label.ageing.$bucket");
        }

        if ($this->errors !== []) {
            return;
        }

        $sum = Money::sum(array_map(
            static fn (string $bucket): Money => Money::of((string) $ageing[$bucket]),
            $buckets
        ));

        $total = Money::of((string) $block['total']);

        if (! $sum->equals($total)) {
            $this->warn(
                'ageing_inconsistent',
                sprintf(
                    '%s buckets sum to %s but the stated total is %s.',
                    $label,
                    $sum->value(),
                    $total->value()
                ),
                ['bucket_sum' => $sum->value(), 'stated_total' => $total->value(), 'block' => $label]
            );
        }
    }

    /**
     * @param  array<string, mixed>  $financial
     */
    private function checkSurplus(array $financial): void
    {
        if ($this->errors !== [] || ! isset($financial['surplus_deficit'], $financial['income_by_group'], $financial['expenditure_by_group'])) {
            return;
        }

        $income = Money::sum(array_map(
            static fn ($a): Money => Money::of((string) $a),
            array_values((array) $financial['income_by_group'])
        ));

        $expenditure = Money::sum(array_map(
            static fn ($a): Money => Money::of((string) $a),
            array_values((array) $financial['expenditure_by_group'])
        ));

        $stated = Money::of((string) $financial['surplus_deficit']);
        $computed = $income->subtract($expenditure);

        if (! $stated->equals($computed)) {
            $this->warn(
                'surplus_mismatch',
                sprintf(
                    'Income %s less expenditure %s is %s, but surplus_deficit is stated as %s.',
                    $income->value(),
                    $expenditure->value(),
                    $computed->value(),
                    $stated->value()
                ),
                [
                    'income' => $income->value(),
                    'expenditure' => $expenditure->value(),
                    'computed' => $computed->value(),
                    'stated' => $stated->value(),
                ]
            );
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function checkOperational(array $payload): void
    {
        $operational = $payload['operational'] ?? null;

        if (! is_array($operational)) {
            return;
        }

        if (isset($operational['enrolment']) && (! is_int($operational['enrolment']) || $operational['enrolment'] < 0)) {
            $this->errors[] = 'operational.enrolment must be a non-negative integer.';
        }

        foreach (['expected_fees', 'collected'] as $key) {
            if (isset($operational[$key])) {
                $this->checkMoneyString($operational[$key], "operational.$key");
            }
        }

        foreach (['collection_rate', 'cash_share'] as $key) {
            if (! isset($operational[$key])) {
                continue;
            }

            if (! is_string($operational[$key]) || preg_match('/^(0(\.\d{1,4})?|1(\.0{1,4})?)$/', $operational[$key]) !== 1) {
                $this->errors[] = sprintf(
                    'operational.%s must be a decimal string between "0" and "1" — never a float.',
                    $key
                );
            }
        }

        $version = (string) ($payload['contract_version'] ?? '');
        $since = ContractVersion::STUDENTS_AND_STAFF_FROM;

        if (array_key_exists('students', $operational)) {
            if (version_compare($version, $since, '<')) {
                $this->errors[] = sprintf('operational.students arrived in contract %s; this report says %s.', $since, $version);
            } else {
                $this->checkStudents($operational['students']);
            }
        }

        if (array_key_exists('staff', $operational)) {
            if (version_compare($version, $since, '<')) {
                $this->errors[] = sprintf('operational.staff arrived in contract %s; this report says %s.', $since, $version);
            } else {
                $this->checkStaff($operational['staff']);
            }
        }

        if (array_key_exists('fees', $operational)) {
            if (version_compare($version, ContractVersion::FEES_FROM, '<')) {
                $this->errors[] = sprintf('operational.fees arrived in contract %s; this report says %s.', ContractVersion::FEES_FROM, $version);
            } else {
                $this->checkFees($operational['fees']);
            }
        }

        $health = [
            'health_activity' => [$operational, 'operational', fn ($block) => $this->checkHealthActivity($block, (string) ($payload['period'] ?? ''))],
            'pharmacy' => [$operational, 'operational', fn ($block) => $this->checkPharmacy($block)],
            'health_controls' => [$operational, 'operational', fn ($block) => $this->checkHealthControls($block)],
            'insurance' => [is_array($payload['financial'] ?? null) ? $payload['financial'] : [], 'financial', fn ($block) => $this->checkInsurance($block)],
        ];

        if (array_key_exists('indicators', $operational)) {
            if (version_compare($version, ContractVersion::INDICATORS_FROM, '<')) {
                $this->errors[] = sprintf('operational.indicators arrived in contract %s; this report says %s.', ContractVersion::INDICATORS_FROM, $version);
            } else {
                $this->checkIndicators($operational['indicators'], version_compare($version, ContractVersion::BREAKDOWNS_FROM, '>='));
            }
        }

        if (array_key_exists('daily', $operational)) {
            if (version_compare($version, ContractVersion::DAILY_FROM, '<')) {
                $this->errors[] = sprintf('operational.daily arrived in contract %s; this report says %s.', ContractVersion::DAILY_FROM, $version);
            } else {
                $this->checkDaily($operational['daily'], $payload);
            }
        }

        foreach ($health as $key => [$section, $where, $check]) {
            if (! array_key_exists($key, $section)) {
                continue;
            }

            if (version_compare($version, ContractVersion::HEALTH_FROM, '<')) {
                $this->errors[] = sprintf('%s.%s arrived in contract %s; this report says %s.', $where, $key, ContractVersion::HEALTH_FROM, $version);
            } else {
                $check($section[$key]);
            }
        }
    }

    /**
     * The month day by day: the parts named once and carried by every day,
     * each day of this month at most once and in order, none still to come.
     * When a closed month carries every day and its patients part, the days
     * should add up to the month: if they do not, say so.
     *
     * @param  mixed  $block
     * @param  array<string, mixed>  $payload
     */
    private function checkDaily($block, array $payload): void
    {
        $parts = is_array($block) ? ($block['parts'] ?? null) : null;
        $days = is_array($block) ? ($block['days'] ?? null) : null;

        if (! is_array($block) || array_diff(array_keys($block), ['days', 'parts']) !== [] || ! is_array($parts) || ! array_is_list($parts) || $parts === []
            || array_diff($parts, PayloadBuilder::DAILY_PARTS) !== [] || count($parts) !== count(array_unique($parts)) || ! is_array($days) || ! array_is_list($days)) {
            $this->errors[] = sprintf('operational.daily must be {"parts": some of %s, "days": a list}.', implode(', ', PayloadBuilder::DAILY_PARTS));

            return;
        }

        $period = (string) ($payload['period'] ?? '');
        $latest = is_string($payload['generated_at'] ?? null) && strtotime($payload['generated_at']) !== false
            ? gmdate('Y-m-d', (int) strtotime($payload['generated_at']) + 86400)
            : null;
        $keys = ['date'];
        if (in_array('money', $parts, true)) {
            $keys = array_merge($keys, ['money_in', 'money_out']);
        }
        if (in_array('patients', $parts, true)) {
            $keys = array_merge($keys, PayloadBuilder::DAILY_PATIENT_COUNTS, ['notifiable']);
        }
        if (in_array('stock', $parts, true)) {
            $keys[] = 'out_of_stock';
        }
        sort($keys);

        $previous = '';
        $sums = [];

        foreach ($days as $i => $day) {
            $where = sprintf('operational.daily.days[%d]', $i);
            $date = is_array($day) ? ($day['date'] ?? null) : null;

            if (! is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)) || substr($date, 0, 7) !== $period) {
                $this->errors[] = sprintf('%s needs a date in %s.', $where, $period);

                continue;
            }

            if ($date <= $previous) {
                $this->errors[] = sprintf('%s: the days must be in order, each once (%s after %s).', $where, $date, $previous);
            }
            $previous = $date;

            if ($latest !== null && $date > $latest) {
                $this->errors[] = sprintf('%s: %s has not come yet. Send only the days that have ended.', $where, $date);
            }

            $given = array_keys($day);
            sort($given);
            if ($given !== $keys) {
                $this->errors[] = sprintf('%s carries %s; with the parts %s it must carry exactly %s.', $where, implode(', ', $given), implode(', ', $parts), implode(', ', $keys));

                continue;
            }

            if (in_array('money', $parts, true)) {
                foreach (['money_in', 'money_out'] as $key) {
                    $this->checkMoneyString($day[$key], "$where.$key");
                    if (is_string($day[$key]) && str_starts_with($day[$key], '-')) {
                        $this->errors[] = sprintf('%s.%s cannot be negative.', $where, $key);
                    }
                }
            }

            if (in_array('patients', $parts, true)) {
                foreach (PayloadBuilder::DAILY_PATIENT_COUNTS as $key) {
                    if (! is_int($day[$key]) || $day[$key] < 0) {
                        $this->errors[] = sprintf('%s.%s must be a whole number.', $where, $key);
                    } else {
                        $sums[$key] = ($sums[$key] ?? 0) + $day[$key];
                    }
                }

                if (is_int($day['maternal_deaths']) && is_int($day['deaths']) && $day['maternal_deaths'] > $day['deaths']) {
                    $this->errors[] = sprintf('%s: maternal deaths are more than all deaths.', $where);
                }

                $seen = [];
                foreach (is_array($day['notifiable']) && array_is_list($day['notifiable']) ? $day['notifiable'] : [null] as $j => $row) {
                    if (! is_array($row) || ! $this->isText($row['disease'] ?? null) || ! is_int($row['cases'] ?? null) || $row['cases'] < 1 || isset($seen[$row['disease']])) {
                        $this->errors[] = sprintf('%s.notifiable[%d] needs a disease, once, and a number of cases of at least 1.', $where, $j);

                        continue;
                    }
                    $seen[$row['disease']] = true;
                    $sums['notifiable'][$row['disease']] = ($sums['notifiable'][$row['disease']] ?? 0) + $row['cases'];
                }
            }

            if (in_array('stock', $parts, true)) {
                if (! is_array($day['out_of_stock']) || ! array_is_list($day['out_of_stock']) || array_filter($day['out_of_stock'], fn ($n) => ! $this->isText($n)) !== []) {
                    $this->errors[] = sprintf('%s.out_of_stock must be a list of drug names.', $where);
                }
            }
        }

        if (($payload['status'] ?? null) !== 'final' || preg_match('/^\d{4}-\d{2}$/', $period) !== 1) {
            return;
        }

        $inMonth = (int) date('t', (int) strtotime($period.'-01'));
        if (count($days) < $inMonth) {
            $this->warn('daily_days_missing', sprintf('The closed month carries %d of its %d days.', count($days), $inMonth), ['days' => count($days), 'month_days' => $inMonth]);

            return;
        }

        $month = $payload['operational']['health_activity'] ?? null;
        if ($sums === [] || ! is_array($month)) {
            return;
        }

        $expected = [
            'outpatients' => ($month['outpatients_new'] ?? 0) + ($month['outpatients_returning'] ?? 0),
            'admissions' => $month['admissions'] ?? null,
            'deliveries' => ($month['deliveries_normal'] ?? 0) + ($month['deliveries_caesarean'] ?? 0),
            'deaths' => $month['deaths'] ?? null,
            'maternal_deaths' => $month['maternal_deaths'] ?? null,
            'emergencies' => $month['emergencies'] ?? null,
            'referrals_out' => $month['referrals_out'] ?? null,
        ];
        foreach ($expected as $key => $value) {
            if (is_int($value) && isset($sums[$key]) && $sums[$key] !== $value) {
                $this->warn('daily_differs_from_month', sprintf('The days add up to %d %s; the month says %d.', $sums[$key], str_replace('_', ' ', $key), $value), ['figure' => $key, 'days' => $sums[$key], 'month' => $value]);
            }
        }

        $monthly = [];
        foreach (is_array($month['notifiable'] ?? null) ? $month['notifiable'] : [] as $row) {
            if (is_array($row) && is_string($row['disease'] ?? null) && is_int($row['cases'] ?? null)) {
                $monthly[$row['disease']] = $row['cases'];
            }
        }
        foreach (array_unique(array_merge(array_keys($monthly), array_keys($sums['notifiable'] ?? []))) as $disease) {
            $fromDays = $sums['notifiable'][$disease] ?? 0;
            if ($fromDays !== ($monthly[$disease] ?? 0)) {
                $this->warn('daily_differs_from_month', sprintf('The days add up to %d cases of %s; the month says %d.', $fromDays, $disease, $monthly[$disease] ?? 0), ['figure' => 'notifiable', 'disease' => $disease, 'days' => $fromDays, 'month' => $monthly[$disease] ?? 0]);
            }
        }
    }

    /**
     * The indicators block: a catalogue version, and for each dataset a status
     * that matches its values, each value well formed, missing ones with a
     * reason, and every breakdown complete and adding up to its value.
     *
     * @param  mixed  $block
     */
    private function checkIndicators($block, bool $breakdowns = false): void
    {
        if (! is_array($block) || ! is_string($block['catalogue_version'] ?? null) || preg_match('/^sha256:[0-9a-f]{64}$/', $block['catalogue_version']) !== 1
            || ! is_array($block['datasets'] ?? null)) {
            $this->errors[] = 'operational.indicators needs a catalogue_version and its datasets.';

            return;
        }

        foreach ($block['datasets'] as $datasetCode => $dataset) {
            $at = 'operational.indicators.'.$datasetCode;

            if (! is_string($datasetCode) || preg_match(Indicators::CODE, $datasetCode) !== 1 || ! is_array($dataset) || ! is_array($dataset['values'] ?? null)) {
                $this->errors[] = sprintf('%s must be a dataset code with its values.', $at);

                continue;
            }

            $partial = false;

            foreach ($dataset['values'] as $code => $entry) {
                $where = $at.'.'.$code;

                if (! is_string($code) || preg_match(Indicators::CODE, $code) !== 1 || ! is_array($entry)) {
                    $this->errors[] = sprintf('%s is not an indicator code with a value.', $where);

                    continue;
                }

                if (! in_array($entry['source'] ?? null, Indicators::SOURCES, true)) {
                    $this->errors[] = sprintf('%s needs a source: auto or manual.', $where);
                }

                $value = $entry['value'] ?? null;
                $by = $entry['by'] ?? null;

                if ($value === null) {
                    $partial = true;

                    if (! in_array($entry['reason'] ?? null, Indicators::REASONS, true) || $by !== null) {
                        $this->errors[] = sprintf('%s is missing, so it needs a reason and no breakdown. Missing is never zero.', $where);
                    }

                    continue;
                }

                if ($breakdowns && Indicators::isOption($value)) {
                    if (($entry['reason'] ?? null) !== null || $by !== null) {
                        $this->errors[] = sprintf('%s is an option, so it has no reason and no breakdown.', $where);
                    }

                    continue;
                }

                if (! Indicators::isValue($value) || ($entry['reason'] ?? null) !== null) {
                    $this->errors[] = sprintf('%s must be a whole number or a decimal string, never negative, never a float, with no reason.', $where);

                    continue;
                }

                if ($by === null) {
                    continue;
                }

                $keys = is_array($by) ? array_map('strval', array_keys($by)) : [];
                $custom = $breakdowns && is_array($by) && is_int($value) && Indicators::isCustomSet($keys);

                if (! is_array($by) || (Indicators::disaggregationOf($keys) === null && ! $custom)) {
                    $this->errors[] = sprintf('%s: a breakdown must have every cell of one disaggregation.', $where);

                    continue;
                }

                $ok = true;

                foreach ($by as $cellValue) {
                    if (! Indicators::isValue($cellValue) || is_int($cellValue) !== is_int($value)) {
                        $ok = false;
                    }
                }

                if (! $ok) {
                    $this->errors[] = sprintf('%s: every cell must be the same kind of value as the total.', $where);
                } elseif (! Indicators::same(Indicators::sum(array_values($by)), $value)) {
                    $this->errors[] = sprintf('%s: the breakdown adds up to %s, not %s.', $where, Indicators::sum(array_values($by)), $value);
                }
            }

            if (($dataset['status'] ?? null) !== ($partial ? 'partial' : 'complete')) {
                $this->errors[] = sprintf('%s.status must be %s.', $at, $partial ? 'partial' : 'complete');
            }
        }
    }

    /**
     * @param  mixed  $block
     */
    private function checkHealthActivity($block, string $period): void
    {
        if (! is_array($block)) {
            $this->errors[] = 'operational.health_activity must be an object.';

            return;
        }

        foreach (PayloadBuilder::HEALTH_COUNTS as $key) {
            if (! is_int($block[$key] ?? null) || $block[$key] < 0) {
                $this->errors[] = sprintf('operational.health_activity.%s must be a whole number.', $key);
            }
        }

        if (is_int($block['maternal_deaths'] ?? null) && is_int($block['deaths'] ?? null) && $block['maternal_deaths'] > $block['deaths']) {
            $this->errors[] = 'operational.health_activity: maternal deaths are more than all deaths.';
        }

        // More bed-days than beds times days is impossible on the beds stated at
        // month end, but beds can close during a month: accept, and say so.
        if (is_int($block['beds'] ?? null) && is_int($block['bed_days'] ?? null) && preg_match('/^\d{4}-\d{2}$/', $period) === 1) {
            $days = (int) date('t', (int) strtotime($period.'-01'));

            if ($block['bed_days'] > $block['beds'] * $days) {
                $this->warn('occupancy_over_100', sprintf('%d bed-days were reported against %d beds in a %d-day month.', $block['bed_days'], $block['beds'], $days), [
                    'bed_days' => $block['bed_days'], 'beds' => $block['beds'], 'days' => $days,
                ]);
            }
        }

        $diagnoses = $block['top_diagnoses'] ?? null;

        if (! is_array($diagnoses) || ! array_is_list($diagnoses) || count($diagnoses) > PayloadBuilder::TOP_DIAGNOSES) {
            $this->errors[] = sprintf('operational.health_activity.top_diagnoses must be a list of at most %d.', PayloadBuilder::TOP_DIAGNOSES);
        } else {
            $codes = [];

            foreach ($diagnoses as $i => $row) {
                $code = is_array($row) ? ($row['code'] ?? null) : null;

                if (! is_string($code) || preg_match(PayloadBuilder::ICD10, $code) !== 1 || ! $this->isText($row['name'] ?? null)) {
                    $this->errors[] = sprintf('operational.health_activity.top_diagnoses[%d] needs an ICD-10 code and a name.', $i);

                    continue;
                }

                $small = ($row['fewer_than_5'] ?? null) === true;
                $cases = $row['cases'] ?? null;

                // The privacy rule: a small count travels only as "fewer than 5".
                if (! is_bool($row['fewer_than_5'] ?? null) || ($small && $cases !== null) || (! $small && (! is_int($cases) || $cases < PayloadBuilder::SMALL_COUNT))) {
                    $this->errors[] = sprintf('operational.health_activity.top_diagnoses[%d]: a count under %d must be sent as fewer_than_5 with no number.', $i, PayloadBuilder::SMALL_COUNT);
                }

                if (isset($codes[$code])) {
                    $this->errors[] = sprintf('operational.health_activity lists the diagnosis %s twice.', $code);
                }

                $codes[$code] = true;
            }
        }

        $notifiable = $block['notifiable'] ?? null;

        if (! is_array($notifiable) || ! array_is_list($notifiable)) {
            $this->errors[] = 'operational.health_activity.notifiable must be a list.';
        } else {
            foreach ($notifiable as $i => $row) {
                if (! is_array($row) || ! $this->isText($row['disease'] ?? null) || ! is_int($row['cases'] ?? null) || $row['cases'] < 1) {
                    $this->errors[] = sprintf('operational.health_activity.notifiable[%d] needs a disease and a number of cases of at least 1.', $i);
                }
            }
        }
    }

    /**
     * @param  mixed  $block
     */
    private function checkPharmacy($block): void
    {
        if (! is_array($block) || ! is_array($block['out_of_stock'] ?? null) || ! array_is_list($block['out_of_stock'])) {
            $this->errors[] = 'operational.pharmacy must have its four values and a list of drugs out of stock.';

            return;
        }

        foreach (['stock_value', 'expired', 'expiring_90_days', 'adjustment_losses'] as $key) {
            $this->checkMoneyString($block[$key] ?? null, "operational.pharmacy.$key");

            if (is_string($block[$key] ?? null) && str_starts_with($block[$key], '-')) {
                $this->errors[] = sprintf('operational.pharmacy.%s cannot be negative.', $key);
            }
        }

        foreach ($block['out_of_stock'] as $i => $name) {
            if (! $this->isText($name)) {
                $this->errors[] = sprintf('operational.pharmacy.out_of_stock[%d] must be a drug name.', $i);
            }
        }
    }

    /**
     * @param  mixed  $block
     */
    private function checkInsurance($block): void
    {
        if (! is_array($block) || ! is_array($block['insurers'] ?? null) || ! array_is_list($block['insurers'])) {
            $this->errors[] = 'financial.insurance must have a list of insurers.';

            return;
        }

        foreach ($block['insurers'] as $i => $row) {
            if (! is_array($row) || ! $this->isText($row['name'] ?? null)) {
                $this->errors[] = sprintf('financial.insurance.insurers[%d] needs a name.', $i);

                continue;
            }

            $before = count($this->errors);

            foreach (PayloadBuilder::INSURANCE_AMOUNTS as $amount) {
                $this->checkMoneyString($row[$amount] ?? null, sprintf('financial.insurance.insurers[%d].%s', $i, $amount));
            }

            $ageing = is_array($row['ageing'] ?? null) ? $row['ageing'] : [];

            foreach (['0_30', '31_60', '61_90', '90_plus'] as $bucket) {
                $this->checkMoneyString($ageing[$bucket] ?? null, sprintf('financial.insurance.insurers[%d].ageing.%s', $i, $bucket));
            }

            if (count($this->errors) > $before) {
                continue;
            }

            $sum = Money::sum(array_map(fn ($v) => Money::of($v), array_values(array_intersect_key($ageing, array_flip(['0_30', '31_60', '61_90', '90_plus'])))));

            if (! $sum->equals(Money::of($row['outstanding']))) {
                $this->errors[] = sprintf('financial.insurance: the ages of what %s owes add up to %s, not the outstanding %s.', $row['name'], $sum->value(), $row['outstanding']);
            }
        }
    }

    /**
     * @param  mixed  $block
     */
    private function checkHealthControls($block): void
    {
        if (! is_array($block)) {
            $this->errors[] = 'operational.health_controls must be an object.';

            return;
        }

        foreach (PayloadBuilder::HEALTH_CONTROL_PAIRS as $key) {
            $pair = $block[$key] ?? null;

            if (! is_array($pair) || ! is_int($pair['count'] ?? null) || $pair['count'] < 0) {
                $this->errors[] = sprintf('operational.health_controls.%s needs a count and a value.', $key);

                continue;
            }

            $this->checkMoneyString($pair['value'] ?? null, "operational.health_controls.$key.value");
        }

        if (! is_int($block['after_hours_files'] ?? null) || $block['after_hours_files'] < 0) {
            $this->errors[] = 'operational.health_controls.after_hours_files must be a whole number.';
        }
    }

    /**
     * The fee position: every amount canonical, every row balanced, the rows
     * adding up to the totals, and the students counted in four whole numbers.
     *
     * @param  mixed  $block
     */
    private function checkFees($block): void
    {
        if (! is_array($block) || ! $this->isText($block['session'] ?? null)
            || ! is_array($block['rows'] ?? null) || ! array_is_list($block['rows'])
            || ! is_array($block['students'] ?? null)) {
            $this->errors[] = 'operational.fees must have a session name, a list of rows and the student counts.';

            return;
        }

        $before = count($this->errors);

        foreach (PayloadBuilder::FEE_AMOUNTS as $amount) {
            $this->checkMoneyString($block[$amount] ?? null, "operational.fees.$amount");
        }

        $counts = $block['students'];

        if (array_diff(array_keys($counts), PayloadBuilder::FEE_STUDENT_COUNTS) !== []
            || array_diff(PayloadBuilder::FEE_STUDENT_COUNTS, array_keys($counts)) !== []) {
            $this->errors[] = 'operational.fees.students must count paid, part_paid, not_paid and not_charged, and nothing else.';
        } else {
            foreach ($counts as $key => $value) {
                if (! is_int($value) || $value < 0) {
                    $this->errors[] = sprintf('operational.fees.students.%s must be a whole number.', $key);
                }
            }
        }

        $sums = array_fill_keys(PayloadBuilder::FEE_AMOUNTS, Money::zero());
        $seen = [];

        foreach ($block['rows'] as $i => $row) {
            if (! is_array($row) || ! $this->isText($row['level'] ?? null) || ! $this->isText($row['category'] ?? null)) {
                $this->errors[] = sprintf('operational.fees.rows[%d] needs a class and a fee name.', $i);

                continue;
            }

            $amounts = [];

            foreach (PayloadBuilder::FEE_AMOUNTS as $amount) {
                $value = $row[$amount] ?? null;
                $this->checkMoneyString($value, sprintf('operational.fees.rows[%d].%s', $i, $amount));

                if (! is_string($value) || preg_match('/^(0|[1-9][0-9]*)\.[0-9]{2}$/', $value) !== 1) {
                    if (is_string($value) && str_starts_with($value, '-')) {
                        $this->errors[] = sprintf('operational.fees.rows[%d].%s cannot be negative.', $i, $amount);
                    }

                    continue 2;
                }

                $amounts[$amount] = Money::of($value);
            }

            if (! $amounts['expected']->subtract($amounts['collected'])->equals($amounts['owed']->subtract($amounts['overpaid']))) {
                $this->errors[] = sprintf('operational.fees.rows[%d]: expected less collected does not equal owed less overpaid.', $i);
            }

            $key = $row['level']."\x1F".$row['category'];

            if (isset($seen[$key])) {
                $this->errors[] = sprintf('operational.fees lists "%s" for "%s" twice.', $row['category'], $row['level']);
            }

            $seen[$key] = true;

            foreach ($amounts as $amount => $money) {
                $sums[$amount] = $sums[$amount]->add($money);
            }
        }

        if (count($this->errors) > $before) {
            return;
        }

        foreach (PayloadBuilder::FEE_AMOUNTS as $amount) {
            if (! $sums[$amount]->equals(Money::of($block[$amount]))) {
                $this->errors[] = sprintf('operational.fees.rows add up to %s %s, not the total of %s.', $sums[$amount]->value(), $amount, $block[$amount]);
            }
        }
    }

    /**
     * @param  mixed  $block
     */
    private function checkStudents($block): void
    {
        if (! is_array($block) || ! $this->isText($block['session'] ?? null) || ! is_int($block['total'] ?? null) || $block['total'] < 0
            || ! is_array($block['by_class'] ?? null) || ! array_is_list($block['by_class'])) {
            $this->errors[] = 'operational.students must have a session name, a total and a list of classes.';

            return;
        }

        $seen = [];
        $sum = 0;

        foreach ($block['by_class'] as $i => $row) {
            if (! is_array($row) || ! $this->isText($row['level'] ?? null) || ! is_int($row['students'] ?? null) || $row['students'] < 0) {
                $this->errors[] = sprintf('operational.students.by_class[%d] needs a class name and a whole number of students.', $i);

                continue;
            }

            if (isset($seen[$row['level']])) {
                $this->errors[] = sprintf('operational.students lists the class "%s" twice.', $row['level']);
            }

            $seen[$row['level']] = true;
            $sum += $row['students'];
        }

        if ($sum !== $block['total']) {
            $this->errors[] = sprintf('operational.students.by_class adds up to %d, not the total of %d.', $sum, $block['total']);
        }
    }

    /**
     * @param  mixed  $block
     */
    private function checkStaff($block): void
    {
        if (! is_array($block) || ! is_int($block['total'] ?? null) || $block['total'] < 0
            || ! is_array($block['people'] ?? null) || ! array_is_list($block['people'])) {
            $this->errors[] = 'operational.staff must have a total and a list of people.';

            return;
        }

        foreach ($block['people'] as $i => $person) {
            $allowed = ['department', 'designation', 'name', 'number'];

            if (! is_array($person) || array_diff(array_keys($person), $allowed) !== [] || ! $this->isText($person['name'] ?? null)) {
                // Anything beyond these four is refused, pay above all: the
                // console was approved to hold who is posted where, not more.
                $this->errors[] = sprintf('operational.staff.people[%d] must carry a name, and nothing besides number, department and designation.', $i);

                continue;
            }

            foreach (['number', 'department', 'designation'] as $key) {
                if (($person[$key] ?? null) !== null && ! $this->isText($person[$key])) {
                    $this->errors[] = sprintf('operational.staff.people[%d].%s must be text of 1 to %d characters, or null.', $i, $key, PayloadBuilder::TEXT_MAX);
                }
            }
        }

        if (count($block['people']) !== $block['total']) {
            $this->errors[] = sprintf('operational.staff.total says %d but the list has %d people.', $block['total'], count($block['people']));
        }

        foreach (['by_department', 'by_designation'] as $key) {
            $rows = $block[$key] ?? null;

            if (! is_array($rows) || ! array_is_list($rows)) {
                $this->errors[] = sprintf('operational.staff.%s must be a list of rows.', $key);

                continue;
            }

            $sum = 0;

            foreach ($rows as $i => $row) {
                if (! is_array($row) || ! (($row['name'] ?? null) === null || $this->isText($row['name'])) || ! is_int($row['staff'] ?? null) || $row['staff'] < 0) {
                    $this->errors[] = sprintf('operational.staff.%s[%d] needs a name (or null) and a whole number of staff.', $key, $i);

                    continue;
                }

                $sum += $row['staff'];
            }

            if ($sum !== $block['total']) {
                $this->errors[] = sprintf('operational.staff.%s adds up to %d, not the total of %d.', $key, $sum, $block['total']);
            }
        }
    }

    /**
     * @param  mixed  $value
     */
    private function isText($value): bool
    {
        return is_string($value) && trim($value) !== '' && mb_strlen($value) <= PayloadBuilder::TEXT_MAX;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function checkIntegrity(array $payload): void
    {
        $integrity = $payload['integrity'] ?? null;

        if (! is_array($integrity)) {
            return;
        }

        if (! isset($integrity['ledger_hash']) || ! is_string($integrity['ledger_hash'])
            || preg_match('/^sha256:[0-9a-f]{64}$/', $integrity['ledger_hash']) !== 1) {
            $this->errors[] = 'integrity.ledger_hash must look like "sha256:<64 hex chars>".';
        }

        foreach (['audit_events', 'reversals', 'backdated_entries'] as $key) {
            if (! isset($integrity[$key]) || ! is_int($integrity[$key]) || $integrity[$key] < 0) {
                $this->errors[] = sprintf('integrity.%s must be a non-negative integer.', $key);
            }
        }

        if ($this->errors !== []) {
            return;
        }

        if ($integrity['backdated_entries'] > 0) {
            $this->warn(
                'backdated_entries',
                sprintf(
                    '%d entries were posted into a period earlier than the date they were created.',
                    $integrity['backdated_entries']
                ),
                ['backdated_entries' => $integrity['backdated_entries']]
            );
        }
    }

    /**
     * @param  mixed  $value
     */
    private function checkMoneyString($value, string $label): void
    {
        if (! is_string($value)) {
            $this->errors[] = sprintf(
                '%s must be a decimal STRING such as "4200000.00", not %s. Money is never a JSON number '
                .'here: float encoding is not reproducible across PHP versions and would break the signature.',
                $label,
                gettype($value)
            );

            return;
        }

        if (preg_match('/^-?(0|[1-9][0-9]*)\.[0-9]{2}$/', $value) !== 1) {
            $this->errors[] = sprintf('%s is not a canonical decimal amount: "%s". Expected exactly 2 decimal places.', $label, $value);
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function warn(string $code, string $message, array $context = []): void
    {
        $this->warnings[] = ['code' => $code, 'message' => $message, 'context' => $context];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function hasPath(array $payload, string $path): bool
    {
        $current = $payload;

        foreach (explode('.', $path) as $segment) {
            if (! is_array($current) || ! array_key_exists($segment, $current)) {
                return false;
            }

            $current = $current[$segment];
        }

        return true;
    }
}
