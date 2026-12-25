<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Institution;
use App\Models\User;
use App\Services\ActivityService;
use App\Services\OverviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSchools;
use Tests\TestCase;

/**
 * The Overview with many schools: who needs attention first, one line for each
 * kind of question, and no total that hides a school that sent nothing.
 */
class OverviewTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    private Body $body;

    private Body $north;

    private Body $south;

    private User $bursar;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startSchoolsConsole();
        $this->body = $this->makeBody('Diocese of Bamenda');
        $this->north = $this->makeBody('North Deanery', $this->body);
        $this->south = $this->makeBody('South Deanery', $this->body);
        $this->bursar = $this->person('Mr Tabi', 'bursary_head', $this->body);
    }

    /** Ten schools, five to each deanery: School 01 sent nothing, 02 breaks the rule, 03 has an urgent question. */
    private function tenSchools(): \Illuminate\Support\Collection
    {
        $this->schedule($this->body);
        $schools = collect(range(1, 10))->map(fn (int $n) => $this->makeSchool($n <= 5 ? $this->north : $this->south, sprintf('School %02d', $n), ['contact_name' => 'Principal '.$n, 'contact_phone' => '67700000'.$n]));

        foreach ($schools->slice(1) as $i => $school) {
            $this->sendReport($school, [['Form 1', 'Tuition', $i === 1 ? '150000.00' : '100000.00', 30]], ['expected' => '1000.00', 'collected' => '400.00', 'owed' => '600.00']);
        }

        $this->question($schools[2], 'final_restated', '2026-11', ['severity' => 'high']);

        return $schools;
    }

    public function test_those_that_need_attention_come_first_and_the_rest_are_folded(): void
    {
        $this->tenSchools();

        $page = $this->as($this->bursar)->get(route('body.dashboard'))->assertOk();
        $overview = $page->viewData('overview');

        $this->assertSame(['School 01', 'School 02', 'School 03'], $overview->attention->map(fn ($row) => $row->institution->name)->all());
        $this->assertCount(7, $overview->others);
        $page->assertSee('3 schools need your attention')
            ->assertSee('7 schools with nothing to do')
            // Folded on the screen, open on paper.
            ->assertSee('data-open-on-paper', false)
            // Whom to ring, beside the one that sent nothing.
            ->assertSee('Principal 1')->assertSee('tel:677000001', false)
            ->assertDontSee('Principal 4');
    }

    public function test_on_paper_it_is_a_few_sheets_without_the_steps_and_the_long_tables(): void
    {
        $this->tenSchools();
        $page = $this->as($this->bursar)->get(route('body.dashboard'))->assertOk()
            ->assertSee('Start here')->assertSee('Show each of the 10 schools')->getContent();

        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8"?>'.$page);
        $find = new \DOMXPath($document);

        // What to do each month is for the screen.
        $this->assertStringContainsString('no-print', $find->query('//section[@aria-labelledby="start-here"]')->item(0)->getAttribute('class'));

        // Of what is folded only the schools with nothing to do are opened for paper.
        $opened = $find->query('//details[@data-open-on-paper]');
        $this->assertSame(1, $opened->length);
        $this->assertStringContainsString('7 schools with nothing to do', $opened->item(0)->textContent);

        // The long tables stay shut, and the words to open them are not printed either.
        $long = $find->query('//details[not(@data-open-on-paper)]/summary[contains(., "Show each of the 10 schools")]');
        $this->assertGreaterThan(0, $long->length);
        foreach ($long as $summary) {
            $this->assertStringContainsString('no-print', $summary->getAttribute('class'));
        }
    }

    public function test_a_short_list_is_not_folded(): void
    {
        foreach (range(1, OverviewService::FOLD_ABOVE) as $n) {
            $this->sendReport($this->makeSchool($this->north, 'School '.$n));
        }

        $this->as($this->bursar)->get(route('body.dashboard'))->assertOk()
            ->assertSee('School 8')->assertDontSee('with nothing to do')->assertDontSee('Show each of the');
    }

    public function test_a_total_says_how_many_schools_it_covers_and_gives_the_share_collected(): void
    {
        $schools = $this->tenSchools();
        // One sends what it collected and not what it expects: it is no part of the share.
        $odd = $this->makeSchool($this->south, 'School 11');
        $this->sendReport($odd, [], ['expected' => null, 'collected' => '5000.00', 'owed' => null]);

        $page = $this->as($this->bursar)->get(route('body.dashboard'))->assertOk();
        $page->assertSeeInOrder(['Fees for the school year', 'Expected', 'for 9 of 11 schools', 'Collected', 'for 10 of 11 schools', 'Share paid', '40%', 'for 9 of 11 schools'])
            ->assertSee('Less than half of the fees paid at 9 schools')
            // Nobody sent income or spending: said in words, never as nought.
            ->assertDontSee('for 0 of');

        // All of them sent: nothing to add beside the total.
        $schools[0]->delete();
        $odd->delete();
        $this->as($this->bursar)->get(route('body.dashboard'))->assertOk()->assertSee('40%')->assertDontSee('for 9 of 9');
    }

    public function test_the_same_question_at_several_schools_is_one_line_with_a_link_to_the_list(): void
    {
        $schools = $this->tenSchools();
        foreach ($schools->take(6) as $school) {
            $this->question($school, 'cash_share_high', '2026-10');
            $this->question($school, 'cash_share_high', '2026-11');
        }
        foreach (['collection_gap', 'unbalanced_ledger', 'backdated_entries', 'unposted_backlog', 'not_reporting', 'another_rule'] as $rule) {
            $this->question($schools[8], $rule);
        }

        $page = $this->as($this->bursar)->get(route('body.dashboard'))->assertOk();
        $questions = $page->viewData('overview')->questions;
        $this->assertSame('final_restated', $questions->first()->rule, 'The most serious first.');
        $this->assertCount(6, $questions->firstWhere('rule', 'cash_share_high')->groups, 'Schools, not months.');

        $page->assertSee('Fees taken mostly in cash:')->assertSee('6 schools')
            ->assertSee(route('body.findings.index', ['rule' => 'cash_share_high']), false)
            // Eight kinds are open; six lines, and the rest behind one link.
            ->assertSee('2 more kinds of question');
        $section = \Illuminate\Support\Str::between($page->getContent(), 'id="look-into"', '</section>');
        $this->assertSame(6, preg_match_all('/Act now|Needs action|Worth a look/', $section));
    }

    public function test_one_deanery_or_one_type_at_a_time(): void
    {
        $this->tenSchools();
        $primary = $this->makeSchool($this->south, 'Primary 1', ['type' => 'school_primary']);
        $this->question($primary, 'cash_share_high');

        $page = $this->as($this->bursar)->get(route('body.dashboard', ['part' => $this->south->id]))->assertOk();
        $this->assertSame(['Primary 1', 'School 06', 'School 07', 'School 08', 'School 09', 'School 10'], $page->viewData('overview')->rows->map(fn ($row) => $row->institution->name)->all());
        $page->assertSee('for 5 of 6 schools')
            // The choice goes with the links that leave the page; the menu still counts everything.
            ->assertSee(e(route('body.compliance.index', ['part' => $this->south->id])), false)
            ->assertViewHas('openFindingCount', 2);

        $page = $this->get(route('body.dashboard', ['part' => $this->south->id, 'kind' => 'school_primary']))->assertOk();
        $this->assertCount(1, $page->viewData('overview')->rows);

        // A dean is offered nothing outside his own deanery.
        $dean = $this->person('Dean of the North', 'education_secretary', $this->north);
        $page = $this->as($dean)->get(route('body.dashboard', ['part' => $this->south->id]))->assertOk();
        $this->assertCount(5, $page->viewData('overview')->rows);
        $page->assertDontSee('South Deanery')->assertDontSee('School 06');
    }

    public function test_the_names_in_the_bubble_lead_to_the_list_that_says_whom_to_call(): void
    {
        $this->tenSchools();
        // Not started yet, so nobody waits for its report.
        $this->makeSchool($this->north, 'School of next year', ['live_from' => '2027-09-01']);

        $this->as($this->bursar);
        $lines = collect(app(ActivityService::class)->for($this->bursar)['items']);
        $missing = $lines->first(fn ($line) => str_starts_with($line['id'], 'missing:'));

        $this->assertStringContainsString('1 of 10 have not sent November 2026 yet', $missing['title']);
        $this->assertStringContainsString('School 01', $missing['text']);
        $this->assertSame(route('body.dashboard', ['period' => '2026-11']).'#schools', $missing['url']);
        $this->get($missing['url'])->assertOk()->assertSee('id="schools"', false)->assertSee('677000001');
    }

    public function test_the_board_can_be_kept_to_one_deanery_and_puts_a_broken_rule_first(): void
    {
        $this->tenSchools();
        $this->schedule($this->body, ['title' => 'Of primary schools only', 'applies_to' => 'school_primary']);
        // At a school the rule covers, in words and not by colour alone.
        $page = $this->as($this->bursar)->get(route('body.compliance.index', ['part' => $this->north->id]))->assertOk();
        $names = $page->viewData('rows')->map(fn ($row) => $row->institution->name)->all();
        $this->assertSame(['School 02', 'School 01'], array_slice($names, 0, 2), 'Broken first, then what cannot be checked.');
        $this->assertCount(5, $names);
        $page->assertSee('rule broken')->assertSee('cannot be checked')
            ->assertSee('class="stack', false)
            ->assertSee('Of primary schools only');
        $this->assertSame(['Fees 2026/2027'], $page->viewData('regulations')->pluck('title')->all(), 'A rule for nobody in the list takes no column.');
        $this->assertSame(['Of primary schools only'], $page->viewData('elsewhere')->pluck('title')->all());
    }
}
