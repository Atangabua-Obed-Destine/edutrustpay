<?php

namespace App\Services;

use App\Models\Institution;
use Carbon\Carbon;

/**
 * Links out to an institution's own system, for the detail this console does
 * not hold.
 *
 * THE ARCHITECTURAL POINT. EdutrustPay receives a signed monthly summary and each
 * school's daybook lines and staff list (number, name, department and post).
 * It holds nothing else: no invoices, no receipts, no student records. So for detail beyond the daybook, the honest answer is not to
 * fetch it; it is to send them to the institution's own system, where the
 * institution's own login decides what they may see.
 *
 * THE BROWSER GOES, NOT THE SERVER. This produces a plain URL. The console
 * makes no request, holds no credential for the far end, and needs no inbound
 * access to the institution — which is the same promise the settings screen at
 * each school makes to its bursar: outbound only, nothing reaches in. A body
 * user who cannot reach that host simply cannot follow the link, and nothing
 * about the console breaks.
 *
 * WHAT IT WILL NOT DO. It never invents a URL. If an institution has no
 * recorded address the links are absent rather than broken, and a target the
 * institution's system cannot answer for is omitted rather than guessed at —
 * a dead link from an oversight platform teaches people the platform is
 * unreliable, which is expensive to undo.
 */
class DrillThroughService
{
    /**
     * What each source system can be asked for, and how to ask.
     *
     * Two shapes, and the difference is not cosmetic:
     *
     *   'month'  the screen accepts a calendar month directly
     *   'range'  the screen accepts start and end dates
     *
     * paxhitestbed's ledger reports take real dates and needed no changes. Its
     * daybook and budget sheet do NOT: the daybook takes database ids, and a
     * budget sheet's id IS its period. Both gained a thin month-addressable
     * redirect in that codebase rather than having their ids guessed at here —
     * an outside system reconstructing another system's primary keys is exactly
     * the coupling this platform exists to avoid.
     */
    private const TARGETS = [
        'paxhitestbed' => [
            'daybook' => [
                'label' => 'Daybook',
                'blurb' => 'Every cash movement in the month, itemised.',
                'path' => 'admin/daybook/month/{month}',
                'shape' => 'month',
            ],
            'budget_sheet' => [
                'label' => 'Budget sheet',
                'blurb' => 'Budgeted against actual for the year this month sits in.',
                'path' => 'admin/budget-sheet/month/{month}',
                'shape' => 'month',
            ],
            'trial_balance' => [
                'label' => 'Trial balance',
                'blurb' => 'Every account with movement in the month.',
                'path' => 'admin/general-ledger/trial-balance',
                'shape' => 'range',
            ],
            'income_statement' => [
                'label' => 'Income statement',
                'blurb' => 'The month in OHADA shape, from the source.',
                'path' => 'admin/general-ledger/income-statement',
                'shape' => 'range',
            ],
            'receivables_aging' => [
                'label' => 'Student fee ageing',
                'blurb' => 'Who owes what, by age, as at month end.',
                'path' => 'admin/accounting-reports/student-fee-aging',
                'shape' => 'as_of',
            ],
            'cash_flow' => [
                'label' => 'Cash flow',
                'blurb' => 'Movement behind the opening and closing cash figures.',
                'path' => 'admin/accounting-reports/cash-flow-statement',
                'shape' => 'range',
            ],
        ],

        'edutrustshsm' => [
            'fee_reports' => [
                'label' => 'Fee report',
                'blurb' => 'Expected against collected, by category and method.',
                'path' => 'admin/fee-reports',
                'shape' => 'none',
            ],
            'payments' => [
                'label' => 'Payments',
                'blurb' => 'Individual receipts, with the method each was paid by.',
                'path' => 'admin/payments',
                'shape' => 'none',
            ],
        ],

        // posinnova's oversight pages (posinnova 7680fd2). The endpoint recorded
        // for a hospital is https://pos.innovakickstarter.com/oversight/{business};
        // every page takes any dates, worked out by the same rules as the
        // monthly figures, and opens under a PosInnova sign-in the hospital
        // granted to that person (statistics always; patients, stock and money
        // only where the hospital ticked them).
        'posinnova' => [
            'statistics' => [
                'label' => 'Statistics: :dataset',
                'blurb' => 'Every line of the form for these dates, worked out in the hospital\'s own system.',
                'path' => 'statistics/{dataset}',
                'shape' => 'range',
                'each' => 'dataset',
            ],
            'activity' => [
                'label' => 'Patients, day by day',
                'blurb' => 'Consultations, admissions, births and deaths for each day.',
                'path' => 'activity',
                'shape' => 'range',
            ],
            'stock' => [
                'label' => 'Essential medicines',
                'blurb' => 'Stock of each essential medicine at the close of the last day.',
                'path' => 'stock',
                'shape' => 'as_of',
                'as_of' => 'date',
            ],
            'money' => [
                'label' => 'Money in and out',
                'blurb' => 'Received and paid out, day by day.',
                'path' => 'money',
                'shape' => 'range',
                'permission' => 'finance.view',
            ],
        ],
    ];

