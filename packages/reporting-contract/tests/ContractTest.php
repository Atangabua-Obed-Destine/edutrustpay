<?php

declare(strict_types=1);

namespace EdutrustPay\Contract\Tests;

use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Capability;
use EdutrustPay\Contract\Exceptions\CapabilityMismatchException;
use EdutrustPay\Contract\Exceptions\ContractException;
use EdutrustPay\Contract\Exceptions\InvalidAmountException;
use EdutrustPay\Contract\Fingerprint;
use EdutrustPay\Contract\Indicators;
use EdutrustPay\Contract\Money;
use EdutrustPay\Contract\PayloadBuilder;
use EdutrustPay\Contract\Signer;
use EdutrustPay\Contract\TestVectors;
use EdutrustPay\Contract\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The contract's own test suite.
 *
 * Roughly in order of how expensive the failure would be if it slipped through:
 * the fixture signatures first (silent cross-codebase drift), then the
 * missing-vs-zero rule, then the accept-don't-reject judgement, then money.
 */
final class ContractTest extends TestCase
{
    // ---------------------------------------------------------------
    // Test vectors — the cross-codebase contract
    // ---------------------------------------------------------------

    #[DataProvider('fixtures')]
    public function test_fixture_canonicalises_to_its_pinned_bytes(string $name): void
    {
        $fixture = $this->fixture($name);

        $this->assertSame(
            $fixture['canonical_json'],
            Canonical::encode($fixture['payload']),
            "Fixture '$name' no longer canonicalises to its pinned bytes. If this was intentional, "
            ."the contract version must be bumped — four codebases sign against these bytes."
        );
    }

    #[DataProvider('fixtures')]
    public function test_fixture_signs_to_its_pinned_signature(string $name): void
    {
        $fixture = $this->fixture($name);

        $this->assertSame(
            $fixture['signing']['signature'],
            Signer::signRaw($fixture['canonical_json'], $fixture['signing']['timestamp'], $fixture['signing']['secret']),
            "Fixture '$name' no longer produces its pinned signature."
        );
    }

    #[DataProvider('fixtures')]
    public function test_fixture_is_structurally_valid(string $name): void
    {
        $result = (new Validator())->validate($this->fixture($name)['payload']);

        $this->assertSame([], $result['errors']);
        $this->assertTrue($result['valid']);
    }

    #[DataProvider('fixtures')]
    public function test_fixture_raises_exactly_its_expected_warnings(string $name): void
    {
        $fixture = $this->fixture($name);
        $result = (new Validator())->validate($fixture['payload']);

        $this->assertSame(
            $fixture['expected_warnings'],
            array_column($result['warnings'], 'code'),
            "Fixture '$name' changed which warnings it raises. Those warnings become Findings."
        );
    }

    #[DataProvider('fixtures')]
    public function test_fixture_canonical_form_is_stable_under_round_trip(string $name): void
    {
        $json = $this->fixture($name)['canonical_json'];

        $this->assertTrue(Canonical::isCanonical($json));
        $this->assertSame($json, Canonical::encode(Canonical::decode($json)));
    }

    // ---------------------------------------------------------------
    // The rule the platform rests on: missing is not zero
    // ---------------------------------------------------------------

    public function test_absent_capability_and_zero_figure_are_different_documents(): void
    {
        $absent = $this->fixture('ledger-only')['payload'];
        $zero = $this->fixture('genuine-zeros')['payload'];

        // Cannot report receivables at all.
        $this->assertNotContains(Capability::RECEIVABLES, $absent['capabilities']);
        $this->assertArrayNotHasKey('receivables', $absent['financial']);

        // Can report receivables, and they are genuinely nil.
        $this->assertContains(Capability::RECEIVABLES, $zero['capabilities']);
        $this->assertSame('0.00', $zero['financial']['receivables']['total']);
    }

    public function test_declaring_a_capability_without_its_figures_is_refused(): void
    {
        $payload = $this->fixture('ledger-only')['payload'];
        $payload['capabilities'][] = Capability::RECEIVABLES;

        $result = (new Validator())->validate($payload);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('is declared but', $result['errors'][0]);
    }

    public function test_supplying_figures_without_declaring_the_capability_is_refused(): void
    {
        $payload = $this->fixture('ledger-only')['payload'];
        $payload['financial']['budget'] = ['budgeted' => '1000.00', 'actual' => '900.00'];

        $result = (new Validator())->validate($payload);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('is not declared', $result['errors'][0]);
    }

    public function test_builder_cannot_produce_a_payload_that_conflates_missing_with_zero(): void
    {
        // There is simply no way to express it: declaring receivables IS
        // supplying them. The closest a caller can get is an empty report.
        $this->expectException(CapabilityMismatchException::class);

        PayloadBuilder::for(TestVectors::INSTITUTION_REF, '2026-08')->build();
    }

    // ---------------------------------------------------------------
    // Fees charged: what the body compares with its own schedule
    // ---------------------------------------------------------------

    public function test_fees_charged_is_valid_sorted_and_stated_as_strings(): void
    {
        $payload = PayloadBuilder::for(TestVectors::INSTITUTION_REF, '2026-10')
            ->status('provisional')
            ->sequence(1)
            ->generatedAt('2026-11-01T00:00:00Z')
            ->currency('XAF')
            ->feesCharged('2026/2027', [
                ['level' => 'Form 2', 'category' => 'Tuition', 'amount' => Money::of('210000.00'), 'students' => 12],
                ['level' => 'Form 1', 'category' => 'Tuition', 'amount' => Money::of('200000.00'), 'students' => 30],
            ])
            ->build();

        $this->assertContains(Capability::FEES_CHARGED, $payload['capabilities']);
        $this->assertTrue((new Validator())->validate($payload)['valid']);

        $rows = Canonical::decode(Canonical::encode($payload))['operational']['fees_charged']['rows'];

        $this->assertSame('Form 1', $rows[0]['level'], 'The same fees must always sign the same way.');
        $this->assertSame('200000.00', $rows[0]['amount']);
    }

    public function test_a_change_in_fees_refiles_an_open_month_but_not_a_closed_one(): void
    {
        $report = fn (string $status, string $amount) => PayloadBuilder::for(TestVectors::INSTITUTION_REF, '2026-10')
            ->status($status)
            ->sequence(1)
            ->generatedAt('2026-11-01T00:00:00Z')
            ->currency('XAF')
            ->feesCharged('2026/2027', [
                ['level' => 'Form 1', 'category' => 'Tuition', 'amount' => Money::of($amount), 'students' => 30],
            ])
            ->build();

        $filed = fn (string $status) => Canonical::encode($report($status, '200000.00'));

        $this->assertFalse(Fingerprint::needsRefiling($filed('provisional'), $report('provisional', '200000.00')));
        $this->assertTrue(Fingerprint::needsRefiling($filed('provisional'), $report('provisional', '250000.00')));
        $this->assertFalse(Fingerprint::needsRefiling($filed('final'), $report('final', '250000.00')));
    }

    public function test_declaring_fees_charged_with_no_fees_is_refused(): void
    {
        // Saying "we charge nothing" and "we cannot say" are different facts.
        $this->expectException(ContractException::class);

        PayloadBuilder::for(TestVectors::INSTITUTION_REF, '2026-10')->feesCharged('2026/2027', []);
    }

    // ---------------------------------------------------------------
    // Group names: the school's own words for its own account groups
    // ---------------------------------------------------------------

    private function namedLedger(array $names, string $status = 'provisional', string $income = '100000.00'): array
    {
        $m = fn (string $v) => Money::of($v);

        return PayloadBuilder::for(TestVectors::INSTITUTION_REF, '2026-10')
            ->status($status)
            ->sequence(1)
            ->generatedAt('2026-11-01T00:00:00Z')
            ->currency('XAF')
            ->ledger(
                ['71' => $m($income)],
                ['60' => $m('40000.00')],
                $m($income)->subtract($m('40000.00')),
                ['opening' => $m('0.00'), 'movement' => $m($income)->subtract($m('40000.00')), 'closing' => $m($income)->subtract($m('40000.00'))],
                ['total_debits' => $m('140000.00'), 'total_credits' => $m('140000.00'), 'journal_entry_count' => 2, 'unposted_count' => 0]
            )
            ->groupNames($names)
            ->build();
    }

    public function test_group_names_cover_the_schools_whole_chart_in_a_fixed_order(): void
    {
        // 79 has no amount this month, and is still named: a closed month is
        // never filed again, so this is how its earlier use gets a name.
        $payload = $this->namedLedger(['79' => 'Reprises de provisions', '71' => '  Scolarites ', '60' => 'Achats']);

        $names = Canonical::decode(Canonical::encode($payload))['financial']['group_names'];

        $this->assertSame(['60' => 'Achats', '71' => 'Scolarites', '79' => 'Reprises de provisions'], $names);
        $this->assertTrue((new Validator())->validate(Canonical::decode(Canonical::encode($payload)))['valid']);
    }

