<?php

declare(strict_types=1);

/**
 * Regenerates the contract test vectors in fixtures/.
 *
 * Run:  php tools/generate-fixtures.php
 *
 * Each fixture pins a payload, its canonical byte string, and the signature that
 * results from signing those bytes with the published test secret. Any client in
 * any of the four codebases can build the same payload and compare — if the
 * bytes differ by one character the signature differs completely, and the test
 * fails loudly at build time instead of quietly in production at month end.
 *
 * REGENERATE ONLY WHEN THE CONTRACT ITSELF CHANGES, and bump the contract
 * version when you do. A fixture changing without a version bump means somebody
 * has altered the wire format underneath four implementations.
 */

foreach ([
    'ContractVersion',
    'Exceptions/ContractException',
    'Exceptions/InvalidAmountException',
    'Exceptions/CapabilityMismatchException',
    'Money',
    'Canonical',
    'Capability',
    'Signer',
    'Validator',
    'PayloadBuilder',
    'TestVectors',
    'Indicators',
] as $class) {
    require __DIR__.'/../src/'.$class.'.php';
}

use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Indicators;
use EdutrustPay\Contract\Money;
use EdutrustPay\Contract\PayloadBuilder;
use EdutrustPay\Contract\Signer;
use EdutrustPay\Contract\TestVectors;
use EdutrustPay\Contract\Validator;

$out = __DIR__.'/../fixtures';

if (! is_dir($out)) {
    mkdir($out, 0777, true);
}

$m = static fn (string $v): Money => Money::of($v);

/** @var array<string, array{description: string, builder: callable(): array}> $fixtures */
$fixtures = [];

/*
 * 1. A fully capable institution — what paxhitestbed can honestly send today.
 *    Its accounting services already produce every figure here.
 */
$fixtures['full-capability'] = [
    'description' => 'An institution reporting every capability. Models a mature paxhitestbed deployment.',
    'builder' => static fn (): array => PayloadBuilder::for(TestVectors::INSTITUTION_REF, '2026-08')
        ->status('final')
        ->sequence(1)
        ->generatedAt('2026-09-02T08:14:00Z')
        ->currency('XAF')
        ->ledger(
            ['70' => $m('4200000.00'), '71' => $m('150000.00'), '75' => $m('0.00')],
            ['60' => $m('900000.00'), '62' => $m('310000.00'), '66' => $m('2100000.00')],
            $m('1040000.00'),
            ['opening' => $m('2300000.00'), 'movement' => $m('1040000.00'), 'closing' => $m('3340000.00')],
            ['total_debits' => $m('12480000.00'), 'total_credits' => $m('12480000.00'), 'journal_entry_count' => 431, 'unposted_count' => 2]
        )
        ->groupNames(['70' => 'Ventes', '71' => 'Scolarites', '75' => 'Autres Produits', '60' => 'Achats', '62' => 'Services Exterieurs', '66' => 'Charges de Personnel', '79' => 'Reprises de provisions'])
        ->receivables($m('5400000.00'), ['0_30' => $m('2000000.00'), '31_60' => $m('1500000.00'), '61_90' => $m('900000.00'), '90_plus' => $m('1000000.00')])
        ->payables($m('1200000.00'), ['0_30' => $m('800000.00'), '31_60' => $m('400000.00'), '61_90' => $m('0.00'), '90_plus' => $m('0.00')])
        ->budget($m('5000000.00'), $m('4200000.00'))
        ->payroll($m('3100000.00'), $m('465000.00'))
        ->enrolment(842, $m('8400000.00'), $m('4200000.00'), '0.50', '0.31')
        ->students('2026/2027', [
            ['level' => 'HND 1', 'students' => 310],
            ['level' => 'HND 2', 'students' => 287],
            ['level' => 'Bachelor 3', 'students' => 245],
        ])
        // Two classes, two fees each. One student overpaid the second
        // instalment in HND 1, which does not hide the others' debt.
        ->fees('2026/2027', [
            ['level' => 'HND 1', 'category' => 'Tuition', 'expected' => $m('9300000.00'), 'collected' => $m('6100000.00'), 'owed' => $m('3200000.00'), 'overpaid' => $m('0.00')],
            ['level' => 'HND 1', 'category' => 'Admission', 'expected' => $m('465000.00'), 'collected' => $m('480000.00'), 'owed' => $m('0.00'), 'overpaid' => $m('15000.00')],
            ['level' => 'HND 2', 'category' => 'Tuition', 'expected' => $m('8610000.00'), 'collected' => $m('4305000.00'), 'owed' => $m('4305000.00'), 'overpaid' => $m('0.00')],
            ['level' => 'HND 2', 'category' => 'Admission', 'expected' => $m('430500.00'), 'collected' => $m('430500.00'), 'owed' => $m('0.00'), 'overpaid' => $m('0.00')],
        ], ['paid' => 212, 'part_paid' => 301, 'not_paid' => 84, 'not_charged' => 3])
        // Invented people, so the fixture names nobody real.
        ->staff([
            ['number' => 'ST-001', 'name' => 'Example Lecturer One', 'department' => 'Accounting', 'designation' => 'Lecturer'],
            ['number' => 'ST-002', 'name' => 'Example Lecturer Two', 'department' => 'Accounting', 'designation' => 'Lecturer'],
            ['number' => 'ST-003', 'name' => 'Example Head', 'department' => 'Accounting', 'designation' => 'Head of Department'],
            ['number' => 'ST-004', 'name' => 'Example Bursar', 'department' => 'Administration', 'designation' => 'Bursar'],
            ['number' => null, 'name' => 'Example Guard', 'department' => null, 'designation' => null],
        ])
        ->integrity('sha256:'.str_repeat('ab', 32), 12, 1, 0)
        ->build(),
];

