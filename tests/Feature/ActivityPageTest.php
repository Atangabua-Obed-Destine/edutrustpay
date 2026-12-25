<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Body;
use App\Models\Institution;
use App\Models\InstitutionCapability;
use App\Models\Role;
use App\Models\User;
use App\Support\BodyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The record of who did what is read by the people of the body it is about.
 *
 * The page read the whole table: an auditor of one diocese could see who signed
 * in, and which school's daybook was opened, in every other one.
 */
class ActivityPageTest extends TestCase
{
    use RefreshDatabase;

    private Body $bamenda;

    private Body $deanery;

    private Body $buea;

    protected function setUp(): void
    {
        parent::setUp();
        BodyContext::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->bamenda = Body::create(['name' => 'Archdiocese of Bamenda', 'type' => 'archdiocese', 'sector' => 'schools']);
        $this->deanery = Body::create(['name' => 'Njinikom Deanery', 'type' => 'Deanery', 'parent_body_id' => $this->bamenda->id])->fresh();
        $this->buea = Body::create(['name' => 'Diocese of Buea', 'type' => 'diocese', 'sector' => 'schools']);
    }

    private function person(string $name, Body $body, ?Institution $only = null, string $role = 'auditor'): User
    {
        $user = User::create(['body_id' => $body->id, 'institution_id' => $only?->id, 'name' => $name, 'email' => str($name)->slug().'@example.test', 'password' => 'password', 'role' => $role]);
        $user->roles()->sync([Role::where('name', $role)->value('id')]);

        return $user;
    }

    private function school(string $name, Body $body): Institution
    {
        return Institution::withoutBodyScope()->create(['body_id' => $body->id, 'name' => $name, 'type' => 'school_secondary', 'system' => 'edutrustshsm']);
    }

    /** Written with a body when the console knew it, and without one when it did not. */
    private function opened(User $who, Institution $school, ?Body $body): void
    {
        $entry = AuditLog::log('daybook.viewed', Institution::class, $school->id, null, ['period' => '2026-10'], $body?->id);
        $entry->update(['user_id' => $who->id]);
    }

    private function as(User $user): self
    {
        $this->actingAs($user->fresh());
        BodyContext::flush();

        return $this;
    }

    public function test_a_body_reads_its_own_record_and_not_that_of_another(): void
    {
        $ours = $this->person('Our Auditor', $this->bamenda);
        $below = $this->person('Deanery Auditor', $this->deanery);
        $theirs = $this->person('Buea Auditor', $this->buea);

        $this->opened($ours, $this->school('St Bede', $this->bamenda), $this->bamenda);
        $this->opened($below, $this->school('St Jerome', $this->deanery), null);
        $this->opened($theirs, $this->school('St Joseph', $this->buea), $this->buea);
        $this->opened($theirs, Institution::withoutBodyScope()->where('name', 'St Joseph')->sole(), null);

        $page = $this->as($ours)->get(route('body.activity'))->assertOk();
        $this->assertSame(2, $page->viewData('entries')->total(), 'Theirs and that of the deanery inside it.');
        $page->assertSee('opened the daybook of St Bede for October 2026')->assertSee('opened the daybook of St Jerome for October 2026')
            ->assertDontSee('Buea Auditor');

        // Asking for somebody else's by number does not widen it.
        $this->assertSame(0, $this->get(route('body.activity', ['who' => $theirs->id]))->viewData('entries')->total());

        // A deanery reads neither the diocese's nor Buea's.
        $page = $this->as($below)->get(route('body.activity'))->assertOk()->assertDontSee('Our Auditor');
        $this->assertSame(1, $page->viewData('entries')->total());
    }

    /** What the console does by itself carries no body, so it is shown to the body whose school it is about. */
    public function test_what_the_console_did_by_itself_goes_to_the_school_it_is_about(): void
    {
        $mine = $this->school('St Bede', $this->bamenda);
        $other = $this->school('St Joseph', $this->buea);

        foreach ([$mine, $other] as $school) {
            InstitutionCapability::create(['institution_id' => $school->id, 'capability' => 'staff', 'source' => 'observed', 'declared_at' => now()]);
        }

        $this->assertSame(2, AuditLog::where('model_type', InstitutionCapability::class)->whereNull('body_id')->count());

        $entries = $this->as($this->person('Our Auditor', $this->bamenda))->get(route('body.activity', ['system' => 1]))->viewData('entries');
        $about = collect($entries->items())->where('model_type', InstitutionCapability::class)->pluck('new_values.institution_id')->all();
        $this->assertSame([$mine->id], $about);
    }

    public function test_a_person_of_one_school_reads_that_school_and_themselves(): void
    {
        $mine = $this->school('St Bede', $this->bamenda);
        $other = $this->school('St Agnes', $this->bamenda);
        $all = $this->person('Diocese Auditor', $this->bamenda);
        $one = $this->person('School Auditor', $this->bamenda, $mine);

        $this->opened($all, $mine, $this->bamenda);
        $this->opened($all, $other, $this->bamenda);

        $page = $this->as($one)->get(route('body.activity'))->assertOk()->assertDontSee('St Agnes');
        $this->assertSame(1, $page->viewData('entries')->total());
        $this->assertSame(['School Auditor'], $page->viewData('people')->pluck('name')->all());
    }
}