    public function test_a_new_group_name_refiles_an_open_month_but_never_a_closed_one(): void
    {
        // The day a school starts sending names, its closed months must not all
        // look changed: each refile of a closed month raises a finding.
        $filed = Canonical::encode($this->namedLedger(['71' => 'Scolarites']));
        $filedFinal = Canonical::encode($this->namedLedger(['71' => 'Scolarites'], 'final'));

        $this->assertFalse(Fingerprint::needsRefiling($filed, $this->namedLedger(['71' => 'Scolarites'])));
        $this->assertTrue(Fingerprint::needsRefiling($filed, $this->namedLedger(['71' => 'Frais de scolarite'])));
        $this->assertFalse(Fingerprint::needsRefiling($filedFinal, $this->namedLedger(['71' => 'Frais de scolarite'], 'final')));

        // And the console's "a closed month was changed" check sees no change.
        $this->assertSame(Fingerprint::ofJson($filedFinal), Fingerprint::of($this->namedLedger(['71' => 'Frais de scolarite'], 'final')));
    }

    public function test_group_names_are_refused_on_an_older_contract_or_when_malformed(): void
    {
        $payload = Canonical::decode(Canonical::encode($this->namedLedger(['71' => 'Scolarites'])));

        $older = $payload;
        $older['contract_version'] = '1.1';
        $this->assertFalse((new Validator())->validate($older)['valid']);

        $stray = $payload;
        $stray['financial']['group_names']['7'] = 'Produits';
        $this->assertFalse((new Validator())->validate($stray)['valid']);

        $blank = $payload;
        $blank['financial']['group_names']['71'] = ' ';
        $this->assertFalse((new Validator())->validate($blank)['valid']);
    }

    public function test_group_names_need_the_ledger(): void
    {
        $this->expectException(CapabilityMismatchException::class);

        PayloadBuilder::for(TestVectors::INSTITUTION_REF, '2026-10')
            ->status('provisional')->sequence(1)->generatedAt('2026-11-01T00:00:00Z')->currency('XAF')
            ->feesCharged('2026/2027', [['level' => 'Form 1', 'category' => 'Tuition', 'amount' => Money::of('200000.00'), 'students' => 1]])
            ->groupNames(['71' => 'Scolarites'])
            ->build();
    }

    /**
     * @param  array<int, array<string, ?string>>  $staff
     * @param  array<int, array{level: string, students: int}>  $classes
     */
    private function peopleReport(array $staff, array $classes = [['level' => 'Form One', 'students' => 30]], string $status = 'provisional'): array
    {
        $m = fn (string $v) => Money::of($v);

        return PayloadBuilder::for(TestVectors::INSTITUTION_REF, '2026-10')
            ->status($status)
            ->sequence(1)
            ->generatedAt('2026-11-01T00:00:00Z')
            ->currency('XAF')
            ->enrolment(array_sum(array_column($classes, 'students')), $m('300000.00'), $m('150000.00'), '0.50', '0.20')
            ->students('2026/2027', $classes)
            ->staff($staff)
            ->build();
    }

    private const TEACHERS = [
        ['number' => 'T2', 'name' => 'Example Teacher', 'department' => 'Sciences', 'designation' => 'Teacher'],
        ['number' => 'T1', 'name' => 'Example Head', 'department' => 'Sciences', 'designation' => 'Head of Department'],
        ['number' => null, 'name' => 'Example Cook', 'department' => null, 'designation' => 'Cook'],
    ];

    public function test_staff_are_counted_by_department_and_post_from_the_same_list(): void
    {
        $payload = $this->peopleReport(self::TEACHERS);
        $staff = $payload['operational']['staff'];

        $this->assertContains(Capability::STAFF, $payload['capabilities']);
        $this->assertSame(3, $staff['total']);
        $this->assertSame([['name' => 'Sciences', 'staff' => 2], ['name' => null, 'staff' => 1]], $staff['by_department']);
        $this->assertSame(['Cook', 'Head of Department', 'Teacher'], array_column($staff['by_designation'], 'name'));
        // A fixed order, whatever order the school's system lists people in.
        $this->assertSame(['Example Cook', 'Example Head', 'Example Teacher'], array_column($staff['people'], 'name'));
        $this->assertSame(Canonical::encode($payload), Canonical::encode($this->peopleReport(array_reverse(self::TEACHERS))));

        $this->assertTrue((new Validator())->validate($payload)['valid']);
    }

    public function test_students_are_counted_by_class_and_need_no_fee_figures(): void
    {
        $payload = $this->peopleReport([], [['level' => 'Form Two', 'students' => 12], ['level' => 'Form One', 'students' => 18]]);

        $this->assertSame([
            'session' => '2026/2027',
            'total' => 30,
            'by_class' => [['level' => 'Form One', 'students' => 18], ['level' => 'Form Two', 'students' => 12]],
        ], $payload['operational']['students']);
        $this->assertTrue((new Validator())->validate($payload)['valid']);

        // A system whose fee records cannot be trusted yet still counts its students.
        $alone = PayloadBuilder::for(TestVectors::INSTITUTION_REF, '2026-10')
            ->students('2026/2027', [['level' => 'HND 1', 'students' => 9]])
            ->build();

        $this->assertSame(['students'], $alone['capabilities']);
        $this->assertTrue((new Validator())->validate($alone)['valid']);
    }

    public function test_a_class_total_that_disagrees_with_the_classes_is_refused(): void
    {
        $payload = Canonical::decode(Canonical::encode($this->peopleReport([])));
        $payload['operational']['students']['total'] = 31;

        $this->assertStringContainsString('by_class adds up to 30, not the total of 31', implode(' ', (new Validator())->validate($payload)['errors']));
    }

    public function test_a_class_named_twice_or_a_nameless_member_of_staff_is_refused(): void
    {
        $refused = 0;

        foreach ([
            fn () => PayloadBuilder::for(TestVectors::INSTITUTION_REF, '2026-10')->students('2026/2027', [['level' => 'Form One', 'students' => 1], ['level' => ' Form  One ', 'students' => 2]]),
            fn () => PayloadBuilder::for(TestVectors::INSTITUTION_REF, '2026-10')->staff([['number' => 'T1', 'name' => '  ', 'department' => null, 'designation' => null]]),
            fn () => PayloadBuilder::for(TestVectors::INSTITUTION_REF, '2026-10')->students('', []),
        ] as $attempt) {
            try {
                $attempt();
            } catch (ContractException) {
                $refused++;
            }
        }

        $this->assertSame(3, $refused);
    }

    public function test_the_console_refuses_pay_or_anything_else_about_a_person(): void
    {
        $payload = Canonical::decode(Canonical::encode($this->peopleReport(self::TEACHERS)));
        $payload['operational']['staff']['people'][0]['salary'] = '250000.00';

        $result = (new Validator())->validate($payload);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('nothing besides number, department and designation', implode(' ', $result['errors']));
    }

    public function test_staff_counts_that_disagree_with_the_list_are_refused(): void
    {
        $payload = Canonical::decode(Canonical::encode($this->peopleReport(self::TEACHERS)));
        $payload['operational']['staff']['total'] = 4;
        $payload['operational']['staff']['by_department'][0]['staff'] = 5;

        $errors = implode(' ', (new Validator())->validate($payload)['errors']);

        $this->assertStringContainsString('total says 4 but the list has 3 people', $errors);
        $this->assertStringContainsString('by_department adds up to 6', $errors);
    }

    public function test_students_and_staff_are_refused_on_an_older_contract(): void
    {
        $payload = Canonical::decode(Canonical::encode($this->peopleReport(self::TEACHERS)));
        $payload['contract_version'] = '1.2';

        $errors = implode(' ', (new Validator())->validate($payload)['errors']);

        $this->assertStringContainsString('operational.students arrived in contract 1.3', $errors);
        $this->assertStringContainsString('operational.staff arrived in contract 1.3', $errors);
    }

    public function test_a_staff_change_refiles_an_open_month_but_never_a_closed_one(): void
    {
        // A post corrected today must not make every closed month look changed:
        // each refile of a closed month raises a finding.
        $moved = self::TEACHERS;
        $moved[0]['designation'] = 'Senior Teacher';
        $grown = [['level' => 'Form One', 'students' => 31]];

        $open = Canonical::encode($this->peopleReport(self::TEACHERS));
        $closed = Canonical::encode($this->peopleReport(self::TEACHERS, status: 'final'));

        $this->assertFalse(Fingerprint::needsRefiling($open, $this->peopleReport(self::TEACHERS)));
        $this->assertTrue(Fingerprint::needsRefiling($open, $this->peopleReport($moved)));
        $this->assertFalse(Fingerprint::needsRefiling($closed, $this->peopleReport($moved, status: 'final')));
        $this->assertSame(Fingerprint::ofJson($closed), Fingerprint::of($this->peopleReport($moved, status: 'final')));

        // Students per class follow the same rule. The fee part's enrolment
        // figure is still a figure, though: it changing in a closed month is a change.
        $this->assertTrue(Fingerprint::needsRefiling($open, $this->peopleReport(self::TEACHERS, $grown)));
        $grownClosed = Canonical::decode(Canonical::encode($this->peopleReport(self::TEACHERS, $grown, 'final')));
        $this->assertTrue(Fingerprint::needsRefiling($closed, $grownClosed), 'enrolment 31 against 30');
        unset($grownClosed['operational']['enrolment']);
        $sameEnrolment = Canonical::decode($closed);
        unset($sameEnrolment['operational']['enrolment']);
        $this->assertSame(Fingerprint::of($sameEnrolment), Fingerprint::of($grownClosed), 'students alone never refile a closed month');
    }