/*
 * 2. Ledger only — an institution mid-build, e.g. edutrustshsm today.
 *
 * THE MOST IMPORTANT FIXTURE IN THIS SET. It carries no receivables block at
 * all. The console must render receivables for this institution as "not yet
 * reporting", and must exclude it from any consolidated receivables total while
 * saying so. A zero here would be a lie with a decimal point on it.
 */
$fixtures['ledger-only'] = [
    'description' => 'An institution that can only report a ledger. Receivables are ABSENT, not zero — the console must render "not yet reporting" and exclude it from consolidated receivables.',
    'builder' => static fn (): array => PayloadBuilder::for(TestVectors::INSTITUTION_REF_2, '2026-08')
        ->status('final')
        ->sequence(1)
        ->generatedAt('2026-09-02T08:14:00Z')
        ->ledger(
            ['70' => $m('1800000.00')],
            ['60' => $m('1200000.00')],
            $m('600000.00'),
            ['opening' => $m('500000.00'), 'movement' => $m('600000.00'), 'closing' => $m('1100000.00')],
            ['total_debits' => $m('3000000.00'), 'total_credits' => $m('3000000.00'), 'journal_entry_count' => 88, 'unposted_count' => 0]
        )
        ->build(),
];

/*
 * 3. Genuine zeros. Distinct from fixture 2 in exactly the way that matters:
 *    here receivables IS declared and IS zero. The institution has no debtors.
 *    Same rendered number, entirely different fact.
 */
$fixtures['genuine-zeros'] = [
    'description' => 'Receivables declared and genuinely zero. Contrast with ledger-only, where the same figure is absent — the console must not render these two alike.',
    'builder' => static fn (): array => PayloadBuilder::for(TestVectors::INSTITUTION_REF_2, '2026-07')
        ->status('final')
        ->sequence(1)
        ->generatedAt('2026-08-02T08:00:00Z')
        ->ledger(
            ['70' => $m('900000.00')],
            ['60' => $m('900000.00')],
            $m('0.00'),
            ['opening' => $m('500000.00'), 'movement' => $m('0.00'), 'closing' => $m('500000.00')],
            ['total_debits' => $m('1800000.00'), 'total_credits' => $m('1800000.00'), 'journal_entry_count' => 40, 'unposted_count' => 0]
        )
        ->receivables($m('0.00'), ['0_30' => $m('0.00'), '31_60' => $m('0.00'), '61_90' => $m('0.00'), '90_plus' => $m('0.00')])
        ->build(),
];

/*
 * 4. A restatement of a FINAL period: higher sequence, same period, lower
 *    income. Must raise final_restated — fraud model B, books edited after the
 *    fact. The prior version is retained and stays visible.
 */
$fixtures['restatement-of-final'] = [
    'description' => 'Sequence 2 for a period already reported as final, with income revised down. Supersedes the prior version, which is retained. Must raise final_restated.',
    'builder' => static fn (): array => PayloadBuilder::for(TestVectors::INSTITUTION_REF, '2026-08')
        ->status('final')
        ->sequence(2)
        ->generatedAt('2026-09-20T11:00:00Z')
        ->ledger(
            ['70' => $m('3900000.00'), '71' => $m('150000.00'), '75' => $m('0.00')],
            ['60' => $m('900000.00'), '62' => $m('310000.00'), '66' => $m('2100000.00')],
            $m('740000.00'),
            ['opening' => $m('2300000.00'), 'movement' => $m('740000.00'), 'closing' => $m('3040000.00')],
            ['total_debits' => $m('12180000.00'), 'total_credits' => $m('12180000.00'), 'journal_entry_count' => 433, 'unposted_count' => 0]
        )
        ->integrity('sha256:'.str_repeat('cd', 32), 31, 3, 2)
        ->build(),
];

/*
 * 5. An unbalanced ledger. MUST BE ACCEPTED at ingest and turned into a
 *    finding. Refusing it would mean the most alarming report of the year is
 *    the one that never arrives, and the institution would show as "not
 *    reporting" rather than "reporting something wrong".
 */
