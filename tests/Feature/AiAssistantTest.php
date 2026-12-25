<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Finding;
use App\Models\Institution;
use App\Models\Role;
use App\Models\User;
use App\Support\Ai\AiSettings;
use App\Support\Ai\BodyAssistant;
use App\Support\BodyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * "Ask about your …" in the activity bubble, and the operator's AI screen.
 *
 * What must hold:
 *   - only the operator sets it up; the keys are stored encrypted and never shown back;
 *   - the bubble offers it only when it is on, has a key, and the body has not switched it off;
 *   - the answer comes from the body's own figures, with no person's name sent;
 *   - Gemini first, Grok when Gemini cannot answer;
 *   - the daily limits hold, and every question is logged against its body.
 */
class AiAssistantTest extends TestCase
{
    use RefreshDatabase;

    private Body $health;

    private User $director;

    protected function setUp(): void
    {
        parent::setUp();
        BodyContext::flush();
        Cache::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->health = Body::create(['name' => 'Bamenda Health Services', 'type' => 'Health Services', 'sector' => 'health', 'country' => 'Cameroon', 'currency' => 'XAF', 'fiscal_year_start_month' => 1]);
        User::create(['name' => 'Operator', 'email' => 'operator@example.test', 'password' => 'password', 'role' => 'super_admin', 'body_id' => null]);
        $this->director = User::create(['name' => 'Quintina Ngwafor', 'email' => 'director@example.test', 'password' => 'password', 'role' => 'health_coordinator', 'body_id' => $this->health->id]);
        $this->director->roles()->sync([Role::where('name', 'health_coordinator')->value('id')]);

        $hospital = Institution::withoutBodyScope()->create(['body_id' => $this->health->id, 'name' => 'St Luke Hospital', 'type' => 'health', 'system' => 'posinnova']);
        Finding::withoutGlobalScopes()->create([
            'body_id' => $this->health->id, 'institution_id' => $hospital->id, 'period' => now()->format('Y-m'), 'rule' => 'maternal_death', 'severity' => 'critical',
            'title' => 'A maternal death at St Luke', 'explanation' => '-', 'figures' => [], 'status' => Finding::OPEN,
            'first_detected_at' => now(), 'last_seen_at' => now(), 'occurrences' => 1,
        ]);
    }

    private function configure(array $extra = []): void
    {
        $this->actingAs(User::where('email', 'operator@example.test')->first());
        $this->post(route('admin.ai.save'), $extra + [
            'enabled' => '1', 'per_user_daily' => 30, 'per_body_daily' => 300, 'first' => 'gemini',
            'gemini_enabled' => '1', 'gemini_model' => 'gemini-flash-latest', 'gemini_key' => 'AIza-test-gemini-1234',
            'grok_enabled' => '1', 'grok_model' => 'grok-3-mini', 'grok_key' => 'xai-test-grok-5678',
        ])->assertRedirect(route('admin.ai.settings'));
        auth()->logout();
        BodyContext::flush();
    }

    private function asDirector(): void
    {
        $this->actingAs($this->director->fresh());
        BodyContext::flush();
    }

    private static function geminiSays(string $answer, array $pages = []): array
    {
        return ['candidates' => [['content' => ['parts' => [['text' => json_encode(['answer' => $answer, 'pages' => $pages, 'follow_up' => ['And last month?']])]]]]]];
    }

    public function test_only_the_operator_sets_it_up_and_keys_are_stored_encrypted(): void
    {
        $this->asDirector();
        $this->get(route('admin.ai.settings'))->assertForbidden();

        $this->configure();

        $stored = DB::table('platform_settings')->where('key', 'ai_gemini_key')->value('value');
        $this->assertNotEmpty($stored);
        $this->assertStringNotContainsString('AIza-test-gemini-1234', $stored);
        $this->assertTrue(AiSettings::ready());

        $this->actingAs(User::where('email', 'operator@example.test')->first());
        $this->get(route('admin.ai.settings'))->assertOk()
            ->assertSee('••••1234')
            ->assertDontSee('AIza-test-gemini-1234');

        // Saving again without typing a key keeps the one saved.
        $this->post(route('admin.ai.save'), ['enabled' => '1', 'per_user_daily' => 30, 'per_body_daily' => 300, 'first' => 'grok',
            'gemini_enabled' => '1', 'gemini_model' => 'gemini-flash-latest', 'gemini_key' => '', 'grok_enabled' => '1', 'grok_model' => 'grok-3-mini', 'grok_key' => ''])
            ->assertRedirect();
        $this->assertSame('AIza-test-gemini-1234', collect(AiSettings::all()['providers'])->firstWhere('name', 'gemini')['key']);
        $this->assertSame('grok', AiSettings::all()['providers'][0]['name']);
    }