    public function test_a_report_on_the_previous_contract_version_is_still_valid(): void
    {
        // Schools upgrade when they can.
        $payload = $this->fixture('full-capability')['payload'];
        unset($payload['financial']['group_names'], $payload['operational']['students'], $payload['operational']['staff'], $payload['operational']['fees']);
        $payload['capabilities'] = array_values(array_diff($payload['capabilities'], [Capability::STUDENTS, Capability::STAFF, Capability::FEES]));
        // The full-capability fixture is a school's; health parts never appear in it.
        $payload['contract_version'] = '1.0';

        $this->assertTrue((new Validator())->validate($payload)['valid']);
    }

    // ---------------------------------------------------------------
    // The fee position for the academic year (1.4)
    // ---------------------------------------------------------------

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}>  $rows  level, category, expected, collected, owed, overpaid
     * @return array<string, mixed>
     */
    private function feesReport(array $rows, string $status = 'provisional', array $students = ['paid' => 1, 'part_paid' => 1, 'not_paid' => 0, 'not_charged' => 2]): array
    {
        return PayloadBuilder::for(TestVectors::INSTITUTION_REF, '2026-10')
            ->status($status)
            ->sequence(1)
            ->generatedAt('2026-11-01T00:00:00Z')
            ->currency('XAF')
            ->fees('2026/2027', array_map(fn (array $r) => [
                'level' => $r[0], 'category' => $r[1],
                'expected' => Money::of($r[2]), 'collected' => Money::of($r[3]),
                'owed' => Money::of($r[4]), 'overpaid' => Money::of($r[5]),
            ], $rows), $students)
            ->build();
    }

    private const FEE_ROWS = [
        ['Form Two', 'Tuition', '200000.00', '50000.00', '150000.00', '0.00'],
        // One overpaid 10 000 while another still owes 30 000: summed first,
        // the class would look as if it owed only 20 000.
        ['Form One', 'Tuition', '100000.00', '80000.00', '30000.00', '10000.00'],
    ];

    public function test_fee_totals_are_added_up_from_the_rows(): void
    {
        $payload = $this->feesReport(self::FEE_ROWS);
        $fees = Canonical::decode(Canonical::encode($payload))['operational']['fees'];

        $this->assertSame(['fees'], $payload['capabilities']);
        $this->assertSame('2026/2027', $fees['session']);
        $this->assertSame(['300000.00', '130000.00', '180000.00', '10000.00'], [$fees['expected'], $fees['collected'], $fees['owed'], $fees['overpaid']]);
        $this->assertEquals(['paid' => 1, 'part_paid' => 1, 'not_paid' => 0, 'not_charged' => 2], $fees['students']);
        // A fixed order, whatever order the school's system lists them in.
        $this->assertSame(['Form One', 'Form Two'], array_column($fees['rows'], 'level'));
        $this->assertSame(Canonical::encode($payload), Canonical::encode($this->feesReport(array_reverse(self::FEE_ROWS))));

        $this->assertTrue((new Validator())->validate($payload)['valid']);
    }

    public function test_a_year_with_nothing_billed_yet_is_sent_as_true_zeros(): void
    {
        $payload = $this->feesReport([], students: ['paid' => 0, 'part_paid' => 0, 'not_paid' => 0, 'not_charged' => 40]);
        $fees = Canonical::decode(Canonical::encode($payload))['operational']['fees'];

        $this->assertSame([], $fees['rows']);
        $this->assertSame('0.00', $fees['expected']);
        $this->assertTrue((new Validator())->validate($payload)['valid']);
    }

    public function test_a_fee_row_that_does_not_balance_is_refused(): void
    {
        $refused = 0;

        foreach ([
            // 100 000 billed, 80 000 paid, but only 10 000 said to be owed.
            fn () => $this->feesReport([['Form One', 'Tuition', '100000.00', '80000.00', '10000.00', '0.00']]),
            fn () => $this->feesReport([['Form One', 'Tuition', '-1.00', '0.00', '0.00', '1.00']]),
            fn () => $this->feesReport([['Form One', 'Tuition', '1.00', '0.00', '1.00', '0.00'], [' Form  One ', 'Tuition', '1.00', '0.00', '1.00', '0.00']]),
            fn () => $this->feesReport([], students: ['paid' => 1]),
            fn () => $this->feesReport([], students: ['paid' => 1, 'part_paid' => 0, 'not_paid' => 0, 'not_charged' => 0, 'names' => 3]),
        ] as $attempt) {
            try {
                $attempt();
            } catch (ContractException) {
                $refused++;
            }
        }

        $this->assertSame(5, $refused);

        $payload = Canonical::decode(Canonical::encode($this->feesReport(self::FEE_ROWS)));
        $payload['operational']['fees']['rows'][0]['owed'] = '20000.00';

        $this->assertStringContainsString('expected less collected does not equal owed less overpaid', implode(' ', (new Validator())->validate($payload)['errors']));
    }

    public function test_fee_totals_that_disagree_with_the_rows_are_refused(): void
    {
        $payload = Canonical::decode(Canonical::encode($this->feesReport(self::FEE_ROWS)));
        $payload['operational']['fees']['collected'] = '999.00';

        $errors = implode(' ', (new Validator())->validate($payload)['errors']);

        $this->assertStringContainsString('rows add up to 130000.00 collected, not the total of 999.00', $errors);
    }

    public function test_fees_are_refused_on_an_older_contract(): void
    {
        $payload = Canonical::decode(Canonical::encode($this->feesReport(self::FEE_ROWS)));
        $payload['contract_version'] = '1.3';

        $this->assertStringContainsString('operational.fees arrived in contract 1.4', implode(' ', (new Validator())->validate($payload)['errors']));
    }

    public function test_a_part_that_held_only_a_snapshot_and_is_no_longer_sent_is_no_change(): void
    {
        // March went with what the school was owed and nothing else about money.
        // Sent again without that figure, its books have not changed.
        $books = fn (bool $owed) => ['status' => 'final', 'period' => '2026-03', 'operational' => ['collected' => '1000.00']]
            + ($owed ? ['financial' => ['receivables' => ['total' => '284000.00']]] : []);

        $this->assertSame(Fingerprint::of($books(true)), Fingerprint::of($books(false)));
        $this->assertFalse(Fingerprint::needsRefiling(Canonical::encode($books(true)), $books(false)));

        // A figure of the month itself that goes away is still a change.
        $withIncome = $books(true);
        $withIncome['financial']['income'] = '5000.00';
        $this->assertNotSame(Fingerprint::of($withIncome), Fingerprint::of($books(false)));
    }

    public function test_a_fee_change_refiles_an_open_month_but_never_a_closed_one(): void
    {
        // A discount granted today changes last month's figures with no new
        // money involved: a closed month must not be refiled for it.
        $paidMore = self::FEE_ROWS;
        $paidMore[0] = ['Form Two', 'Tuition', '200000.00', '90000.00', '110000.00', '0.00'];

        $open = Canonical::encode($this->feesReport(self::FEE_ROWS));
        $closed = Canonical::encode($this->feesReport(self::FEE_ROWS, 'final'));

        $this->assertFalse(Fingerprint::needsRefiling($open, $this->feesReport(self::FEE_ROWS)));
        $this->assertTrue(Fingerprint::needsRefiling($open, $this->feesReport($paidMore)));
        $this->assertFalse(Fingerprint::needsRefiling($closed, $this->feesReport($paidMore, 'final')));
    }

    public function test_fees_do_not_apply_to_a_hospital_or_a_shop(): void
    {
        $this->assertContains(Capability::FEES, Capability::notApplicableTo('health'));
        $this->assertContains(Capability::FEES, Capability::notApplicableTo('business'));
        $this->assertNotContains(Capability::FEES, Capability::notApplicableTo('school_higher'));
    }

    // ---------------------------------------------------------------
    // Health facilities (1.5)
    // ---------------------------------------------------------------

    private const HEALTH_COUNTS = [
        'outpatients_new' => 120, 'outpatients_returning' => 200, 'consultations' => 320,
        'admissions' => 40, 'discharges' => 38, 'deaths' => 2, 'maternal_deaths' => 0,
        'beds' => 20, 'bed_days' => 410,
        'deliveries_normal' => 10, 'deliveries_caesarean' => 3,
        'referrals_out' => 2, 'emergencies' => 15, 'lab_tests' => 500, 'imaging' => 40,
    ];

    private function healthReport(array $counts = self::HEALTH_COUNTS, array $diagnoses = [], array $notifiable = []): array
    {
        $m = fn (string $v) => Money::of($v);

        return PayloadBuilder::for(TestVectors::INSTITUTION_REF, '2026-10')
            ->status('provisional')->sequence(1)->generatedAt('2026-11-01T00:00:00Z')->currency('XAF')
            ->healthActivity($counts, $diagnoses, $notifiable)
            ->pharmacy($m('500000.00'), $m('12000.00'), $m('30000.00'), $m('0.00'), ['Oxytocin 10 IU injection', 'Oxytocin 10 IU injection'])
            ->insurance([['name' => 'BEPHA', 'billed' => $m('100000.00'), 'submitted' => $m('90000.00'), 'paid' => $m('50000.00'), 'refused' => $m('0.00'), 'outstanding' => $m('140000.00'),
                'ageing' => ['0_30' => $m('90000.00'), '31_60' => $m('50000.00'), '61_90' => $m('0.00'), '90_plus' => $m('0.00')]]])
            ->healthControls([
                'cash_shortfalls' => ['count' => 0, 'value' => $m('0.00')],
                'voided_receipts' => ['count' => 3, 'value' => $m('15000.00')],
                'discounts' => ['count' => 5, 'value' => $m('20000.00')],
                'unpaid_emergencies' => ['count' => 1, 'value' => $m('8000.00')],
                'after_hours_files' => 4,
            ])
            ->build();
    }

    public function test_a_health_report_carries_four_parts_and_validates(): void
    {
        $payload = $this->healthReport();

        $this->assertSame([Capability::HEALTH_ACTIVITY, Capability::PHARMACY, Capability::INSURANCE, Capability::HEALTH_CONTROLS], $payload['capabilities']);
        $this->assertTrue((new Validator())->validate($payload)['valid']);

        $wire = Canonical::decode(Canonical::encode($payload));
        // The same drug named twice is listed once.
        $this->assertSame(['Oxytocin 10 IU injection'], $wire['operational']['pharmacy']['out_of_stock']);
        $this->assertSame('140000.00', $wire['financial']['insurance']['insurers'][0]['outstanding']);
    }

    public function test_a_diagnosis_seen_fewer_than_five_times_never_travels_as_its_count(): void
    {
        $payload = Canonical::decode(Canonical::encode($this->healthReport(diagnoses: [
            ['code' => 'o14', 'name' => 'Pre-eclampsia', 'cases' => 3],
            ['code' => 'B54', 'name' => 'Malaria, unspecified', 'cases' => 64],
            ['code' => 'A01.0', 'name' => 'Typhoid fever', 'cases' => 0],
        ], notifiable: [['disease' => 'Measles', 'cases' => 1], ['disease' => 'Cholera', 'cases' => 0]])));

        $rows = $payload['operational']['health_activity']['top_diagnoses'];

        $this->assertSame(['B54', 'O14'], array_column($rows, 'code'), 'Most cases first; a diagnosis with no case is left out.');
        $this->assertSame([64, null], array_column($rows, 'cases'));
        $this->assertSame([false, true], array_column($rows, 'fewer_than_5'));
        // A notifiable disease is reported exactly, even a single case.
        $this->assertSame([['cases' => 1, 'disease' => 'Measles']], $payload['operational']['health_activity']['notifiable']);

        // A sender that tries to slip the small number through is refused.
        $payload['operational']['health_activity']['top_diagnoses'][1]['cases'] = 3;
        $this->assertStringContainsString('must be sent as fewer_than_5', implode(' ', (new Validator())->validate($payload)['errors']));
    }

    public function test_health_parts_refuse_what_cannot_be_true(): void
    {
        $m = fn (string $v) => Money::of($v);
        $refused = 0;

        foreach ([
            fn () => $this->healthReport(array_merge(self::HEALTH_COUNTS, ['maternal_deaths' => 3])),
            fn () => $this->healthReport(array_diff_key(self::HEALTH_COUNTS, ['beds' => 1])),
            fn () => $this->healthReport(diagnoses: [['code' => 'malaria', 'name' => 'Malaria', 'cases' => 10]]),
            fn () => $this->healthReport(diagnoses: array_fill(0, 11, ['code' => 'B54', 'name' => 'Malaria', 'cases' => 10])),
            fn () => PayloadBuilder::for(TestVectors::INSTITUTION_REF, '2026-10')->insurance([['name' => 'BEPHA', 'billed' => $m('0.00'), 'submitted' => $m('0.00'), 'paid' => $m('0.00'), 'refused' => $m('0.00'), 'outstanding' => $m('100.00'),
                'ageing' => ['0_30' => $m('50.00'), '31_60' => $m('0.00'), '61_90' => $m('0.00'), '90_plus' => $m('0.00')]]]),
            fn () => PayloadBuilder::for(TestVectors::INSTITUTION_REF, '2026-10')->healthControls(['cash_shortfalls' => ['count' => 0, 'value' => $m('500.00')], 'voided_receipts' => ['count' => 0, 'value' => $m('0.00')], 'discounts' => ['count' => 0, 'value' => $m('0.00')], 'unpaid_emergencies' => ['count' => 0, 'value' => $m('0.00')], 'after_hours_files' => 0]),
        ] as $attempt) {
            try {
                $attempt();
            } catch (ContractException) {
                $refused++;
            }
        }

        $this->assertSame(6, $refused);
    }

    public function test_more_bed_days_than_beds_allow_is_accepted_and_warned(): void
    {
        $payload = $this->healthReport(array_merge(self::HEALTH_COUNTS, ['beds' => 10, 'bed_days' => 400]));
        $result = (new Validator())->validate($payload);

        $this->assertTrue($result['valid']);
        $this->assertContains('occupancy_over_100', array_column($result['warnings'], 'code'));
    }

    public function test_health_parts_are_refused_on_an_older_contract_and_do_not_apply_to_schools(): void
    {
        $payload = Canonical::decode(Canonical::encode($this->healthReport()));
        $payload['contract_version'] = '1.4';

        $errors = implode(' ', (new Validator())->validate($payload)['errors']);
        $this->assertStringContainsString('operational.health_activity arrived in contract 1.5', $errors);
        $this->assertStringContainsString('financial.insurance arrived in contract 1.5', $errors);

        foreach (Capability::HEALTH_PARTS as $part) {
            $this->assertContains($part, Capability::applicableTo('health'));
            $this->assertNotContains($part, Capability::applicableTo('school_secondary'));
            $this->assertNotContains($part, Capability::applicableTo('business'));
        }
    }

    public function test_stock_and_insurance_balances_refile_an_open_month_only(): void
    {
        $open = Canonical::encode($this->healthReport());
        $moved = $this->healthReport();
        $moved['operational']['pharmacy']['stock_value'] = Money::of('480000.00');

        $this->assertTrue(Fingerprint::needsRefiling($open, $moved));
        $this->assertSame(Fingerprint::ofJson($open), Fingerprint::of($moved), 'Stock on hand never refiles a closed month.');

        // Patients seen are the month's own figures: a change is a change.
        $more = $this->healthReport(array_merge(self::HEALTH_COUNTS, ['admissions' => 41]));
        $this->assertNotSame(Fingerprint::ofJson($open), Fingerprint::of($more));
    }

    // ---------------------------------------------------------------
    // Indicators (1.6)
    // ---------------------------------------------------------------

    private const CATALOGUE_VERSION = 'sha256:0000000000000000000000000000000000000000000000000000000000000000';

    private function indicatorReport(array $values): array
    {
        return PayloadBuilder::for(TestVectors::INSTITUTION_REF, '2026-11')
            ->status('provisional')->sequence(1)->generatedAt('2026-12-01T00:00:00Z')->currency('XAF')
            ->indicators(self::CATALOGUE_VERSION, ['CHS-MONTHLY' => $values])
            ->build();
    }

    public function test_indicator_breakdowns_are_complete_and_add_up(): void
    {
        $bySex = ['m' => 31, 'f' => 50, 'x' => 2];
        $payload = Canonical::decode(Canonical::encode($this->indicatorReport([
            'HIV.TESTED' => ['value' => 83, 'by' => $bySex, 'reason' => null, 'source' => 'auto'],
            'FIN.OCCUPANCY' => ['value' => '72.4', 'by' => null, 'reason' => null, 'source' => 'auto'],
        ])));

        $dataset = $payload['operational']['indicators']['datasets']['CHS-MONTHLY'];
        $this->assertSame('complete', $dataset['status']);
        $this->assertSame('72.4', $dataset['values']['FIN.OCCUPANCY']['value'], 'A decimal travels as a string, never a float.');
        $this->assertCount(21, Indicators::cells('sex_age'));
        $this->assertTrue((new Validator())->validate($payload)['valid']);

        $payload['operational']['indicators']['datasets']['CHS-MONTHLY']['values']['HIV.TESTED']['by']['f'] = 49;
        $this->assertStringContainsString('the breakdown adds up to 82, not 83', implode(' ', (new Validator())->validate($payload)['errors']));
    }

    public function test_a_missing_indicator_is_null_with_a_reason_and_makes_the_dataset_partial(): void
    {
        $payload = Canonical::decode(Canonical::encode($this->indicatorReport([
            'COM.OUTREACH' => ['value' => null, 'by' => null, 'reason' => 'not_recorded', 'source' => 'manual'],
        ])));

        $this->assertSame('partial', $payload['operational']['indicators']['datasets']['CHS-MONTHLY']['status']);
        $this->assertTrue((new Validator())->validate($payload)['valid']);

        $payload['operational']['indicators']['datasets']['CHS-MONTHLY']['status'] = 'complete';
        $this->assertStringContainsString('status must be partial', implode(' ', (new Validator())->validate($payload)['errors']));
    }

    public function test_indicator_values_that_cannot_be_true_are_refused(): void
    {
        $refused = 0;

        foreach ([
            ['OPD.NEW' => ['value' => 0, 'by' => null, 'reason' => 'not_recorded', 'source' => 'auto']],
            ['OPD.NEW' => ['value' => null, 'by' => null, 'reason' => null, 'source' => 'auto']],
            ['OPD.NEW' => ['value' => -1, 'by' => null, 'reason' => null, 'source' => 'auto']],
            ['OPD.NEW' => ['value' => 3, 'by' => ['m' => 1, 'f' => 2], 'reason' => null, 'source' => 'auto']],
            ['OPD.NEW' => ['value' => 3, 'by' => ['m' => 1, 'f' => 1, 'x' => 0], 'reason' => null, 'source' => 'auto']],
            ['FIN.OCCUPANCY' => ['value' => '72.4', 'by' => ['m' => 1, 'f' => 2, 'x' => 0], 'reason' => null, 'source' => 'auto']],
            ['OPD.NEW' => ['value' => 3, 'by' => null, 'reason' => null, 'source' => 'guessed']],
            ['opd new' => ['value' => 3, 'by' => null, 'reason' => null, 'source' => 'auto']],
        ] as $values) {
            try {
                $this->indicatorReport($values);
            } catch (ContractException) {
                $refused++;
            }
        }

        $this->assertSame(8, $refused);
    }

    public function test_the_catalogue_request_signs_the_method_and_path(): void
    {
        $fixture = json_decode((string) file_get_contents(__DIR__.'/../fixtures/indicators-catalogue.json'), true);

        $this->assertSame('GET /api/v1/indicators', Indicators::signedTarget('get', Indicators::CATALOGUE_PATH));
        $this->assertSame($fixture['request']['signature'], Signer::signRaw($fixture['request']['signed_string'], TestVectors::TIMESTAMP, TestVectors::SECRET));
        $this->assertSame($fixture['catalogue_version'], Indicators::catalogueVersion($fixture['response']['datasets']));
        $this->assertSame([], Indicators::catalogueErrors($fixture['response']['datasets']));

        $health = json_decode((string) file_get_contents(__DIR__.'/../fixtures/health-indicators.json'), true);
        $this->assertSame($fixture['catalogue_version'], $health['payload']['operational']['indicators']['catalogue_version']);
    }

    public function test_a_catalogue_with_mistakes_says_what_they_are(): void
    {
        $errors = Indicators::catalogueErrors([
            ['code' => 'CHS', 'name_en' => 'x', 'name_fr' => 'x', 'period_type' => 'monthly', 'indicators' => [
                ['code' => 'A', 'name_en' => 'a', 'name_fr' => 'a', 'value_type' => 'number', 'disaggregation' => 'none', 'rule' => null],
                ['code' => 'A', 'name_en' => 'a', 'name_fr' => 'a', 'value_type' => 'integer', 'disaggregation' => 'by_colour', 'rule' => ['kind' => 'none']],
            ]],
        ]);

        $text = implode(' ', $errors);
        $this->assertStringContainsString('CHS/A is a number and needs a scale', $text);
        $this->assertStringContainsString('lists the indicator A twice', $text);
        $this->assertStringContainsString('unknown disaggregation', $text);
        $this->assertStringContainsString('rule without a rule_version', $text);
    }

    public function test_indicators_are_refused_on_an_older_contract_and_never_refile_a_closed_month(): void
    {
        $values = ['HIV.TESTED' => ['value' => 83, 'by' => null, 'reason' => null, 'source' => 'auto']];
        $payload = Canonical::decode(Canonical::encode($this->indicatorReport($values)));
        $payload['contract_version'] = '1.5';
        $this->assertStringContainsString('operational.indicators arrived in contract 1.6', implode(' ', (new Validator())->validate($payload)['errors']));

        $open = Canonical::encode($this->indicatorReport($values));
        $more = $this->indicatorReport(['HIV.TESTED' => ['value' => 84, 'by' => null, 'reason' => null, 'source' => 'auto']]);
        $this->assertTrue(Fingerprint::needsRefiling($open, $more));
        $this->assertSame(Fingerprint::ofJson($open), Fingerprint::of($more));
    }

    // ---------------------------------------------------------------
    // Indicators: own breakdowns, options, quarterly lines, rule kinds (1.7)
    // ---------------------------------------------------------------

    private const RMA_AGES = [['key' => '0_59m', 'from' => [0, 'm'], 'to' => [60, 'm']], ['key' => '5_14y', 'from' => [5, 'y'], 'to' => [15, 'y']], ['key' => '15yp', 'from' => [15, 'y'], 'to' => null]];

    public function test_a_custom_breakdown_has_its_cells_in_order(): void
    {
        $this->assertSame(
            ['m.0_59m', 'm.5_14y', 'm.15yp', 'm.unknown', 'f.0_59m', 'f.5_14y', 'f.15yp', 'f.unknown', 'x.0_59m', 'x.5_14y', 'x.15yp', 'x.unknown'],
            Indicators::cells('custom', ['sex' => true, 'age_groups' => self::RMA_AGES, 'pregnancy' => false])
        );
        $this->assertSame(['p', 'np', 'x'], Indicators::cells('custom', ['sex' => false, 'age_groups' => [], 'pregnancy' => true]));
        $this->assertCount(3 * 4 * 3, Indicators::cells('custom', ['sex' => true, 'age_groups' => self::RMA_AGES, 'pregnancy' => true]));
        $this->assertSame([], Indicators::breakdownErrors(['sex' => true, 'age_groups' => self::RMA_AGES, 'pregnancy' => false]));
        $this->assertSame([], Indicators::breakdownErrors(['age_groups' => [['key' => '0_27d', 'from' => [0, 'd'], 'to' => [28, 'd']], ['key' => '28d_11m', 'from' => [28, 'd'], 'to' => [12, 'm']], ['key' => '1yp', 'from' => [1, 'y'], 'to' => null]]]));
    }

    public function test_age_groups_that_leave_gaps_or_overlap_are_refused(): void
    {
        $errorsFor = fn (array $groups) => implode(' ', Indicators::breakdownErrors(['sex' => false, 'age_groups' => $groups, 'pregnancy' => false]));

        $this->assertStringContainsString('must start at 0', $errorsFor([['key' => 'a', 'from' => [1, 'y'], 'to' => null]]));
        $this->assertStringContainsString('where the one before it ends', $errorsFor([['key' => 'a', 'from' => [0, 'y'], 'to' => [5, 'y']], ['key' => 'b', 'from' => [6, 'y'], 'to' => null]]));
        $this->assertStringContainsString('Only the last age group may be open', $errorsFor([['key' => 'a', 'from' => [0, 'y'], 'to' => null], ['key' => 'b', 'from' => [5, 'y'], 'to' => null]]));
        $this->assertStringContainsString('must end after it starts', $errorsFor([['key' => 'a', 'from' => [0, 'y'], 'to' => [0, 'y']]]));
        $this->assertStringContainsString('not "unknown"', $errorsFor([['key' => 'unknown', 'from' => [0, 'y'], 'to' => null]]));
        $this->assertStringContainsString('appears twice', $errorsFor([['key' => 'a', 'from' => [0, 'y'], 'to' => [5, 'y']], ['key' => 'a', 'from' => [5, 'y'], 'to' => null]]));
        $this->assertStringContainsString('at least one of', implode(' ', Indicators::breakdownErrors(['sex' => false, 'age_groups' => [], 'pregnancy' => false])));
        $this->assertStringContainsString('more than 20 groups', $errorsFor(array_map(fn ($i) => ['key' => 'a'.$i, 'from' => [$i * 5, 'y'], 'to' => $i === 20 ? null : [($i + 1) * 5, 'y']], range(0, 20))));
    }

    public function test_rules_of_version_2_are_checked_against_the_registry(): void
    {
        $this->assertSame([], Indicators::ruleErrors(['rule_version' => 2, 'kind' => 'diagnosis', 'icd10_prefixes' => ['B50', 'O', 'B50.0'], 'case' => 'new']));
        $this->assertSame([], Indicators::ruleErrors(['rule_version' => 1, 'kind' => 'anything', 'whatever' => true]), 'Version 1 stays free-form.');
        $this->assertSame([], Indicators::ruleErrors(['rule_version' => 2, 'kind' => 'stock', 'product_tag' => 'act.adult', 'measure' => 'closing'], 'number'));

        $text = fn (array $rule, string $type = 'integer', bool $by = false) => implode(' ', Indicators::ruleErrors($rule, $type, $by));
        $this->assertStringContainsString('unknown rule kind "guess"', $text(['rule_version' => 2, 'kind' => 'guess']));
        $this->assertStringContainsString('needs the rule parameter case', $text(['rule_version' => 2, 'kind' => 'consultations']));
        $this->assertStringContainsString('bad rule parameter icd10_prefixes', $text(['rule_version' => 2, 'kind' => 'diagnosis', 'icd10_prefixes' => ['malaria'], 'case' => 'new']));
        $this->assertStringContainsString('does not take', $text(['rule_version' => 2, 'kind' => 'surgeries', 'size' => 'major', 'kind_of' => 'x']));
        $this->assertStringContainsString('counts number', $text(['rule_version' => 2, 'kind' => 'avg_stay']));
        $this->assertStringContainsString('cannot be', $text(['rule_version' => 2, 'kind' => 'bed_days'], 'integer', true));
        $this->assertStringContainsString('bad rule parameter test_tag', $text(['rule_version' => 2, 'kind' => 'lab_tests', 'test_tag' => 'Malaria RDT', 'result' => 'any']));
    }

    public function test_options_and_quarterly_lines_are_declared_properly(): void
    {
        $catalogue = fn (array $indicator) => implode(' ', Indicators::catalogueErrors([['code' => 'RMA', 'name_en' => 'x', 'name_fr' => 'x', 'period_type' => 'monthly', 'indicators' => [$indicator + ['code' => 'A', 'name_en' => 'a', 'name_fr' => 'a', 'rule' => null]]]]));

        $this->assertSame('', $catalogue(['value_type' => 'option', 'disaggregation' => 'none', 'options' => [['code' => 'yes', 'name_en' => 'Yes', 'name_fr' => 'Oui'], ['code' => 'no', 'name_en' => 'No', 'name_fr' => 'Non']]]));
        $this->assertStringContainsString('needs 2 to 20 options', $catalogue(['value_type' => 'option', 'disaggregation' => 'none', 'options' => [['code' => 'yes', 'name_en' => 'Yes', 'name_fr' => 'Oui']]]));
        $this->assertStringContainsString('not broken down', $catalogue(['value_type' => 'option', 'disaggregation' => 'sex', 'options' => [['code' => 'yes', 'name_en' => 'Yes', 'name_fr' => 'Oui'], ['code' => 'no', 'name_en' => 'No', 'name_fr' => 'Non']]]));
        $this->assertStringContainsString('so it is a whole number', $catalogue(['value_type' => 'number', 'scale' => 1, 'disaggregation' => 'custom', 'breakdown' => ['sex' => true]]));
        $this->assertStringContainsString('unknown frequency', $catalogue(['value_type' => 'integer', 'disaggregation' => 'none', 'frequency' => 'weekly']));

        $this->assertTrue(Indicators::isDue('quarterly', '2026-12'));
        $this->assertFalse(Indicators::isDue('quarterly', '2026-11'));
        $this->assertTrue(Indicators::isDue('monthly', '2026-11'));
        $this->assertFalse(Indicators::needsBreakdownsVersion(['value_type' => 'integer', 'disaggregation' => 'sex', 'rule' => ['rule_version' => 1]]));
        $this->assertTrue(Indicators::needsBreakdownsVersion(['value_type' => 'integer', 'disaggregation' => 'none', 'frequency' => 'quarterly']));
    }

    public function test_custom_cells_and_options_travel_from_1_7_and_are_refused_before(): void
    {
        $values = [
            'RMA.CONS' => ['value' => 6, 'by' => ['0_4y.p' => 0, '0_4y.np' => 2, '0_4y.x' => 0, '5yp.p' => 1, '5yp.np' => 3, '5yp.x' => 0, 'unknown.p' => 0, 'unknown.np' => 0, 'unknown.x' => 0], 'reason' => null, 'source' => 'auto'],
            'RMA.LAB' => ['value' => 'functional', 'by' => null, 'reason' => null, 'source' => 'manual'],
        ];
        $payload = Canonical::decode(Canonical::encode($this->indicatorReport($values)));
        $this->assertSame([], (new Validator())->validate($payload)['errors']);

        $payload['contract_version'] = '1.6';
        $errors = implode(' ', (new Validator())->validate($payload)['errors']);
        $this->assertStringContainsString('RMA.CONS: a breakdown must have every cell', $errors);
        $this->assertStringContainsString('RMA.LAB must be a whole number', $errors);

        // A grid with a part missing is not a breakdown: no "x" for pregnancy not recorded.
        $this->expectException(ContractException::class);
        $this->indicatorReport(['RMA.CONS' => ['value' => 3, 'by' => ['0_4y.p' => 1, '0_4y.np' => 2, 'unknown.p' => 0, 'unknown.np' => 0], 'reason' => null, 'source' => 'auto']]);
    }

    public function test_rule_parameters_of_1_8_are_checked_and_raise_the_version_needed(): void
    {
        $this->assertSame([], Indicators::ruleErrors(['rule_version' => 2, 'kind' => 'referrals_out', 'who' => ['age_to' => [28, 'd']]]));
        $this->assertSame([], Indicators::ruleErrors(['rule_version' => 2, 'kind' => 'lab_tests', 'test_tag' => 'hb', 'result' => 'any', 'value_below' => '9.5', 'who' => ['sex' => 'f', 'age_from' => [15, 'y'], 'pregnant' => true]]));
        $this->assertSame([], Indicators::ruleErrors(['rule_version' => 2, 'kind' => 'dispensing', 'product_tag' => 'sp_iptp', 'measure' => 'patients', 'dose' => '4p', 'free' => true]));
        $this->assertSame([], Indicators::ruleErrors(['rule_version' => 2, 'kind' => 'antenatal_visits', 'visit' => 'all', 'from_weeks' => 28, 'bp_high' => true]));

        $text = fn (array $rule) => implode(' ', Indicators::ruleErrors($rule));
        $this->assertStringContainsString('who.sex is m or f', $text(['rule_version' => 2, 'kind' => 'consultations', 'case' => 'all', 'who' => ['sex' => 'x']]));
        $this->assertStringContainsString('who does not take colour', $text(['rule_version' => 2, 'kind' => 'consultations', 'case' => 'all', 'who' => ['colour' => 'red']]));
        $this->assertStringContainsString('comes after', $text(['rule_version' => 2, 'kind' => 'deaths', 'group' => 'all', 'who' => ['age_from' => [5, 'y'], 'age_to' => [5, 'y']]]));
        $this->assertStringContainsString('decimal string', $text(['rule_version' => 2, 'kind' => 'lab_tests', 'test_tag' => 'hb', 'result' => 'any', 'value_below' => 9.5]));
        $this->assertStringContainsString('does not take', $text(['rule_version' => 2, 'kind' => 'stock', 'product_tag' => 'act', 'measure' => 'closing', 'who' => ['sex' => 'f']]));

        $this->assertSame('1.6', Indicators::minimumVersion(['value_type' => 'integer', 'disaggregation' => 'sex', 'rule' => ['rule_version' => 1, 'kind' => 'anything', 'who' => 'x']]));
        $this->assertSame('1.7', Indicators::minimumVersion(['value_type' => 'integer', 'disaggregation' => 'none', 'rule' => ['rule_version' => 2, 'kind' => 'referrals_out']]));
        $this->assertSame('1.8', Indicators::minimumVersion(['value_type' => 'integer', 'disaggregation' => 'none', 'rule' => ['rule_version' => 2, 'kind' => 'referrals_out', 'who' => ['age_to' => [28, 'd']]]]));

        $fixture = json_decode((string) file_get_contents(__DIR__.'/../fixtures/rules-catalogue.json'), true);
        $this->assertSame([], $fixture['catalogue_errors']);
        $this->assertSame(['1.8'], array_values(array_unique(array_map([Indicators::class, 'minimumVersion'], $fixture['response']['datasets'][0]['indicators']))));
    }

    public function test_a_sum_and_a_diagnosis_without_a_test_are_checked_and_need_1_9(): void
    {
        $tested = ['rule_version' => 2, 'kind' => 'lab_tests', 'test_tag' => 'malaria_test', 'result' => 'any', 'measure' => 'patients'];
        $untested = ['rule_version' => 2, 'kind' => 'diagnosis', 'icd10_prefixes' => ['B50', 'B54'], 'case' => 'all', 'test_tag' => 'malaria_test', 'tested' => 'no'];
        $sum = ['rule_version' => 2, 'kind' => 'sum', 'of' => [$tested, $untested]];

        $this->assertSame([], Indicators::ruleErrors($untested));
        $this->assertSame([], Indicators::ruleErrors($sum, 'integer', true), 'Both parts can be broken down, so the sum can.');
        $this->assertSame([], Indicators::ruleErrors($tested), 'lab_tests keeps its own test_tag, with no tested.');

        $text = fn (array $rule, bool $brokenDown = false) => implode(' ', Indicators::ruleErrors($rule, 'integer', $brokenDown));
        $this->assertStringContainsString('come together', $text(['rule_version' => 2, 'kind' => 'diagnosis', 'icd10_prefixes' => ['B50'], 'case' => 'all', 'tested' => 'no']));
        $this->assertStringContainsString('one of yes, no', $text(['tested' => 'maybe'] + $untested));
        $this->assertStringContainsString('2 to 10 rules', $text(['rule_version' => 2, 'kind' => 'sum', 'of' => [$tested]]));
        $this->assertStringContainsString('of[1] cannot be of kind sum', $text(['rule_version' => 2, 'kind' => 'sum', 'of' => [$tested, $sum]]));
        $this->assertStringContainsString('of[0] is a rule with rule_version 2', $text(['rule_version' => 2, 'kind' => 'sum', 'of' => [['kind' => 'referrals_out'], $tested]]));
        $this->assertStringContainsString('of[1] needs the rule parameter case', $text(['rule_version' => 2, 'kind' => 'sum', 'of' => [$tested, ['rule_version' => 2, 'kind' => 'diagnosis', 'icd10_prefixes' => ['B50']]]]));
        $this->assertStringContainsString('of[1] is broken down, but the rule kind lab_activity cannot be', $text(['rule_version' => 2, 'kind' => 'sum', 'of' => [$tested, ['rule_version' => 2, 'kind' => 'lab_activity', 'measure' => 'exams']]], true));
        $this->assertStringContainsString('is number, but the rule kind sum counts integer', implode(' ', Indicators::ruleErrors($sum, 'number')));

        $line = fn (array $rule) => ['value_type' => 'integer', 'disaggregation' => 'none', 'rule' => $rule];
        $this->assertSame('1.9', Indicators::minimumVersion($line($sum)));
        $this->assertSame('1.9', Indicators::minimumVersion($line($untested)));
        $this->assertSame('1.7', Indicators::minimumVersion($line($tested)));

        $fixture = json_decode((string) file_get_contents(__DIR__.'/../fixtures/sums-catalogue.json'), true);
        $this->assertSame([], $fixture['catalogue_errors']);
        $this->assertSame(['1.9'], array_values(array_unique(array_map([Indicators::class, 'minimumVersion'], $fixture['response']['datasets'][0]['indicators']))));
    }

    public function test_a_closed_month_is_filed_again_when_its_confirmed_indicators_change(): void
    {
        $month = fn (string $status, array $datasets, string $catalogue = self::CATALOGUE_VERSION) => PayloadBuilder::for(TestVectors::INSTITUTION_REF, '2026-11')
            ->status($status)->sequence(1)->generatedAt('2026-12-01T00:00:00Z')->currency('XAF')
            ->indicators($catalogue, $datasets)->build();
        $value = fn (int $n) => ['value' => $n, 'by' => null, 'reason' => null, 'source' => 'auto'];
        $filed = Canonical::encode($month('final', ['RMA' => ['II.01' => $value(400)]]));

        $this->assertFalse(Fingerprint::needsRefiling($filed, $month('final', ['RMA' => ['II.01' => $value(400)]])));
        $this->assertTrue(Fingerprint::needsRefiling($filed, $month('final', ['RMA' => ['II.01' => $value(412)]])), 'Corrected and confirmed again: the console must hear of it.');
        $this->assertTrue(Fingerprint::needsRefiling($filed, $month('final', ['RMA' => ['II.01' => $value(400)], 'CHS' => ['C.1' => $value(3)]])), 'A data set confirmed late for a closed month.');
        $this->assertFalse(Fingerprint::needsRefiling($filed, $month('final', ['RMA' => ['II.01' => $value(400)]], 'sha256:'.str_repeat('1', 64))), 'A new catalogue alone changes nothing.');
        $this->assertFalse(Fingerprint::needsRefiling($filed, $month('final', [])), 'A data set no longer carried withdraws nothing.');
        $this->assertSame(Fingerprint::of(Canonical::decode($filed)), Fingerprint::of($month('final', ['RMA' => ['II.01' => $value(412)]])), 'The fingerprint itself still leaves the indicators out.');
    }

    public function test_the_rma_fixture_was_filled_against_its_catalogue(): void
    {
        $catalogue = json_decode((string) file_get_contents(__DIR__.'/../fixtures/rma-indicators-catalogue.json'), true);
        $rma = json_decode((string) file_get_contents(__DIR__.'/../fixtures/rma-indicators.json'), true);

        $this->assertSame([], $catalogue['catalogue_errors']);
        $this->assertSame($catalogue['catalogue_version'], Indicators::catalogueVersion($catalogue['response']['datasets']));
        $this->assertSame($catalogue['catalogue_version'], $rma['payload']['operational']['indicators']['catalogue_version']);
        $this->assertTrue(version_compare($rma['contract_version'], '1.7', '>='));

        foreach ($catalogue['response']['datasets'][0]['indicators'] as $indicator) {
            $sent = $rma['payload']['operational']['indicators']['datasets']['RMA2-SAMPLE']['values'][$indicator['code']];
            $cells = Indicators::cells($indicator['disaggregation'], $indicator['breakdown'] ?? null);
            $this->assertEqualsCanonicalizing($cells, array_keys($sent['by'] ?? []), $indicator['code']);
        }
    }

    // ---------------------------------------------------------------
    // Accept and warn, do not reject
    // ---------------------------------------------------------------

    public function test_an_unbalanced_ledger_is_accepted_so_that_it_can_raise_a_finding(): void
    {
        $result = (new Validator())->validate($this->fixture('unbalanced-ledger')['payload']);

        // The judgement that matters: this report is ACCEPTED. Refusing it would
        // make the institution look silent rather than alarming, and those get
        // very different responses from a bursary head.
        $this->assertTrue($result['valid'], 'An unbalanced ledger must be accepted at ingest, not rejected.');
        $this->assertContains('unbalanced_ledger', array_column($result['warnings'], 'code'));
    }

    public function test_ageing_buckets_that_do_not_sum_to_their_total_are_accepted_and_warned(): void
    {
        $payload = $this->fixture('full-capability')['payload'];
        $payload['financial']['receivables']['ageing']['90_plus'] = '999.00';

        $result = (new Validator())->validate($payload);

        $this->assertTrue($result['valid']);
        $this->assertContains('ageing_inconsistent', array_column($result['warnings'], 'code'));
    }

    public function test_cash_that_does_not_reconcile_is_accepted_and_warned(): void
    {
        $payload = $this->fixture('ledger-only')['payload'];
        $payload['financial']['cash']['closing'] = '9999999.00';

        $result = (new Validator())->validate($payload);

        $this->assertTrue($result['valid']);
        $this->assertContains('cash_discontinuity', array_column($result['warnings'], 'code'));
    }

    public function test_a_surplus_that_disagrees_with_the_groups_is_accepted_and_warned(): void
    {
        $payload = $this->fixture('ledger-only')['payload'];
        $payload['financial']['surplus_deficit'] = '123456.00';

        $result = (new Validator())->validate($payload);

        $this->assertTrue($result['valid']);
        $this->assertContains('surplus_mismatch', array_column($result['warnings'], 'code'));
    }

    // ---------------------------------------------------------------
    // Signing
    // ---------------------------------------------------------------

    public function test_signature_covers_the_timestamp_so_the_replay_window_cannot_be_moved(): void
    {
        $json = $this->fixture('full-capability')['canonical_json'];
        $signature = Signer::signRaw($json, '2026-09-02T08:15:00Z', 'secret');

        $this->assertTrue(Signer::verifyRaw($json, '2026-09-02T08:15:00Z', $signature, 'secret'));
        $this->assertFalse(
            Signer::verifyRaw($json, '2026-09-02T09:15:00Z', $signature, 'secret'),
            'Rewriting the timestamp must invalidate the signature, or replay protection is defeated.'
        );
    }

    public function test_a_tampered_figure_invalidates_the_signature(): void
    {
        $json = $this->fixture('full-capability')['canonical_json'];
        $signature = Signer::signRaw($json, TestVectors::TIMESTAMP, 'secret');
        $tampered = str_replace('"4200000.00"', '"9200000.00"', $json);

        $this->assertNotSame($json, $tampered);
        $this->assertFalse(Signer::verifyRaw($tampered, TestVectors::TIMESTAMP, $signature, 'secret'));
    }

    public function test_the_wrong_secret_does_not_verify(): void
    {
        $json = $this->fixture('full-capability')['canonical_json'];
        $signature = Signer::signRaw($json, TestVectors::TIMESTAMP, 'right');

        $this->assertFalse(Signer::verifyRaw($json, TestVectors::TIMESTAMP, $signature, 'wrong'));
    }

    public function test_signing_with_an_empty_secret_is_refused(): void
    {
        $this->expectException(ContractException::class);

        Signer::signRaw('{}', TestVectors::TIMESTAMP, '');
    }

    public function test_stale_and_future_timestamps_are_both_rejected(): void
    {
        $now = strtotime('2026-09-02T08:15:00Z');

        $this->assertTrue(Signer::timestampIsFresh('2026-09-02T08:15:00Z', $now));
        $this->assertTrue(Signer::timestampIsFresh('2026-09-02T08:12:00Z', $now));
        $this->assertFalse(Signer::timestampIsFresh('2026-09-02T07:00:00Z', $now), 'Too old.');
        $this->assertFalse(Signer::timestampIsFresh('2026-09-02T09:30:00Z', $now), 'A clock set forward is a problem too.');
        $this->assertFalse(Signer::timestampIsFresh('not a timestamp', $now));
    }

    // ---------------------------------------------------------------
    // Canonical serialisation
    // ---------------------------------------------------------------

    public function test_key_order_does_not_affect_the_bytes(): void
    {
        $this->assertSame(
            Canonical::encode(['b' => 1, 'a' => ['z' => 2, 'y' => 3]]),
            Canonical::encode(['a' => ['y' => 3, 'z' => 2], 'b' => 1])
        );
    }

    public function test_a_map_never_degrades_into_a_json_array(): void
    {
        // PHP cannot tell ['0' => 'a', '1' => 'b'] from a list, which is why the
        // caller marks maps with stdClass and PayloadBuilder always does so.
        $this->assertSame('{"m":["a","b"]}', json_encode(['m' => ['0' => 'a', '1' => 'b']]));
        $this->assertSame('{"m":{"0":"a","1":"b"}}', Canonical::encode(['m' => (object) ['0' => 'a', '1' => 'b']]));
    }

    public function test_an_empty_group_map_serialises_as_an_object(): void
    {
        $json = $this->fixture('empty-groups')['canonical_json'];

        $this->assertStringContainsString('"income_by_group":{}', $json);
        $this->assertStringNotContainsString('"income_by_group":[]', $json);
    }

    public function test_a_genuine_list_stays_a_list(): void
    {
        $this->assertSame('{"l":["a","b"]}', Canonical::encode(['l' => ['a', 'b']]));
    }

    public function test_floats_cannot_reach_the_wire(): void
    {
        $this->expectException(ContractException::class);
        $this->expectExceptionMessageMatches('/Float found/');

        Canonical::encode(['amount' => 1040000.0]);
    }

    // ---------------------------------------------------------------
    // Money
    // ---------------------------------------------------------------

    public function test_money_refuses_floats(): void
    {
        $this->expectException(InvalidAmountException::class);

        Money::of(4200000.50);
    }

    public function test_money_refuses_silent_rounding(): void
    {
        $this->expectException(InvalidAmountException::class);

        Money::of('1.234');
    }

    public function test_from_numeric_rounds_half_up_because_that_is_what_the_statements_do(): void
    {
        $this->assertSame('2.35', Money::fromNumeric(2.345)->value());
        $this->assertSame('2.45', Money::fromNumeric(2.445)->value());
        $this->assertSame('0.30', Money::fromNumeric(0.1 + 0.2)->value());
    }

    public function test_negative_zero_normalises_so_equal_amounts_always_share_bytes(): void
    {
        $this->assertSame('0.00', Money::of('5.00')->subtract(Money::of('5.00'))->value());
    }

    public function test_arithmetic_is_exact_at_scale(): void
    {
        $total = Money::sum([Money::of('0.01'), Money::of('0.02'), Money::of('0.03')]);

        $this->assertSame('0.06', $total->value());
        $this->assertTrue($total->equals(Money::of('0.06')));
    }

    public function test_large_amounts_do_not_lose_precision(): void
    {
        // Well beyond a float's exact integer range, and entirely plausible in
        // XAF, where a modest annual budget runs to hundreds of millions.
        $this->assertSame(
            '99999999999999.99',
            Money::of('99999999999999.98')->add(Money::of('0.01'))->value()
        );
    }

    // ---------------------------------------------------------------
    // Envelope
    // ---------------------------------------------------------------

    public function test_the_period_must_be_a_calendar_month(): void
    {
        $this->expectException(ContractException::class);

        // A fiscal year is exactly what must not be reportable: paxhitestbed runs
        // January-December and the schools run July-June.
        PayloadBuilder::for(TestVectors::INSTITUTION_REF, '2026');
    }

    public function test_money_sent_as_a_json_number_is_refused(): void
    {
        $payload = $this->fixture('ledger-only')['payload'];
        $payload['financial']['surplus_deficit'] = 600000;

        $result = (new Validator())->validate($payload);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('must be a decimal STRING', $result['errors'][0]);
    }

    public function test_an_unknown_capability_is_refused(): void
    {
        $payload = $this->fixture('ledger-only')['payload'];
        $payload['capabilities'][] = 'telepathy';

        $result = (new Validator())->validate($payload);

        $this->assertFalse($result['valid']);
    }

    public function test_a_business_institution_has_no_enrolment_capability(): void
    {
        $this->assertNotContains(Capability::ENROLMENT, Capability::applicableTo('business'));
        $this->assertNotContains(Capability::ENROLMENT, Capability::applicableTo('health'));
        $this->assertNotContains(Capability::FEES_CHARGED, Capability::applicableTo('health'));
        $this->assertContains(Capability::ENROLMENT, Capability::applicableTo('school_primary'));
        $this->assertContains(Capability::ENROLMENT, Capability::applicableTo('school_secondary'));
    }

    // ---------------------------------------------------------------
    // The month day by day (1.10)
    // ---------------------------------------------------------------

    public function test_the_days_of_a_month_are_sent_in_order_with_the_same_parts_each_day(): void
    {
        $payload = $this->fixture('health-daily')['payload'];
        $result = (new Validator())->validate($payload);

        $this->assertTrue($result['valid'], implode("\n", $result['errors']));
        $this->assertSame(['money', 'patients', 'stock'], $payload['operational']['daily']['parts']);
        $this->assertSame(['2026-12-01', '2026-12-02', '2026-12-03'], array_column($payload['operational']['daily']['days'], 'date'));
        $this->assertSame([['cases' => 3, 'disease' => 'Cholera']], $payload['operational']['daily']['days'][1]['notifiable']);
        $this->assertSame('612500.00', $payload['operational']['daily']['days'][0]['money_in']);

        // A day of another month, a day twice, a day out of order, a part missing on one day.
        $bad = function (callable $change): array {
            $p = $this->fixture('health-daily')['payload'];
            $change($p['operational']['daily']['days']);

            return (new Validator())->validate($p)['errors'];
        };
        $this->assertNotSame([], $bad(function (&$days) { $days[0]['date'] = '2026-11-30'; }));
        $this->assertNotSame([], $bad(function (&$days) { $days[2]['date'] = '2026-12-02'; }));
        $this->assertNotSame([], $bad(function (&$days) { $days = array_reverse($days); }));
        $this->assertNotSame([], $bad(function (&$days) { unset($days[1]['out_of_stock']); }));
        $this->assertNotSame([], $bad(function (&$days) { $days[1]['deaths'] = -1; }));
        $this->assertNotSame([], $bad(function (&$days) { $days[1]['money_in'] = 587000; }));
    }

    public function test_a_day_that_has_not_come_is_refused(): void
    {
        $p = $this->fixture('health-daily')['payload'];
        $p['operational']['daily']['days'][] = $p['operational']['daily']['days'][2];
        $p['operational']['daily']['days'][3]['date'] = '2026-12-09';

        $errors = (new Validator())->validate($p)['errors'];
        $this->assertStringContainsString('has not come yet', implode(' ', $errors));
    }

    public function test_the_builder_keeps_the_days_to_the_parts_named_and_to_the_month(): void
    {
        $day = ['date' => '2026-12-01', 'money_in' => Money::of('10.00'), 'money_out' => Money::of('0.00')];
        $builder = fn () => PayloadBuilder::for(TestVectors::INSTITUTION_REF_3, '2026-12')->generatedAt('2026-12-04T05:00:00Z');

        $payload = $builder()->daily(['money'], [['date' => '2026-12-02'] + $day, $day])->build();
        $this->assertSame(['daily'], $payload['capabilities']);
        $this->assertSame(['2026-12-01', '2026-12-02'], array_column($payload['operational']['daily']['days'], 'date'), 'Put in order.');
        $this->assertTrue((new Validator())->validate(Canonical::decode(Canonical::encode($payload)))['valid']);

        foreach ([
            fn () => $builder()->daily(['money'], [['date' => '2026-11-30'] + $day]),
            fn () => $builder()->daily(['money'], [$day, $day]),
            fn () => $builder()->daily(['money'], [$day + ['outpatients' => 4]]),
            fn () => $builder()->daily(['weather'], [$day]),
            fn () => $builder()->daily(['money', 'stock'], [$day]),
        ] as $i => $call) {
            try {
                $call();
                $this->fail("Case $i should have been refused.");
            } catch (ContractException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_closed_month_whose_days_do_not_add_up_to_it_is_accepted_with_a_warning(): void
    {
        $p = $this->fixture('health-daily')['payload'];
        $p['status'] = 'final';

        $short = (new Validator())->validate($p);
        $this->assertTrue($short['valid']);
        $this->assertSame(['daily_days_missing'], array_column($short['warnings'], 'code'));

        // Thirty-one days whose outpatients add up to 310 against a month of 285.
        $first = $p['operational']['daily']['days'][0];
        $p['operational']['daily']['days'] = [];
        for ($d = 1; $d <= 31; $d++) {
            $p['operational']['daily']['days'][] = ['date' => sprintf('2026-12-%02d', $d), 'outpatients' => 10, 'notifiable' => $d === 2 ? [['cases' => 3, 'disease' => 'Cholera']] : []] + $first;
        }
        $p['generated_at'] = '2027-01-01T05:00:00Z';

        $result = (new Validator())->validate($p);
        $this->assertTrue($result['valid'], implode("\n", $result['errors']));
        $messages = implode(' ', array_column($result['warnings'], 'message'));
        $this->assertStringContainsString('The days add up to 310 outpatients; the month says 285.', $messages);
        $this->assertStringNotContainsString('Cholera', $messages, 'Its three cases agree.');
    }

    public function test_an_open_month_is_filed_again_as_each_day_ends_and_a_closed_one_is_not_for_its_days_alone(): void
    {
        $open = $this->fixture('health-daily')['payload'];
        $filed = Canonical::encode($open);

        $nextDay = $open;
        $nextDay['operational']['daily']['days'][] = ['date' => '2026-12-04'] + $open['operational']['daily']['days'][0];
        $this->assertTrue(Fingerprint::needsRefiling($filed, $nextDay));

        $closed = $this->fixture('health-facility')['payload'];
        $closed['status'] = 'final';
        $withDays = $closed;
        $withDays['contract_version'] = '1.10';
        $withDays['capabilities'][] = 'daily';
        $withDays['operational']['daily'] = ['days' => [], 'parts' => ['money']];
        $this->assertFalse(Fingerprint::needsRefiling(Canonical::encode($closed), $withDays), 'Learning to send days refiles no closed month.');
    }

    public function test_days_arrived_in_1_10(): void
    {
        $p = $this->fixture('health-daily')['payload'];
        $p['contract_version'] = '1.9';

        $this->assertStringContainsString('operational.daily arrived in contract 1.10', implode(' ', (new Validator())->validate($p)['errors']));
        $this->assertTrue(version_compare('1.10', '1.9', '>'), 'Versions compare as numbers, part by part.');
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    /**
     * @return array<int, array{0: string}>
     */
    public static function fixtures(): array
    {
        $index = json_decode((string) file_get_contents(__DIR__.'/../fixtures/index.json'), true);

        return array_map(static fn (string $name): array => [$name], array_keys($index));
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(string $name): array
    {
        $document = json_decode((string) file_get_contents(__DIR__.'/../fixtures/'.$name.'.json'), true);

        // Take the payload from the pinned canonical bytes rather than from the
        // fixture file's convenience copy, and decode it the way the ingest API
        // does. A plain json_decode(assoc) would turn {} into [] and quietly
        // destroy the empty-map distinction before the test could check it.
        $document['payload'] = Canonical::decode($document['canonical_json']);

        return $document;
    }
}