$fixtures['unbalanced-ledger'] = [
    'description' => 'Debits do not equal credits, and there is an unposted backlog. Must be ACCEPTED and raise unbalanced_ledger — never rejected at the door.',
    'builder' => static fn (): array => PayloadBuilder::for(TestVectors::INSTITUTION_REF, '2026-06')
        ->status('provisional')
        ->sequence(1)
        ->generatedAt('2026-07-02T08:00:00Z')
        ->ledger(
            ['70' => $m('2000000.00')],
            ['60' => $m('1500000.00')],
            $m('500000.00'),
            ['opening' => $m('100000.00'), 'movement' => $m('500000.00'), 'closing' => $m('600000.00')],
            ['total_debits' => $m('5000000.00'), 'total_credits' => $m('4750000.00'), 'journal_entry_count' => 120, 'unposted_count' => 7]
        )
        ->build(),
];

/*
 * 6. A business institution, posinnova-shaped: revenue derived from the
 *    transactions table, no budget, no integrity block, no enrolment. This is
 *    the honest shape for a system whose double-entry ledger has never been
 *    written to — verified: accounting_accounts_transactions is empty.
 */
$fixtures['business-reduced'] = [
    'description' => 'A pharmacy on posinnova. Ledger and receivables only — no budget, no integrity, no enrolment, because those genuinely do not exist there.',
    'builder' => static fn (): array => PayloadBuilder::for(TestVectors::INSTITUTION_REF_3, '2026-08')
        ->status('final')
        ->sequence(1)
        ->generatedAt('2026-09-01T06:30:00Z')
        ->ledger(
            ['70' => $m('7450000.00')],
            ['60' => $m('5980000.00')],
            $m('1470000.00'),
            ['opening' => $m('820000.00'), 'movement' => $m('1470000.00'), 'closing' => $m('2290000.00')],
            ['total_debits' => $m('13430000.00'), 'total_credits' => $m('13430000.00'), 'journal_entry_count' => 517, 'unposted_count' => 0]
        )
        ->receivables($m('340000.00'), ['0_30' => $m('210000.00'), '31_60' => $m('90000.00'), '61_90' => $m('40000.00'), '90_plus' => $m('0.00')])
        ->build(),
];

/*
 * A mission hospital on posinnova, every health part declared (1.5). Invented
 * figures; no patient is named. The two rarest diagnoses travel as
 * "fewer than 5", and the one notifiable disease with its exact count.
 */
$fixtures['health-facility'] = [
    'description' => 'A mission hospital on posinnova: ledger, staff, and the four health parts of contract 1.5.',
    'builder' => static fn (): array => PayloadBuilder::for(TestVectors::INSTITUTION_REF_3, '2026-10')
        ->status('provisional')
        ->sequence(1)
        ->generatedAt('2026-11-02T06:30:00Z')
        ->ledger(
            ['70' => $m('18400000.00'), '75' => $m('2100000.00')],
            ['60' => $m('9800000.00'), '66' => $m('7600000.00')],
            $m('3100000.00'),
            ['opening' => $m('4200000.00'), 'movement' => $m('2650000.00'), 'closing' => $m('6850000.00')],
            ['total_debits' => $m('51200000.00'), 'total_credits' => $m('51200000.00'), 'journal_entry_count' => 1834, 'unposted_count' => 0]
        )
        ->healthActivity(
            [
                'outpatients_new' => 1260, 'outpatients_returning' => 1745, 'consultations' => 3005,
                'admissions' => 312, 'discharges' => 298, 'deaths' => 9, 'maternal_deaths' => 1,
                'beds' => 80, 'bed_days' => 1736,
                'deliveries_normal' => 74, 'deliveries_caesarean' => 21,
                'referrals_out' => 17, 'emergencies' => 141, 'lab_tests' => 4120, 'imaging' => 386,
            ],
            [
                ['code' => 'B54', 'name' => 'Malaria, unspecified', 'cases' => 642],
                ['code' => 'J18.9', 'name' => 'Pneumonia, unspecified', 'cases' => 118],
                ['code' => 'A09', 'name' => 'Diarrhoea and gastroenteritis', 'cases' => 96],
                ['code' => 'I10', 'name' => 'Essential hypertension', 'cases' => 71],
                ['code' => 'E11', 'name' => 'Type 2 diabetes', 'cases' => 38],
                ['code' => 'O14', 'name' => 'Pre-eclampsia', 'cases' => 3],
                ['code' => 'A01.0', 'name' => 'Typhoid fever', 'cases' => 2],
            ],
            [['disease' => 'Measles', 'cases' => 2]]
        )
        ->pharmacy($m('14350000.00'), $m('236500.00'), $m('812000.00'), $m('48500.00'), ['Oxytocin 10 IU injection', 'Amoxicillin 250 mg dispersible'])
        ->insurance([
            ['name' => 'BEPHA', 'billed' => $m('2140000.00'), 'submitted' => $m('1980000.00'), 'paid' => $m('1210000.00'), 'refused' => $m('85000.00'), 'outstanding' => $m('3460000.00'),
                'ageing' => ['0_30' => $m('1980000.00'), '31_60' => $m('820000.00'), '61_90' => $m('410000.00'), '90_plus' => $m('250000.00')]],
            ['name' => 'Example Mutual', 'billed' => $m('360000.00'), 'submitted' => $m('360000.00'), 'paid' => $m('0.00'), 'refused' => $m('0.00'), 'outstanding' => $m('980000.00'),
                'ageing' => ['0_30' => $m('360000.00'), '31_60' => $m('0.00'), '61_90' => $m('0.00'), '90_plus' => $m('620000.00')]],
        ])
        ->healthControls([
            'cash_shortfalls' => ['count' => 2, 'value' => $m('37500.00')],
            'voided_receipts' => ['count' => 14, 'value' => $m('182000.00')],
            'discounts' => ['count' => 41, 'value' => $m('265000.00')],
            'unpaid_emergencies' => ['count' => 6, 'value' => $m('214000.00')],
            'after_hours_files' => 23,
        ])
        ->staff([
            ['number' => 'H-001', 'name' => 'Example Medical Director', 'department' => 'Medicine', 'designation' => 'Medical Director'],
            ['number' => 'H-014', 'name' => 'Example Midwife', 'department' => 'Maternity', 'designation' => 'Midwife'],
            ['number' => 'H-022', 'name' => 'Example Pharmacist', 'department' => 'Pharmacy', 'designation' => 'Pharmacist'],
        ])
        ->build(),
];

