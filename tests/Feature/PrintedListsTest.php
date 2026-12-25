<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Institution;
use App\Models\Regulation;
use App\Models\Role;
use App\Models\User;
use App\Support\BodyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The lists taken to a meeting on paper: on their side, in letters one can read. */
class PrintedListsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_lists_read_in_a_meeting_print_wide_and_large_enough(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        BodyContext::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $body = Body::create(['name' => 'Archdiocese', 'type' => 'archdiocese']);
        Institution::withoutBodyScope()->create(['body_id' => $body->id, 'name' => 'St Jerome', 'type' => 'school_secondary', 'system' => 'none']);
        $user = User::create(['body_id' => $body->id, 'name' => 'Admin', 'email' => 'a@example.test', 'password' => 'password', 'role' => 'body_admin']);
        $user->roles()->sync([Role::where('name', 'body_admin')->value('id')]);
        $this->actingAs($user);
        BodyContext::flush();
        Regulation::withoutGlobalScopes()->create(['body_id' => $body->id, 'area' => 'other', 'check_type' => Regulation::ATTESTATION, 'title' => 'PTA meeting held', 'is_active' => true, 'effective_from' => '2026-01-01']);

        foreach (['body.institutions.index', 'body.people.index', 'body.compliance.index'] as $page) {
            $html = $this->get(route($page))->assertOk()->assertSee('St Jerome')->getContent();
            $this->assertStringContainsString('class="print-wide print-read', $html, $page);
        }

        // On paper a CSS pixel is three quarters of a point: 11 are a little over 8 points.
        preg_match_all('/\.print-read table[^{]*\{\s*font-size: (\d+)px/', file_get_contents(resource_path('css/app.css')), $sizes);
        $this->assertCount(2, $sizes[1]);
        $this->assertGreaterThanOrEqual(11, min(array_map('intval', $sizes[1])));
    }
}
