<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Finding;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Models\Role;
use App\Models\User;
use App\Services\ActivityService;
use App\Support\Ai\BodyAssistant;
use App\Support\BodyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Questions about money are hidden from whoever may not see the money. The
 * console says how many it hides; it never lets that read as "all is well".
 */
class HiddenQuestionsTest extends TestCase
{
    use RefreshDatabase;

    private Body $body;

    private Institution $school;

    private Institution $other;

    protected function setUp(): void
    {
        parent::setUp();
        BodyContext::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->body = Body::create(['name' => 'Archdiocese of Bamenda', 'type' => 'archdiocese']);
        $this->school = $this->school('St Jerome');
        $this->other = $this->school('PAXHI');
    }

    private function school(string $name): Institution
    {
        return Institution::withoutBodyScope()->create(['body_id' => $this->body->id, 'name' => $name, 'type' => 'school_secondary', 'system' => 'edutrustshsm']);
    }

    private function question(Institution $school, string $rule, ?string $period, string $title, string $status = Finding::OPEN): Finding
    {
        return Finding::withoutBodyScope()->create([
            'body_id' => $school->body_id, 'institution_id' => $school->id, 'period' => $period, 'rule' => $rule, 'severity' => 'medium',
            'title' => $title, 'explanation' => 'Because.', 'figures' => [], 'status' => $status, 'first_detected_at' => now(), 'last_seen_at' => now(), 'occurrences' => 1,
        ]);
    }

    private function as(string $role, ?Institution $only = null): User
    {
        $user = User::create(['body_id' => $this->body->id, 'institution_id' => $only?->id, 'name' => 'X', 'email' => $role.'@example.test', 'password' => 'password', 'role' => $role]);
        $user->roles()->sync([Role::where('name', $role)->value('id')]);
        $this->actingAs($user);
        BodyContext::flush();

        return $user;
    }

    public function test_the_hidden_questions_are_counted_as_the_pages_list_them(): void
    {
        // The same kind of question in two months is one line on every page.
        $this->question($this->school, 'cash_share_high', '2026-10', 'Cash in October');
        $this->question($this->school, 'cash_share_high', '2026-11', 'Cash in November');
        $this->question($this->school, 'collection_gap', '2026-11', 'Fees behind');
        $this->question($this->school, 'unbalanced_ledger', '2026-09', 'Answered already', Finding::ACCEPTED);
        $this->question($this->school, 'final_restated', '2026-10', 'The surplus moved');
        $this->question($this->school, 'not_reporting', null, 'Not about money');
        $this->question($this->other, 'collection_gap', '2026-11', 'Somebody else\'s fees');

        $this->as('institution_liaison', $this->school);
        $this->assertSame(3, Finding::hiddenOpenCount($this->school->id));
        $this->assertSame(3, Finding::hiddenOpenCount(), 'Only his own school is counted.');
        $this->assertSame(0, Finding::hiddenOpenCount($this->other->id), 'Another school is not his to count.');

        $this->as('health_coordinator');
        $this->assertSame(4, Finding::hiddenOpenCount());

        $this->as('bursary_head');
        $this->assertSame(0, Finding::hiddenOpenCount(), 'Whoever sees the money has nothing hidden.');
    }

    /** "The surplus moved from ... to ..." is money, wherever the question is read. */
    public function test_a_changed_month_and_its_amounts_are_kept_from_whoever_may_not_see_the_money(): void
    {
        $this->travelTo('2026-12-15 10:00:00');
        $question = $this->question($this->school, 'final_restated', '2026-10', 'A closed month was refiled');
        $question->update(['severity' => 'critical', 'explanation' => 'The surplus moved from 909 067 to 2 817 400, a change of 1 908 333.', 'figures' => ['previous_surplus' => '909067.00', 'new_surplus' => '2817400.00']]);
        PeriodReport::withoutBodyScope()->forceCreate([
            'institution_id' => $this->school->id, 'body_id' => $this->body->id, 'period' => '2026-10', 'status' => 'final', 'sequence' => 1, 'is_current' => true, 'contract_version' => '1.10', 'currency' => 'XAF',
            'capabilities' => [], 'payload' => '{}', 'payload_hash' => 'h', 'signature' => 'x', 'key_id' => 'k', 'generated_at' => now(), 'received_at' => now(),
        ]);

        $pages = [route('body.findings.index'), route('body.institutions.show', $this->school), route('body.institutions.monthly', [$this->school, '2026-10']), route('body.dashboard')];

        foreach (['institution_liaison', 'health_coordinator'] as $role) {
            $user = $this->as($role, $role === 'institution_liaison' ? $this->school : null);

            foreach ($pages as $page) {
                $this->get($page)->assertOk()->assertSee('1 question about money is open')->assertDontSee('2 817 400')->assertDontSee('A closed month was refiled');
            }
            $this->get(route('body.findings.show', $question))->assertNotFound();
            $this->assertStringNotContainsString('closed month', json_encode(app(ActivityService::class)->for($user)));
            $brief = json_encode(app(BodyAssistant::class)->brief($user));
            $this->assertStringNotContainsString('2 817 400', $brief);
            $this->assertStringNotContainsString('A closed month was refiled', $brief);
        }

        $bursar = $this->as('bursary_head');
        $this->get(route('body.findings.show', $question))->assertOk()->assertSee('2 817 400');
        $this->assertStringContainsString('closed month', json_encode(app(ActivityService::class)->for($bursar)));
    }

    public function test_the_overview_of_a_health_console_does_not_say_nothing_when_it_hides_something(): void
    {
        $this->body->update(['sector' => 'health']);
        $hospital = Institution::withoutBodyScope()->create(['body_id' => $this->body->id, 'name' => 'St Blaise', 'type' => 'health', 'system' => 'posinnova']);
        $this->question($hospital, 'final_restated', '2026-10', 'A closed month was refiled');

        $this->as('health_coordinator');
        $this->get(route('body.dashboard'))->assertOk()->assertSee('1 question about money is open')->assertDontSee('Nothing at the moment.');
    }
}