/*
 * A mission hospital reporting the indicators its health service assigned it
 * (1.6): one dataset complete with breakdowns by sex and by sex and age, one
 * project dataset partial with a value not recorded. Built against the
 * catalogue in indicators-catalogue.json.
 */
$indicatorCatalogue = [
    [
        'code' => 'GF-MALARIA', 'name_en' => 'Global Fund malaria project', 'name_fr' => 'Projet paludisme Fonds mondial', 'period_type' => 'monthly',
        'indicators' => [
            ['code' => 'GF.MAL.U5CASES', 'name_en' => 'Confirmed malaria in children under 5', 'name_fr' => 'Paludisme confirmé chez les moins de 5 ans', 'section_en' => 'Children under 5', 'section_fr' => 'Enfants de moins de 5 ans', 'value_type' => 'integer', 'disaggregation' => 'sex', 'rule' => ['rule_version' => 1, 'kind' => 'diagnosis', 'icd10_prefixes' => ['B50', 'B51', 'B52', 'B53', 'B54'], 'case' => 'new', 'certainty' => 'confirmed', 'age_max_months' => 59]],
            ['code' => 'GF.MAL.LLIN', 'name_en' => 'Mosquito nets given out', 'name_fr' => 'Moustiquaires distribuées', 'section_en' => 'Prevention', 'section_fr' => 'Prévention', 'value_type' => 'integer', 'disaggregation' => 'none', 'rule' => ['rule_version' => 1, 'kind' => 'none']],
        ],
    ],
    [
        'code' => 'CHS-MONTHLY', 'name_en' => 'Catholic Health Service monthly statistics', 'name_fr' => 'Statistiques mensuelles du Service de Santé Catholique', 'period_type' => 'monthly',
        'indicators' => [
            ['code' => 'OPD.NEW', 'name_en' => 'New consultations', 'name_fr' => 'Nouvelles consultations', 'section_en' => 'Outpatients', 'section_fr' => 'Consultations externes', 'value_type' => 'integer', 'disaggregation' => 'sex_age', 'rule' => ['rule_version' => 1, 'kind' => 'consultations', 'case' => 'new']],
            ['code' => 'HIV.TESTED', 'name_en' => 'People tested for HIV', 'name_fr' => 'Personnes dépistées pour le VIH', 'section_en' => 'HIV', 'section_fr' => 'VIH', 'value_type' => 'integer', 'disaggregation' => 'sex', 'rule' => ['rule_version' => 1, 'kind' => 'lab_tests', 'test_tag' => 'hiv', 'result' => 'any']],
            ['code' => 'FIN.OCCUPANCY', 'name_en' => 'Bed occupancy rate (%)', 'name_fr' => 'Taux d’occupation des lits (%)', 'section_en' => 'Hospital', 'section_fr' => 'Hospitalisation', 'value_type' => 'number', 'scale' => 1, 'disaggregation' => 'none', 'rule' => ['rule_version' => 1, 'kind' => 'bed_occupancy']],
        ],
    ],
];
$catalogueVersion = Indicators::catalogueVersion($indicatorCatalogue);

// New consultations, sex by age: 21 cells that add up to 640.
$opd = array_fill_keys(Indicators::cells('sex_age'), 0);
foreach (['m.lt1' => 22, 'm.1_4' => 61, 'm.5_14' => 48, 'm.15_24' => 39, 'm.25_59' => 88, 'm.60p' => 31, 'f.lt1' => 19, 'f.1_4' => 57, 'f.5_14' => 52, 'f.15_24' => 71, 'f.25_59' => 112, 'f.60p' => 36, 'x.unknown' => 4] as $cell => $n) {
    $opd[$cell] = $n;
}

