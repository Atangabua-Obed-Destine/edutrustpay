<?php

namespace Tests\Concerns;

use App\Models\Body;
use App\Models\Finding;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Models\Regulation;
use App\Models\Role;
use App\Models\User;
use App\Support\BodyContext;
use EdutrustPay\Contract\Canonical;

/**
 * Bodies, schools, people, rules, reports and questions, made in a line each,
 * for the tests of the schools console. "Today" is 15 December 2026.
 */
trait BuildsSchools
{
    protected function startSchoolsConsole(): void
    {
        BodyContext::flush();
        $this->travelTo('2026-12-15 10:00:00');
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
    }

    protected function makeBody(string $name, ?Body $parent = null, array $more = []): Body
    {
        return Body::create($more + ['name' => $name, 'parent_body_id' => $parent?->id, 'country' => 'Cameroon', 'currency' => 'XAF', 'fiscal_year_start_month' => 9])->fresh();
    }

    protected function makeSchool(Body $body, string $name, array $more = []): Institution
    {
        return Institution::withoutBodyScope()->create($more + ['body_id' => $body->id, 'name' => $name, 'type' => 'school_secondary', 'system' => 'edutrustshsm']);
    }

    protected function person(string $name, string $role, Body $body, ?Institution $only = null): User
    {
        $user = User::create(['name' => $name, 'email' => \Illuminate\Support\Str::slug($name).'@example.test', 'password' => 'password', 'role' => $role, 'body_id' => $body->id, 'institution_id' => $only?->id]);
        $user->roles()->attach(Role::where('name', $role)->firstOrFail()->id);

        return $user;
    }

    protected function as(User $user): self
    {
        $this->actingAs($user);
        BodyContext::flush();

        return $this;
    }

    /** A fee schedule of one line, Form 1 tuition at 100 000, unless told otherwise. */
    protected function schedule(Body $body, array $more = [], array $items = [['Form 1', 'Tuition', '100000.00']]): Regulation
    {
        $rule = Regulation::withoutBodyScope()->create($more + ['body_id' => $body->id, 'area' => 'fees', 'check_type' => Regulation::FEE_SCHEDULE, 'title' => 'Fees 2026/2027', 'fee_mode' => 'maximum', 'effective_from' => '2026-09-01']);

        foreach ($items as [$level, $category, $amount]) {
            $rule->feeItems()->create(['level' => $level, 'category' => $category, 'amount' => $amount]);
        }

        return $rule->load('feeItems');
    }

    /**
     * A report with what the school charges, and its fees for the year when given.
     *
     * @param  array<int, array{0: string, 1: string, 2: string, 3: int}>  $rows
     * @param  array{expected: string, collected: string, owed: string}|null  $fees
     */
    protected function sendReport(Institution $school, array $rows = [], ?array $fees = null, string $period = '2026-11'): PeriodReport
    {
        $capabilities = array_merge($rows ? ['fees_charged'] : [], $fees ? ['fees'] : []);
        $payload = Canonical::encode([
            'contract_version' => '1.4', 'capabilities' => $capabilities, 'period' => $period,
            'operational' => ['fees_charged' => ['session' => '2026/2027', 'rows' => array_map(fn ($r) => ['level' => $r[0], 'category' => $r[1], 'amount' => $r[2], 'students' => $r[3]], $rows)]],
        ]);

        return PeriodReport::withoutBodyScope()->create([
            'institution_id' => $school->id, 'body_id' => $school->body_id, 'period' => $period, 'sequence' => 1, 'status' => 'final', 'is_current' => true,
            'contract_version' => '1.4', 'currency' => 'XAF', 'capabilities' => $capabilities, 'payload' => $payload, 'payload_hash' => hash('sha256', $payload),
            'signature' => str_repeat('a', 64), 'key_id' => 'etp_test', 'generated_at' => now(), 'received_at' => now(),
            'fees_expected' => $fees['expected'] ?? null, 'fees_collected' => $fees['collected'] ?? null, 'fees_owed' => $fees['owed'] ?? null, 'fee_session' => $fees ? '2026/2027' : null,
        ]);
    }

    protected function question(Institution $school, string $rule = 'cash_share_high', string $period = '2026-11', array $more = []): Finding
    {
        return Finding::withoutBodyScope()->create($more + [
            'body_id' => $school->body_id, 'institution_id' => $school->id, 'period' => $period, 'rule' => $rule, 'severity' => 'medium',
            'title' => 'Question of '.$period, 'explanation' => 'Because.', 'figures' => [], 'status' => Finding::OPEN,
            'first_detected_at' => now(), 'last_seen_at' => now(), 'occurrences' => 1,
        ]);
    }
}
