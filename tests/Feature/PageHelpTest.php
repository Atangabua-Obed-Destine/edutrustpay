<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Role;
use App\Models\User;
use App\Support\BodyContext;
use App\Support\PageHelp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * "How to use this page": every text belongs to a page that exists, says
 * what the page is for, and shows on the page in the right panel's words.
 */
class PageHelpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['platform.page_help' => true]);
    }

    private function person(string $role, Body $body): User
    {
        $user = User::create(['name' => ucfirst($role), 'email' => $role.'@example.test', 'password' => 'password', 'role' => $role, 'body_id' => $body->id]);
        $user->roles()->sync([Role::where('name', $role)->value('id')]);

        return $user;
    }

    public function test_a_health_reader_never_reads_school_and_money_only_with_the_money(): void
    {
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $health = Body::create(['name' => 'Bamenda Health Services', 'type' => 'Health Services', 'sector' => 'health', 'country' => 'Cameroon', 'currency' => 'XAF', 'fiscal_year_start_month' => 1]);

        $coordinator = $this->person('health_coordinator', $health);
        $this->assertFalse($coordinator->can('finance.view'));
        $this->actingAs($coordinator);

        foreach (array_keys(PageHelp::all()) as $key) {
            [$route, $sector] = array_pad(explode('|', $key, 2), 2, null);
            if ($sector === 'schools' || str_starts_with($route, 'admin.')) {
                continue;
            }
            $text = json_encode(PageHelp::for($route, 'health'), JSON_UNESCAPED_UNICODE);
            $this->assertDoesNotMatchRegularExpression('/\\bschools?\\b/i', $text, "School wording in the health help of $route");
            // A page only people with the money may open can speak of it.
            if (in_array('permission:finance.view', Route::getRoutes()->getByName($route)->gatherMiddleware(), true)) {
                continue;
            }
            $this->assertStringNotContainsStringIgnoringCase('if you may see the money', $text, "Money promised to someone who may not see it, on $route");
        }
        $this->assertArrayNotHasKey('Refused', PageHelp::for('body.institutions.monthly', 'health')['words']);

        $treasurer = $this->person('education_secretary', $health);
        $this->assertTrue($treasurer->can('finance.view'));
        $this->actingAs($treasurer);
        $monthly = PageHelp::for('body.institutions.monthly', 'health');
        $this->assertArrayHasKey('Refused', $monthly['words']);
        $this->assertStringNotContainsStringIgnoringCase('if you may see the money', json_encode($monthly), 'Someone who may see the money is not told "if".');
    }

    public function test_every_help_text_is_for_a_real_page_and_is_complete(): void
    {
        $all = PageHelp::all();
        $this->assertGreaterThan(40, count($all));

        foreach ($all as $key => $help) {
            [$route, $sector] = array_pad(explode('|', $key, 2), 2, null);
            $this->assertTrue(Route::has($route), "Help for a page that does not exist: $key");
            $this->assertContains($sector, [null, 'health', 'schools', 'business'], "Unknown panel in $key");
            $this->assertNotEmpty($help['for'] ?? null, "$key says what the page is for");
            $this->assertNotEmpty($help['read'] ?? null, "$key says how to read the page");
            $this->assertContains('GET', Route::getRoutes()->getByName($route)->methods(), "$key is a page, not an action");
        }
    }

    public function test_the_page_shows_its_own_panels_help(): void
    {
        BodyContext::flush();
        Cache::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $health = Body::create(['name' => 'Bamenda Health Services', 'type' => 'Health Services', 'sector' => 'health', 'country' => 'Cameroon', 'currency' => 'XAF', 'fiscal_year_start_month' => 1]);
        $director = User::create(['name' => 'Director', 'email' => 'director@example.test', 'password' => 'password', 'role' => 'health_coordinator', 'body_id' => $health->id]);
        $director->roles()->sync([Role::where('name', 'health_coordinator')->value('id')]);

        $this->actingAs($director);
        $help = PageHelp::for('body.dashboard', 'health');

        $this->get(route('body.dashboard'))->assertOk()
            ->assertSee('How to use this page')
            ->assertSee('What this page is for')
            ->assertSee($help['for'])
            ->assertSee('How the whole console works');

        $this->assertNotSame($help['for'], PageHelp::for('body.dashboard', 'schools')['for'], 'Each panel has its own words for its home page.');
    }
}
