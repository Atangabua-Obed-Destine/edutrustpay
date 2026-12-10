<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Finding;
use App\Models\Institution;
use App\Models\Role;
use App\Models\User;
use App\Support\BodyContext;
use App\Support\BodyHost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Each body's own sign-in page, at its own address, and the activity bubble.
 *
 * What must hold end to end:
 *   - a body's address shows its page, in its name and the words of its sector;
 *   - only its people (and those of the bodies within it) sign in there;
 *   - the superadmin signs in on the main address only;
 *   - an address nobody has goes to the main address, a host nobody has is refused;
 *   - a session that turns up on another body's address is ended;
 *   - the bubble lists what the person may see, and nothing else.
 */
class BodyAddressTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'console.test';

    private string $covered;

    private Body $health;

    private Body $district;

    private Body $schools;

    protected function setUp(): void
    {
        parent::setUp();
        BodyContext::flush();
        BodyHost::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->covered = sys_get_temp_dir().DIRECTORY_SEPARATOR.'etp-hosts-'.uniqid();
        mkdir($this->covered);
        config([
            'app.url' => 'https://'.self::BASE,
            'platform.hosts.base' => self::BASE,
            'platform.hosts.server_ip' => '203.0.113.9',
            'platform.hosts.covered_dir' => $this->covered,
            'platform.hosts.reserved_domains' => ['innovakickstarter.com'],
        ]);

        $this->health = Body::create(['name' => 'Bamenda Health Services', 'type' => 'Health Services', 'sector' => 'health', 'subdomain' => 'bamenda-health', 'country' => 'Cameroon', 'currency' => 'XAF', 'fiscal_year_start_month' => 1]);
        $this->district = Body::create(['name' => 'Wum Health District', 'parent_body_id' => $this->health->id, 'country' => 'Cameroon', 'currency' => 'XAF', 'fiscal_year_start_month' => 1]);
        $this->schools = Body::create(['name' => 'Bamenda Schools', 'type' => 'Archdiocese', 'sector' => 'schools', 'subdomain' => 'bamenda-schools', 'custom_domain' => 'schools.diocese.org', 'country' => 'Cameroon', 'currency' => 'XAF', 'fiscal_year_start_month' => 1]);

        User::create(['name' => 'Operator', 'email' => 'operator@example.test', 'password' => 'password', 'role' => 'super_admin', 'body_id' => null]);
        $this->person('director@example.test', $this->health, 'health_coordinator');
        $this->person('district@example.test', $this->district, 'health_coordinator');
        $this->person('secretary@example.test', $this->schools, 'education_secretary');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->covered.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->covered);
        BodyHost::flush();
        parent::tearDown();
    }

    // ---------------------------------------------------------------
    // The pages
    // ---------------------------------------------------------------

    public function test_the_main_page_speaks_for_both_sectors(): void
    {
        $this->get('https://'.self::BASE.'/login')
            ->assertOk()
            ->assertSee('Sign in to your console')
            ->assertSee('schools and health facilities')
            ->assertDontSee('name="b"', false);
    }

    public function test_a_health_body_has_its_own_page_at_its_address_in_health_words(): void
    {
        $this->get('https://bamenda-health.'.self::BASE.'/login')
            ->assertOk()
            ->assertSee('Sign in to Bamenda Health Services')
            ->assertSee('hospitals and health centres')
            ->assertSee('Alerts the next day')
            ->assertDontSee('Every school')
            // On its own address the page needs no hidden name: the address is the name.
            ->assertDontSee('name="b"', false);
    }

    public function test_a_body_page_on_the_main_address_until_its_own_is_ready_then_it_sends_people_there(): void
    {
        $this->get('https://'.self::BASE.'/b/bamenda-health')
            ->assertOk()
            ->assertSee('Sign in to Bamenda Health Services')
            ->assertSee('name="b" value="bamenda-health"', false);

        file_put_contents($this->covered.'/subdomains_covered.txt', "bamenda-health.".self::BASE."\n");
        BodyHost::flush();

        $this->get('https://'.self::BASE.'/b/bamenda-health')
            ->assertRedirect('https://bamenda-health.'.self::BASE.'/login');

        // Once its own domain is ready too, the domain wins.
        file_put_contents($this->covered.'/domains_covered.txt', "schools.diocese.org\nwww.schools.diocese.org\n");
        BodyHost::flush();
        $this->get('https://'.self::BASE.'/b/bamenda-schools')->assertRedirect('https://schools.diocese.org/login');
        $this->get('https://bamenda-schools.'.self::BASE.'/login?x=1')->assertRedirect('https://schools.diocese.org/login?x=1')->assertStatus(301);
    }

    public function test_a_tagline_replaces_the_line_under_the_name(): void
    {
        $this->health->update(['login_tagline' => 'For the Diocesan Health Coordination team.']);

        $this->get('https://bamenda-health.'.self::BASE.'/login')->assertSee('For the Diocesan Health Coordination team.');
    }

    public function test_an_address_nobody_has_goes_to_the_main_address_and_a_strange_host_is_refused(): void
    {
        $this->get('https://nobody.'.self::BASE.'/login')->assertRedirect('https://'.self::BASE.'/');

        $this->health->update(['is_active' => false]);
        $this->get('https://bamenda-health.'.self::BASE.'/login')->assertRedirect('https://'.self::BASE.'/');

        $this->get('https://evil.example.com/login')->assertNotFound();
    }

    public function test_a_body_own_domain_shows_its_page_and_www_is_dropped(): void
    {
        $this->get('https://schools.diocese.org/login')->assertOk()->assertSee('Sign in to Bamenda Schools')->assertSee('Every school');
        $this->get('https://www.schools.diocese.org/login')->assertRedirect('https://schools.diocese.org/login')->assertStatus(301);
    }

    public function test_another_bodys_page_is_never_shown_on_a_bodys_address(): void
    {
        $this->get('https://bamenda-health.'.self::BASE.'/b/bamenda-schools')->assertRedirect(route('login'));
    }

    // ---------------------------------------------------------------
    // Who signs in where
    // ---------------------------------------------------------------

    public function test_only_the_bodys_people_sign_in_on_its_address(): void
    {
        $page = 'https://bamenda-health.'.self::BASE;

        // Another body's person: the same message as a wrong password.
        $this->from($page.'/login')->post($page.'/login', ['email' => 'secretary@example.test', 'password' => 'password'])
            ->assertSessionHasErrors(['email' => 'Those credentials do not match our records.']);
        $this->assertGuest();

        // The superadmin works on the main address only.
        $this->post($page.'/login', ['email' => 'operator@example.test', 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();

        // Someone of a body within it may.
        $this->post($page.'/login', ['email' => 'district@example.test', 'password' => 'password'])->assertRedirect();
        $this->assertAuthenticated();
        $this->post($page.'/logout');
        $this->assertGuest();

        $this->post($page.'/login', ['email' => 'director@example.test', 'password' => 'password'])
            ->assertRedirect(route('body.dashboard'));
        $this->assertAuthenticatedAs(User::where('email', 'director@example.test')->first());
    }

    public function test_the_body_page_on_the_main_address_is_scoped_too_and_sign_out_returns_to_it(): void
    {
        $main = 'https://'.self::BASE;

        $this->post($main.'/login', ['email' => 'secretary@example.test', 'password' => 'password', 'b' => 'bamenda-health'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->post($main.'/login', ['email' => 'director@example.test', 'password' => 'password', 'b' => 'bamenda-health'])->assertRedirect();
        $this->assertAuthenticated();

        $this->post($main.'/logout')->assertRedirect(route('login.body', 'bamenda-health'));
    }

    public function test_the_main_page_still_signs_everyone_in(): void
    {
        $main = 'https://'.self::BASE;

        $this->post($main.'/login', ['email' => 'operator@example.test', 'password' => 'password'])->assertRedirect(route('admin.dashboard'));
        $this->post($main.'/logout');
        $this->post($main.'/login', ['email' => 'secretary@example.test', 'password' => 'password'])->assertRedirect(route('body.dashboard'));
    }

    public function test_a_session_on_another_bodys_address_is_ended(): void
    {
        $this->actingAs(User::where('email', 'secretary@example.test')->first());

        $this->get('https://bamenda-health.'.self::BASE.'/body')
            ->assertRedirect(route('login'));
        $this->assertGuest();

        $this->actingAs(User::where('email', 'operator@example.test')->first());
        $this->get('https://bamenda-health.'.self::BASE.'/admin')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    // ---------------------------------------------------------------
    // The superadmin sets the addresses
    // ---------------------------------------------------------------

    public function test_a_new_top_level_body_gets_an_address_and_bad_ones_are_refused(): void
    {
        $this->actingAs(User::where('email', 'operator@example.test')->first());
        $form = ['type' => 'Diocese', 'sector' => 'health', 'country' => 'Cameroon', 'currency' => 'XAF', 'fiscal_year_start_month' => 1, 'is_active' => 1];

        $this->post(route('admin.bodies.store'), $form + ['name' => 'Diocese of Kumbo Health Service'])->assertRedirect();
        $this->assertSame('diocese-of-kumbo-health-service', Body::where('name', 'Diocese of Kumbo Health Service')->value('subdomain'));

        $this->post(route('admin.bodies.store'), $form + ['name' => 'X', 'subdomain' => 'www'])->assertSessionHasErrors('subdomain');
        $this->post(route('admin.bodies.store'), $form + ['name' => 'X', 'subdomain' => 'bamenda-health'])->assertSessionHasErrors('subdomain');
        $this->post(route('admin.bodies.store'), $form + ['name' => 'X', 'subdomain' => '-bad-'])->assertSessionHasErrors('subdomain');
        $this->post(route('admin.bodies.store'), $form + ['name' => 'X', 'custom_domain' => 'foo.innovakickstarter.com'])->assertSessionHasErrors('custom_domain');
        $this->post(route('admin.bodies.store'), $form + ['name' => 'X', 'custom_domain' => '203.0.113.9'])->assertSessionHasErrors('custom_domain');

        $this->post(route('admin.bodies.store'), $form + ['name' => 'Kumbo Schools', 'subdomain' => 'Kumbo', 'custom_domain' => 'https://www.Kumbo-Diocese.org/home'])->assertSessionHasNoErrors();
        $kumbo = Body::where('name', 'Kumbo Schools')->first();
        $this->assertSame('kumbo', $kumbo->subdomain);
        $this->assertSame('kumbo-diocese.org', $kumbo->custom_domain);

        $this->get(route('admin.bodies.show', $kumbo))->assertOk()->assertSee('kumbo.'.self::BASE)->assertSee('www.kumbo-diocese.org');
    }

    public function test_the_server_scripts_read_the_addresses_from_two_commands(): void
    {
        $this->artisan('console:subdomains')->expectsOutput('bamenda-health.'.self::BASE)->expectsOutput('bamenda-schools.'.self::BASE)->assertExitCode(0);
        $this->artisan('console:domains')->expectsOutput('schools.diocese.org www.schools.diocese.org')->assertExitCode(0);
    }

    // ---------------------------------------------------------------
    // The activity bubble
    // ---------------------------------------------------------------

    public function test_the_bubble_lists_what_needs_the_person_and_nothing_they_may_not_see(): void
    {
        $hospital = Institution::withoutBodyScope()->create(['body_id' => $this->health->id, 'name' => 'St Luke Hospital', 'type' => 'health', 'system' => 'posinnova']);
        // Enrolled long enough ago to count as quiet (a new one has a grace period).
        Institution::withoutBodyScope()->whereKey($hospital->id)->update(['created_at' => now()->subDays(120)]);
        $school = Institution::withoutBodyScope()->create(['body_id' => $this->schools->id, 'name' => 'St Bede College', 'type' => 'school_secondary', 'system' => 'edutrustshsm']);
        $finding = fn (Institution $i, string $rule, string $severity, string $title) => Finding::withoutGlobalScopes()->create([
            'body_id' => $i->body_id, 'institution_id' => $i->id, 'period' => now()->format('Y-m'), 'rule' => $rule, 'severity' => $severity,
            'title' => $title, 'explanation' => '-', 'figures' => [], 'status' => Finding::OPEN,
            'first_detected_at' => now(), 'last_seen_at' => now(), 'occurrences' => 1,
        ]);
        $finding($hospital, 'maternal_death', 'critical', 'A maternal death at St Luke');
        $finding($hospital, 'cash_shortfall', 'critical', 'Cash short at St Luke');
        $finding($school, 'unbalanced_ledger', 'critical', 'Books do not balance at St Bede');

        $this->actingAs(User::where('email', 'director@example.test')->first());
        BodyContext::flush();

        $live = $this->getJson(route('body.live'))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $titles = collect($live->json('items'))->pluck('title');

        $this->assertContains('A maternal death at St Luke', $titles);
        // Money needs "See the money"; another body's alerts are never listed.
        $this->assertNotContains('Cash short at St Luke', $titles);
        $this->assertNotContains('Books do not balance at St Bede', $titles);
        $this->assertSame(1, $live->json('needs'));
        $this->assertSame(30, $live->json('poll'));

        // Last month not in yet, and the hospital never reported.
        $this->assertTrue(collect($live->json('items'))->contains(fn ($i) => $i['group'] === 'unfinished' && str_contains($i['title'], 'have not sent')));
        $this->assertTrue(collect($live->json('items'))->contains(fn ($i) => $i['id'] === 'silent:'.$hospital->id));

        // And the bubble is on the console's pages.
        $this->get(route('body.dashboard'))->assertOk()->assertSee('id="etp-act"', false);
    }

    public function test_the_operator_has_no_bubble_and_no_feed(): void
    {
        $this->actingAs(User::where('email', 'operator@example.test')->first());

        $this->get(route('admin.dashboard'))->assertOk()->assertDontSee('id="etp-act"', false);
        $this->get(route('body.live'))->assertRedirect();
    }

    private function person(string $email, Body $body, string $role): User
    {
        $user = User::create(['name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => 'password', 'role' => $role, 'body_id' => $body->id]);
        $user->roles()->sync([Role::where('name', $role)->value('id')]);

        return $user;
    }
}
