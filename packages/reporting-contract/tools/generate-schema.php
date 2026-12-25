<?php

declare(strict_types=1);

/**
 * Regenerates schema/report.v1.json.
 *
 * Run:  php tools/generate-schema.php
 *
 * The schema is GENERATED from Capability::blocks(), the same source of truth
 * the Validator uses. Hand-maintaining both would guarantee they drift, and a
 * schema that disagrees with the validator is worse than no schema: it tells an
 * implementer their payload is fine when the server will refuse it.
 *
 * The schema exists mainly for implementers outside PHP and for tooling. PHP
 * clients should use the Validator, which also produces the semantic warnings
 * (unbalanced ledger, ageing that does not sum) that a schema cannot express.
 */

foreach (['ContractVersion', 'Capability', 'Exceptions/ContractException', 'Exceptions/InvalidAmountException', 'Exceptions/CapabilityMismatchException', 'Money', 'Canonical', 'Validator', 'PayloadBuilder', 'Indicators'] as $class) {
    require __DIR__.'/../src/'.$class.'.php';
}

use EdutrustPay\Contract\Capability;
use EdutrustPay\Contract\ContractVersion;

/** A money amount on the wire: a decimal string, never a JSON number. */
$money = [
    'type' => 'string',
    'pattern' => '^-?(0|[1-9][0-9]*)\\.[0-9]{2}$',
    'description' => 'A decimal string such as "4200000.00". NEVER a JSON number: float encoding is not reproducible across PHP versions and would break the payload signature.',
];

$rate = [
    'type' => 'string',
    'pattern' => '^(0(\\.[0-9]{1,4})?|1(\\.0{1,4})?)$',
    'description' => 'A decimal string between "0" and "1", e.g. "0.50". Never a float.',
];

$ageing = [
    'type' => 'object',
    'required' => ['0_30', '31_60', '61_90', '90_plus'],
    'additionalProperties' => false,
    'properties' => [
        '0_30' => $money,
        '31_60' => $money,
        '61_90' => $money,
        '90_plus' => $money,
    ],
];

$ageingBlock = [
    'type' => 'object',
    'required' => ['total', 'ageing'],
    'additionalProperties' => false,
    'properties' => ['total' => $money, 'ageing' => $ageing],
];

/*
 * A map keyed by two-digit OHADA group.
 *
 * Expressed as patternProperties + additionalProperties:false rather than the
 * more obvious propertyNames, because propertyNames is widely unimplemented —
 * opis/json-schema ignores it entirely, and so a schema relying on it would
 * accept a one-digit group while appearing to forbid it. This formulation says
 * the same thing and is enforced by every validator worth using: keys matching
 * two digits must be money, and no other key is permitted at all.
 *
 * propertyNames is kept alongside for validators that do implement it.
 */
$groupMap = [
    'type' => 'object',
    'description' => 'Keyed by two-digit OHADA group. Consolidation happens at OHADA class/group level so no institution has to adopt anyone else\'s chart of accounts. An empty month is {} — never [].',
    'propertyNames' => ['pattern' => '^[0-9]{2}$'],
    'patternProperties' => ['^[0-9]{2}$' => $money],
    'additionalProperties' => false,
];

