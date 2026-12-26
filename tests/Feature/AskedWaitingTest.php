<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Body;
use App\Models\Finding;
use App\Models\Institution;
use App\Models\User;
use App\Services\ActivityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSchools;
use Tests\TestCase;

/**
 * A question put to a school and not yet answered reads apart from one nobody
 * has raised, and one answer can be used for every open month of a question.
 */
class AskedWaitingTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    private Body $body;

    private Institution $school;

    private Institution $other;

    private User $secretary;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startSchoolsConsole();
        $this->body = $this->makeBody('Diocese of Bamenda');
        $this->school = $this->makeSchool($this->body, 'St Mary');
        $this->other = $this->makeSchool($this->body, 'St Paul');
        $this->secretary = $this->person('Sr Agnes', 'education_secretary', $this->body);
        $this->as($this->secretary);
    }

    public function test_one_answer_is_used_for_every_open_month_and_each_keeps_its_own_record(): void
    {
        $september = $this->question($this->school, 'cash_share_high', '2026-09');
        $october = $this->question($this->school, 'cash_share_high', '2026-10');
        $november = $this->question($this->school, 'cash_share_high', '2026-11');
        $answered = $this->question($this->school, 'cash_share_high', '2026-08', ['status' => Finding::EXPLAINED, 'resolution_note' => 'Said in August.']);
        $another = $this->question($this->school, 'collection_gap', '2026-11');
        $elsewhere = $this->question($this->other, 'cash_share_high', '2026-11');

        $this->get(route('body.findings.show', $november))->assertOk()
            ->assertSee('Use this answer for all 3 open months of this question')
            ->assertSee('Question of 2026-09');
        // Asked in one month only, there is nothing to offer.
        $this->get(route('body.findings.show', $another))->assertOk()->assertDontSee('Use this answer for all');

        $this->post(route('body.findings.resolve', $november), ['status' => Finding::EXPLAINED, 'note' => 'Parents pay at the school gate.', 'all_months' => '1'])
            ->assertRedirect()->assertSessionHas('success', 'Answer recorded for 3 months as explained.');

        foreach ([$september, $october, $november] as $month) {
            $month->refresh();
            $this->assertSame([Finding::EXPLAINED, 'Parents pay at the school gate.', $this->secretary->id], [$month->status, $month->resolution_note, $month->resolved_by]);
        }
        $this->assertSame('Said in August.', $answered->fresh()->resolution_note);
        $this->assertTrue($another->fresh()->isOpen());
        $this->assertTrue($elsewhere->fresh()->isOpen(), 'Another school\'s question is its own.');
    }

    public function test_who_may_read_a_question_but_not_answer_it_opens_it_from_the_list(): void
    {
        $report = $this->sendReport($this->school);
        $raised = $this->question($this->school, 'cash_share_high', '2026-11', ['period_report_id' => $report->id]);
        $waiting = $this->question($this->other, 'cash_share_high', '2026-11', ['awaiting_reply' => true, 'asked_at' => now(), 'asked_by' => $this->secretary->id, 'asked_who' => 'The bursar', 'reply_by' => '2026-12-20']);
        $answered = $this->question($this->school, 'cash_share_high', '2026-08', ['status' => Finding::EXPLAINED, 'resolution_note' => 'Said in August.']);
        $link = fn (Finding $finding, string $words) => '/href="'.preg_quote(route('body.findings.show', $finding), '/').'"[^>]*>\s*'.$words.'\s*</';

        $this->as($this->person('Mr Fru', 'auditor', $this->body));
        $list = $this->get(route('body.findings.index', ['status' => 'all']))->assertOk()
            ->assertSee('Open one to read it. Each one is')->assertDontSee('answer it once you know what happened')
            ->assertDontSee('Record the reply')->getContent();
        $this->assertMatchesRegularExpression($link($raised, 'Read the question'), $list);
        $this->assertMatchesRegularExpression($link($waiting, 'Read the question'), $list);
        $this->assertMatchesRegularExpression($link($answered, 'Read the answer'), $list);
        $this->get(route('body.findings.show', $raised))->assertOk()->assertSee('You can read this but not answer it.');
        // The same on the school's own page and on its month.
        foreach ([route('body.institutions.show', $this->school), route('body.institutions.monthly', [$this->school, '2026-11'])] as $url) {
            $this->assertMatchesRegularExpression($link($raised, 'Read the question'), $this->get($url)->assertOk()->getContent(), $url);
        }

        // Whoever answers them sees what he saw before.
        $this->as($this->secretary);
        $list = $this->get(route('body.findings.index', ['status' => 'all']))->assertOk()->assertDontSee('Read the question')->getContent();
        $this->assertMatchesRegularExpression($link($raised, 'Answer'), $list);
        $this->assertMatchesRegularExpression($link($waiting, 'Record the reply'), $list);
    }

    public function test_without_the_box_only_the_month_on_the_page_is_answered(): void
    {
        $october = $this->question($this->school, 'cash_share_high', '2026-10');
        $november = $this->question($this->school, 'cash_share_high', '2026-11');

        $this->post(route('body.findings.resolve', $november), ['status' => Finding::ACCEPTED, 'note' => 'Only of November.'])->assertRedirect();

        $this->assertTrue($october->fresh()->isOpen());
        $this->assertFalse($november->fresh()->isOpen());
    }

    /** Reports come at any hour. An answer is for what the page showed, never for figures nobody has read. */
    public function test_figures_that_come_in_while_somebody_is_answering_are_not_answered_for(): void
    {
        [$september, $october, $november] = array_map(fn ($month) => $this->question($this->school, 'final_restated', $month, ['figures' => ['new_sequence' => 2, 'collected_after' => '700000.00']]), ['2026-09', '2026-10', '2026-11']);
        $page = $this->get(route('body.findings.show', $november))->assertOk()->getContent();
        preg_match_all('/name="seen\[(\d+)\]" value="(\w+)"/', $page, $found);
        $seen = array_combine($found[1], $found[2]);
        $this->assertEqualsCanonicalizing([$september->id, $october->id, $november->id], array_keys($seen));
        $answer = ['status' => Finding::EXPLAINED, 'note' => 'A parent paid late, seen the receipt.', 'all_months' => '1', 'seen' => $seen];

        // The very question changes: nothing is recorded, for no month, and the words are kept.
        $november->forceFill(['figures' => ['new_sequence' => 3, 'collected_after' => '450000.00']])->saveQuietly();
        foreach (['resolve' => $answer, 'ask' => ['asked_who' => 'The bursar', 'reply_by' => '2026-12-20', 'all_months' => '1', 'seen' => $seen]] as $what => $sent) {
            $this->post(route("body.findings.$what", $november), $sent)->assertRedirect(route('body.findings.show', $november))
                ->assertSessionHas('warning', 'New figures came in while you were reading, so nothing was recorded. Read the question again. What you wrote is still here.');
            $this->assertSame([3, 0], [Finding::query()->open()->count(), Finding::query()->waiting()->count()]);
        }
        $this->post(route('body.findings.resolve', $november), $answer);
        $page = $this->get(route('body.findings.show', $november))->assertOk()->assertSee('A parent paid late, seen the receipt.')->getContent();

        // Read again and answered. Meanwhile October changed and August came in: both stay open, and it says so.
        preg_match_all('/name="seen\[(\d+)\]" value="(\w+)"/', $page, $found);
        $october->forceFill(['figures' => ['new_sequence' => 3, 'collected_after' => '100000.00']])->saveQuietly();
        $august = $this->question($this->school, 'final_restated', '2026-08', ['figures' => ['new_sequence' => 2]]);
        $this->post(route('body.findings.resolve', $november), ['seen' => array_combine($found[1], $found[2])] + $answer)->assertRedirect(route('body.findings.index'))
            ->assertSessionHas('success', 'Answer recorded for 2 months as explained.')
            ->assertSessionHas('warning', '2 more months came in or changed while you were reading. They are still open.');
        $this->assertSame([false, true, false, true], array_map(fn (Finding $f) => $f->fresh()->isOpen(), [$november, $october, $september, $august]));

        // Somebody else answered first: that answer stands.
        $this->as($this->person('Fr Bursar', 'bursary_head', $this->body));
        $this->post(route('body.findings.resolve', $november), ['status' => Finding::ACCEPTED, 'note' => 'Another answer altogether.'])->assertSessionHas('warning', 'This was answered meanwhile. The answer is below.');
        $this->assertSame(['A parent paid late, seen the receipt.', $this->secretary->id], [$november->fresh()->resolution_note, $november->fresh()->resolved_by]);
    }

    /** Going back and ticking the box, or a colleague was first: that answer stands, and the other months get this one. */
    public function test_a_month_answered_meanwhile_does_not_stop_the_answer_for_the_others(): void
    {
        [$september, $october, $november] = array_map(fn ($month) => $this->question($this->school, 'cash_share_high', $month), ['2026-09', '2026-10', '2026-11']);
        $seen = collect([$september, $october, $november])->mapWithKeys(fn (Finding $f) => [$f->id => $f->fresh()->asSeen()])->all();
        $this->post(route('body.findings.resolve', $november), ['status' => Finding::EXPLAINED, 'note' => 'Only November, said first.', 'seen' => $seen]);

        $september->forceFill(['explanation' => 'Something else now.'])->saveQuietly();
        $this->post(route('body.findings.resolve', $november), ['status' => Finding::ACCEPTED, 'note' => 'Parents pay at the gate.', 'all_months' => '1', 'seen' => $seen])
            ->assertRedirect(route('body.findings.index'))
            ->assertSessionHas('success', 'Answer recorded for one other month as accepted.')
            ->assertSessionHas('warning', 'The month on that page was answered meanwhile, and that answer stays as it is. One more month came in or changed while you were reading. It is still open.');
        $this->assertSame(['Only November, said first.', 'Parents pay at the gate.', null], array_map(fn (Finding $f) => $f->fresh()->resolution_note, [$november, $october, $september]));
    }

    public function test_a_colleague_was_first_and_all_the_others_changed_nothing_is_recorded_and_the_words_are_kept(): void
    {
        [$september, $october, $november] = array_map(fn ($month) => $this->question($this->school, 'cash_share_high', $month), ['2026-09', '2026-10', '2026-11']);
        $seen = collect([$september, $october, $november])->mapWithKeys(fn (Finding $f) => [$f->id => $f->fresh()->asSeen()])->all();
        $november->resolve(Finding::EXPLAINED, $this->person('Fr Bursar', 'bursary_head', $this->body), 'Seen with the principal.');
        foreach ([$september, $october] as $changed) {
            $changed->forceFill(['explanation' => 'Something else now.'])->saveQuietly();
        }

        $this->post(route('body.findings.resolve', $november), ['status' => Finding::ACCEPTED, 'note' => 'Parents pay at the gate.', 'all_months' => '1', 'seen' => $seen])
            ->assertRedirect(route('body.findings.show', $october))
            ->assertSessionHas('warning', 'The month you had open was answered meanwhile. 2 other months of this question are open, with figures you have not seen. The latest is below, and nothing was recorded for any of them. Read it first. What you wrote is still here.');
        $this->get(route('body.findings.show', $october))->assertOk()->assertSee('Parents pay at the gate.');
        $this->assertSame([true, true, 'Seen with the principal.'], [$september->fresh()->isOpen(), $october->fresh()->isOpen(), $november->fresh()->resolution_note]);
    }

    /** Which disease it is stands in the words alone. */
    public function test_the_same_number_of_something_else_is_another_question(): void
    {
        $question = $this->question($this->school, 'notifiable_disease', '2026-11', ['title' => 'Notifiable disease: Cholera', 'explanation' => '12 cases of cholera.', 'figures' => ['notifiable_cases' => 12]]);
        $seen = [$question->id => $question->asSeen()];
        $question->forceFill(['title' => 'Notifiable disease: Measles', 'explanation' => '12 cases of measles.'])->saveQuietly();
        $this->post(route('body.findings.resolve', $question), ['status' => Finding::EXPLAINED, 'note' => 'Cholera notified to the district.', 'seen' => $seen])->assertSessionHas('warning');
        $this->assertTrue($question->fresh()->isOpen());
    }

    public function test_the_form_for_asking_is_open_again_with_what_was_written(): void
    {
        $question = $this->question($this->school, 'cash_share_high', '2026-11');
        $this->post(route('body.findings.ask', $question), ['asked_who' => 'The principal, by telephone', 'reply_by' => '2026-12-20', 'seen' => [$question->id => 'before']])->assertSessionHas('warning');
        $page = $this->get(route('body.findings.show', $question))->assertOk()->assertSee('The principal, by telephone')->getContent();
        $this->assertMatchesRegularExpression('/<details class="rounded border border-rule bg-surface"\s+open/', $page);
    }

    /** It read the question a moment ago; meanwhile a person answered. */
    public function test_the_console_never_writes_over_the_answer_of_a_person(): void
    {
        $question = $this->question($this->school, 'opening_cash_gap', '2026-11');
        $read = Finding::query()->find($question->id);
        $question->resolve(Finding::ACCEPTED, $this->secretary, 'I counted it with the bursar.');

        $this->assertFalse($read->whileOpen(fn (Finding $held) => $held->forceFill(Finding::closedByTheConsole('The two months agree now.'))->save()));
        $this->assertSame(['I counted it with the bursar.', $this->secretary->id], [$question->fresh()->resolution_note, $question->fresh()->resolved_by]);
        foreach (['OpeningCashCheck.php', 'FindingEngine.php'] as $file) {
            preg_match_all('/.*closedByTheConsole\(.*/', file_get_contents(app_path("Services/$file")), $lines);
            $this->assertNotEmpty($lines[0]);
            foreach ($lines[0] as $line) {
                $this->assertStringContainsString('whileOpen(', $line, $file);
            }
        }
    }

    /** A silence grows by a day each morning, and is the same silence. */
    public function test_one_more_day_of_silence_does_not_stop_an_answer(): void
    {
        $silence = $this->question($this->school, 'not_reporting', more: ['period' => null, 'figures' => ['days_silent' => 45]]);
        $seen = [$silence->id => $silence->asSeen()];
        $silence->forceFill(['figures' => ['days_silent' => 46]])->saveQuietly();
        $this->post(route('body.findings.resolve', $silence), ['status' => Finding::EXPLAINED, 'note' => 'Their computer is being repaired.', 'seen' => $seen])->assertSessionMissing('warning');
        $this->assertFalse($silence->fresh()->isOpen());
    }

    public function test_a_question_asked_and_waiting_is_still_open_and_reads_apart(): void
    {
        $finding = $this->question($this->school, 'cash_share_high', '2026-11', ['severity' => 'high']);
        $month = $this->question($this->school, 'cash_share_high', '2026-10', ['severity' => 'high']);
        $this->question($this->other, 'collection_gap');

        $this->post(route('body.findings.ask', $finding), ['asked_who' => 'The bursar, by telephone', 'reply_by' => '2026-12-20', 'asked_note' => 'Why so much cash?', 'all_months' => '1'])
            ->assertRedirect(route('body.findings.show', $finding))->assertSessionHas('success');

        $this->assertTrue($finding->fresh()->isWaiting() && $month->fresh()->isWaiting());
        $this->assertSame(3, Finding::query()->open()->count(), 'Asking explains nothing: all are still open.');
        $this->assertTrue(AuditLog::query()->where('action', 'finding.asked')->exists());

        $this->get(route('body.findings.show', $finding))->assertOk()
            ->assertSee('Asked, waiting for the reply')
            ->assertSee('Asked on 15 December 2026: The bursar, by telephone. Reply expected by 20 December 2026')
            ->assertSee('Why so much cash?')->assertSee('Record the reply');

        // In the list of open questions it carries its own word; its tab has it alone.
        $this->get(route('body.findings.index'))->assertOk()->assertSee('St Mary')->assertSee('St Paul')->assertSee('Asked, waiting')
            ->assertViewHas('counts', fn ($counts) => $counts === ['open' => 2, 'waiting' => 1, 'explained' => 0, 'accepted' => 0]);
        $tab = $this->get(route('body.findings.index', ['status' => 'waiting']))->assertOk();
        $this->assertSame(['St Mary'], $tab->viewData('groups')->map(fn ($g) => $g->latest->institution->name)->unique()->values()->all());

        // Asked is not urgent any more: the Overview counts it, and does not press.
        $overview = $this->get(route('body.dashboard'))->assertOk()->viewData('overview');
        $line = $overview->questions->firstWhere('rule', 'cash_share_high');
        $this->assertSame([1, 0], [$line->waiting, $line->overdue]);
        $this->assertSame(0, $overview->rows->firstWhere('institution.name', 'St Mary')->issues->urgent);
        $this->assertStringNotContainsString('No reply yet', json_encode(app(ActivityService::class)->for($this->secretary)));

        // The answer ends the waiting.
        $this->post(route('body.findings.resolve', $finding), ['status' => Finding::EXPLAINED, 'note' => 'The bank was closed for a week.', 'all_months' => '1'])->assertRedirect();
        $this->assertSame(0, Finding::query()->waiting()->count());
        $this->assertFalse((bool) $finding->fresh()->awaiting_reply);
    }

    public function test_a_reply_that_is_overdue_shows_on_the_overview_and_in_the_bubble(): void
    {
        $finding = $this->question($this->school, 'cash_share_high', '2026-11', ['severity' => 'high']);
        $this->post(route('body.findings.ask', $finding), ['asked_who' => 'The bursar', 'reply_by' => '2026-12-20'])->assertRedirect();

        $this->travelTo('2026-12-20 18:00:00');
        $this->assertFalse($finding->fresh()->isReplyOverdue(), 'The day itself is still in time.');
        $this->travelTo('2026-12-21 08:00:00');

        $this->get(route('body.dashboard'))->assertOk()->assertSee('Waiting for you')->assertSee('No reply yet: St Mary')->assertSee('Reply overdue')
            ->assertViewHas('overview', fn ($o) => $o->rows->firstWhere('institution.name', 'St Mary')->issues->urgent === 1);
        $this->assertStringContainsString('No reply yet: St Mary', json_encode(app(ActivityService::class)->for($this->secretary)));
        $this->get(route('body.findings.index'))->assertSee('Reply overdue');
        $this->get(route('body.findings.show', $finding))->assertSee('Asked, and the reply is overdue');

        // A new day is agreed: it is quiet again, and the first asking is kept in the record.
        $this->post(route('body.findings.ask', $finding), ['asked_who' => 'The principal', 'reply_by' => '2026-12-30'])->assertRedirect();
        $this->get(route('body.dashboard'))->assertDontSee('No reply yet');
        $this->assertSame(2, AuditLog::query()->where('action', 'finding.asked')->count());
    }

    public function test_an_auditor_sees_who_was_asked_and_changes_nothing(): void
    {
        $finding = $this->question($this->school);
        $this->post(route('body.findings.ask', $finding), ['asked_who' => 'The bursar', 'reply_by' => '2026-12-16'])->assertRedirect();
        $this->travelTo('2026-12-18 08:00:00');

        $auditor = $this->person('Mr Fon', 'auditor', $this->body);
        $this->as($auditor)->get(route('body.findings.show', $finding))->assertOk()
            ->assertSee('Asked on 15 December 2026: The bursar.')->assertDontSee('Record that I asked')->assertDontSee('Record the reply');
        $this->get(route('body.findings.index', ['status' => 'waiting']))->assertOk()->assertSee('St Mary');
        $this->post(route('body.findings.ask', $finding), ['asked_who' => 'Somebody else', 'reply_by' => '2026-12-30'])->assertForbidden();
        $this->post(route('body.findings.resolve', $finding), ['status' => Finding::EXPLAINED, 'note' => 'Not mine to answer.'])->assertForbidden();
        $this->assertSame('The bursar', $finding->fresh()->asked_who);
        // It is not his to chase, so it does not wait for him.
        $this->get(route('body.dashboard'))->assertOk()->assertDontSee('Waiting for you');
    }

    public function test_whom_and_by_when_are_needed_and_an_answered_question_is_not_asked_again(): void
    {
        $finding = $this->question($this->school);
        $this->post(route('body.findings.ask', $finding), ['asked_who' => '', 'reply_by' => '2026-12-01'])->assertSessionHasErrors(['asked_who', 'reply_by']);
        $this->assertFalse($finding->fresh()->isWaiting());

        $finding->resolve(Finding::EXPLAINED, $this->secretary, 'Answered by a colleague.');
        $this->post(route('body.findings.ask', $finding), ['asked_who' => 'The bursar', 'reply_by' => '2026-12-20'])->assertRedirect(route('body.findings.show', $finding))->assertSessionHas('warning');
        $this->assertFalse((bool) $finding->fresh()->awaiting_reply);
    }

    public function test_the_list_can_be_kept_to_one_kind_of_question(): void
    {
        $this->question($this->school, 'cash_share_high');
        $this->question($this->school, 'final_restated');
        $this->question($this->other, 'cash_share_high');

        $page = $this->get(route('body.findings.index', ['rule' => 'cash_share_high']))->assertOk();
        $this->assertSame(['cash_share_high'], $page->viewData('groups')->map(fn ($g) => $g->latest->rule)->unique()->values()->all());
        $page->assertViewHas('counts', fn ($counts) => $counts['open'] === 2)->assertSee('Fees taken mostly in cash')
            // The menu counts everything, whatever this page is showing.
            ->assertViewHas('openFindingCount', 3);
    }
}
