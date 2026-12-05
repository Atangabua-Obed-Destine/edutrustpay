<?php

namespace App\Services;

use App\Models\Institution;
use App\Models\PeriodReport;
use App\Support\DayRange;
use EdutrustPay\Contract\Capability;
use EdutrustPay\Contract\Money;
use EdutrustPay\Contract\PayloadBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The days institutions send inside their monthly reports (contract 1.10),
 * read back day by day. Nothing is stored apart: the report that stands for
 * a month holds its days, and a later report for the month replaces them.
 *
 * A day an institution did not send is not a day of zeros. Every total says
 * how many institutions it comes from, as the monthly pages do.
 */
class DailyService
{
    /** The patient counts, in the order the page shows them. */
    public const COUNTS = PayloadBuilder::DAILY_PATIENT_COUNTS;

    /**
     * @param  Collection<int, Institution>  $institutions
     */
    public function load(Collection $institutions, DayRange $range): object
    {
        $days = $range->days();
        $months = array_values(array_unique(array_merge($range->months(), [now()->format('Y-m'), now()->subMonthNoOverflow()->format('Y-m')])));

        /** @var array<string, array<int, array<string, mixed>>> $byDay date, then institution id */
        $byDay = array_fill_keys($days, []);
        $parts = [];
        $lastDay = [];

        PeriodReport::query()
            ->whereIn('institution_id', $institutions->pluck('id'))
            ->whereIn('period', $months)
            ->where('is_current', true)
            ->orderBy('period')
            ->get()
            ->each(function (PeriodReport $report) use (&$byDay, &$parts, &$lastDay) {
                $payload = $report->decodedPayload();
                if (! in_array(Capability::DAILY, $payload['capabilities'] ?? [], true)) {
                    return;
                }
                $daily = $payload['operational']['daily'] ?? [];
                $parts[$report->institution_id] = array_values((array) ($daily['parts'] ?? []));
                foreach ((array) ($daily['days'] ?? []) as $day) {
                    $day = (array) $day;
                    $date = (string) ($day['date'] ?? '');
                    $lastDay[$report->institution_id] = max($lastDay[$report->institution_id] ?? '', $date);
                    if (array_key_exists($date, $byDay)) {
                        $byDay[$date][$report->institution_id] = $day;
                    }
                }
            });

        $names = $institutions->pluck('name', 'id');
        $sends = fn (string $part) => array_keys(array_filter($parts, fn ($p) => in_array($part, $p, true)));

        // Day by day: each count's total and how many sent it.
        $totals = [];
        foreach ($days as $date) {
            $sent = array_filter($byDay[$date], fn ($d) => array_key_exists('outpatients', $d));
            $row = ['date' => $date, 'from' => count($sent)];
            foreach (self::COUNTS as $key) {
                $row[$key] = $sent ? array_sum(array_map(fn ($d) => (int) $d[$key], $sent)) : null;
            }
            $money = array_filter($byDay[$date], fn ($d) => array_key_exists('money_in', $d));
            $row['money_from'] = count($money);
            $row['money_in'] = $money ? Money::sum(array_map(fn ($d) => Money::of((string) $d['money_in']), $money))->value() : null;
            $row['money_out'] = $money ? Money::sum(array_map(fn ($d) => Money::of((string) $d['money_out']), $money))->value() : null;
            $totals[$date] = $row;
        }

        // Over the whole range, institution by institution.
        $byInstitution = [];
        foreach ($institutions as $institution) {
            $mine = array_filter(array_map(fn ($date) => $byDay[$date][$institution->id] ?? null, $days));
            $row = ['institution' => $institution, 'days' => count($mine), 'last' => $lastDay[$institution->id] ?? null, 'parts' => $parts[$institution->id] ?? []];
            foreach (self::COUNTS as $key) {
                $row[$key] = in_array('patients', $row['parts'], true) && $mine ? array_sum(array_map(fn ($d) => (int) ($d[$key] ?? 0), $mine)) : null;
            }
            $withMoney = array_filter($mine, fn ($d) => array_key_exists('money_in', $d));
            $row['money_in'] = $withMoney ? Money::sum(array_map(fn ($d) => Money::of((string) $d['money_in']), $withMoney))->value() : null;
            $row['money_out'] = $withMoney ? Money::sum(array_map(fn ($d) => Money::of((string) $d['money_out']), $withMoney))->value() : null;
            $byInstitution[$institution->id] = (object) $row;
        }

        // Notifiable diseases, day by day and week by week (Monday to Sunday).
        $cases = [];
        foreach ($byDay as $date => $sent) {
            foreach ($sent as $id => $day) {
                foreach ((array) ($day['notifiable'] ?? []) as $case) {
                    $case = (array) $case;
                    $cases[] = (object) ['date' => $date, 'week' => Carbon::createFromFormat('!Y-m-d', $date)->startOfWeek(Carbon::MONDAY)->format('Y-m-d'), 'disease' => (string) $case['disease'], 'cases' => (int) $case['cases'], 'institution' => $names[$id] ?? '?', 'institution_id' => $id];
                }
            }
        }
        $weeks = collect($days)->map(fn ($d) => Carbon::createFromFormat('!Y-m-d', $d)->startOfWeek(Carbon::MONDAY)->format('Y-m-d'))->unique()->values()->all();
        $diseases = collect($cases)->groupBy('disease')->map(fn ($rows, $disease) => (object) [
            'disease' => $disease,
            'total' => $rows->sum('cases'),
            'first' => $rows->min('date'),
            'last' => $rows->max('date'),
            'weeks' => collect($weeks)->mapWithKeys(fn ($w) => [$w => $rows->where('week', $w)->sum('cases') ?: null])->all(),
            'at' => $rows->groupBy('institution')->map(fn ($r) => $r->sum('cases'))->sortDesc()->all(),
        ])->sortByDesc('last')->values();

        // Drugs out: on each institution's last day sent in the range, with
        // the day the shelf first showed empty in an unbroken run.
        $stock = [];
        foreach ($sends('stock') as $id) {
            $sentDays = array_values(array_filter($days, fn ($d) => isset($byDay[$d][$id]['out_of_stock'])));
            if ($sentDays === []) {
                continue;
            }
            $last = end($sentDays);
            $outNow = (array) $byDay[$last][$id]['out_of_stock'];
            $since = [];
            foreach ($outNow as $drug) {
                $since[$drug] = $last;
                for ($i = count($sentDays) - 2; $i >= 0 && in_array($drug, (array) $byDay[$sentDays[$i]][$id]['out_of_stock'], true); $i--) {
                    $since[$drug] = $sentDays[$i];
                }
            }
            $wasOut = collect($sentDays)->flatMap(fn ($d) => (array) $byDay[$d][$id]['out_of_stock'])->unique()->diff($outNow)->values()->all();
            $stock[$id] = (object) ['institution' => $institutions->firstWhere('id', $id), 'on' => $last, 'out' => $since, 'restocked' => $wasOut];
        }

        return (object) [
            'days' => $days,
            'weeks' => $weeks,
            'byDay' => $byDay,
            'totals' => $totals,
            'byInstitution' => $byInstitution,
            'senders' => $institutions->whereIn('id', array_keys($parts))->values(),
            'sendsPatients' => $sends('patients'),
            'sendsMoney' => $sends('money'),
            'sendsStock' => $sends('stock'),
            'diseases' => $diseases,
            'cases' => collect($cases),
            'stock' => $stock,
            'sum' => fn (string $key) => ($vals = array_filter(array_column($totals, $key), fn ($v) => $v !== null)) ? array_sum($vals) : null,
        ];
    }
}
