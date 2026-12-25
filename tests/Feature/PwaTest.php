<?php

namespace Tests\Feature;

use App\Http\Controllers\PwaController;
use App\Models\Body;
use App\Models\Role;
use App\Models\User;
use App\Support\BodyContext;
use App\Support\BodyHost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The console as an app (PWA), as PosInnova's:
 *   - each body installs as itself: its name, its colour and its icon;
 *   - on the main address a body is named with ?b=, and one whose own address
 *     is ready installs there instead;
 *   - the icons are real PNGs, in the sizes asked for only;
 *   - the offline page opens to anyone, and is never stored by a browser cache;
 *   - every console page and sign-in page carries the manifest and the button.
 */
class PwaTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'console.test';

    private string $covered;

    private Body $health;

    protected function setUp(): void
    {
        parent::setUp();
        BodyContext::flush();
        BodyHost::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->covered = sys_get_temp_dir().DIRECTORY_SEPARATOR.'etp-pwa-'.uniqid();
        mkdir($this->covered);
        config([
            'app.url' => 'https://'.self::BASE,
            'platform.hosts.base' => self::BASE,
            'platform.hosts.server_ip' => '203.0.113.9',
            'platform.hosts.covered_dir' => $this->covered,
        ]);

        $this->health = Body::create(['name' => 'Bamenda Health Services', 'type' => 'Health Services', 'sector' => 'health', 'subdomain' => 'bamenda-health', 'accent_colour' => '#0f766e', 'country' => 'Cameroon', 'currency' => 'XAF', 'fiscal_year_start_month' => 1]);
        User::create(['name' => 'Operator', 'email' => 'operator@example.test', 'password' => 'password', 'role' => 'super_admin', 'body_id' => null]);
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

    private function cover(): void
    {
        file_put_contents($this->covered.'/subdomains_covered.txt', 'bamenda-health.'.self::BASE."\n");
        BodyHost::flush();
    }

    public function test_on_its_own_address_a_body_installs_as_itself(): void
    {
        $this->cover();
        $res = $this->get('https://bamenda-health.'.self::BASE.'/app.webmanifest')->assertOk();

        $this->assertStringContainsString('application/manifest+json', $res->headers->get('Content-Type'));
        $m = json_decode($res->getContent(), true);
        $this->assertSame('Bamenda Health Services', $m['name']);
        $this->assertSame('Bamenda', $m['short_name']);
        $this->assertSame('#0f766e', $m['theme_color']);
        $this->assertSame('standalone', $m['display']);
        $this->assertStringContainsString('health facilities', $m['description']);
        $this->assertStringEndsWith('/?source=app', $m['start_url']);
        $this->assertStringContainsString('/app-icon/bamenda-health/512.png', $m['icons'][2]['src']);
        $this->assertContains('maskable', array_column($m['icons'], 'purpose'));
    }

    public function test_on_the_main_address_a_body_is_named_and_starts_on_its_own_sign_in_page(): void
    {
        $m = $this->get('https://'.self::BASE.'/app.webmanifest?b=bamenda-health')->assertOk()->json();
        $this->assertSame('Bamenda Health Services', $m['name']);
        $this->assertSame('https://'.self::BASE.'/b/bamenda-health?source=app', $m['start_url']);

        // No body: the console's own name; an unknown one is not guessed.
        $plain = $this->get('https://'.self::BASE.'/app.webmanifest?b=nobody')->assertOk()->json();
        $this->assertSame(console_name(), $plain['name']);
        $this->assertStringContainsString('/app-icon/console/', $plain['icons'][0]['src']);
    }

    public function test_the_icons_are_pngs_in_the_sizes_asked_for_only(): void
    {
        foreach (['bamenda-health/192', 'bamenda-health/512', 'console/180'] as $path) {
            $res = $this->get('https://'.self::BASE.'/app-icon/'.$path.'.png')->assertOk();
            $png = file_get_contents($res->baseResponse->getFile()->getPathname());
            $this->assertSame("\x89PNG", substr($png, 0, 4), $path);
            [$w, $h] = getimagesizefromstring($png);
            $this->assertSame((int) basename($path), $w);
            $this->assertSame($w, $h);
        }
        $this->get('https://'.self::BASE.'/app-icon/bamenda-health/192.png?mask=1')->assertOk();

        $this->get('https://'.self::BASE.'/app-icon/bamenda-health/64.png')->assertNotFound();
        $this->get('https://'.self::BASE.'/app-icon/nobody/192.png')->assertNotFound();
        $this->assertSame('BH', PwaController::initials('Bamenda Health Services'));
        $this->assertSame('AB', PwaController::initials('Archdiocese of Bamenda Health Services'));
    }

    public function test_the_offline_page_opens_to_anyone_and_is_never_kept_by_the_browser(): void
    {
        $res = $this->get('https://'.self::BASE.'/offline')->assertOk()->assertSee('No connection')->assertSee('Try again');
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
        $this->assertFileExists(public_path('sw.js'));
    }

    public function test_the_sign_in_pages_carry_the_app(): void
    {
        // The body's page on the main address, its own address not ready: its manifest by name.
        $this->get('https://'.self::BASE.'/b/bamenda-health')->assertOk()
            ->assertSee('app.webmanifest?b=bamenda-health', false)
            ->assertSee('#0f766e', false)
            ->assertSee('data-etp-install-btn', false)
            ->assertSee('Install the app')
            ->assertDontSee('name="etp-app-home"', false);

        // On its own address: the plain manifest, which is its own.
        $this->get('https://bamenda-health.'.self::BASE.'/login')->assertOk()
            ->assertSee('rel="manifest" href="https://bamenda-health.'.self::BASE.'/app.webmanifest"', false)
            ->assertSee('/app-icon/bamenda-health/180.png', false);
    }

    public function test_every_console_page_carries_the_app_in_the_bodys_name(): void
    {
        $user = User::create(['name' => 'Director', 'email' => 'director@example.test', 'password' => 'password', 'role' => 'health_coordinator', 'body_id' => $this->health->id]);
        $user->roles()->sync([Role::where('name', 'health_coordinator')->value('id')]);

        $this->actingAs($user)->get('https://'.self::BASE.'/body')->assertOk()
            ->assertSee('rel="manifest"', false)
            ->assertSee('app.webmanifest?b=bamenda-health', false)
            ->assertSee('apple-mobile-web-app-title" content="Bamenda Health Services"', false)
            ->assertSee('data-etp-install-btn', false)
            ->assertSee('sw.js', false)
            ->assertDontSee('name="etp-app-home"', false);

        // Its own address ready: the app installs there, so the button leads to its sign-in page.
        $this->cover();
        BodyContext::flush();
        $this->actingAs($user)->get('https://'.self::BASE.'/body')->assertOk()
            ->assertSee('name="etp-app-home" content="https://bamenda-health.'.self::BASE.'/login?install=1"', false);
    }
}
