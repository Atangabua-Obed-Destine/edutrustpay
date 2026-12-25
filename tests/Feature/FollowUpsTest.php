<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\ComplianceCase;
use App\Models\Institution;
use App\Models\Regulation;
use App\Models\User;
use App\Services\ActivityService;
use App\Services\ComplianceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSchools;
use Tests\TestCase;

/**
 * A follow-up on a rule reaches the person it was given to, on the page he
 * opens first, and he can say how it ended.
 */
class FollowUpsTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    private Body $body;

    private Body $north;

    private Body $south;

    private Institution $school;

    private Institution $southern;

    private Regulation $rule;

    private User $secretary;

    private User $auditor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startSchoolsConsole();

        $this->body = $this->makeBody('Diocese of Bamenda');
        $this->north = $this->makeBody('North Deanery', $this->body);
        $this->south = $this->makeBody('South Deanery', $this->body);
        $this->school = $this->makeSchool($this->north, 'St Mary');
        $this->southern = $this->makeSchool($this->south, 'St Paul');
        $this->rule = $this->schedule($this->body);
        $this->secretary = $this->person('Sr Agnes', 'education_secretary', $this->body);
        // May read the rules and answer nothing: no compliance.follow_up.
        $this->auditor = $this->person('Mr Fon', 'auditor', $this->body);
    }

    private function followUp(array $more = []): ComplianceCase
    {
        return ComplianceCase::query()->create($more + [
            'regulation_id' => $this->rule->id, 'institution_id' => $this->school->id, 'status' => ComplianceCase::OPEN,
            'note' => 'Ask the bursar about the lab fee.', 'opened_by' => $this->secretary->id, 'assigned_to' => $this->auditor->id, 'due_on' => '2026-12-31',
        ]);
    }

    /** The titles in one person's bubble. */
    private function bubble(User $user): string
    {
        $this->as($user);

        return json_encode(app(ActivityService::class)->for($user), JSON_UNESCAPED_UNICODE);
    }

    public function test_it_reaches_the_person_it_was_given_to(): void
    {
        $this->assertFalse($this->auditor->can('compliance.follow_up'));
        $this->followUp();

        $this->as($this->auditor)->get(route('body.dashboard'))->assertOk()
            ->assertSee('Waiting for you')
            ->assertSee('Follow-up given to you: St Mary')
            ->assertSee('Ask the bursar about the lab fee.')
            ->assertSee('due 31 December 2026')
            ->assertSee(route('body.compliance.show', [$this->rule->id, $this->school]).'#follow-up', false);
        $this->assertStringContainsString('Follow-up given to you: St Mary', $this->bubble($this->auditor));

        // Not yet late, so the one who opened it is left in peace.
        $this->as($this->secretary)->get(route('body.dashboard'))->assertOk()->assertDontSee('Waiting for you');
        $this->assertStringNotContainsString('St Mary: ', $this->bubble($this->secretary));
    }

    public function test_an_overdue_one_reaches_both_the_person_and_the_one_who_opened_it(): void
    {
        $this->followUp(['due_on' => '2026-12-10']);

        $this->as($this->auditor)->get(route('body.dashboard'))->assertSee('Overdue follow-up, given to you: St Mary')->assertSee('was due 10 December 2026');
        $this->assertStringContainsString('Overdue follow-up, given to you: St Mary', $this->bubble($this->auditor));

        $this->as($this->secretary)->get(route('body.dashboard'))->assertSee('Overdue follow-up you opened: St Mary')->assertSee('with Mr Fon');
        $this->assertStringContainsString('Overdue follow-up you opened: St Mary', $this->bubble($this->secretary));

        // Somebody it does not concern hears nothing of it.
        $other = $this->person('Mr Tabi', 'bursary_head', $this->body);
        $this->as($other)->get(route('body.dashboard'))->assertOk()->assertDontSee('follow-up you opened')->assertDontSee('given to you');
        $this->assertStringNotContainsString('ollow-up', $this->bubble($other));
    }

    public function test_an_overdue_one_given_to_nobody_reaches_those_who_may_follow_up(): void
    {
        $opener = $this->person('Fr Paul', 'body_admin', $this->body);
        $this->followUp(['assigned_to' => null, 'opened_by' => $opener->id, 'due_on' => '2026-12-10']);
        $words = 'Overdue follow-up, given to nobody: St Mary';

        // She neither opened it nor was given it; the one who opened it reads the same words.
        foreach ([$this->secretary, $opener] as $person) {
            $this->as($person)->get(route('body.dashboard'))->assertOk()->assertSee($words)->assertSee('was due 10 December 2026')
                ->assertSee(route('body.compliance.show', [$this->rule->id, $this->school]).'#follow-up', false);
            $this->assertStringContainsString($words, $this->bubble($person));
        }

        // Who only reads the rules cannot act on it, and a person of the other deanery does not see the school.
        $this->assertStringNotContainsString('ollow-up', $this->bubble($this->auditor));
        $this->assertStringNotContainsString('ollow-up', $this->bubble($this->person('Dean of the South', 'education_secretary', $this->south)));
    }

    public function test_one_given_to_nobody_that_is_not_late_waits_on_the_page_of_the_rules(): void
    {
        $this->followUp(['assigned_to' => null, 'due_on' => '2026-12-15']);
        $this->assertStringNotContainsString('ollow-up', $this->bubble($this->person('Mr Tabi', 'bursary_head', $this->body)));

        $this->travelTo('2026-12-16 08:00:00');
        $this->assertStringContainsString('given to nobody', $this->bubble(User::where('name', 'Mr Tabi')->firstOrFail()));
    }

    public function test_the_person_it_was_given_to_records_how_it_ended(): void
    {
        $case = $this->followUp();
        $close = route('body.compliance.cases.close', [$this->rule->id, $this->school, $case]);

        $this->as($this->auditor)->get(route('body.compliance.show', [$this->rule->id, $this->school]))->assertOk()
            ->assertSee('How did it end?')
            // His to close, not his to give away.
            ->assertDontSee(route('body.compliance.cases.change', [$this->rule->id, $this->school, $case]), false);
        $this->post($close, ['outcome' => 'The fee was put back to 100 000.'])->assertRedirect()->assertSessionHas('success');

        $case->refresh();
        $this->assertSame(ComplianceCase::CLOSED, $case->status);
        $this->assertSame($this->auditor->id, $case->closed_by);

        // A second click, or a colleague a minute later, is told so and changes nothing.
        $this->as($this->secretary)->from(route('body.compliance.index'))->post($close, ['outcome' => 'Something else entirely.'])
            ->assertRedirect(route('body.compliance.index'))->assertSessionHas('warning');
        $this->assertSame('The fee was put back to 100 000.', $case->fresh()->outcome);
    }

    public function test_somebody_else_who_only_reads_cannot_close_or_change_it(): void
    {
        $case = $this->followUp(['assigned_to' => $this->secretary->id]);

        $this->as($this->auditor)->post(route('body.compliance.cases.close', [$this->rule->id, $this->school, $case]), ['outcome' => 'Not mine to say'])->assertForbidden();
        $this->post(route('body.compliance.cases.change', [$this->rule->id, $this->school, $case]), ['assigned_to' => $this->auditor->id])->assertForbidden();
        $this->assertTrue($case->fresh()->status === ComplianceCase::OPEN && $case->fresh()->assigned_to === $this->secretary->id);
    }

    public function test_it_can_be_given_to_somebody_else_and_its_date_changed_and_both_are_kept(): void
    {
        $bursar = $this->person('Mr Tabi', 'bursary_head', $this->body);
        $case = $this->followUp(['due_on' => '2026-12-10']);
        $change = route('body.compliance.cases.change', [$this->rule->id, $this->school, $case]);

        $this->as($this->secretary)->post($change, ['assigned_to' => $bursar->id, 'due_on' => '2027-01-15', 'why' => 'Mr Fon is on leave.'])
            ->assertRedirect()->assertSessionHas('success');

        $case->refresh();
        $this->assertSame($bursar->id, $case->assigned_to);
        $this->assertSame('2027-01-15', $case->due_on->format('Y-m-d'));
        $this->assertFalse($case->isOverdue());

        $this->get(route('body.compliance.show', [$this->rule->id, $this->school]))->assertOk()
            ->assertSee('given to Mr Tabi, was with Mr Fon')
            ->assertSee('due 15 January 2027, was 10 December 2026')
            ->assertSee('Mr Fon is on leave.');

        // The same again changes nothing and leaves no empty line in the record.
        $this->post($change, ['assigned_to' => $bursar->id, 'due_on' => '2027-01-15'])->assertSessionHas('warning');
        $this->assertCount(1, $case->fresh()->historyLines());

        // A new date has to be a day to come.
        $this->post($change, ['assigned_to' => $bursar->id, 'due_on' => '2026-12-01'])->assertSessionHasErrors(['due_on'], null, 'change');
    }

    public function test_it_can_only_be_given_to_somebody_who_can_open_that_page(): void
    {
        $dean = $this->person('Dean of the North', 'education_secretary', $this->north);
        $elsewhere = $this->person('Dean of the South', 'education_secretary', $this->south);
        $liaison = $this->person('Liaison of St Mary', 'institution_liaison', $this->north, $this->school);
        $neighbour = $this->makeSchool($this->north, 'St Clare');
        $other = $this->person('Liaison of St Clare', 'institution_liaison', $this->north, $neighbour);
        $gone = $this->person('Mr Past', 'auditor', $this->body);
        $gone->forceFill(['is_active' => false])->save();

        $this->as($this->secretary);
        $names = app(ComplianceService::class)->peopleFor($this->school->fresh())->pluck('name')->all();
        $this->assertSame(['Dean of the North', 'Liaison of St Mary', 'Mr Fon', 'Sr Agnes'], $names);

        $this->get(route('body.compliance.show', [$this->rule->id, $this->school]))->assertOk()
            ->assertSee('Dean of the North')->assertDontSee('Dean of the South')->assertDontSee('Liaison of St Clare')->assertDontSee('Mr Past');

        foreach ([$elsewhere, $other, $gone] as $person) {
            $this->post(route('body.compliance.cases.open', [$this->rule->id, $this->school]), ['note' => 'Please look into this', 'assigned_to' => $person->id])->assertStatus(422);
        }
        $this->assertSame(0, ComplianceCase::query()->count());

        $this->post(route('body.compliance.cases.open', [$this->rule->id, $this->school]), ['note' => 'Please look into this', 'assigned_to' => $dean->id])->assertRedirect();
        $this->assertStringContainsString('Follow-up given to you: St Mary', $this->bubble($dean));
        // Another deanery's follow-ups are not his to hear of, even had one been put in his name.
        ComplianceCase::query()->create(['regulation_id' => $this->rule->id, 'institution_id' => $this->southern->id, 'status' => 'open', 'note' => 'Of the south', 'opened_by' => $this->secretary->id, 'assigned_to' => $dean->id]);
        $this->assertStringNotContainsString('St Paul', $this->bubble($dean));
    }

    public function test_too_few_words_are_refused_in_words_a_person_would_use(): void
    {
        $this->as($this->secretary);
        $open = route('body.compliance.cases.open', [$this->rule->id, $this->school]);
        $close = route('body.compliance.cases.close', [$this->rule->id, $this->school, $this->followUp()]);

        foreach (['', 'Call'] as $note) {
            $this->post($open, ['note' => $note])->assertSessionHasErrors(['note' => 'Write a few words: what needs doing.']);
        }
        foreach (['', 'Ok'] as $outcome) {
            $this->post($close, ['outcome' => $outcome])->assertSessionHasErrors(['outcome' => 'Write a few words: how it ended.']);
        }
        $this->assertSame(1, ComplianceCase::query()->where('status', ComplianceCase::OPEN)->count());
    }
}
