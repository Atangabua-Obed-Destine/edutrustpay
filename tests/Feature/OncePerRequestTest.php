<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Finding;
use App\Models\Institution;
use App\Models\Regulation;
use App\Models\RegulationAttestation;
use App\Models\RegulationMapping;
use App\Models\RegulationWaiver;
use App\Models\User;
use App\Support\BodyContext;
use App\Support\Sector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsSchools;
use Tests\TestCase;

/**
 * What a page needs is read once, not once for every school, and what is
 * remembered for that is never remembered for anybody else.
 */
class OncePerRequestTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    private const PAGES = [
        '/body', '/body/institutions', '/body/findings', '/body/compliance', '/body/live', '/body/pupils-and-staff', '/body/all-staff',
        '/body/consolidation', '/body/consolidation?view=year', '/body/consolidation?period=2026-11&from=2026-09', '/body/owed', '/body/budgets', '/body/daybook/compare', '/body/activity',
    ];

    private Body $body;

    private Body $north;

    private Body $south;

    private Regulation $fees;

    private Regulation $confirmed;

    private int $made = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startSchoolsConsole();

        // Told what it manages: a test counts as a command, where the guess is made again each time.
        $this->body = $this->makeBody('Archdiocese of Bamenda', null, ['sector' => Sector::SCHOOLS]);
        $this->north = $this->makeBody('North Deanery', $this->body, ['sector' => Sector::SCHOOLS]);
        $this->south = $this->makeBody('South Deanery', $this->body, ['sector' => Sector::SCHOOLS]);
        $this->fees = $this->schedule($this->body);
        $this->confirmed = Regulation::withoutBodyScope()->create(['body_id' => $this->body->id, 'area' => 'safety', 'check_type' => 'attestation', 'title' => 'Fire drill', 'effective_from' => '2026-09-01']);
    }

    // ------------------------------------------------- once, however many schools

    public function test_a_page_asks_the_database_no_more_for_twelve_schools_than_for_four(): void
    {
        $secretary = $this->person('Sr Agnes', 'education_secretary', $this->body);
        $noMoney = $this->person('Mrs Ngwa', 'health_coordinator', $this->body);

        $this->schools(4);
        $withoutMoney = ['/body', '/body/findings', '/body/findings?part='.$this->north->id, '/body/compliance'];
        $few = [$this->queries($secretary, self::PAGES), $this->queries($noMoney, $withoutMoney)];

        $this->schools(8);
        $many = [$this->queries($secretary, self::PAGES), $this->queries($noMoney, $withoutMoney)];

        $this->assertSame($few, $many);
        $this->assertLessThan(60, max($many[0]));
    }

    public function test_the_hidden_questions_of_many_schools_are_counted_as_for_each_alone(): void
    {
        $this->schools(3);
        [$a, $b, $c] = Institution::withoutBodyScope()->orderBy('id')->get()->all();
        $this->question($a, 'collection_gap');
        $this->question($b, 'cash_share_high', '2026-10');
        $this->question($c, 'unbalanced_ledger', '2026-10', ['status' => Finding::ACCEPTED]);

        $this->as($this->person('Mrs Ngwa', 'health_coordinator', $this->body));
        $counts = Finding::hiddenOpenCounts([$a->id, $b->id, $c->id]);
        $this->assertSame([2, 1, 1], [$counts[$a->id], $counts[$b->id], $counts[$c->id]]);
        foreach ([$a, $b, $c] as $school) {
            $this->assertSame(Finding::hiddenOpenCount($school->id), $counts[$school->id]);
        }

        $this->as($this->person('Dean of the North', 'health_coordinator', $this->north));
        $this->assertSame(Institution::query()->pluck('id')->sort()->values()->all(), Finding::hiddenOpenCounts([$a->id, $b->id, $c->id])->keys()->sort()->values()->all(), 'A school that is not his is not counted for him.');

        $this->as($this->person('Sr Agnes', 'education_secretary', $this->body));
        $this->assertSame([], Finding::hiddenOpenCounts([$a->id])->all(), 'Nothing is hidden from who sees the money.');
    }

    public function test_the_board_of_all_schools_says_what_each_school_says_alone(): void
    {
        $this->schools(5);
        $schools = Institution::withoutBodyScope()->orderBy('id')->get();
        // Of two waivers the later one stands, and one that was taken back does not.
        RegulationWaiver::create(['regulation_id' => $this->fees->id, 'institution_id' => $schools[0]->id, 'reason' => 'The newer reason.', 'expires_on' => '2027-02-01']);
        RegulationWaiver::create(['regulation_id' => $this->fees->id, 'institution_id' => $schools[1]->id, 'reason' => 'Taken back.', 'expires_on' => '2027-02-01', 'revoked_at' => now()]);
        // The newest month carries no fees, so the month before it is the one to go by.
        $this->sendReport($schools[2], [], null, '2026-12');

        $this->as($this->person('Sr Agnes', 'education_secretary', $this->body));
        $service = app(\App\Services\ComplianceService::class);
        $rows = $service->board($schools)['rows'];

        foreach ($schools as $i => $school) {
            foreach ([$this->fees, $this->confirmed] as $rule) {
                $alone = $service->check($rule, $school);
                $cell = $rows[$i]->cells[$rule->id];
                $this->assertSame([$alone->state, $alone->found, $alone->summary, $alone->waiver?->id, $alone->report?->period], [$cell->state, $cell->found, $cell->summary, $cell->waiver?->id, $cell->report?->period]);
            }
        }

        $this->assertStringContainsString('The newer reason.', $rows[0]->cells[$this->fees->id]->summary);
        $this->assertStringNotContainsString('Taken back.', $rows[1]->cells[$this->fees->id]->summary);
        $this->assertSame('2026-11', $rows[2]->cells[$this->fees->id]->report->period);
    }

    // ------------------------------------------------- never for anybody else

    public function test_the_next_person_never_gets_the_body_of_the_one_before(): void
    {
        $north = $this->person('Dean of the North', 'education_secretary', $this->north);
        $south = $this->person('Dean of the South', 'education_secretary', $this->south);
        $this->makeSchool($this->north, 'St Mary');
        $this->makeSchool($this->south, 'St Paul');

        // Nobody calls flush() between them: the memo has to know whom it is for.
        $this->actingAs($north);
        $this->assertSame([$this->north->id, ['St Mary']], [BodyContext::currentBody()->id, Institution::query()->pluck('name')->all()]);
        $this->actingAs($south);
        $this->assertSame([$this->south->id, ['St Paul']], [BodyContext::currentBody()->id, Institution::query()->pluck('name')->all()]);

        // And in two requests one after the other in one process, as in a worker that stays up.
        foreach ([[$north, 'St Mary', 'St Paul'], [$south, 'St Paul', 'St Mary']] as [$person, $own, $other]) {
            $this->actingAs($person)->get('/body/institutions')->assertOk()->assertSee($own)->assertDontSee($other);
        }
    }

    public function test_a_person_moved_to_another_body_is_there_at_once(): void
    {
        $person = $this->person('Dean', 'education_secretary', $this->north);
        $this->actingAs($person);
        $this->assertSame($this->north->id, BodyContext::currentBody()->id);

        $person->update(['body_id' => $this->south->id]);
        $this->assertSame($this->south->id, BodyContext::currentBody()->id);
        $this->assertSame([$this->south->id], BodyContext::scopeIds());
    }

    public function test_nothing_is_remembered_with_nobody_signed_in(): void
    {
        $this->actingAs($this->person('Dean', 'education_secretary', $this->north));
        $this->assertSame($this->north->id, BodyContext::currentBody()->id);

        // What a job in the queue or a command at night meets in the same process.
        $this->app['auth']->forgetGuards();
        $this->assertNull(BodyContext::currentBody());
        $this->assertSame([], BodyContext::scopeIds());
        $this->makeSchool($this->south, 'St Paul');
        $this->assertSame(1, Institution::query()->count(), 'A job sees every school, not those of the last person.');

        $this->assertCount(3, BodyContext::subtreeIds($this->body->id));
        DB::table('bodies')->where('id', $this->south->id)->update(['path' => '/99/']);
        $this->assertCount(2, BodyContext::subtreeIds($this->body->id), 'And each looks at the tree as it is.');
    }

    public function test_looking_through_the_eyes_of_a_body_begins_and_ends_with_the_banner(): void
    {
        $operator = User::create(['name' => 'Operator', 'email' => 'operator@example.test', 'password' => 'password', 'role' => 'super_admin']);
        $this->actingAs($operator);
        $all = BodyContext::accessibleIds();
        $this->assertCount(3, $all);

        BodyContext::impersonate($this->south);
        $this->assertSame([$this->south->id, [$this->south->id]], [BodyContext::currentBody()->id, BodyContext::accessibleIds()]);

        // Written to the session without the helper, as a request that brings its session does.
        session([BodyContext::IMPERSONATION_KEY => $this->north->id]);
        $this->assertSame([$this->north->id, [$this->north->id]], [BodyContext::currentBody()->id, BodyContext::scopeIds()]);

        BodyContext::stopImpersonating();
        $this->assertSame($all, BodyContext::accessibleIds());
        $this->assertNull(BodyContext::chromeBody());
    }

    public function test_choosing_another_of_his_bodies_is_followed(): void
    {
        $this->actingAs($this->person('Sr Agnes', 'education_secretary', $this->body));
        $this->assertSame($this->body->id, BodyContext::currentBody()->id);

        session([BodyContext::SESSION_KEY => $this->south->id]);
        $this->assertSame([$this->south->id, [$this->south->id]], [BodyContext::currentBody()->id, BodyContext::scopeIds()]);

        BodyContext::set($this->north->id);
        $this->assertSame($this->north->id, BodyContext::currentBody()->id);
    }

    public function test_a_change_to_the_tree_or_to_the_body_is_seen_in_the_same_request(): void
    {
        $this->actingAs($this->person('Sr Agnes', 'education_secretary', $this->body));
        $this->assertSame([3, Sector::SCHOOLS], [count(BodyContext::scopeIds()), Sector::panel()]);

        $east = Body::create(['name' => 'East Deanery', 'parent_body_id' => $this->body->id]);
        $this->assertContains($east->id, BodyContext::scopeIds());

        $east->update(['parent_body_id' => null]);
        $this->assertNotContains($east->id, BodyContext::scopeIds());

        $this->north->delete();
        $this->assertNotContains($this->north->id, BodyContext::scopeIds());

        Body::findOrFail($this->body->id)->update(['name' => 'Archdiocese of Buea', 'sector' => Sector::BOTH]);
        $this->assertSame('Archdiocese of Buea', BodyContext::currentBody()->name);
        $this->assertSame([true, Sector::SCHOOLS], [Sector::hasPanels(), Sector::panel()]);
        $this->makeSchool($this->body, 'Mbingo Health Centre', ['type' => 'health', 'system' => 'paxhitestbed']);
        $this->makeSchool($this->body, 'St Mary');

        // The panel chosen is part of what is asked, not of what is remembered.
        $this->assertSame(['St Mary'], Institution::query()->pluck('name')->all());
        $this->withSession([Sector::sessionKey() => Sector::HEALTH])->get('/body/institutions')->assertOk()->assertSee('Mbingo Health Centre')->assertDontSee('St Mary');
        $this->withSession([Sector::sessionKey() => Sector::SCHOOLS])->get('/body/institutions')->assertOk()->assertSee('St Mary')->assertDontSee('Mbingo Health Centre');
    }

    // ------------------------------------------------------------------ helpers

    /** Schools that each have one of everything the pages read school by school. */
    private function schools(int $count): void
    {
        $signedIn = auth()->user();
        $this->app['auth']->forgetGuards();

        for ($i = 0; $i < $count; $i++) {
            $n = ++$this->made;
            $school = $this->makeSchool($n % 2 ? $this->north : $this->south, 'School '.$n, ['live_from' => '2026-09-01']);
            $this->sendReport($school, [['Form 1', 'Tuition', '100000.00', 30], ['Form One', 'Levy', '5000.00', 30]], $n % 4 ? ['expected' => '900.00', 'collected' => '300.00', 'owed' => '600.00'] : null);
            DB::table('period_reports')->where('institution_id', $school->id)->update(['group_names' => json_encode(['71' => 'Fees of '.$n])]);
            $school->update(['last_report_at' => now()]);
            RegulationMapping::create(['regulation_id' => $this->fees->id, 'institution_id' => $school->id, 'school_level' => 'Form One', 'school_category' => 'Levy', 'ignored' => true]);
            RegulationAttestation::create(['regulation_id' => $this->confirmed->id, 'institution_id' => $school->id, 'outcome' => 'complies', 'note' => 'Seen.', 'valid_until' => '2027-06-30']);
            if ($n % 2) {
                RegulationWaiver::create(['regulation_id' => $this->fees->id, 'institution_id' => $school->id, 'reason' => 'Agreed.', 'expires_on' => '2027-01-31']);
            }
            $this->question($school, 'cash_share_high');
            $this->question($school, 'not_reporting', '2026-11', ['title' => 'Not about money']);
        }

        if ($signedIn) {
            $this->actingAs($signedIn);
        }
    }

    /** @return array<string, int> page => how often it asked the database */
    private function queries(User $person, array $pages): array
    {
        // The first visit also notes what is done of the set-up; it is not the one to count.
        $this->as($person)->get('/body');
        $asked = [];

        foreach ($pages as $page) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->get($page)->assertOk();
            $asked[$page] = count(DB::getQueryLog());
            DB::disableQueryLog();
        }

        return $asked;
    }
}
