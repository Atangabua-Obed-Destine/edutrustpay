<?php

namespace App\Services;

use App\Models\PeriodReport;
use EdutrustPay\Contract\Capability;
use Illuminate\Support\Collection;

/**
 * Two versions of one school's month, figure by figure.
 *
 * A month that was sent again replaces the version before it and both are
 * kept, but "it changed" is no use to a bursar until she sees what changed.
 * Every figure of the report the console adds up or asks about is set side by
 * side. A figure one version did not carry is null and said to be, never
 * worked into a difference as if it had been nought.
 */
class VersionComparison
{
    public const MONEY = 'money';

    public const COUNT = 'count';

    public const SHARE = 'share';

    /**
     * @return list<object{title: string, rows: list<object{label: string, as: string, before: ?string, after: ?string, change: ?float, changed: bool}>}>
     */
    public function compare(PeriodReport $before, PeriodReport $after): array
    {
        $sections = [];

        foreach ($this->figures($before, $after) as $title => $rows) {
            $lines = [];

            foreach ($rows as [$label, $as, $was, $is]) {
                // Neither version carries it: nothing to compare.
                if ($was === null && $is === null) {
                    continue;
                }

                $lines[] = (object) [
                    'label' => $label,
                    'as' => $as,
                    'before' => $was,
                    'after' => $is,
                    'change' => $was === null || $is === null ? null : round((float) $is - (float) $was, 4),
                    'changed' => $was === null || $is === null || round((float) $is - (float) $was, 4) != 0.0,
                ];
            }

            if ($lines) {
                $sections[] = (object) ['title' => $title, 'rows' => $lines];
            }
        }

        return $sections;
    }

    /** How many figures differ. */
    public function changes(array $sections): int
    {
        return collect($sections)->sum(fn ($section) => collect($section->rows)->where('changed', true)->count());
    }

    /**
     * The version to set the later one against when nobody chose: the nearest
     * earlier one whose figures differ. A school sends a month again for a
     * changed name or fee list too, and those pairs would show nothing.
     *
     * @param  Collection<int, PeriodReport>  $versions
     */
    public function nearestDifferent(Collection $versions, PeriodReport $latest): ?PeriodReport
    {
        $earlier = $versions->where('sequence', '<', $latest->sequence)->sortByDesc('sequence')->values();

        return $earlier->first(fn (PeriodReport $version) => $this->changes($this->compare($version, $latest)) > 0) ?? $earlier->first();
    }

