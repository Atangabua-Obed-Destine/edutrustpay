<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\ComplianceCase;
use App\Models\Institution;
use App\Models\Permission;
use App\Models\Regulation;
use App\Models\Role;
use App\Models\User;
use App\Services\ActivityService;
use App\Support\Ai\BodyAssistant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSchools;
use Tests\TestCase;

/**
 * The person of one school reads the rules set for it and its own result, and
 * changes neither. Nothing of another school reaches him, and what is kept from
 * him is said.
 */
class LiaisonRulesTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    /** What the neighbour charges, 654 321, however it is written. "654" alone also turns up in a reference. */
    private const NEIGHBOURS_FEE = '/654(\s|\x{00a0}|\x{202f}|\\\\u00a0|\\\\u202f|[,.])?321/u';

    private Body $body;

    private Institution $school;

    private Institution $neighbour;

    private Regulation $rule;

    private User $liaison;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startSchoolsConsole();
        $this->body = $this->makeBody('Diocese of Bamenda');
        $deanery = $this->makeBody('North Deanery', $this->body);
        $this->school = $this->makeSchool($deanery, 'St Mary');
        $this->neighbour = $this->makeSchool($deanery, 'Neighbour College', ['contact_name' => 'Mr Elsewhere', 'contact_phone' => '677111222']);
        $this->rule = $this->schedule($this->body, ['title' => 'Fees of the diocese']);
        $this->liaison = $this->person('Liaison of St Mary', 'institution_liaison', $deanery, $this->school);

        $this->sendReport($this->school, [['Form 1', 'Tuition', '120000.00', 30]]);
        $this->sendReport($this->neighbour, [['Form 1', 'Tuition', '654321.00', 30]]);
    }

    public function test_he_reads_the_rules_for_his_own_school_and_its_result(): void
    {
        $this->schedule($this->body, ['title' => 'For primary schools', 'applies_to' => 'school_primary']);
        $this->schedule($this->body, ['title' => 'Given up', 'is_active' => false]);
        $this->schedule($this->body, ['title' => 'Fees of next year', 'effective_from' => '2027-09-01']);

        $board = $this->as($this->liaison)->get(route('body.compliance.index'))->assertOk()
            ->assertSee('Does your school follow the rules set for it?')
            ->assertSee('Fees of the diocese')->assertSee('rule broken')
            ->assertSee('Fees of next year')->assertSee('starts on 1 September 2027')
            ->assertDontSee('Neighbour College')->assertDontSee('For primary schools')->assertDontSee('New fee schedule');
        $this->assertSame(['St Mary'], $board->viewData('rows')->map(fn ($row) => $row->institution->name)->all());

        $rules = $this->get(route('body.compliance.regulations.index'))->assertOk()
            ->assertDontSee('For primary schools')->assertDontSee('Given up')->assertDontSee('Copy for next year')->assertDontSee('Retire');
        $this->assertSame(['Fees of next year', 'Fees of the diocese'], $rules->viewData('regulations')->pluck('title')->sort()->values()->all());

        $page = $this->get(route('body.compliance.show', [$this->rule->id, $this->school]))->assertOk()
            ->assertSee('What the rule allows: 1 fee')->assertSee('above schedule')
            ->assertDontSee('Save matching')->assertDontSee('Open follow-up');
        $this->assertDoesNotMatchRegularExpression(self::NEIGHBOURS_FEE, $page->getContent());

        // His Overview says how his school stands on them.
        $this->get(route('body.dashboard'))->assertOk()->assertSee('Following the rules')->assertDontSee('Neighbour College');
    }

    public function test_he_cannot_open_another_school_nor_change_anything(): void
    {
        $this->as($this->liaison)->get(route('body.compliance.show', [$this->rule->id, $this->neighbour]))->assertNotFound();

        $here = [$this->rule->id, $this->school];
        $case = ComplianceCase::create(['regulation_id' => $this->rule->id, 'institution_id' => $this->school->id, 'status' => 'open', 'note' => 'Between colleagues at the office.', 'opened_by' => $this->person('Sr Agnes', 'education_secretary', $this->body)->id]);

        foreach ([
            route('body.compliance.mappings', $here), route('body.compliance.waiver', $here), route('body.compliance.attest', $here),
            route('body.compliance.cases.open', $here), route('body.compliance.cases.change', [...$here, $case]), route('body.compliance.cases.close', [...$here, $case]),
            route('body.compliance.regulations.store'), route('body.compliance.regulations.toggle', $this->rule), route('body.compliance.regulations.copy', $this->rule),
        ] as $url) {
            // A rule of the diocese is not even found from inside a deanery, to change it.
            $this->assertContains($this->post($url, ['outcome' => 'Closed by me, thank you.'])->status(), [403, 404], $url);
        }
        foreach ([route('body.compliance.regulations.create'), route('body.compliance.regulations.edit', $this->rule), route('body.compliance.regulations.next', $this->rule)] as $url) {
            $this->assertContains($this->get($url)->status(), [403, 404], $url);
        }
        $this->assertSame('open', $case->fresh()->status);

        // What the office wrote for itself is not shown; what he was given is, and he may close it.
        $this->get(route('body.compliance.show', $here))->assertDontSee('Between colleagues at the office.');
        $this->get(route('body.compliance.index'))->assertSee('None has been given to you.');
        $case->update(['assigned_to' => $this->liaison->id]);
        $this->get(route('body.dashboard'))->assertSee('Follow-up given to you: St Mary');
        $this->get(route('body.compliance.show', $here))->assertSee('Between colleagues at the office.');
        $this->post(route('body.compliance.cases.close', [...$here, $case]), ['outcome' => 'The fee was put right.'])->assertRedirect();
        $this->assertSame('closed', $case->fresh()->status);
    }

    public function test_nothing_of_another_school_reaches_him_by_the_bubble_or_the_assistant(): void
    {
        ComplianceCase::create(['regulation_id' => $this->rule->id, 'institution_id' => $this->neighbour->id, 'status' => 'open', 'note' => 'About the neighbour', 'opened_by' => $this->liaison->id, 'assigned_to' => $this->liaison->id, 'due_on' => '2026-12-01']);
        $this->question($this->neighbour, 'final_restated', '2026-11', ['severity' => 'high']);

        $this->as($this->liaison);
        $said = json_encode([app(ActivityService::class)->for($this->liaison), app(BodyAssistant::class)->brief($this->liaison)], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('St Mary', $said);
        $this->assertStringNotContainsString('eighbour', $said);
        $this->assertDoesNotMatchRegularExpression(self::NEIGHBOURS_FEE, $said);

        foreach (['body.dashboard', 'body.findings.index', 'body.compliance.index', 'body.compliance.regulations.index', 'body.guide'] as $page) {
            $this->get(route($page))->assertOk()->assertDontSee('eighbour');
        }
    }

    public function test_the_questions_about_money_kept_from_him_are_said_and_never_read_as_all_is_well(): void
    {
        $this->question($this->school, 'cash_share_high');
        $this->question($this->school, 'collection_gap');
        $this->question($this->neighbour, 'collection_gap');

        $page = $this->as($this->liaison)->get(route('body.dashboard'))->assertOk()
            ->assertSee('2 questions about money are open. Your role does not show them.')
            ->assertSee('2 about money, not shown to you')
            ->assertDontSee('Nothing at the moment.')
            ->assertDontSee('Fees taken mostly in cash');
        $tile = collect($page->viewData('overview')->tiles)->firstWhere('label', 'To look into');
        $this->assertSame('0', $tile->value);
        $this->assertNotSame('good', $tile->tone, 'No tick over what is hidden.');

        $this->get(route('body.findings.index'))->assertOk()->assertSee('2 questions about money are open. Your role does not show them.');
        // Among the answered ones nothing is claimed about the open ones.
        $this->get(route('body.findings.index', ['status' => 'explained']))->assertOk()->assertDontSee('questions about money are open');

        // Whoever may see the money sees the questions themselves instead.
        $this->as($this->person('Mr Tabi', 'bursary_head', $this->body))->get(route('body.dashboard'))->assertOk()
            ->assertSee('Fewer fees collected than expected')->assertDontSee('Your role does not show');
    }

    public function test_a_hospitals_liaison_reads_the_same_pages_in_the_words_of_health(): void
    {
        $health = $this->makeBody('Health Services', null, ['sector' => 'health', 'type' => 'Health Services']);
        $hospital = $this->makeSchool($health, 'Shisong Hospital', ['type' => 'health']);
        $rule = Regulation::withoutBodyScope()->create(['body_id' => $health->id, 'area' => 'other', 'check_type' => Regulation::ATTESTATION, 'title' => 'Monthly drug count', 'effective_from' => '2026-01-01']);
        $liaison = $this->person('Liaison of Shisong', 'institution_liaison', $health, $hospital);

        $this->as($liaison);
        foreach ([route('body.compliance.index'), route('body.compliance.regulations.index'), route('body.compliance.show', [$rule->id, $hospital]), route('body.findings.index')] as $url) {
            $text = strip_tags(preg_replace('~<(script|style)\b.*?</\1>~s', '', $this->get($url)->assertOk()->getContent()));
            $this->assertDoesNotMatchRegularExpression('/\b(schools?|pupils?|deaner(y|ies))\b/i', $text, $url);
        }
    }

    public function test_a_body_with_both_never_names_a_rule_for_schools_on_the_health_board(): void
    {
        $both = $this->makeBody('Archdiocese of Both', null, ['sector' => 'both']);
        $this->makeSchool($both, 'Shisong Hospital', ['type' => 'health']);
        $this->makeSchool($both, 'St Clare');
        $this->schedule($both, ['title' => 'Secondary fees', 'applies_to' => 'school_secondary']);
        $this->schedule($both, ['title' => 'Primary fees', 'applies_to' => 'school_primary']);
        $this->as($this->person('Sr Agnes', 'education_secretary', $both));

        $this->post(route('body.panel', 'health'));
        $this->get(route('body.compliance.index'))->assertOk()
            ->assertSee('Shisong Hospital')->assertDontSee('Secondary fees')->assertDontSee('Primary fees');
        // In the schools panel the rule that covers none of them yet is named.
        $this->post(route('body.panel', 'schools'));
        $this->get(route('body.compliance.index'))->assertOk()
            ->assertSee('St Clare')->assertSee('Secondary fees')->assertSee('Primary fees')->assertSee('applies to none of the schools shown here');
    }

    public function test_the_migration_gives_the_right_to_consoles_already_running(): void
    {
        $role = Role::where('name', 'institution_liaison')->firstOrFail();
        $right = Permission::where('name', 'compliance.view')->firstOrFail();
        $role->permissions()->detach($right->id);
        // A role the body made for itself keeps what it was given, and no more.
        $own = Role::create(['name' => 'own_role', 'display_name' => 'Own role', 'is_system' => false, 'body_id' => $this->body->id]);
        $own->permissions()->sync([Permission::where('name', 'report.view')->value('id')]);

        (require database_path('migrations/2026_12_25_000022_let_a_liaison_read_the_rules.php'))->up();

        $this->assertTrue($role->permissions()->where('name', 'compliance.view')->exists());
        $this->assertFalse($role->permissions()->where('name', 'compliance.manage')->exists());
        $this->assertFalse($role->permissions()->where('name', 'finance.view')->exists());
        $this->assertSame(['report.view'], $own->permissions()->pluck('name')->all());
    }

    public function test_the_amounts_of_a_rule_are_money_so_only_whoever_may_see_the_money_reads_them(): void
    {
        $here = route('body.compliance.show', [$this->rule->id, $this->school]);
        $coordinator = $this->person('Mrs Without Money', 'health_coordinator', $this->body);
        $bursar = $this->person('Fr Bursar', 'bursary_head', $this->body);

        foreach ([$this->liaison, $coordinator] as $person) {
            $page = $this->as($person)->get($here)->assertOk()
                ->assertSee('above schedule')->assertSee('What the rule allows: 1 fee')->assertSee('Form 1')
                ->assertSee('The amounts are shown only to people who may see the money.')
                ->assertDontSee('Charged')->assertDontSee('Allowed');
            $this->assertDoesNotMatchRegularExpression('/120[\s\x{00a0}\x{202f},.]?000|100[\s\x{00a0}\x{202f},.]?000|\+\s?20[\s\x{00a0}\x{202f},.]?000/u', $page->getContent());
        }

        $this->as($bursar)->get($here)->assertOk()->assertSee(money_text('120000'))->assertSee(money_text('100000'))
            ->assertSee('Charged')->assertDontSee('The amounts are shown only to people who may see the money.');
    }

    public function test_a_fee_schedule_is_written_only_by_whoever_may_see_the_money(): void
    {
        $coordinator = $this->person('Mrs Without Money', 'health_coordinator', $this->body);
        $this->as($coordinator);

        // Neither the rule's own amounts nor those a school charges, filled in to save typing.
        foreach ([
            route('body.compliance.regulations.create'), route('body.compliance.regulations.create', ['copy_from' => $this->school->uuid]),
            route('body.compliance.regulations.edit', $this->rule), route('body.compliance.regulations.next', $this->rule),
        ] as $url) {
            $this->get($url)->assertForbidden();
        }
        $written = ['title' => 'Mine', 'area' => 'fees', 'check_type' => Regulation::FEE_SCHEDULE, 'effective_from' => '2026-09-01', 'items' => [['level' => 'Form 1', 'category' => 'Tuition', 'amount' => '1']]];
        $this->post(route('body.compliance.regulations.store'), $written)->assertForbidden();
        $this->put(route('body.compliance.regulations.update', $this->rule), $written)->assertForbidden();
        $this->post(route('body.compliance.regulations.copy', $this->rule), ['title' => 'Mine', 'effective_from' => '2027-09-01'])->assertForbidden();
        $this->assertSame('100000.00', (string) $this->rule->feeItems()->first()->amount);

        foreach (['body.compliance.index', 'body.compliance.regulations.index'] as $page) {
            $this->get(route($page))->assertOk()->assertDontSee('New fee schedule')
                ->assertDontSee(route('body.compliance.regulations.edit', $this->rule))->assertDontSee(route('body.compliance.regulations.next', $this->rule));
        }

        // A rule a person confirms has no amounts: that one is his to write.
        $this->get(route('body.compliance.regulations.create', ['type' => Regulation::ATTESTATION]))->assertOk();
        $this->post(route('body.compliance.regulations.store'), ['title' => 'PTA each term', 'area' => 'other', 'check_type' => Regulation::ATTESTATION, 'effective_from' => '2026-09-01'])->assertRedirect();
        $this->get(route('body.compliance.regulations.edit', Regulation::withoutBodyScope()->where('title', 'PTA each term')->firstOrFail()))->assertOk();
    }
}
