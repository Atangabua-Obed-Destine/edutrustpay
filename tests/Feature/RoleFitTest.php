<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSchools;
use Tests\TestCase;

/**
 * The standard roles and permissions are shared by every kind of console. A
 * body is offered those it has a use for: no Education Secretary for the owner
 * of two shops, no Health Coordinator for a body of schools.
 */
class RoleFitTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startSchoolsConsole();
    }

    private function adminOf(string $sector): array
    {
        $body = $this->makeBody('Body of '.$sector, null, ['sector' => $sector]);

        return [$body, $this->person('Administrator of '.$sector, 'body_admin', $body)];
    }

    /** @return list<string> the roles on the Roles page, which are those offered to a new person too */
    private function roles(User $who): array
    {
        $names = $this->as($who)->get(route('body.manage.roles.index'))->assertOk()->viewData('roles')->pluck('name')->sort()->values()->all();
        $offered = $this->get(route('body.manage.users.create'))->assertOk()->viewData('roles')->pluck('name')->sort()->values()->all();
        $this->assertSame($names, $offered);

        return $names;
    }

    public function test_each_kind_of_body_is_offered_the_roles_it_has_a_use_for(): void
    {
        $this->assertSame(['auditor', 'body_admin', 'institution_liaison', 'storekeeper'], $this->roles($this->adminOf('business')[1]));
        $this->assertSame(['auditor', 'body_admin', 'bursary_head', 'education_secretary', 'institution_liaison'], $this->roles($this->adminOf('schools')[1]));
        $this->assertSame(['auditor', 'body_admin', 'bursary_head', 'health_coordinator', 'institution_liaison'], $this->roles($this->adminOf('health')[1]));
        $this->assertSame(['auditor', 'body_admin', 'bursary_head', 'education_secretary', 'health_coordinator', 'institution_liaison'], $this->roles($this->adminOf('both')[1]));
    }

    public function test_a_role_somebody_there_holds_is_listed_with_how_many_hold_it_here(): void
    {
        [$owner, $boss] = $this->adminOf('business');
        // Held in another body: nothing to this one.
        $this->person('Sr Agnes', 'education_secretary', $this->makeBody('Archdiocese'));
        $this->assertNotContains('education_secretary', $this->roles($boss));

        $manager = $this->person('Manager', 'education_secretary', $owner);
        $list = $this->as($boss)->get(route('body.manage.roles.index'))->assertOk()->assertSee('Education Secretary');
        $this->assertSame(1, $list->viewData('roles')->firstWhere('name', 'education_secretary')->users_count);
        // On the page of his roles it is ticked, so it can be taken away.
        $edit = $this->get(route('body.manage.users.edit', $manager))->assertOk();
        $this->assertContains('education_secretary', $edit->viewData('roles')->pluck('name')->all());
    }

    public function test_a_health_service_inside_a_body_of_schools_brings_its_role_with_it(): void
    {
        [$archdiocese, $admin] = $this->adminOf('schools');
        $this->makeBody('Health Service', $archdiocese, ['sector' => 'health']);

        $this->assertContains('health_coordinator', $this->roles($admin));
    }

    public function test_an_owner_is_not_offered_the_permissions_of_pages_he_does_not_have(): void
    {
        [$owner, $boss] = $this->adminOf('business');
        $form = $this->as($boss)->get(route('body.manage.roles.create'))->assertOk()
            ->assertSee('Write notes on a branch')->assertSee('Record whom to call at a branch')->assertSee('See the money: sales, profit, cash and debts')->assertSee('e.g. Shop Manager');
        $text = strtolower($form->getContent());
        foreach (['name="permissions[]" value="indicator.', 'value="compliance.', 'value="daybook.', 'value="staff.', 'value="consolidation.', ' fees', 'insurers', 'a school', 'education'] as $other) {
            $this->assertStringNotContainsString($other, $text, $other);
        }

        // The number on the list is of those that mean something here.
        $auditor = $this->get(route('body.manage.roles.index'))->assertOk();
        $auditor->assertDontSee('See whether rules are followed')->assertDontSee('View Indicator')->assertSee('One branch only: its figures');

        // One his own role already has stays on its form: saving it takes nothing away unseen.
        $role = Role::create(['body_id' => $owner->id, 'name' => 'b_own', 'display_name' => 'Shop Manager', 'is_system' => false]);
        $role->permissions()->sync(Permission::whereIn('name', ['institution.view', 'staff.view'])->pluck('id'));
        $this->get(route('body.manage.roles.edit', $role))->assertOk()->assertSee('value="staff.view"', false)->assertDontSee('value="indicator.view"', false);
        $this->put(route('body.manage.roles.update', $role), ['display_name' => 'Shop Manager', 'permissions' => ['institution.view', 'staff.view']])->assertSessionHasNoErrors();
        $this->assertTrue($role->fresh()->hasPermission('staff.view'));
    }

    public function test_the_words_of_a_permission_follow_the_kind_of_body(): void
    {
        $form = fn (string $sector) => $this->as($this->adminOf($sector)[1])->get(route('body.manage.roles.create'))->assertOk();

        $form('schools')->assertSee('Write notes on a school')->assertSee('See the money: cash, ledgers, fees and budgets')->assertDontSee('insurers')->assertSee('value="indicator.view"', false);
        $form('health')->assertSee('Write notes on a health facility')->assertSee('See the money: cash, ledgers, budgets and insurers')->assertDontSee('on a school')->assertSee('value="indicator.view"', false);
        $form('both')->assertSee('Write notes on a school or health facility')->assertSee('fees, budgets and insurers');
    }

    public function test_the_operator_sees_every_role(): void
    {
        $operator = User::create(['name' => 'Operator', 'email' => 'operator@example.test', 'password' => 'password', 'role' => 'super_admin', 'body_id' => null]);
        $this->adminOf('business');

        $this->assertCount(Role::count(), $this->as($operator)->get(route('admin.users.create'))->assertOk()->viewData('roles'));
    }

    public function test_a_role_that_is_not_offered_is_refused_when_it_is_sent_by_hand(): void
    {
        [$archdiocese, $admin] = $this->adminOf('schools');
        $role = fn (string $name) => Role::where('name', $name)->value('id');
        $send = fn (string $email, array $roles) => $this->post(route('body.manage.users.store'), ['name' => 'New person', 'email' => $email, 'body_id' => $archdiocese->id, 'role_ids' => array_map($role, $roles)]);

        $this->as($admin);
        $send('one@example.test', ['health_coordinator'])->assertSessionHasErrors(['role_ids' => 'You cannot give somebody the role Health Coordinator.']);
        $send('two@example.test', ['education_secretary', 'health_coordinator'])->assertSessionHasErrors('role_ids');
        $this->assertFalse(User::where('email', 'one@example.test')->orWhere('email', 'two@example.test')->exists());
        $send('three@example.test', ['education_secretary'])->assertSessionHasNoErrors();

        // Nor to somebody already here.
        $agnes = $this->person('Sr Agnes', 'education_secretary', $archdiocese);
        $this->as($admin)->put(route('body.manage.users.update', $agnes), ['role_ids' => [$role('health_coordinator')]])->assertSessionHasErrors('role_ids');
        $this->assertSame(['education_secretary'], $agnes->roles()->pluck('name')->all());

        // The platform operator may give any; once somebody holds it, it is offered here, and saved with the rest.
        $operator = User::create(['name' => 'Operator', 'email' => 'operator@example.test', 'password' => 'password', 'role' => 'super_admin', 'body_id' => null]);
        $this->as($operator)->put(route('admin.users.update', $agnes), ['role_ids' => [$role('education_secretary'), $role('health_coordinator')]])->assertSessionHasNoErrors();
        $this->as($admin)->put(route('body.manage.users.update', $agnes), ['role_ids' => [$role('health_coordinator')]])->assertSessionHasNoErrors();
        $this->assertSame(['health_coordinator'], $agnes->roles()->pluck('name')->all());
    }
}