    /** @return array<string, list<array{0: string, 1: string, 2: ?string, 3: ?string}>> */
    private function figures(PeriodReport $a, PeriodReport $b): array
    {
        $words = institution_words_for($a->institution?->type);
        $column = fn (string $label, string $column, string $capability, string $as = self::MONEY) => [$label, $as, $this->value($a, $column, $capability), $this->value($b, $column, $capability)];
        $ages = fn (string $prefix, string $capability) => [
            $column(__('In all'), $prefix.'_total', $capability),
            $column(__('Up to 30 days'), $prefix.'_0_30', $capability),
            $column(__('31 to 60 days'), $prefix.'_31_60', $capability),
            $column(__('61 to 90 days'), $prefix.'_61_90', $capability),
            $column(__('Over 90 days'), $prefix.'_90_plus', $capability),
        ];

        return [
            __('Income and spending') => [
                [__('Income'), self::MONEY, $this->sum($a, 'income'), $this->sum($b, 'income')],
                [__('Spending'), self::MONEY, $this->sum($a, 'expenditure'), $this->sum($b, 'expenditure')],
                $column(__('Income less spending'), 'surplus_deficit', Capability::LEDGER),
            ],
            __('Cash') => [
                $column(__('Cash at the start of the month'), 'cash_opening', Capability::LEDGER),
                $column(__('Change in cash'), 'cash_movement', Capability::LEDGER),
                $column(__('Cash at month end'), 'cash_closing', Capability::LEDGER),
            ],
            __('Income by account class') => $this->byClass($a, $b, 'income'),
            __('Spending by account class') => $this->byClass($a, $b, 'expenditure'),
            __('Owed to the :one', $words) => $ages('receivables', Capability::RECEIVABLES),
            __('Owed by the :one', $words) => $ages('payables', Capability::PAYABLES),
            __('Fees for the school year') => [
                $column(__('Expected for the year'), 'fees_expected', Capability::FEES),
                $column(__('Collected'), 'fees_collected', Capability::FEES),
                $column(__('Still owed'), 'fees_owed', Capability::FEES),
                $column(__('Paid beyond what was charged'), 'fees_overpaid', Capability::FEES),
            ],
            __('Students and fees since the :one started using its system', $words) => [
                $column(__('Students'), 'enrolment', Capability::ENROLMENT, self::COUNT),
                $column(__('Fees billed so far'), 'expected_fees', Capability::ENROLMENT),
                $column(__('Collected so far'), 'collected', Capability::ENROLMENT),
                $column(__('Taken as physical cash'), 'cash_share', Capability::ENROLMENT, self::SHARE),
            ],
            __('Staff pay') => [
                $column(__('Paid through payroll'), 'staff_cost', Capability::PAYROLL),
                $column(__('Owed for tax and social insurance'), 'statutory_liabilities', Capability::PAYROLL),
            ],
            __('Budget') => [
                $column(__('Budgeted'), 'budgeted', Capability::BUDGET),
                $column(__('Spent'), 'budget_actual', Capability::BUDGET),
            ],
            __('Bank statement check') => [
                $column(__('The bank statement says'), 'bank_statement_closing', Capability::BANK_RECON),
                $column(__('The :one\'s books say', $words), 'bank_ledger_closing', Capability::BANK_RECON),
                $column(__('Difference'), 'bank_divergence', Capability::BANK_RECON),
            ],
            __('How the books were kept') => [
                $column(__('Entries made'), 'journal_entry_count', Capability::LEDGER, self::COUNT),
                $column(__('Entered but never posted'), 'unposted_count', Capability::LEDGER, self::COUNT),
                $column(__('Entries reversed'), 'reversals', Capability::INTEGRITY, self::COUNT),
                $column(__('Entered late'), 'backdated_entries', Capability::INTEGRITY, self::COUNT),
            ],
        ];
    }

    private function value(PeriodReport $report, string $column, string $capability): ?string
    {
        return $report->declares($capability) && $report->{$column} !== null ? (string) $report->{$column} : null;
    }

    /** Null when the version carried no ledger; a ledger with no lines in a section is a real nought. */
    private function sum(PeriodReport $report, string $section): ?string
    {
        return $report->declares(Capability::LEDGER)
            ? (string) $report->lines->where('section', $section)->sum(fn ($line) => (float) $line->amount)
            : null;
    }

    /** @return list<array{0: string, 1: string, 2: ?string, 3: ?string}> */
    private function byClass(PeriodReport $a, PeriodReport $b, string $section): array
    {
        $groups = fn (PeriodReport $report) => $report->declares(Capability::LEDGER)
            ? $report->lines->where('section', $section)->pluck('amount', 'ohada_group')
            : null;
        $was = $groups($a);
        $is = $groups($b);
        $names = ($a->group_names ?? []) + ($b->group_names ?? []);
        $codes = collect($was?->keys())->merge($is?->keys())->map(fn ($c) => (string) $c)->unique()->sort(SORT_STRING)->values();

        return $codes->map(fn (string $code) => [
            class_label($code, $names[$code] ?? null),
            self::MONEY,
            // A class a version with a ledger does not list had nothing in it.
            $was === null ? null : (string) ($was[$code] ?? '0'),
            $is === null ? null : (string) ($is[$code] ?? '0'),
        ])->all();
    }
}
