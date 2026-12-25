<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Finding;
use App\Models\Institution;
use App\Models\Role;
use App\Models\User;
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
        $this->question($this->school, 'final_restated', '2026-10', 'Not about money');
        $this->question($this->other, 'collection_gap', '2026-11', 'Somebody else\'s fees');

        $this->as('institution_liaison', $this->school);
        $this->assertSame(2, Finding::hiddenOpenCount($this->school->id));
        $this->assertSame(2, Finding::hiddenOpenCount(), 'Only his own school is counted.');
        $this->assertSame(0, Finding::hiddenOpenCount($this->other->id), 'Another school is not his to count.');

        $this->as('health_coordinator');
        $this->assertSame(3, Finding::hiddenOpenCount());

        $this->as('bursary_head');
        $this->assertSame(0, Finding::hiddenOpenCount(), 'Whoever sees the money has nothing hidden.');
    }
}