$financial = [
    'type' => 'object',
    'additionalProperties' => false,
    'properties' => [
        'income_by_group' => $groupMap,
        'expenditure_by_group' => $groupMap,
        'group_names' => [
            'type' => 'object',
            'description' => 'Since 1.2. The institution\'s own name for each of its income and spending groups, from its own chart of accounts, whether or not the group has an amount this month: closed months are never filed again, so this is how earlier months get their names. Optional: absent means unnamed.',
            'propertyNames' => ['pattern' => '^[0-9]{2}$'],
            'patternProperties' => ['^[0-9]{2}$' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 120]],
            'additionalProperties' => false,
        ],
        'surplus_deficit' => $money,
        'cash' => [
            'type' => 'object',
            'required' => ['opening', 'movement', 'closing'],
            'additionalProperties' => false,
            'properties' => ['opening' => $money, 'movement' => $money, 'closing' => $money],
        ],
        'control' => [
            'type' => 'object',
            'description' => 'Control totals, so the console can verify the ledger balances itself rather than trusting a summary. An unbalanced set is ACCEPTED and raises a finding — it is never rejected at ingest.',
            'required' => ['total_debits', 'total_credits', 'journal_entry_count', 'unposted_count'],
            'additionalProperties' => false,
            'properties' => [
                'total_debits' => $money,
                'total_credits' => $money,
                'journal_entry_count' => ['type' => 'integer', 'minimum' => 0],
                'unposted_count' => ['type' => 'integer', 'minimum' => 0],
            ],
        ],
        'receivables' => $ageingBlock,
        'payables' => $ageingBlock,
        'budget' => [
            'type' => 'object',
            'required' => ['budgeted', 'actual'],
            'additionalProperties' => false,
            'properties' => ['budgeted' => $money, 'actual' => $money],
        ],
        'payroll' => [
            'type' => 'object',
            'required' => ['staff_cost', 'statutory_liabilities'],
            'additionalProperties' => false,
            'properties' => ['staff_cost' => $money, 'statutory_liabilities' => $money],
        ],
        'bank_recon' => [
            'type' => 'object',
            'description' => 'Reconciliation against a source the bursar does not author — the highest-value control in the platform.',
            'required' => ['statement_closing', 'ledger_closing', 'divergence', 'statement_ref'],
            'additionalProperties' => false,
            'properties' => [
                'statement_closing' => $money,
                'ledger_closing' => $money,
                'divergence' => $money,
                'statement_ref' => ['type' => 'string', 'minLength' => 1],
            ],
        ],
        'insurance' => [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['insurers'],
            'description' => 'Since 1.5. Claims on insurers, one row per insurer. Outstanding is at month end and its ages add up to it.',
            'properties' => [
                'insurers' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['name', 'billed', 'submitted', 'paid', 'refused', 'outstanding', 'ageing'],
                        'properties' => [
                            'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 120],
                            'billed' => $money,
                            'submitted' => $money,
                            'paid' => $money,
                            'refused' => $money,
                            'outstanding' => $money,
                            'ageing' => $ageing,
                        ],
                    ],
                ],
            ],
        ],
    ],
];

/** A class, session, name, number, department or post. */
$text = ['type' => 'string', 'minLength' => 1, 'maxLength' => 120];
$textOrNull = ['type' => ['string', 'null'], 'minLength' => 1, 'maxLength' => 120, 'description' => 'null when the school has not recorded it.'];
$staffCount = [
    'type' => 'array',
    'items' => [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['name', 'staff'],
        'properties' => ['name' => $textOrNull, 'staff' => ['type' => 'integer', 'minimum' => 0]],
    ],
];