$fixtures['health-indicators'] = [
    'description' => 'A mission hospital reporting its assigned indicators (1.6): CHS-MONTHLY complete with sex and sex-by-age breakdowns and a decimal rate, GF-MALARIA partial with a value not recorded.',
    'builder' => static fn (): array => PayloadBuilder::for(TestVectors::INSTITUTION_REF_3, '2026-11')
        ->status('final')
        ->sequence(1)
        ->generatedAt('2026-12-01T03:10:00Z')
        ->indicators($catalogueVersion, [
            'CHS-MONTHLY' => [
                'OPD.NEW' => ['value' => array_sum($opd), 'by' => $opd, 'reason' => null, 'source' => 'auto'],
                'HIV.TESTED' => ['value' => 83, 'by' => ['m' => 31, 'f' => 50, 'x' => 2], 'reason' => null, 'source' => 'auto'],
                'FIN.OCCUPANCY' => ['value' => '72.4', 'by' => null, 'reason' => null, 'source' => 'auto'],
            ],
            'GF-MALARIA' => [
                'GF.MAL.U5CASES' => ['value' => 47, 'by' => ['m' => 25, 'f' => 22, 'x' => 0], 'reason' => null, 'source' => 'auto'],
                'GF.MAL.LLIN' => ['value' => null, 'by' => null, 'reason' => 'not_recorded', 'source' => 'manual'],
            ],
        ])
        ->build(),
];

/*
 * A district hospital filling part of the Ministry's RMA (1.7): consultations
 * by sex and the RMA's own age groups, malaria by age and pregnancy, maternal
 * deaths by the mother's age, a service "functional" or not, and a quarterly
 * HIV line, sent in December as the quarter ends. Built against the catalogue
 * in rma-indicators-catalogue.json.
 */
$rmaCatalogue = [
    [
        'code' => 'RMA2-SAMPLE', 'name_en' => 'Monthly activity report (sample)', 'name_fr' => 'Rapport mensuel d’activités (extrait)', 'period_type' => 'monthly',
        'indicators' => [
            ['code' => 'RMA.CONS.NEW', 'name_en' => 'New consultations', 'name_fr' => 'Nouvelles consultations', 'section_en' => 'Activities', 'section_fr' => 'Activités', 'value_type' => 'integer', 'disaggregation' => 'custom',
                'breakdown' => ['sex' => true, 'age_groups' => [['key' => '0_59m', 'from' => [0, 'm'], 'to' => [60, 'm']], ['key' => '5_14y', 'from' => [5, 'y'], 'to' => [15, 'y']], ['key' => '15yp', 'from' => [15, 'y'], 'to' => null]], 'pregnancy' => false],
                'rule' => ['rule_version' => 2, 'kind' => 'consultations', 'case' => 'new']],
            ['code' => 'RMA.MAL.CONF', 'name_en' => 'Confirmed malaria cases', 'name_fr' => 'Cas de paludisme confirmés', 'section_en' => 'Malaria', 'section_fr' => 'Paludisme', 'value_type' => 'integer', 'disaggregation' => 'custom',
                'breakdown' => ['sex' => false, 'age_groups' => [['key' => '0_4y', 'from' => [0, 'y'], 'to' => [5, 'y']], ['key' => '5yp', 'from' => [5, 'y'], 'to' => null]], 'pregnancy' => true],
                'rule' => ['rule_version' => 2, 'kind' => 'diagnosis', 'icd10_prefixes' => ['B50', 'B51', 'B52', 'B53', 'B54'], 'case' => 'new', 'certainty' => 'confirmed']],
            ['code' => 'RMA.DTH.MAT', 'name_en' => 'Maternal deaths', 'name_fr' => 'Décès maternels', 'section_en' => 'Deaths', 'section_fr' => 'Décès', 'value_type' => 'integer', 'disaggregation' => 'custom',
                'breakdown' => ['sex' => false, 'age_groups' => [['key' => 'lt15y', 'from' => [0, 'y'], 'to' => [15, 'y']], ['key' => '15_19y', 'from' => [15, 'y'], 'to' => [20, 'y']], ['key' => '20_24y', 'from' => [20, 'y'], 'to' => [25, 'y']], ['key' => '25_44y', 'from' => [25, 'y'], 'to' => [45, 'y']], ['key' => '45yp', 'from' => [45, 'y'], 'to' => null]], 'pregnancy' => false],
                'rule' => ['rule_version' => 2, 'kind' => 'deaths', 'group' => 'maternal']],
            ['code' => 'RMA.SVC.LAB', 'name_en' => 'Laboratory', 'name_fr' => 'Laboratoire', 'section_en' => 'Services', 'section_fr' => 'Services', 'value_type' => 'option', 'disaggregation' => 'none',
                'options' => [['code' => 'functional', 'name_en' => 'Functional', 'name_fr' => 'Fonctionnel'], ['code' => 'not_functional', 'name_en' => 'Not functional', 'name_fr' => 'Non fonctionnel'], ['code' => 'not_applicable', 'name_en' => 'Not applicable', 'name_fr' => 'Non applicable']],
                'rule' => ['rule_version' => 2, 'kind' => 'none']],
            ['code' => 'RMA.HIV.ART', 'name_en' => 'People on antiretroviral treatment', 'name_fr' => 'Personnes sous traitement antirétroviral', 'section_en' => 'HIV', 'section_fr' => 'VIH', 'value_type' => 'integer', 'disaggregation' => 'sex', 'frequency' => 'quarterly',
                'rule' => ['rule_version' => 2, 'kind' => 'none']],
        ],
    ],
];
$rmaVersion = Indicators::catalogueVersion($rmaCatalogue);