    public function test_the_bubble_offers_it_only_when_on_with_a_key_and_not_off_for_the_body(): void
    {
        $this->asDirector();
        $this->get(route('body.dashboard'))->assertOk()
            ->assertSee('id="etp-act"', false)
            ->assertSee('Needs your attention')
            ->assertSee('Quick actions')
            ->assertDontSee('id="etp-ai-open"', false);

        $this->configure();
        $this->asDirector();
        $this->get(route('body.dashboard'))->assertOk()->assertSee('id="etp-ai-open"', false)->assertSee('Ask about your health facilities');

        $this->health->update(['ai_off' => true]);
        $this->asDirector();
        $this->get(route('body.dashboard'))->assertOk()->assertDontSee('id="etp-ai-open"', false);
        $this->postJson(route('body.ask'), ['question' => 'How are we doing?'])->assertOk()->assertJson(['ok' => false, 'error' => 'off']);
    }

    public function test_it_answers_from_the_body_figures_without_naming_people(): void
    {
        $this->configure();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(self::geminiSays("**One alert**\n- Call <St Luke>", ['to-look-into', 'nonsense']))]);
        $this->asDirector();

        $r = $this->postJson(route('body.ask'), ['question' => 'What should I look into first?', 'page' => 'Overview', 'url' => '/body'])->assertOk();

        $r->assertJson(['ok' => true, 'provider' => 'gemini', 'follow_up' => ['And last month?']]);
        // Escaped, with only the light formatting kept.
        $this->assertSame('<p><strong>One alert</strong></p><ul><li>Call &lt;St Luke&gt;</li></ul>', $r->json('html'));
        // A page the model named is linked when it exists for this person; an invented one is dropped.
        $this->assertSame([['To look into', route('body.findings.index')]], $r->json('links'));
        $this->assertSame(29, $r->json('left'));

        Http::assertSent(function (ClientRequest $req) {
            $body = $req->body();

            return $req->hasHeader('x-goog-api-key', 'AIza-test-gemini-1234')
                && ! str_contains($req->url(), 'AIza')
                && str_contains($body, 'A maternal death at St Luke')
                && str_contains($body, 'St Luke Hospital')
                && ! str_contains($body, 'Quintina')
                && ! str_contains($body, 'director@example.test');
        });

        $this->assertDatabaseHas('ai_questions', ['body_id' => $this->health->id, 'user_id' => $this->director->id, 'ok' => true, 'provider' => 'gemini', 'page' => 'Overview']);
    }

    public function test_grok_answers_when_gemini_cannot(): void
    {
        $this->configure();
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'Quota exceeded per day']], 429),
            'api.x.ai/*' => Http::response(['choices' => [['message' => ['content' => json_encode(['answer' => 'From Grok', 'pages' => []])]]]]),
        ]);
        $this->asDirector();

        $this->postJson(route('body.ask'), ['question' => 'How are we doing?'])->assertOk()->assertJson(['ok' => true, 'provider' => 'grok', 'text' => 'From Grok']);
        // Gemini rests until its quota comes back; the next question goes straight to Grok.
        $this->assertTrue(Cache::has('etp_ai_rest_gemini'));
    }

    public function test_the_daily_limit_holds_and_a_failure_is_logged(): void
    {
        $this->configure(['per_user_daily' => 1]);
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'bad key']], 403),
            'api.x.ai/*' => Http::response(['error' => ['message' => 'bad key']], 401),
        ]);
        $this->asDirector();

        $this->postJson(route('body.ask'), ['question' => 'How are we doing?'])->assertOk()
            ->assertJson(['ok' => false, 'error' => 'busy', 'left' => 0]);
        $this->assertDatabaseHas('ai_questions', ['body_id' => $this->health->id, 'ok' => false]);

        $this->postJson(route('body.ask'), ['question' => 'And now?'])->assertOk()->assertJson(['ok' => false, 'error' => 'limit']);
        $this->assertSame(0, BodyAssistant::left($this->director));
    }

    public function test_the_brief_leaves_the_money_out_for_someone_who_may_not_see_it(): void
    {
        $this->asDirector();
        $brief = app(BodyAssistant::class)->brief($this->director);

        $this->assertFalse($brief['body']['person_may_see_money']);
        $this->assertArrayNotHasKey('money_'.now()->subMonthNoOverflow()->format('Y-m'), $brief);
        $this->assertSame('A maternal death at St Luke', $brief['findings_to_look_into'][0]['title']);
    }
}