    /**
     * Every link available for this institution and month.
     *
     * @return list<object{key: string, label: string, blurb: string, url: string}>
     */
    public function for(Institution $institution, string $period): array
    {
        $month = $this->month($period);

        return $month ? $this->between($institution, $month->format('Y-m-d'), $month->copy()->endOfMonth()->format('Y-m-d'), $period) : [];
    }

    /**
     * Every link available for this institution over any dates (YYYY-MM-DD),
     * for a system whose screens take them; a month-only screen is offered
     * only when the dates are one whole month.
     *
     * @param  list<string>|null  $only  target keys to keep, in that order
     * @return list<object{key: string, label: string, blurb: string, url: string}>
     */
    public function between(Institution $institution, string $from, string $to, ?string $period = null, ?array $only = null): array
    {
        if (! $institution->endpoint) {
            return [];
        }

        $base = rtrim($institution->endpoint, '/');
        $targets = self::TARGETS[$institution->system] ?? [];
        if ($only !== null) {
            $targets = array_intersect_key($targets, array_flip($only));
        }
        $links = [];

        foreach ($targets as $key => $target) {
            if (isset($target['permission']) && ! auth()->user()?->can($target['permission'])) {
                continue;
            }
            if ($target['shape'] === 'month' && $period === null) {
                continue;
            }

            foreach ($this->expand($institution, $target) as [$label, $path]) {
                $links[] = (object) [
                    'key' => $key,
                    'label' => $label,
                    'blurb' => __($target['blurb']),
                    'url' => $this->url($base, ['path' => $path] + $target, $from, $to, $period),
                ];
            }
        }

        return $links;
    }

    /**
     * A target that stands for one screen, or one per data set the
     * institution reports.
     *
     * @return list<array{0: string, 1: string}>  label and path
     */
    private function expand(Institution $institution, array $target): array
    {
        if (($target['each'] ?? null) !== 'dataset') {
            return [[__($target['label']), $target['path']]];
        }

        return app(IndicatorService::class)->datasetsFor($institution)
            ->map(fn ($d) => [__($target['label'], ['dataset' => $d->code]), str_replace('{dataset}', rawurlencode($d->code), $target['path'])])
            ->values()->all();
    }

    public function available(Institution $institution): bool
    {
        return $institution->endpoint && (self::TARGETS[$institution->system] ?? []) !== [];
    }

    /**
     * @param  array<string, string>  $target
     */
    private function url(string $base, array $target, string $from, string $to, ?string $period): string
    {
        $path = str_replace('{month}', (string) $period, $target['path']);

        $query = match ($target['shape']) {
            'range' => ['start_date' => $from, 'end_date' => $to],
            // Ageing and stock are a position at a moment, not a movement over a window.
            'as_of' => [($target['as_of'] ?? 'as_of_date') => $to],
            default => [],
        };

        return $base.'/'.$path.($query ? '?'.http_build_query($query) : '');
    }

    private function month(string $period): ?Carbon
    {
        if (! preg_match('/^\d{4}-\d{2}$/', $period)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $period.'-01')->startOfMonth();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