$fixtures['rma-indicators'] = [
    'description' => 'A district hospital filling part of the RMA (1.7): its own age groups by sex, age by pregnancy, the mother\'s age, an option, and a quarterly line sent in the quarter\'s last month.',
    'builder' => static fn (): array => PayloadBuilder::for(TestVectors::INSTITUTION_REF_3, '2026-12')
        ->status('final')
        ->sequence(1)
        ->generatedAt('2027-01-03T03:10:00Z')
        ->indicators($rmaVersion, [
            'RMA2-SAMPLE' => [
                'RMA.CONS.NEW' => ['value' => 412, 'by' => ['m.0_59m' => 61, 'm.5_14y' => 40, 'm.15yp' => 88, 'm.unknown' => 2, 'f.0_59m' => 58, 'f.5_14y' => 44, 'f.15yp' => 117, 'f.unknown' => 0, 'x.0_59m' => 0, 'x.5_14y' => 0, 'x.15yp' => 1, 'x.unknown' => 1], 'reason' => null, 'source' => 'auto'],
                'RMA.MAL.CONF' => ['value' => 96, 'by' => ['0_4y.p' => 0, '0_4y.np' => 38, '0_4y.x' => 0, '5yp.p' => 9, '5yp.np' => 47, '5yp.x' => 1, 'unknown.p' => 0, 'unknown.np' => 0, 'unknown.x' => 1], 'reason' => null, 'source' => 'auto'],
                'RMA.DTH.MAT' => ['value' => 1, 'by' => ['lt15y' => 0, '15_19y' => 0, '20_24y' => 0, '25_44y' => 1, '45yp' => 0, 'unknown' => 0], 'reason' => null, 'source' => 'auto'],
                'RMA.SVC.LAB' => ['value' => 'functional', 'by' => null, 'reason' => null, 'source' => 'manual'],
                'RMA.HIV.ART' => ['value' => 230, 'by' => ['m' => 88, 'f' => 141, 'x' => 1], 'reason' => null, 'source' => 'manual'],
            ],
        ])
        ->build(),
];

/*
 * 7. A dormant month. Exercises the empty-map case: group maps must serialise
 *    as {} and not [], or a truthful report fails schema validation.
 */
/*
 * The month day by day (1.10): a hospital's open month sent on the morning of
 * the 4th, carrying the three days that have ended. The 4th itself is not
 * sent: it has not ended. Cholera seen on the 2nd, oxytocin out from the 3rd.
 */
$fixtures['health-daily'] = [
    'description' => 'The open month of a hospital with its days (1.10): money, patients with notifiable diseases, and drugs out at the close of each day, for the days that have ended.',
    'builder' => static fn (): array => PayloadBuilder::for(TestVectors::INSTITUTION_REF_3, '2026-12')
        ->status('provisional')
        ->sequence(3)
        ->generatedAt('2026-12-04T05:00:00Z')
        ->healthActivity(
            [
                'outpatients_new' => 118, 'outpatients_returning' => 167, 'consultations' => 285,
                'admissions' => 31, 'discharges' => 27, 'deaths' => 1, 'maternal_deaths' => 0,
                'beds' => 80, 'bed_days' => 171,
                'deliveries_normal' => 7, 'deliveries_caesarean' => 2,
                'referrals_out' => 2, 'emergencies' => 14, 'lab_tests' => 402, 'imaging' => 37,
            ],
            [['code' => 'B54', 'name' => 'Malaria, unspecified', 'cases' => 61]],
            [['disease' => 'Cholera', 'cases' => 3]]
        )
        ->daily(['money', 'patients', 'stock'], [
            ['date' => '2026-12-01', 'money_in' => $m('612500.00'), 'money_out' => $m('148000.00'),
                'outpatients' => 97, 'admissions' => 11, 'deliveries' => 3, 'deaths' => 0, 'maternal_deaths' => 0, 'emergencies' => 5, 'referrals_out' => 1,
                'notifiable' => [], 'out_of_stock' => []],
            ['date' => '2026-12-02', 'money_in' => $m('587000.00'), 'money_out' => $m('96500.00'),
                'outpatients' => 102, 'admissions' => 9, 'deliveries' => 4, 'deaths' => 1, 'maternal_deaths' => 0, 'emergencies' => 6, 'referrals_out' => 0,
                'notifiable' => [['disease' => 'Cholera', 'cases' => 3]], 'out_of_stock' => []],
            ['date' => '2026-12-03', 'money_in' => $m('498250.00'), 'money_out' => $m('310000.00'),
                'outpatients' => 86, 'admissions' => 11, 'deliveries' => 2, 'deaths' => 0, 'maternal_deaths' => 0, 'emergencies' => 3, 'referrals_out' => 1,
                'notifiable' => [], 'out_of_stock' => ['Oxytocin 10 IU injection']],
        ])
        ->build(),
];

