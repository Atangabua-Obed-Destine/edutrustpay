<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyInstitutionSignature as Sig;
use App\Models\AuditLog;
use App\Models\Body;
use App\Models\Finding;
use App\Models\Institution;
use App\Models\InstitutionCredential;
use App\Models\PeriodReport;
use App\Models\User;
use App\Services\ActivityService;
use App\Services\CarriedTotalsCheck;
use App\Simulator\PushClient;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Daybook;
use EdutrustPay\Contract\Money;
use EdutrustPay\Contract\PayloadBuilder;
use EdutrustPay\Contract\Signer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\Concerns\BuildsSchools;
use Tests\TestCase;

/**
 * One payment recorded late with a date in January changes what was collected in
 * January and in every closed month since. That is one question, not one a month,
 * unless the books of a month itself changed as well.
 */
class CarriedTotalsTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    private const MONTHS = ['2026-01', '2026-02', '2026-03', '2026-04', '2026-05'];

    private Body $body;

    private Institution $school;

    private User $bursar;

    /** @var array{credential: InstitutionCredential, secret: string} */
    private array $key;

    /** @var array<string, int> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['findings.rules.carried_totals.enabled' => true]);
        $this->startSchoolsConsole();
        $this->travelTo('2026-06-10 03:00:00');
        $this->body = $this->makeBody('Archdiocese of Bamenda', null, ['sector' => 'schools']);
        $this->school = $this->makeSchool($this->body, 'St Jerome');
        $this->bursar = $this->person('Fr Bursar', 'bursary_head', $this->body);
        $this->key = InstitutionCredential::issue($this->school, 'Test');
    }

    public function test_one_late_payment_is_asked_about_once_under_the_first_month_it_changes(): void
    {
        $this->sendAll();
        $this->travelTo('2026-12-28 03:00:00');
        $this->sendAll(60000);

        $question = $this->open()->sole();
        $this->assertSame(['carried_totals', '2026-01', 'medium', 'A payment was recorded later, with an older date'], [$question->rule, $question->period, $question->severity, $question->title]);
        $this->assertStringContainsString('St Jerome sent January 2026 again on 28 December 2026, as version 2, after it had closed it. The entries in its books for the month are the same. Fees collected so far went from 1 000 000 to 1 060 000.', $question->explanation);
        $this->assertStringContainsString('here one in January 2026 or before it', $question->explanation);
        $this->assertStringContainsString('The 4 closed months after it changed with it, and are not asked about one by one.', $question->explanation);
        $this->assertSame(1, Finding::withoutBodyScope()->whereIn('rule', ['carried_totals', 'final_restated'])->count(), 'None of the later months was asked about, not even for a moment.');

        // The same figures once more are not news.
        $before = $question->toArray();
        $this->travel(1)->days();
        $this->sendAll(60000);
        $this->assertSame($before, $this->open()->sole()->toArray());
    }

    public function test_the_order_in_which_the_months_arrive_makes_no_difference(): void
    {
        $this->sendAll();
        $this->travelTo('2026-12-28 03:00:00');

        foreach (['2026-04', '2026-05', '2026-02', '2026-01', '2026-03'] as $month) {
            $this->send($month, 60000);
        }

        $question = $this->open()->sole();
        $this->assertSame(['2026-01', 4], [$question->period, $question->figures['later_months']]);
        $this->assertSame(0, Finding::withoutBodyScope()->where('rule', 'final_restated')->count());

        foreach (Finding::withoutBodyScope()->where('rule', 'carried_totals')->where('status', 'explained')->get() as $closed) {
            $this->assertTrue($closed->wasClosedByTheConsole());
            $this->assertStringContainsString('That change is asked about once, under ', $closed->resolution_note);
        }
    }

    public function test_the_first_month_whose_own_books_changed_is_asked_about_as_ever_and_tells_it_for_the_others(): void
    {
        $this->sendAll();
        $this->travelTo('2026-12-28 03:00:00');
        $this->sendAll(60000, books: ['2026-01' => 'an entry of 60 000 more']);

        $question = $this->open()->sole();
        $this->assertSame(['final_restated', '2026-01', 'critical'], [$question->rule, $question->period, $question->severity]);
        $this->assertStringContainsString('Fees collected so far went from 1 000 000 to 1 060 000.', $question->explanation);

        // Answered, and sent once more: the later months are covered by that answer.
        $this->travel(5)->hours();
        $question->resolve(Finding::EXPLAINED, $this->bursar, 'A receipt of January was found.');
        $this->travel(1)->days();
        $this->sendAll(60000, books: ['2026-01' => 'an entry of 60 000 more'], billed: '1700000.00');
        $this->assertCount(0, $this->open());
    }

    public function test_an_earlier_month_changed_for_another_reason_does_not_hide_the_late_payment(): void
    {
        $this->sendAll();
        $this->travelTo('2026-12-28 03:00:00');
        $this->send('2026-01', 0, 'an expense moved to another account');
        foreach (['2026-03', '2026-04', '2026-05'] as $month) {
            $this->send($month, 60000);
        }

        $this->assertSame([['final_restated', '2026-01', 'critical'], ['carried_totals', '2026-03', 'medium']],
            $this->open()->map(fn (Finding $q) => [$q->rule, $q->period, $q->severity])->all());
        $this->assertStringContainsString('went from 1 200 000 to 1 260 000', $this->open()->last()->explanation);
    }

    public function test_a_second_late_payment_after_the_answer_is_asked_under_its_own_month_from_what_was_answered(): void
    {
        $this->sendAll();
        $this->travelTo('2026-12-20 03:00:00');
        $this->sendAll(60000);
        $this->travel(6)->hours();
        $this->open()->sole()->resolve(Finding::EXPLAINED, $this->bursar, 'The receipt was lost in a drawer.');

        $this->travelTo('2026-12-27 03:00:00');
        $this->sendAll(60000);
        $this->assertCount(0, $this->open(), 'Nothing new.');
        foreach (['2026-03', '2026-04', '2026-05'] as $month) {
            $this->send($month, 85000);
        }

        $question = $this->open()->sole();
        $this->assertSame(['2026-03', 2], [$question->period, $question->figures['later_months']]);
        $this->assertStringContainsString('Fees collected so far went from 1 260 000 to 1 285 000.', $question->explanation);
        $this->assertSame(Finding::EXPLAINED, Finding::withoutBodyScope()->where('rule', 'carried_totals')->where('period', '2026-01')->sole()->status);

        // A third one, in the month that was answered: asked again there, its answer kept.
        $this->travel(6)->hours();
        $question->resolve(Finding::EXPLAINED, $this->bursar, 'And another one.');
        $this->travel(1)->days();
        foreach (self::MONTHS as $month) {
            $this->send($month, $month < '2026-03' ? 65000 : 90000);
        }
        $question = $this->open()->sole();
        $this->assertSame('2026-01', $question->period);
        $this->assertStringContainsString('Fees collected so far went from 1 060 000 to 1 065 000.', $question->explanation);
        $this->assertStringContainsString('The last answer was about version 2', $question->explanation);
        $this->assertSame('The receipt was lost in a drawer.', $question->earlier_answers[0]['note']);
        $this->assertStringNotContainsString('not the same in all of them', $question->explanation);
    }

    public function test_a_second_late_payment_before_the_answer_is_told_in_the_same_question(): void
    {
        $this->sendAll();
        $this->travelTo('2026-12-20 03:00:00');
        $this->sendAll(60000);
        $this->open()->sole()->ask($this->bursar, 'The school bursar', now()->addWeek());

        $this->travelTo('2026-12-27 03:00:00');
        foreach (['2026-03', '2026-04', '2026-05'] as $month) {
            $this->send($month, 100000);
        }

        $question = $this->open()->sole();
        $this->assertSame('2026-01', $question->period);
        $this->assertStringContainsString('The change is not the same in all of them: 40 000 more from March 2026. So more than one payment was recorded late or corrected.', $question->explanation);
        $this->assertFalse($question->isWaiting(), 'Nobody has asked the school about the second one yet.');
        $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('action', 'finding.changed_since_asked')->count());
        $this->assertSame('March 2026: 40 000', $question->figureLines()['What changed besides in later months']);
        $this->assertSame('Payments were recorded later, with older dates', $question->title);
    }

    public function test_a_payment_taken_back_before_the_answer_leaves_one_question_that_says_so(): void
    {
        $this->sendAll();
        $this->travelTo('2026-12-20 03:00:00');
        $this->sendAll(60000);
        $this->travelTo('2026-12-21 03:00:00');
        $this->sendAll();

        $question = $this->open()->sole();
        $this->assertSame(['2026-01', 'low'], [$question->period, $question->severity]);
        $this->assertStringContainsString('has since changed them back. They are the same again as in version 1.', $question->explanation);
        $this->assertSame(1, Finding::withoutBodyScope()->count());
    }

    public function test_totals_an_updated_system_counts_in_a_new_way_are_one_question_of_little_weight(): void
    {
        $this->sendAll(format: '1.10');
        $this->travelTo('2026-12-25 03:00:00');
        $this->sendAll(share: '0.9960');

        $question = $this->open()->sole();
        $this->assertSame(['carried_totals', '2026-01', 'low', 'Totals carried through closed months changed'], [$question->rule, $question->period, $question->severity, $question->title]);
        $this->assertStringContainsString('The share of fees paid in cash went from 40% to 99.6%.', $question->explanation);
        $this->assertStringContainsString('Its system was updated between the two versions, so the figures may be worked out in a new way without anybody having touched the books.', $question->explanation);
        $this->assertStringNotContainsString('This happens when a payment', $question->explanation);
        $this->assertStringContainsString('about 59 600 more from February 2026, 59 600 more from March 2026, 59 600 more from April 2026 and others after it.', $question->explanation);
        $this->assertSame(['1.10', '1.11'], [$question->figureLines()['Report format, before'], $question->figureLines()['Report format, after']]);
    }

    /** With no ledger, what was received in the month is its total less that of the month before. */
    public function test_a_school_without_a_ledger_is_asked_about_the_month_of_the_payment_and_not_about_the_others(): void
    {
        $this->sendAll(ledger: false);
        $this->travelTo('2026-12-28 03:00:00');
        foreach (['2026-03', '2026-04', '2026-05'] as $month) {
            $this->send($month, 60000, ledger: false);
        }

        $question = $this->open()->sole();
        $this->assertSame(['final_restated', '2026-03', 'critical'], [$question->rule, $question->period, $question->severity]);
        $this->assertStringContainsString('Fees collected so far went from 1 200 000 to 1 260 000.', $question->explanation);
    }

    public function test_a_daybook_that_comes_after_the_report_can_show_that_the_month_itself_changed(): void
    {
        $this->sendAll();
        foreach (self::MONTHS as $month) {
            $this->daybook($month, 1, '150000.00');
        }
        $this->travelTo('2026-12-28 03:00:00');
        $this->sendAll(60000);
        $this->assertSame('carried_totals', $this->open()->sole()->rule);

        // Names put right, the money the same: nothing in the month changed.
        $this->travel(15)->minutes();
        $this->daybook('2026-02', 2, '150000.00', 'Written another way');
        $this->assertSame('carried_totals', $this->open()->sole()->rule);

        $this->daybook('2026-01', 2, '210000.00');
        $question = $this->open()->sole();
        $this->assertSame(['final_restated', '2026-01', 'critical'], [$question->rule, $question->period, $question->severity]);
        $this->assertStringContainsString('The money in its daybook for the month changed as well.', $question->explanation);
        $this->assertStringContainsString('The books of January 2026 itself changed as well, so it is asked about as a changed month.', Finding::withoutBodyScope()->where('rule', 'carried_totals')->sole()->resolution_note);
    }

    public function test_questions_open_before_this_are_put_together_once_and_the_reply_awaited_stays(): void
    {
        $this->sendAll();
        $this->travelTo('2026-12-20 03:00:00');
        $this->sendAll(60000);
        $this->travel(1)->days();
        $this->asBefore();
        $this->assertCount(5, $this->open());
        $this->open()->first()->ask($this->bursar, 'The school bursar', now()->addWeek());
        $answered = $this->open()->last();
        $answered->resolve(Finding::ACCEPTED, $this->bursar, 'Seen, it is known.');

        $migration = require database_path('migrations/2026_12_25_000070_ask_once_about_totals_carried_through_closed_months.php');

        foreach ([1, 2] as $time) {
            $migration->up();
            $question = $this->open()->sole();
            $this->assertSame(['carried_totals', '2026-01', 'medium'], [$question->rule, $question->period, $question->severity]);
            $this->assertTrue($question->isWaiting(), 'The school was asked about this very change.');
            $this->assertSame(3, $question->figures['later_months']);
            $this->assertSame('Seen, it is known.', $answered->fresh()->resolution_note);
            $this->assertSame(3, Finding::withoutBodyScope()->where('rule', 'final_restated')->where('status', 'explained')->whereNull('resolved_by')->count());

            // Doing it twice changes nothing.
            $all = Finding::withoutBodyScope()->orderBy('id')->get()->toArray();
            $migration->up();
            $this->assertSame($all, Finding::withoutBodyScope()->orderBy('id')->get()->toArray());

            $migration->down();
            $this->assertSame(['final_restated'], Finding::withoutBodyScope()->distinct()->pluck('rule')->all());
            $this->assertCount(4, $this->open());
        }
    }

    public function test_a_reply_awaited_about_a_later_month_is_awaited_where_the_change_is_asked_about_now(): void
    {
        $this->sendAll();
        $this->travelTo('2026-12-20 03:00:00');
        $this->sendAll(60000);
        $this->asBefore();
        $this->open()->firstWhere('period', '2026-03')->ask($this->bursar, 'The school bursar', now()->addWeek(), 'By phone.');

        app(CarriedTotalsCheck::class)->all();

        $question = $this->open()->sole();
        $this->assertSame('2026-01', $question->period);
        $this->assertTrue($question->isWaiting());
        $this->assertSame(['The school bursar', $this->bursar->id, '2026-12-27'], [$question->asked_who, $question->asked_by, $question->reply_by->format('Y-m-d')]);
        $this->assertSame('It was asked about March 2026, for the same change. By phone.', $question->asked_note);
        $this->assertSame(1, Finding::withoutBodyScope()->waiting()->count());

        // Somebody was asked about both: what stands there stays.
        $this->asBefore();
        $this->open()->firstWhere('period', '2026-03')->ask($this->bursar, 'The school bursar', now()->addWeek());
        $this->open()->firstWhere('period', '2026-01')->ask($this->bursar, 'The principal', now()->addDays(2));
        app(CarriedTotalsCheck::class)->all();
        $this->assertSame(['The principal', null], [$this->open()->sole()->asked_who, $this->open()->sole()->asked_note]);
    }

    public function test_a_month_still_open_is_closed_when_the_same_change_was_answered_under_an_earlier_one(): void
    {
        $this->sendAll();
        $this->travelTo('2026-12-20 03:00:00');
        $this->sendAll(60000);
        // March was rewritten as well: that is another matter.
        $this->send('2026-03', 60000, 'rewritten');
        $this->travel(1)->days();
        $this->asBefore();
        $this->open()->firstWhere('period', '2026-01')->resolve(Finding::EXPLAINED, $this->bursar, 'A parent paid late.');
        $this->travel(1)->days();

        app(CarriedTotalsCheck::class)->all();

        $this->assertSame(['2026-03'], $this->open()->pluck('period')->all());
        $april = Finding::withoutBodyScope()->where('period', '2026-04')->sole();
        $this->assertStringStartsWith('Nothing in the books of April 2026 itself changed, only totals that count everything from the beginning. That change was answered under January 2026. Closed by the console', $april->resolution_note);
        $this->assertNull($april->resolved_by);
        $this->assertSame('A parent paid late.', Finding::withoutBodyScope()->where('period', '2026-01')->sole()->resolution_note);

        // It comes again with the same figures, and later with other books: only that is asked.
        $this->travel(1)->days();
        $this->send('2026-04', 60000);
        $this->assertSame(['2026-03'], $this->open()->pluck('period')->all());
        $this->send('2026-04', 60000, 'rewritten');
        $this->assertSame(['2026-03', '2026-04'], $this->open()->pluck('period')->all());
    }

    public function test_a_closed_month_put_under_another_is_asked_about_when_its_own_books_change_later(): void
    {
        $this->sendAll();
        $this->travelTo('2026-12-20 03:00:00');
        $this->sendAll(60000);
        $this->asBefore();
        app(CarriedTotalsCheck::class)->all();

        $this->travelTo('2026-12-27 03:00:00');
        $this->send('2026-02', 60000, 'rewritten');

        $question = $this->open()->firstWhere('rule', 'final_restated');
        $this->assertSame(['2026-02', 'critical', null], [$question->period, $question->severity, $question->earlier_answers]);
        $this->assertStringNotContainsString('After the last answer', $question->explanation);
        $this->assertCount(2, $this->open());
    }

    public function test_the_overview_the_list_and_the_bubble_say_the_same(): void
    {
        $this->sendAll();
        $this->travelTo('2026-12-28 09:00:00');
        $this->sendAll(60000);
        $this->as($this->bursar);

        $this->assertSame(0, app(ActivityService::class)->for($this->bursar)['needs'], 'It is worth a look, and needs no action now.');
        $this->get(route('body.dashboard'))->assertOk()->assertSee('A payment was recorded later, with an older date')->assertDontSee('A closed month was refiled')->assertViewHas('openFindingCount', 1);
        $this->assertSame('Totals carried through closed months changed', $this->open()->sole()->kindLabel());
        $this->get(route('body.findings.index'))->assertOk()->assertSee('A payment was recorded later, with an older date')->assertSee('Worth a look')->assertDontSee('A closed month was refiled');
        $this->get(route('body.findings.show', $this->open()->sole()))->assertOk()->assertSee('See what changed, figure by figure')->assertSee('Later closed months that changed with it');

        // It is about money.
        $this->as($this->person('Sr Agnes', 'institution_liaison', $this->body, $this->school));
        $this->assertSame(auth()->user()->can('finance.view') ? 1 : 0, Finding::query()->where('rule', 'carried_totals')->count());
        $this->assertContains('carried_totals', Finding::MONEY_RULES);
    }

    public function test_cash_carried_into_the_closed_months_of_a_health_facility_is_asked_once_in_its_own_words(): void
    {
        $this->school->forceFill(['type' => 'health', 'system' => 'other'])->save();
        $this->sendAll(fees: false);
        $this->travelTo('2026-12-28 03:00:00');
        foreach (['2026-02', '2026-03', '2026-04', '2026-05'] as $month) {
            $this->send($month, 0, fees: false, cash: 70000);
        }

        $question = $this->open()->where('rule', 'carried_totals')->sole();
        $this->assertSame(['2026-02', 3], [$question->period, $question->figures['later_months']]);
        $this->assertStringContainsString('The cash the month starts with went from 200 000 to 270 000.', $question->explanation);
        $this->assertDoesNotMatchRegularExpression('/school|pupil|student|fee/i', str_replace('St Jerome', '', $question->title.$question->explanation));
        $this->assertCount(0, $this->open()->where('rule', 'final_restated'));
    }

    // -------------------------------------------------------------- helpers

    /** @return Collection<int, Finding>  open, about months that changed, the first month first */
    private function open(): Collection
    {
        return Finding::withoutBodyScope()->open()->whereIn('rule', ['final_restated', 'carried_totals'])->orderBy('period')->get();
    }

    /** As the console asked before: each month by itself, as refiled. */
    private function asBefore(): void
    {
        Finding::withoutBodyScope()->whereIn('rule', ['final_restated', 'carried_totals'])->delete();

        foreach (PeriodReport::withoutBodyScope()->where('is_current', true)->orderBy('period')->get() as $report) {
            $first = PeriodReport::withoutBodyScope()->where('period', $report->period)->where('sequence', 1)->sole();
            $this->question($this->school, 'final_restated', $report->period, [
                'severity' => 'critical', 'title' => 'A closed month was refiled', 'explanation' => 'Its income, spending and cash entries are the same; another figure of the month changed.', 'period_report_id' => $report->id,
                'figures' => ['period' => $report->period, 'previous_sequence' => 1, 'new_sequence' => $report->sequence, 'collected_before' => $first->collected, 'collected_after' => $report->collected, 'days_between' => 193],
            ]);
        }
    }

    /** @param  array<string, string>  $books  month => what makes its entries other than they were */
    private function sendAll(int $more = 0, array $books = [], ?string $format = null, string $share = '0.4000', bool $ledger = true, ?string $billed = null, bool $fees = true): void
    {
        foreach (self::MONTHS as $month) {
            $this->send($month, $more, $books[$month] ?? '', $format, $share, $ledger, $billed, $fees);
        }
    }

    /** One closed month: 1 000 000 collected by the end of January, 100 000 more each month, and what was added since. */
    private function send(string $month, int $more = 0, string $books = '', ?string $format = null, string $share = '0.4000', bool $ledger = true, ?string $billed = null, bool $fees = true, int $cash = 0): void
    {
        $sequence = $this->sent[$month] = ($this->sent[$month] ?? 0) + 1;
        $m = fn (int|string $v) => Money::of(is_int($v) ? $v.'.00' : $v);
        $report = PayloadBuilder::for($this->school->uuid, $month)->status('final')->sequence($sequence)->generatedAt(now()->toIso8601ZuluString())->currency('XAF');

        if ($fees) {
            $collected = 900000 + 100000 * (int) substr($month, 5) + $more;
            $billed ??= ($collected - $more + 150000).'.00';
            $report->enrolment(120, $m($billed), $m($collected), number_format(min(1, $collected / (float) $billed), 4, '.', ''), $share);
        }

        if ($ledger) {
            $cash += 200000 * ((int) substr($month, 5) - 1);
            $report->ledger(['70' => $m(500000)], ['60' => $m(300000)], $m(200000), ['opening' => $m($cash), 'movement' => $m(200000), 'closing' => $m($cash + 200000)],
                ['total_debits' => $m(900000), 'total_credits' => $m(900000), 'journal_entry_count' => 50, 'unposted_count' => 0])
                ->integrity('sha256:'.hash('sha256', $month.$books), 1, 0, 0);
        }

        $answer = (new PushClient($this->key['credential'], $this->key['secret']))->pushReport(array_filter(['contract_version' => $format]) + $report->build());
        $this->assertSame(202, $answer['status'], json_encode($answer['body']));
    }

    private function daybook(string $month, int $sequence, string $amount, string $what = 'Tuition'): void
    {
        $json = Canonical::encode(Daybook::build($this->school->uuid, $month, $sequence, now()->toIso8601ZuluString(), 'XAF', [
            ['date' => $month.'-15', 'ref' => 'R-1', 'description' => $what, 'party' => null, 'heading' => 'Tuition', 'kind' => 'fee', 'direction' => 'in', 'amount' => Money::of($amount), 'method' => 'cash', 'source_id' => 'fee:1'],
        ]));
        $at = gmdate('Y-m-d\TH:i:s\Z'); // The console checks it against the real clock.
        $head = fn (string $name) => 'HTTP_'.str_replace('-', '_', strtoupper($name));

        $this->call('POST', '/api/v1/daybook', [], [], [], [
            $head(Sig::KEY_HEADER) => $this->key['credential']->key_id,
            $head(Sig::TIMESTAMP_HEADER) => $at,
            $head(Sig::SIGNATURE_HEADER) => Signer::signRaw($json, $at, $this->key['secret']),
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], $json)->assertStatus(202);
    }
}
