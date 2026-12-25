<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Body;
use App\Models\Finding;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Models\Role;
use App\Models\User;
use App\Support\BodyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Every time the console prints is the time on the reader's wall. The database
 * keeps UTC, an hour behind Cameroon: a sign-in at eight read "07:00", and what
 * came in just after midnight carried the day before.
 */
class LocalTimesTest extends TestCase
{
    use RefreshDatabase;

    private Body $body;

    private Institution $school;

    protected function setUp(): void
    {
        parent::setUp();
        BodyContext::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->body = Body::create(['name' => 'Archdiocese', 'type' => 'archdiocese', 'sector' => 'schools']);
        $this->school = Institution::withoutBodyScope()->create(['body_id' => $this->body->id, 'name' => 'St Jerome', 'type' => 'school_secondary', 'system' => 'edutrustshsm']);
        // Half past midnight on 2 December in Douala; still the 1st in UTC.
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-01 23:30:00', 'UTC'));
    }

    private function as(string $role): User
    {
        $user = User::firstOrCreate(['email' => $role.'@example.test'], ['body_id' => $this->body->id, 'name' => ucfirst($role), 'password' => 'password', 'role' => $role]);
        $user->roles()->sync([Role::where('name', $role)->value('id')]);
        $this->actingAs($user);
        BodyContext::flush();

        return $user;
    }

    public function test_the_activity_page_reads_local_times_and_survives_an_unreadable_month(): void
    {
        $this->as('auditor');
        foreach (['2026-10', 'not-a-month', '2026-13', ''] as $period) {
            AuditLog::log('daybook.viewed', Institution::class, $this->school->id, null, ['period' => $period], $this->body->id);
        }
        AuditLog::log('indicator.entered', null, null, null, ['institution_id' => $this->school->id, 'period' => '2026-10'], $this->body->id);
        AuditLog::log('indicator.exported', null, null, null, ['period' => '2026-10'], $this->body->id);
        AuditLog::log('finding.explained', Finding::class, 1, null, ['institution_id' => $this->school->id], $this->body->id);

        $this->get(route('body.activity'))->assertOk()
            ->assertSee('2 Dec 2026, 00:30')->assertDontSee('1 Dec 2026')
            ->assertSee('opened the daybook of St Jerome for October 2026')
            ->assertSee('opened the daybook of St Jerome for not-a-month')
            ->assertSee('typed in statistics of St Jerome for October 2026')
            ->assertSee('downloaded statistics for October 2026')
            ->assertSee('answered an item to look into of St Jerome');
        $this->get(route('body.activity', ['kind' => 'downloads']))->assertOk()->assertSee('downloaded statistics')->assertDontSee('typed in statistics');
        $this->get(route('body.activity', ['kind' => 'changes']))->assertOk()->assertSee('typed in statistics')->assertSee('answered an item')->assertDontSee('downloaded statistics');
        $this->get(route('body.activity', ['kind' => 'keys']))->assertOk()->assertSee('Nothing matches what you chose above.');
    }

    public function test_what_a_page_and_a_download_print_is_the_local_time(): void
    {
        $this->as('education_secretary');
        $printed = $this->get(route('body.dashboard'))->assertOk();
        $printed->assertSee('Printed from')->assertSee('2 December 2026, 00:30')->assertDontSee('1 December 2026');

        $finding = Finding::withoutGlobalScopes()->create([
            'body_id' => $this->body->id, 'institution_id' => $this->school->id, 'rule' => 'test.closed', 'severity' => 'medium',
            'status' => Finding::EXPLAINED, 'title' => 'Late', 'explanation' => 'Test', 'period' => '2026-10',
            'first_detected_at' => now(), 'last_seen_at' => now(), 'resolved_at' => now(), 'resolution_note' => 'Seen to.',
            // A rule keeps the moment as it is stored; the page prints it by the reader's clock.
            'figures' => ['last_report_at' => '2026-10-31 23:15:00'],
        ]);
        $this->get(route('body.findings.show', $finding))->assertOk()->assertSee('1 November 2026, 00:15')->assertDontSee('2026-10-31')->assertSee('2 December 2026, 00:30')->assertDontSee('Dec 1, 2026');

        $report = PeriodReport::withoutGlobalScopes()->create([
            'body_id' => $this->body->id, 'institution_id' => $this->school->id, 'period' => '2026-11', 'status' => 'provisional', 'sequence' => 1, 'is_current' => true,
            'contract_version' => '1.5', 'capabilities' => ['ledger'], 'payload' => '{}', 'payload_hash' => str_repeat('a', 64), 'signature' => 'x', 'currency' => 'XAF',
            'generated_at' => now(), 'received_at' => now(),
        ]);
        $this->get(route('body.institutions.monthly', [$this->school, $report->period]))->assertOk()->assertSee('Sent on 2 December 2026, 00:30.')->assertDontSee('Dec 1, 2026');
    }

    /**
     * A moment is printed through local_time() and nothing else. A date that
     * has no time (a due date, the first day of a budget) is printed as it is.
     */
    public function test_no_page_or_download_prints_a_moment_as_it_is_stored(): void
    {
        $wrong = [];
        foreach ([resource_path('views'), app_path()] as $folder) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $path = str_replace('\\', '/', $file->getPathname());
                // The business pages use each shop's own zone, and what is sent to a machine stays in UTC.
                if (preg_match('#/(business|Business|BusinessService|ShopController|BranchMove|BodyAssistant|Console)[^/]*(/|$)#', $path) || str_ends_with($path, 'institutions/show.blade.php')) {
                    continue;
                }
                // toDateTimeString() is how a moment is put away in a record; it is wrong only where somebody reads it: on a page, never where a rule keeps it among its figures.
                $put = preg_match('#/views/#', $path) ? 'toDateTimeString|' : '';
                foreach (file($path) as $n => $line) {
                    if (preg_match('/(_at|_seen|now\(\)|[aA]t\(\))\??->(translatedFormat|toFormattedDateString|toDayDateTimeString|'.$put.'isoFormat|format\(\'[^\']*[GHhj])/', $line)) {
                        $wrong[] = basename($path).':'.($n + 1).' '.trim($line);
                    }
                }
            }
        }
        $this->assertSame([], $wrong);
    }
}
