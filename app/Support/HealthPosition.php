<?php

namespace App\Support;

use App\Models\PeriodReport;
use EdutrustPay\Contract\Capability;
use EdutrustPay\Contract\Money;

/**
 * One health facility's month, read from the four health parts of its report
 * (contract 1.5): patients and activity, pharmacy, insurance claims, and cash
 * and billing controls. A part the facility does not send is null here, so a
 * page can say "doesn't send this" rather than show a zero.
 *
 * The rates a health director reads (bed occupancy, the caesarean share of
 * deliveries) are worked out here from the counts, never sent by the facility.
 */
final class HealthPosition
{
    /**
     * @param  array<string, mixed>|null  $activity
     * @param  array<string, mixed>|null  $pharmacy
     * @param  list<array<string, mixed>>|null  $insurers
     * @param  array<string, mixed>|null  $controls
     */
    private function __construct(
        public readonly string $period,
        public readonly ?array $activity,
        public readonly ?array $pharmacy,
        public readonly ?array $insurers,
        public readonly ?array $controls,
    ) {}

    public static function fromReport(?PeriodReport $report): ?self
    {
        if (! $report) {
            return null;
        }

        $declared = array_intersect(Capability::HEALTH_PARTS, (array) $report->capabilities);

        if ($declared === []) {
            return null;
        }

        $payload = $report->decodedPayload();
        $operational = $payload['operational'] ?? [];

        return new self(
            (string) $report->period,
            $report->declares(Capability::HEALTH_ACTIVITY) ? ($operational['health_activity'] ?? null) : null,
            $report->declares(Capability::PHARMACY) ? ($operational['pharmacy'] ?? null) : null,
            $report->declares(Capability::INSURANCE) ? ($payload['financial']['insurance']['insurers'] ?? []) : null,
            $report->declares(Capability::HEALTH_CONTROLS) ? ($operational['health_controls'] ?? null) : null,
        );
    }

    public function count(string $key): ?int
    {
        return isset($this->activity[$key]) ? (int) $this->activity[$key] : null;
    }

    public function outpatients(): ?int
    {
        return $this->activity ? $this->count('outpatients_new') + $this->count('outpatients_returning') : null;
    }

    public function deliveries(): ?int
    {
        return $this->activity ? $this->count('deliveries_normal') + $this->count('deliveries_caesarean') : null;
    }

    /** Nights spent in beds as a share of the nights available, in percent (share_number()). */
    public function occupancy(): int|float|null
    {
        $beds = $this->count('beds');

        if (! $beds) {
            return null;
        }

        $days = (int) date('t', (int) strtotime($this->period.'-01'));

        return share_number($this->count('bed_days') / ($beds * $days));
    }

    /** Caesareans as a share of all deliveries, in percent (share_number()). */
    public function caesareanShare(): int|float|null
    {
        $all = $this->deliveries();

        return $all ? share_number($this->count('deliveries_caesarean') / $all) : null;
    }

    /** @return list<array{code: string, name: string, cases: ?int, fewer_than_5: bool}> */
    public function diagnoses(): array
    {
        return (array) ($this->activity['top_diagnoses'] ?? []);
    }

    /** @return list<array{disease: string, cases: int}> */
    public function notifiable(): array
    {
        return (array) ($this->activity['notifiable'] ?? []);
    }

    public function pharmacyMoney(string $key): ?Money
    {
        return isset($this->pharmacy[$key]) ? Money::of((string) $this->pharmacy[$key]) : null;
    }

    /** @return list<string> */
    public function outOfStock(): array
    {
        return (array) ($this->pharmacy['out_of_stock'] ?? []);
    }

    /**
     * Every insurer's amounts added up.
     *
     * @return array{billed: Money, submitted: Money, paid: Money, refused: Money, outstanding: Money, over_90: Money}|null
     */
    public function insuranceTotals(): ?array
    {
        if ($this->insurers === null) {
            return null;
        }

        $totals = array_fill_keys(['billed', 'submitted', 'paid', 'refused', 'outstanding', 'over_90'], Money::zero());

        foreach ($this->insurers as $insurer) {
            foreach (['billed', 'submitted', 'paid', 'refused', 'outstanding'] as $key) {
                $totals[$key] = $totals[$key]->add(Money::of((string) $insurer[$key]));
            }

            $totals['over_90'] = $totals['over_90']->add(Money::of((string) ($insurer['ageing']['90_plus'] ?? '0.00')));
        }

        return $totals;
    }

    /** @return array{count: int, value: Money}|null */
    public function control(string $key): ?array
    {
        $pair = $this->controls[$key] ?? null;

        return is_array($pair) ? ['count' => (int) $pair['count'], 'value' => Money::of((string) $pair['value'])] : null;
    }

    public function afterHoursFiles(): ?int
    {
        return isset($this->controls['after_hours_files']) ? (int) $this->controls['after_hours_files'] : null;
    }
}
