<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Institution;
use App\Models\Regulation;
use App\Models\RegulationMapping;
use App\Models\User;
use App\Services\ComplianceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSchools;
use Tests\TestCase;

/**
 * A rule says whether it is checked today, the next year's is copied from it
 * with the matching done by hand, and many fees are put outside it at once.
 */
class RulesByYearTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    private Body $body;

    private Institution $school;

    private User $secretary;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startSchoolsConsole();
        $this->body = $this->makeBody('Diocese of Bamenda');
        $this->school = $this->makeSchool($this->body, 'St Mary');
        $this->secretary = $this->person('Sr Agnes', 'education_secretary', $this->body);
        $this->as($this->secretary);
    }

    public function test_a_rule_reads_starts_on_in_force_or_ended_on_from_its_dates(): void
    {
        $this->schedule($this->body, ['title' => 'Of last year', 'effective_from' => '2025-09-01', 'effective_to' => '2026-08-31']);
        $this->schedule($this->body, ['title' => 'Of this year']);
        $this->schedule($this->body, ['title' => 'Of next year', 'effective_from' => '2027-09-01']);
        // The last day of a rule is still a day it is checked on.
        $today = $this->schedule($this->body, ['title' => 'Ends today', 'effective_to' => '2026-12-15']);
        $this->assertSame(Regulation::IN_FORCE, $today->standing());

        $this->get(route('body.compliance.regulations.index'))->assertOk()
            ->assertSeeInOrder(['From', 'Until', 'Status'])
            ->assertSee('ended on 31 August 2026')
            ->assertSee('starts on 1 September 2027')
            ->assertSee('no end date');

        // The board leaves them out, and says so.
        $page = $this->get(route('body.compliance.index'))->assertOk();
        $page->assertSeeInOrder(['Not checked today', 'Of last year', 'ended on 31 August 2026', 'Of next year', 'starts on 1 September 2027']);
        $board = app(ComplianceService::class)->board(Institution::query()->get());
        $this->assertSame(['Ends today', 'Of this year'], $board['regulations']->pluck('title')->all());
        $this->assertSame(['Of last year', 'Of next year'], $board['notChecked']->pluck('title')->all());
    }

    public function test_the_message_after_saving_says_when_checking_begins(): void
    {
        $form = ['title' => 'Fees 2027/2028', 'area' => 'fees', 'check_type' => 'fee_schedule', 'fee_mode' => 'maximum', 'items' => [['level' => 'Form 1', 'category' => 'Tuition', 'amount' => '110 000']]];

        $this->post(route('body.compliance.regulations.store'), $form + ['effective_from' => '2027-09-01'])
            ->assertSessionHas('success', 'Fees 2027/2028 is saved. Checking begins on 1 September 2027. Until then nothing is compared with it.');
        $this->post(route('body.compliance.regulations.store'), ['title' => 'Fees now'] + $form + ['effective_from' => '2026-12-15'])
            ->assertSessionHas('success', 'Fees now is now in force. Checking begins today.');

        // Changed so that it has already ended, it does not claim to be checked.
        $rule = Regulation::where('title', 'Fees now')->firstOrFail();
        $this->put(route('body.compliance.regulations.update', $rule), ['title' => 'Fees now'] + $form + ['effective_from' => '2026-09-01', 'effective_to' => '2026-11-30'])
            ->assertSessionHas('success', 'Fees now is saved, but it ended on 30 November 2026, so nothing is compared with it.');
    }

    public function test_copy_for_next_year_keeps_the_lines_and_every_schools_matching(): void
    {
        $other = $this->makeSchool($this->body, 'St Paul');
        $rule = $this->schedule($this->body, ['title' => 'Secondary fees 2026/2027', 'applies_to' => 'school_secondary', 'fee_mode' => 'exact'], [['Form 1', 'Tuition', '100000.00'], ['Form 2', 'Tuition', '90000.00']]);
        $line = $rule->feeItems->firstWhere('level', 'Form 2');
        RegulationMapping::create(['regulation_id' => $rule->id, 'institution_id' => $this->school->id, 'school_level' => 'Class Two', 'school_category' => 'School fees', 'regulation_fee_item_id' => $line->id]);
        RegulationMapping::create(['regulation_id' => $rule->id, 'institution_id' => $other->id, 'school_level' => 'Form 1', 'school_category' => 'Uniform', 'ignored' => true]);

        $this->get(route('body.compliance.regulations.next', $rule))->assertOk()
            ->assertSee('Secondary fees 2027/2028')->assertSee('2027-09-01')
            ->assertSee('Its 2 fees, with their amounts.')->assertSee('2 fees at 2 schools');

        $this->post(route('body.compliance.regulations.copy', $rule), ['title' => 'Secondary fees 2027/2028', 'effective_from' => '2027-09-01'])
            ->assertRedirect()->assertSessionHas('success');

        $next = Regulation::where('title', 'Secondary fees 2027/2028')->with('feeItems')->firstOrFail();
        $this->assertSame(['Form 1', 'Form 2'], $next->feeItems->pluck('level')->sort()->values()->all());
        $this->assertSame(['school_secondary', 'exact', '2027-09-01'], [$next->applies_to, $next->fee_mode, $next->effective_from->format('Y-m-d')]);
        $this->assertSame('2027-08-31', $rule->fresh()->effective_to->format('Y-m-d'), 'The old rule ends the day before.');

        $copied = RegulationMapping::where('regulation_id', $next->id)->get();
        $this->assertSame($next->feeItems->firstWhere('level', 'Form 2')->id, $copied->firstWhere('institution_id', $this->school->id)->regulation_fee_item_id, 'Matched to the new rule\'s own line.');
        $this->assertTrue((bool) $copied->firstWhere('institution_id', $other->id)->ignored);

        // The amounts are then changed for the new year, and the matching survives that.
        $this->put(route('body.compliance.regulations.update', $next), ['title' => $next->title, 'area' => 'fees', 'check_type' => 'fee_schedule', 'fee_mode' => 'exact', 'applies_to' => 'school_secondary', 'effective_from' => '2027-09-01', 'items' => [
            ['level' => 'Form 1', 'category' => 'Tuition', 'amount' => '110000'], ['level' => 'Form 2', 'category' => 'Tuition', 'amount' => '95000'],
        ]])->assertRedirect();
        $this->assertSame('95000.00', (string) $next->feeItems()->findOrFail(RegulationMapping::where('regulation_id', $next->id)->whereNotNull('regulation_fee_item_id')->firstOrFail()->regulation_fee_item_id)->amount);

        // A second click does not make a second rule, and a start before the old one is refused.
        $this->post(route('body.compliance.regulations.copy', $rule), ['title' => 'Secondary fees 2027/2028', 'effective_from' => '2027-09-01'])->assertSessionHasErrors('title');
        $this->post(route('body.compliance.regulations.copy', $rule), ['title' => 'Too early', 'effective_from' => '2026-09-01'])->assertSessionHasErrors('effective_from');
        $this->assertSame(2, Regulation::count());
    }

    public function test_only_those_who_set_rules_may_copy_one(): void
    {
        $rule = $this->schedule($this->body);
        $this->as($this->person('Mr Fon', 'auditor', $this->body));

        $this->get(route('body.compliance.regulations.index'))->assertOk()->assertDontSee('Copy for next year');
        $this->get(route('body.compliance.regulations.next', $rule))->assertForbidden();
        $this->post(route('body.compliance.regulations.copy', $rule), ['title' => 'Mine', 'effective_from' => '2027-09-01'])->assertForbidden();
        $this->assertSame(1, Regulation::count());
    }

    public function test_the_fees_left_in_one_class_or_in_all_are_put_outside_the_rule_at_once(): void
    {
        $rule = $this->schedule($this->body);
        $this->sendReport($this->school, [
            ['Form 1', 'Tuition', '100000.00', 30], ['Form 1', 'Uniform', '5000.00', 30],
            ['Class 1', 'Tuition', '40000.00', 20], ['Class 1', 'Uniform', '3000.00', 20], ['Class 2', 'Tuition', '40000.00', 20],
        ]);
        $page = route('body.compliance.show', [$rule->id, $this->school]);
        $save = route('body.compliance.mappings', [$rule->id, $this->school]);
        $states = fn () => app(ComplianceService::class)->check($rule->fresh('feeItems'), $this->school->fresh('body'))->lines->countBy('state')->all();
        // What the page sends: every fee, with what is chosen beside it.
        $table = fn (array $chosen = []) => collect(['Form 1|Uniform', 'Class 1|Tuition', 'Class 1|Uniform', 'Class 2|Tuition'])
            ->map(fn ($key) => ['level' => explode('|', $key)[0], 'category' => explode('|', $key)[1], 'target' => $chosen[$key] ?? ''])->all();

        $this->get($page)->assertOk()->assertSee('Class 1')->assertSee('outside this rule');
        $this->assertSame(['ok' => 1, 'unmatched' => 4], collect($states())->sortKeys()->all());

        $this->post($save, ['mappings' => $table(), 'outside' => 'class', 'outside_class' => 'Class 1'])->assertSessionHas('success', fn ($text) => str_contains($text, '2 fees are now outside this rule'));
        $this->assertSame(['ignored' => 2, 'ok' => 1, 'unmatched' => 2], collect($states())->sortKeys()->all());

        // What was chosen in the same click stays chosen; only what is still left goes.
        $item = (string) $rule->feeItems->first()->id;
        $this->post($save, ['mappings' => $table(['Class 1|Tuition' => 'ignore', 'Class 1|Uniform' => 'ignore', 'Class 2|Tuition' => $item]), 'outside' => 'all'])->assertSessionHas('success', fn ($text) => str_contains($text, '1 fee is now outside'));
        $this->assertSame(['ignored' => 3, 'ok' => 2], collect($states())->sortKeys()->all());

        // The class has to be said, and it is for those who set the rules.
        $this->post($save, ['mappings' => $table(), 'outside' => 'class'])->assertSessionHasErrors('outside_class');
        $this->as($this->person('Mr Fon', 'auditor', $this->body))->post($save, ['mappings' => $table(), 'outside' => 'all'])->assertForbidden();
    }

    /** The report did arrive: it is the rule that has not begun. */
    public function test_a_rule_not_begun_does_not_say_that_the_fee_figures_have_not_arrived(): void
    {
        $school = $this->makeSchool($this->body, 'St Jerome');
        $next = $this->schedule($this->body, ['title' => 'Of next year', 'effective_from' => '2027-09-01']);
        $now = $this->schedule($this->body, ['title' => 'Of this year']);
        $this->sendReport($school, [['Form 1', 'Tuition', '120000.00', 30]]);

        $this->get(route('body.compliance.show', [$next->id, $school]))->assertOk()
            ->assertSee('Fees are compared with this rule from 1 September 2027.')
            ->assertDontSee('No fee figures to compare yet')->assertDontSee('From the report for');
        $this->get(route('body.compliance.show', [$now->id, $school]))->assertOk()
            ->assertSee('From the report for November 2026')->assertDontSee('Fees are compared with this rule from');

        // One that sent nothing: nothing arrived, and there is no report to name.
        $silent = $this->makeSchool($this->body, 'St Silent');
        $this->get(route('body.compliance.show', [$now->id, $silent]))->assertOk()
            ->assertSee('No fee figures to compare yet')->assertDontSee('From the report for');
    }

    public function test_a_schedule_of_one_line_counts_one_fee(): void
    {
        $this->schedule($this->body, ['title' => 'One line']);
        $this->schedule($this->body, ['title' => 'Two lines'], [['Form 1', 'Tuition', '1'], ['Form 2', 'Tuition', '2']]);

        $this->get(route('body.compliance.regulations.index'))->assertOk()
            ->assertSee('The system, 1 fee')->assertDontSee('1 fees')->assertSee('The system, 2 fees');
    }
}