$operational = [
    'type' => 'object',
    'additionalProperties' => false,
    'properties' => [
        'enrolment' => ['type' => 'integer', 'minimum' => 0],
        'expected_fees' => array_merge($money, [
            'description' => 'Enrolment multiplied by the fee structure the BODY set — not a figure the institution chose. Compared against collected, it turns "do we trust this report" into arithmetic.',
        ]),
        'collected' => $money,
        'collection_rate' => $rate,
        'fees_charged' => [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['session', 'rows'],
            'description' => 'What is actually being charged, per class and fee. No student is named.',
            'properties' => [
                'session' => ['type' => 'string', 'minLength' => 1],
                'rows' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['level', 'category', 'amount', 'students'],
                        'properties' => [
                            'level' => ['type' => 'string', 'minLength' => 1],
                            'category' => ['type' => 'string', 'minLength' => 1],
                            'amount' => $money,
                            'students' => ['type' => 'integer', 'minimum' => 0],
                        ],
                    ],
                ],
            ],
        ],
        'cash_share' => array_merge($rate, [
            'description' => 'Proportion taken as physical cash. The exposure measure for interception.',
        ]),
        'students' => [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['session', 'total', 'by_class'],
            'description' => 'Since 1.3. How many students the institution has in the session the month falls in, class by class. No student is named.',
            'properties' => [
                'session' => $text,
                'total' => ['type' => 'integer', 'minimum' => 0],
                'by_class' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['level', 'students'],
                        'properties' => [
                            'level' => $text,
                            'students' => ['type' => 'integer', 'minimum' => 0],
                        ],
                    ],
                ],
            ],
        ],
        'staff' => [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['total', 'by_department', 'by_designation', 'people'],
            'description' => 'Since 1.3. The staff on the books at the end of the month: number, name, department and post. Never pay.',
            'properties' => [
                'total' => ['type' => 'integer', 'minimum' => 0],
                'by_department' => $staffCount,
                'by_designation' => $staffCount,
                'people' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['name', 'number', 'department', 'designation'],
                        'properties' => [
                            'name' => $text,
                            'number' => $textOrNull,
                            'department' => $textOrNull,
                            'designation' => $textOrNull,
                        ],
                    ],
                ],
            ],
        ],
        'health_activity' => [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => array_merge(\EdutrustPay\Contract\PayloadBuilder::HEALTH_COUNTS, ['top_diagnoses', 'notifiable']),
            'description' => 'Since 1.5. A health facility\'s month of patients, counts only. beds is beds in service at month end; bed_days the nights patients spent in them. No patient is named.',
            'properties' => array_merge(
                array_fill_keys(\EdutrustPay\Contract\PayloadBuilder::HEALTH_COUNTS, ['type' => 'integer', 'minimum' => 0]),
                [
                    'top_diagnoses' => [
                        'type' => 'array',
                        'maxItems' => 10,
                        'description' => 'Up to ten diagnoses by ICD-10 code. A count under 5 is sent as fewer_than_5 with cases null, never as the number.',
                        'items' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'required' => ['code', 'name', 'cases', 'fewer_than_5'],
                            'properties' => [
                                'code' => ['type' => 'string', 'pattern' => '^[A-Z][0-9]{2}(\\.[0-9A-Z]{1,4})?$'],
                                'name' => $text,
                                'cases' => ['type' => ['integer', 'null'], 'minimum' => 5],
                                'fewer_than_5' => ['type' => 'boolean'],
                            ],
                        ],
                    ],
                    'notifiable' => [
                        'type' => 'array',
                        'description' => 'Every notifiable disease seen in the month, with its exact number of cases.',
                        'items' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'required' => ['disease', 'cases'],
                            'properties' => ['disease' => $text, 'cases' => ['type' => 'integer', 'minimum' => 1]],
                        ],
                    ],
                ]
            ),
        ],
        'daily' => [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['parts', 'days'],
            'description' => 'Since 1.10. The month day by day: only days of this month that have ENDED, in order, each once. Every day carries exactly the parts named: money (money_in, money_out), patients (the counts below and notifiable diseases, exactly), stock (essential drugs out at the close of the day). A day left out was not sent; a day of zeros had nothing.',
            'properties' => [
                'parts' => ['type' => 'array', 'minItems' => 1, 'uniqueItems' => true, 'items' => ['enum' => \EdutrustPay\Contract\PayloadBuilder::DAILY_PARTS]],
                'days' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['date'],
                        'properties' => array_merge(
                            ['date' => ['type' => 'string', 'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}$'], 'money_in' => $money, 'money_out' => $money],
                            array_fill_keys(\EdutrustPay\Contract\PayloadBuilder::DAILY_PATIENT_COUNTS, ['type' => 'integer', 'minimum' => 0]),
                            [
                                'notifiable' => [
                                    'type' => 'array',
                                    'items' => [
                                        'type' => 'object',
                                        'additionalProperties' => false,
                                        'required' => ['disease', 'cases'],
                                        'properties' => ['disease' => $text, 'cases' => ['type' => 'integer', 'minimum' => 1]],
                                    ],
                                ],
                                'out_of_stock' => ['type' => 'array', 'items' => $text],
                            ]
                        ),
                    ],
                ],
            ],
        ],
        'pharmacy' => [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['stock_value', 'expired', 'expiring_90_days', 'adjustment_losses', 'out_of_stock'],
            'description' => 'Since 1.5. The pharmacy at month end. out_of_stock names the essential drugs with none left.',
            'properties' => [
                'stock_value' => $money,
                'expired' => $money,
                'expiring_90_days' => $money,
                'adjustment_losses' => $money,
                'out_of_stock' => ['type' => 'array', 'items' => $text],
            ],
        ],
        'indicators' => [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['catalogue_version', 'datasets'],
            'description' => 'Since 1.6. Values of the indicators the body assigned, dataset by dataset, against the catalogue version they were filled with. Missing is null with a reason, never zero. A breakdown has every cell of one disaggregation and adds up to the value. Since 1.7: custom breakdowns, option values, and quarterly lines sent only in a quarter\'s last month.',
            'properties' => [
                'catalogue_version' => ['type' => 'string', 'pattern' => '^sha256:[0-9a-f]{64}$'],
                'datasets' => [
                    'type' => 'object',
                    'additionalProperties' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['status', 'values'],
                        'properties' => [
                            'status' => ['enum' => ['complete', 'partial']],
                            'values' => [
                                'type' => 'object',
                                'additionalProperties' => [
                                    'type' => 'object',
                                    'additionalProperties' => false,
                                    'required' => ['value', 'by', 'reason', 'source'],
                                    'properties' => [
                                        'value' => ['oneOf' => [['type' => 'integer', 'minimum' => 0], ['type' => 'string', 'pattern' => '^(0|[1-9][0-9]*)(\\.[0-9]{1,6})?$'], ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_]{0,31}$', 'description' => 'Since 1.7: an option code.'], ['type' => 'null']]],
                                        'by' => ['type' => ['object', 'null'], 'description' => 'Keys: m|f|x, lt1|1_4|5_14|15_24|25_59|60p|unknown, or both as m.lt1. Since 1.7 also the indicator\'s own cells (sex.age_group.pregnancy, such as f.15_24y.p), as its catalogue lists them.'],
                                        'reason' => ['enum' => [null, 'not_recorded', 'not_applicable']],
                                        'source' => ['enum' => ['auto', 'manual']],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
        'health_controls' => [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['cash_shortfalls', 'voided_receipts', 'discounts', 'unpaid_emergencies', 'after_hours_files'],
            'description' => 'Since 1.5. Cash and billing controls of a health facility for the month.',
            'properties' => array_merge(
                array_fill_keys(\EdutrustPay\Contract\PayloadBuilder::HEALTH_CONTROL_PAIRS, [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['count', 'value'],
                    'properties' => ['count' => ['type' => 'integer', 'minimum' => 0], 'value' => $money],
                ]),
                ['after_hours_files' => ['type' => 'integer', 'minimum' => 0]]
            ),
        ],
        'fees' => [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['session', 'expected', 'collected', 'owed', 'overpaid', 'students', 'rows'],
            'description' => 'Since 1.4. The fee position for the academic year the month falls in, as at the end of the month. Owed and overpaid are worked out fee by fee before summing; on every row and in total, expected - collected = owed - overpaid. No student is named.',
            'properties' => [
                'session' => $text,
                'expected' => array_merge($money, ['description' => 'Billed for the year by month end, net of discounts and fines.']),
                'collected' => array_merge($money, ['description' => 'Paid against those fees by month end.']),
                'owed' => array_merge($money, ['description' => 'Still to pay, fee by fee.']),
                'overpaid' => array_merge($money, ['description' => 'Paid beyond a fee, fee by fee.']),
                'students' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['paid', 'part_paid', 'not_paid', 'not_charged'],
                    'description' => 'Students, not fees: owes nothing for the year; has paid some; owes and has paid nothing; enrolled with no fee at all.',
                    'properties' => [
                        'paid' => ['type' => 'integer', 'minimum' => 0],
                        'part_paid' => ['type' => 'integer', 'minimum' => 0],
                        'not_paid' => ['type' => 'integer', 'minimum' => 0],
                        'not_charged' => ['type' => 'integer', 'minimum' => 0],
                    ],
                ],
                'rows' => [
                    'type' => 'array',
                    'description' => 'One row per class and fee, the same class names as students and fees_charged.',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['level', 'category', 'expected', 'collected', 'owed', 'overpaid'],
                        'properties' => [
                            'level' => $text,
                            'category' => $text,
                            'expected' => $money,
                            'collected' => $money,
                            'owed' => $money,
                            'overpaid' => $money,
                        ],
                    ],
                ],
            ],
        ],
    ],
];

$integrity = [
    'type' => 'object',
    'required' => ['ledger_hash', 'audit_events', 'reversals', 'backdated_entries'],
    'additionalProperties' => false,
    'properties' => [
        'ledger_hash' => [
            'type' => 'string',
            'pattern' => '^sha256:[0-9a-f]{64}$',
            'description' => 'Hash over the period\'s journal lines, so the console can tell that a period\'s underlying detail changed even when its totals did not.',
        ],
        'audit_events' => ['type' => 'integer', 'minimum' => 0],
        'reversals' => ['type' => 'integer', 'minimum' => 0],
        'backdated_entries' => [
            'type' => 'integer',
            'minimum' => 0,
            'description' => 'Entries whose entry date precedes the date they were created, EXCLUDING reversals. Reversals are legitimately dated to the original entry when its period is still open, so counting them here would make the finding fire constantly on correct behaviour.',
        ],
    ],
];

/*
 * The capability coupling, expressed as if/then pairs generated from
 * Capability::blocks(). Both directions: declaring a capability requires its
 * blocks, and omitting it forbids them.
 */
$coupling = [];

foreach (Capability::blocks() as $capability => $blocks) {
    $declared = ['properties' => ['capabilities' => ['contains' => ['const' => $capability]]]];

    $requireBlocks = [];
    $forbidBlocks = [];

    foreach ($blocks as $block) {
        $parts = explode('.', $block);

        if (count($parts) === 1) {
            $requireBlocks['required'] = array_merge($requireBlocks['required'] ?? [], [$parts[0]]);
            $forbidBlocks['properties'][$parts[0]] = false;

            continue;
        }

        [$section, $key] = $parts;
        $requireBlocks['properties'][$section]['required'] = array_merge(
            $requireBlocks['properties'][$section]['required'] ?? [],
            [$key]
        );
        $requireBlocks['required'] = array_values(array_unique(array_merge($requireBlocks['required'] ?? [], [$section])));
        $forbidBlocks['properties'][$section]['properties'][$key] = false;
    }

    $coupling[] = [
        'title' => sprintf('Capability "%s" is declared if and only if its figures are present.', $capability),
        'if' => $declared,
        'then' => $requireBlocks,
        'else' => $forbidBlocks,
    ];
}

$schema = [
    '$schema' => 'http://json-schema.org/draft-07/schema#',
    '$id' => 'https://edutrustpay.local/schema/report.v'.ContractVersion::CURRENT.'.json',
    'title' => 'EdutrustPay Reporting Contract v'.ContractVersion::CURRENT,
    'description' => implode(' ', [
        'A single institution\'s figures for a single CALENDAR MONTH.',
        'The unit is always the calendar month, never a fiscal year: paxhitestbed runs January-December while the schools run July-June, so a body holds both and the console assembles any fiscal year from months.',
        'A capability absent from "capabilities" means CANNOT REPORT; a figure present with value 0 means GENUINELY ZERO. These are different facts and must never be conflated.',
    ]),
    'type' => 'object',
    'required' => ['contract_version', 'institution_ref', 'period', 'status', 'sequence', 'generated_at', 'currency', 'capabilities'],
    'additionalProperties' => false,
    'properties' => [
        'contract_version' => ['type' => 'string', 'enum' => ContractVersion::SUPPORTED],
        'institution_ref' => ['type' => 'string', 'minLength' => 1],
        'period' => [
            'type' => 'string',
            'pattern' => '^[0-9]{4}-(0[1-9]|1[0-2])$',
            'description' => 'Calendar month, "YYYY-MM". Never a fiscal year.',
        ],
        'status' => [
            'type' => 'string',
            'enum' => ['provisional', 'final'],
            'description' => 'A month may be reported while still open (provisional) and again when closed (final). Restating a FINAL period is a control event.',
        ],
        'sequence' => [
            'type' => 'integer',
            'minimum' => 1,
            'description' => 'Increments per (institution, period). A higher sequence supersedes; the prior version is retained, never overwritten.',
        ],
        'generated_at' => ['type' => 'string', 'format' => 'date-time'],
        'currency' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$'],
        'capabilities' => [
            'type' => 'array',
            'minItems' => 1,
            'uniqueItems' => true,
            'items' => ['type' => 'string', 'enum' => Capability::all()],
            'description' => 'What this institution can report. Omission means cannot report. An institution with nothing new to say sends a heartbeat, not an empty report.',
        ],
        'financial' => $financial,
        'operational' => $operational,
        'integrity' => $integrity,
    ],
    'allOf' => $coupling,
];

file_put_contents(
    __DIR__.'/../schema/report.v'.ContractVersion::CURRENT.'.json',
    json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n"
);

echo 'Wrote schema/report.v'.ContractVersion::CURRENT.".json\n";
echo count($coupling)." capability coupling rules generated from Capability::blocks()\n";