$fixtures['empty-groups'] = [
    'description' => 'A dormant month: no income and no expenditure in any OHADA group. Group maps must serialise as {} not [].',
    'builder' => static fn (): array => PayloadBuilder::for(TestVectors::INSTITUTION_REF_2, '2026-05')
        ->status('final')
        ->sequence(1)
        ->generatedAt('2026-06-01T05:00:00Z')
        ->ledger(
            [],
            [],
            $m('0.00'),
            ['opening' => $m('500000.00'), 'movement' => $m('0.00'), 'closing' => $m('500000.00')],
            ['total_debits' => $m('0.00'), 'total_credits' => $m('0.00'), 'journal_entry_count' => 0, 'unposted_count' => 0]
        )
        ->build(),
];

$index = [];
$validator = new Validator();

foreach ($fixtures as $name => $spec) {
    $payload = ($spec['builder'])();
    $canonical = Canonical::encode($payload);
    $signature = Signer::signRaw($canonical, TestVectors::TIMESTAMP, TestVectors::SECRET);

    $result = $validator->validate($payload);

    // Every fixture must be structurally valid. Warnings are expected in some
    // of them (that is the point of the unbalanced one), but an ERROR here means
    // the fixture itself is wrong and would teach four codebases the wrong shape.
    if (! $result['valid']) {
        fwrite(STDERR, "FIXTURE $name IS INVALID:\n  ".implode("\n  ", $result['errors'])."\n");
        exit(1);
    }

    file_put_contents(
        $out.'/'.$name.'.json',
        json_encode([
            'name' => $name,
            'description' => $spec['description'],
            'contract_version' => $payload['contract_version'],
            'signing' => [
                'note' => 'The secret below is a published test vector, not a credential.',
                'secret' => TestVectors::SECRET,
                'timestamp' => TestVectors::TIMESTAMP,
                'signature_base' => 'timestamp . "." . canonical_json',
                'signature' => $signature,
            ],
            'expected_warnings' => array_column($result['warnings'], 'code'),
            'canonical_json' => $canonical,
            'payload' => json_decode($canonical, true),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n"
    );

    $index[$name] = [
        'description' => $spec['description'],
        'signature' => $signature,
        'expected_warnings' => array_column($result['warnings'], 'code'),
    ];

    printf("%-22s %s  %s\n", $name, substr($signature, 0, 24).'...', implode(',', array_column($result['warnings'], 'code')));
}

/*
 * The signed catalogue request (1.6). A GET has no body, so the client signs
 * "GET /api/v1/indicators" in its place, with the same timestamp and headers.
 * The response body is the catalogue below; its version is the hash of it.
 */
$target = Indicators::signedTarget('GET', Indicators::CATALOGUE_PATH);
$writeCatalogue = static function (string $name, string $description, array $datasets, string $version) use ($out, $target): void {
    $catalogueBody = Canonical::encode(['catalogue_version' => $version, 'datasets' => $datasets]);
    file_put_contents($out.'/'.$name.'.json', json_encode([
        'name' => $name,
        'description' => $description,
        'request' => [
            'method' => 'GET',
            'path' => Indicators::CATALOGUE_PATH,
            'signed_string' => $target,
            'signature_base' => 'timestamp . "." . signed_string',
            'timestamp' => TestVectors::TIMESTAMP,
            'secret' => TestVectors::SECRET,
            'signature' => Signer::signRaw($target, TestVectors::TIMESTAMP, TestVectors::SECRET),
        ],
        'catalogue_version' => $version,
        'catalogue_errors' => Indicators::catalogueErrors($datasets),
        'cells' => array_merge(...array_map(fn (array $d) => array_merge(...array_map(fn (array $i) => [$d['code'].'/'.$i['code'] => Indicators::cells($i['disaggregation'], $i['breakdown'] ?? null)], $d['indicators'])), $datasets)),
        'response_canonical_json' => $catalogueBody,
        'response' => json_decode($catalogueBody, true),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");

    if (Indicators::catalogueErrors($datasets) !== []) {
        fwrite(STDERR, "CATALOGUE $name IS INVALID:\n  ".implode("\n  ", Indicators::catalogueErrors($datasets))."\n");
        exit(1);
    }

    printf("%-22s %s\n", $name, $version);
};
$writeCatalogue('indicators-catalogue', 'GET /api/v1/indicators: the signed request and the catalogue it returns (1.6). health-indicators.json was filled against this catalogue_version.', $indicatorCatalogue, $catalogueVersion);
$rulesCatalogue = [
    [
        'code' => 'RMA2-RULES', 'name_en' => 'RMA lines counted from records (sample)', 'name_fr' => 'Lignes du RMA comptées depuis les dossiers (extrait)', 'period_type' => 'monthly',
        'indicators' => [
            ['code' => 'III.N14', 'name_en' => 'Newborns referred', 'name_fr' => 'Nouveau-nés référés', 'section_en' => 'Newborns', 'section_fr' => 'Nouveau-nés', 'value_type' => 'integer', 'disaggregation' => 'none',
                'rule' => ['rule_version' => 2, 'kind' => 'referrals_out', 'who' => ['age_to' => [28, 'd']]]],
            ['code' => 'III.07.1', 'name_en' => 'IPTp1 given', 'name_fr' => 'TPIp1 administré', 'section_en' => 'Antenatal care', 'section_fr' => 'Consultations prénatales', 'value_type' => 'integer', 'disaggregation' => 'none',
                'rule' => ['rule_version' => 2, 'kind' => 'dispensing', 'product_tag' => 'sp_iptp', 'measure' => 'patients', 'dose' => '1', 'who' => ['pregnant' => true]]],
            ['code' => 'III.04', 'name_en' => 'Antenatal visits in the third trimester', 'name_fr' => 'CPN au troisième trimestre', 'section_en' => 'Antenatal care', 'section_fr' => 'Consultations prénatales', 'value_type' => 'integer', 'disaggregation' => 'none',
                'rule' => ['rule_version' => 2, 'kind' => 'antenatal_visits', 'visit' => 'all', 'from_weeks' => 28]],
            ['code' => 'VI.05', 'name_en' => 'Anaemia detected (Hb under 9 g/dl)', 'name_fr' => 'Anémie dépistée (Hb inférieure à 9 g/dl)', 'section_en' => 'Laboratory', 'section_fr' => 'Laboratoire', 'value_type' => 'integer', 'disaggregation' => 'none',
                'rule' => ['rule_version' => 2, 'kind' => 'lab_tests', 'test_tag' => 'hb', 'result' => 'any', 'value_below' => '9', 'who' => ['pregnant' => true]]],
            ['code' => 'V3.15', 'name_en' => 'Microscopy positive for P. falciparum', 'name_fr' => 'Goutte épaisse positive à P. falciparum', 'section_en' => 'Malaria', 'section_fr' => 'Paludisme', 'value_type' => 'integer', 'disaggregation' => 'none',
                'rule' => ['rule_version' => 2, 'kind' => 'lab_tests', 'test_tag' => 'malaria_microscopy', 'result' => 'positive', 'species' => 'pf']],
            ['code' => 'V3.08', 'name_en' => 'Malaria treated free of charge', 'name_fr' => 'Paludisme traité gratuitement', 'section_en' => 'Malaria', 'section_fr' => 'Paludisme', 'value_type' => 'integer', 'disaggregation' => 'none',
                'rule' => ['rule_version' => 2, 'kind' => 'dispensing', 'product_tag' => 'act', 'measure' => 'patients', 'free' => true]],
        ],
    ],
];
$writeCatalogue('rules-catalogue', 'GET /api/v1/indicators (1.8): rules using the parameters that came in 1.8 (who, value_below, species, from_weeks, dose, free), served to an institution at 1.8 or later. Reports are unchanged.', $rulesCatalogue, Indicators::catalogueVersion($rulesCatalogue));
$sumsCatalogue = [
    [
        'code' => 'RMA2-SUMS', 'name_en' => 'RMA lines that add up rules (sample)', 'name_fr' => 'Lignes du RMA qui additionnent des règles (extrait)', 'period_type' => 'monthly',
        'indicators' => [
            ['code' => 'V3.01', 'name_en' => 'Suspected malaria: tested, plus diagnosed without a test', 'name_fr' => 'Paludisme suspect : testés, plus diagnostiqués sans test', 'section_en' => 'Malaria', 'section_fr' => 'Paludisme', 'value_type' => 'integer', 'disaggregation' => 'sex',
                'rule' => ['rule_version' => 2, 'kind' => 'sum', 'of' => [
                    ['rule_version' => 2, 'kind' => 'lab_tests', 'test_tag' => 'malaria_test', 'result' => 'any', 'measure' => 'patients'],
                    ['rule_version' => 2, 'kind' => 'diagnosis', 'icd10_prefixes' => ['B50', 'B51', 'B52', 'B53', 'B54'], 'case' => 'all', 'setting' => 'any', 'test_tag' => 'malaria_test', 'tested' => 'no'],
                ]]],
            ['code' => 'V3.04', 'name_en' => 'Malaria treated without a test', 'name_fr' => 'Paludisme traité sans test', 'section_en' => 'Malaria', 'section_fr' => 'Paludisme', 'value_type' => 'integer', 'disaggregation' => 'none',
                'rule' => ['rule_version' => 2, 'kind' => 'diagnosis', 'icd10_prefixes' => ['B50', 'B51', 'B52', 'B53', 'B54'], 'case' => 'new', 'test_tag' => 'malaria_test', 'tested' => 'no']],
        ],
    ],
];
$writeCatalogue('sums-catalogue', 'GET /api/v1/indicators (1.9): a "sum" line (each part a full rule, added up cell by cell) and a diagnosis counted only without a test, served to an institution at 1.9 or later. Reports are unchanged.', $sumsCatalogue, Indicators::catalogueVersion($sumsCatalogue));
$writeCatalogue('rma-indicators-catalogue', 'GET /api/v1/indicators (1.7): a catalogue with custom breakdowns, an option and a quarterly line, served to an institution at 1.7 or later. "cells" lists every cell each indicator has, in order. rma-indicators.json was filled against it.', $rmaCatalogue, $rmaVersion);

file_put_contents($out.'/index.json', json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

echo "\n".count($fixtures)." fixtures written to fixtures/\n";
