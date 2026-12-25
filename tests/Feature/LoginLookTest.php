<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Support\BodyContext;
use App\Support\LoginLook;
use App\Support\Sector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Each kind of console is known by its sign-in page at a glance: its own
 * colours, readable, with the words and the drawing of what it manages.
 */
class LoginLookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        BodyContext::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        \App\Models\User::create(['name' => 'Operator', 'email' => 'operator@example.test', 'password' => 'password', 'role' => 'super_admin', 'body_id' => null]);
    }

    private function body(string $sector, array $more = []): Body
    {
        return Body::create($more + ['name' => 'Body '.$sector, 'slug' => 'body-'.$sector, 'sector' => $sector, 'country' => 'Cameroon', 'currency' => 'XAF', 'fiscal_year_start_month' => 1]);
    }

    public function test_every_sector_has_colours_of_its_own_and_so_has_the_main_page(): void
    {
        $this->assertEqualsCanonicalizing(array_merge(['platform'], array_keys(Sector::options())), array_keys(LoginLook::COLOURS));

        foreach (['deep', 'end', 'highlight', 'brand'] as $part) {
            $all = array_column(LoginLook::COLOURS, $part);
            $this->assertSame($all, array_values(array_unique($all)), "Two kinds of console share their $part colour.");
        }

        foreach (array_keys(Sector::options()) as $sector) {
            $c = LoginLook::COLOURS[$sector];
            $this->get('/b/'.$this->body($sector)->slug)->assertOk()
                ->assertSee('--lg-deep: '.$c['deep'], false)
                ->assertSee('--lg-hi: '.$c['highlight'], false)
                ->assertSee('--body-accent: '.$c['brand'], false)
                ->assertSee('<meta name="theme-color" content="'.$c['deep'].'">', false);
        }

        $this->get('/login')->assertOk()->assertSee('--lg-deep: '.LoginLook::COLOURS['platform']['deep'], false);
    }

    public function test_the_words_can_be_read_on_every_colour(): void
    {
        foreach (LoginLook::COLOURS as $sector => $c) {
            foreach (['deep', 'mid', 'end'] as $ground) {
                $this->assertGreaterThanOrEqual(4.5, $this->contrast('#ffffff', $c[$ground], 0.65), "$sector: the faintest words on $ground");
                $this->assertGreaterThanOrEqual(4.5, $this->contrast($c['highlight'], $c[$ground]), "$sector: the highlight on $ground");
            }
            // The last line sits in the lit corner, on up to 30% of the glow.
            $lit = $this->over($c['glow'], $c['end'], 0.3);
            $this->assertGreaterThanOrEqual(4.5, $this->contrast('#ffffff', $lit, 0.7), "$sector: the last line over the glow");
            foreach (['brand', 'mid'] as $button) {
                $this->assertGreaterThanOrEqual(4.5, $this->contrast('#ffffff', $c[$button]), "$sector: white on the button's $button");
            }
            $this->assertGreaterThanOrEqual(4.5, $this->contrast($c['brand'], '#ffffff'), "$sector: the links on white");
        }
    }

    public function test_a_colour_the_body_chose_is_on_its_button_and_the_forms_default_is_not_a_choice(): void
    {
        $chosen = $this->body(Sector::HEALTH, ['accent_colour' => '#9A3412']);
        $this->assertSame('#9a3412', LoginLook::for($chosen)['accent']);
        $this->assertSame(LoginLook::COLOURS['health'], LoginLook::for($chosen)['colours']);

        // A body below takes the colour chosen above it.
        $below = Body::create(['name' => 'District', 'parent_body_id' => $chosen->id, 'country' => 'Cameroon', 'currency' => 'XAF', 'fiscal_year_start_month' => 1]);
        $this->assertSame('#9a3412', LoginLook::for($below->fresh())['accent']);

        // Also when the form stored its default colour on the body below.
        $below->update(['accent_colour' => config('platform.accent')]);
        $this->assertSame('#9a3412', LoginLook::for($below->fresh())['accent']);

        // The body form always sends a colour: the platform's own is not a choice.
        $default = $this->body(Sector::BUSINESS, ['accent_colour' => config('platform.accent')]);
        $this->assertSame(LoginLook::COLOURS['business']['brand'], LoginLook::for($default)['accent']);
    }

    public function test_a_colour_too_light_to_read_is_darkened_and_the_main_page_keeps_the_platforms(): void
    {
        $gold = LoginLook::for($this->body(Sector::SCHOOLS, ['accent_colour' => '#f5c542']))['accent'];
        $this->assertGreaterThanOrEqual(4.5, $this->contrast($gold, '#ffffff'));
        [$r, $g, $b] = array_map('hexdec', str_split(ltrim($gold, '#'), 2));
        $this->assertTrue($r > $g && $g > $b, "Still a gold, only darker: $gold");

        $this->assertSame('#1f3a5f', LoginLook::for(null)['accent']);
        config(['platform.accent' => '#7a1f1f']);
        $this->assertSame('#7a1f1f', LoginLook::for(null)['accent']);
    }

    public function test_the_main_page_speaks_to_shop_owners_too_and_each_drawing_shows_its_own_places(): void
    {
        $this->get('/login')->assertOk()->assertSee('schools and health facilities, and for the owners of shops')->assertSee('health facilities or shops');

        $shop = 'M-9 -3 L-7 -9 H7 L9 -3 Z';
        $cross = 'M-3 -9 H3 V-3 H9 V3 H3 V9 H-3 V3 H-9 V-3 H-3 Z';
        $house = 'M-9 -2 L0 -9 L9 -2 Z';
        $shown = fn (string $url) => array_map(fn ($d) => substr_count($this->get($url)->assertOk()->getContent(), $d), ['house' => $house, 'cross' => $cross, 'shop' => $shop]);

        $this->assertSame(['house' => 2, 'cross' => 2, 'shop' => 1], $shown('/login'));
        $this->assertSame(['house' => 5, 'cross' => 0, 'shop' => 0], $shown('/b/'.$this->body(Sector::SCHOOLS)->slug));
        $this->assertSame(['house' => 0, 'cross' => 5, 'shop' => 0], $shown('/b/'.$this->body(Sector::HEALTH)->slug));
        $this->assertSame(['house' => 0, 'cross' => 0, 'shop' => 5], $shown('/b/'.$this->body(Sector::BUSINESS)->slug));
        $this->assertSame(['house' => 3, 'cross' => 2, 'shop' => 0], $shown('/b/'.$this->body(Sector::BOTH)->slug));
    }

    public function test_an_owners_app_is_not_described_as_schools_or_health(): void
    {
        $this->body(Sector::BUSINESS);
        config(['app.url' => 'http://localhost', 'platform.hosts.base' => 'console.test']);

        $said = $this->get('/app.webmanifest?b=body-business')->assertOk()->json('description');
        $this->assertStringContainsString('its branches side by side', $said);
        $this->assertDoesNotMatchRegularExpression('/school|health/i', $said);

        // A body below that says nothing of its own is described by the sector above it.
        $health = $this->body(Sector::HEALTH);
        Body::create(['name' => 'Wum District', 'slug' => 'wum-district', 'parent_body_id' => $health->id, 'country' => 'Cameroon', 'currency' => 'XAF', 'fiscal_year_start_month' => 1]);
        $this->assertDoesNotMatchRegularExpression('/school/i', $this->get('/app.webmanifest?b=wum-district')->assertOk()->json('description'));
    }

    private function over(string $top, string $ground, float $alpha): string
    {
        $mix = array_map(fn ($a, $b) => (int) round(hexdec($a) * $alpha + hexdec($b) * (1 - $alpha)), str_split(ltrim($top, '#'), 2), str_split(ltrim($ground, '#'), 2));

        return vsprintf('#%02x%02x%02x', $mix);
    }

    /** The WCAG contrast of a colour (laid over the ground at $alpha) against that ground. */
    private function contrast(string $over, string $ground, float $alpha = 1.0): float
    {
        $rgb = fn (string $h) => array_map('hexdec', str_split(ltrim($h, '#'), 2));
        $light = function (array $c) {
            [$r, $g, $b] = array_map(fn ($v) => ($v /= 255) <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $c);

            return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
        };
        $g = $rgb($ground);
        $o = array_map(fn ($a, $b) => $a * $alpha + $b * (1 - $alpha), $rgb($over), $g);
        [$x, $y] = [$light($o), $light($g)];

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }
}
