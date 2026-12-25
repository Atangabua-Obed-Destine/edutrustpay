<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyInstitutionSignature as Sig;
use App\Models\Body;
use App\Models\Institution;
use App\Models\InstitutionCredential;
use App\Models\PeriodReport;
use App\Models\Role;
use App\Models\User;
use App\Support\BodyContext;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Money;
use EdutrustPay\Contract\PayloadBuilder;
use EdutrustPay\Contract\Signer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A school's system sends its fees for the school year (contract 1.4): what is
 * expected, collected and still owed, class by class and fee by fee, and how
 * many students have paid. The Education Secretary sees it on the month, on
 * the school's page and side by side with the other schools on the Overview.
 */
class FeesForTheYearTest extends TestCase
{
    use RefreshDatabase;

    private Body $body;

    /** @var array<string, array{school: Institution, credential: InstitutionCredential, secret: string}> */
    private array $schools = [];

    protected function setUp(): void
    {
        parent::setUp();
        BodyContext::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->body = Body::create(['name' => 'Archdiocese of Bamenda', 'type' => 'archdiocese']);

        foreach (['SAHIK' => 'school_higher', 'St Jerome' => 'school_secondary'] as $name => $type) {
            $school = Institution::withoutBodyScope()->create(['body_id' => $this->body->id, 'name' => $name, 'type' => $type, 'system' => 'paxhitestbed']);
            $issued = InstitutionCredential::issue($school, 'Test');
            $this->schools[$name] = ['school' => $school, 'credential' => $issued['credential'], 'secret' => $issued['secret']];
        }
    }

    /** SAHIK sends its fees for the year. */
    private function yearReport(): array
    {
        $m = fn (string $v) => Money::of($v);

        return PayloadBuilder::for($this->schools['SAHIK']['school']->uuid, '2026-10')
            ->status('provisional')
            ->sequence(1)
            ->generatedAt(now()->toIso8601String())
            ->currency('XAF')
            ->fees('2026/2027', [
                ['level' => 'HND - NURSING', 'category' => 'First Installment', 'expected' => $m('3250000.00'), 'collected' => $m('2000000.00'), 'owed' => $m('1250000.00'), 'overpaid' => $m('0.00')],
                ['level' => 'HND - NURSING', 'category' => 'Admission Fees', 'expected' => $m('210000.00'), 'collected' => $m('225000.00'), 'owed' => $m('0.00'), 'overpaid' => $m('15000.00')],
                ['level' => 'HND - ACCOUNTANCY', 'category' => 'First Installment', 'expected' => $m('5800000.00'), 'collected' => $m('2900000.00'), 'owed' => $m('2900000.00'), 'overpaid' => $m('0.00')],
            ], ['paid' => 12, 'part_paid' => 20, 'not_paid' => 10, 'not_charged' => 2])
            ->build();
    }

    /** St Jerome's system is older: billed and collected since it started. */
    private function runningReport(): array
    {
        return PayloadBuilder::for($this->schools['St Jerome']['school']->uuid, '2026-10')
            ->status('provisional')
            ->sequence(1)
            ->generatedAt(now()->toIso8601String())
            ->currency('XAF')
            ->enrolment(42, Money::of('455000.00'), Money::of('300000.00'), '0.6593', '0.40')
            ->build();
    }

    private function push(string $name, array $payload): void
    {
        $school = $this->schools[$name];
        $json = Canonical::encode($payload);
        $timestamp = now()->toIso8601String();

        $this->call('POST', '/api/v1/reports', [], [], [], [
            'HTTP_'.str_replace('-', '_', strtoupper(Sig::KEY_HEADER)) => $school['credential']->key_id,
            'HTTP_'.str_replace('-', '_', strtoupper(Sig::TIMESTAMP_HEADER)) => $timestamp,
            'HTTP_'.str_replace('-', '_', strtoupper(Sig::SIGNATURE_HEADER)) => Signer::signRaw($json, $timestamp, $school['secret']),
            'CONTENT_TYPE' => 'application/json',
        ], $json)->assertStatus(202);
    }

    private function asSecretary(): self
    {
        $user = User::create(['body_id' => $this->body->id, 'name' => 'Ed Sec', 'email' => 'es@example.test', 'password' => 'password', 'role' => 'education_secretary']);
        $user->roles()->sync([Role::where('name', 'education_secretary')->value('id')]);

        $this->actingAs($user);
        BodyContext::flush();

        return $this;
    }

    public function test_the_year_s_fees_are_kept_with_the_report(): void
    {
        $this->push('SAHIK', $this->yearReport());

        $report = PeriodReport::withoutBodyScope()->sole();

        $this->assertTrue($report->declares('fees'));
        $this->assertSame('2026/2027', $report->fee_session);
        $this->assertSame(['9260000.00', '5125000.00', '4150000.00', '15000.00'], [$report->fees_expected, $report->fees_collected, $report->fees_owed, $report->fees_overpaid]);
    }

    public function test_the_month_shows_the_year_by_class_and_by_fee_with_who_has_paid(): void
    {
        $this->push('SAHIK', $this->yearReport());

        $this->asSecretary()
            ->get(route('body.institutions.monthly', ['institution' => $this->schools['SAHIK']['school'], 'period' => '2026-10']))
            ->assertOk()
            ->assertSee('Fees for the 2026/2027 year')
            ->assertSeeInOrder(['Expected for the year', '9 260 000', 'Collected', '5 125 000', '55% of what is expected', 'Still owed', '4 150 000'], false)
            ->assertSeeInOrder(['Paid everything', '12', 'Paid part', '20', 'Paid nothing yet', '10', 'Enrolled, never charged', '2'])
            ->assertSee('2 students are enrolled for the year but have not been charged any fee')
            // By class: Nursing owes 1 250 000. Its admission overpayment of 15 000 does not reduce that.
            ->assertSeeInOrder(['By class', 'HND - ACCOUNTANCY', '2 900 000', 'HND - NURSING', '1 250 000'], false)
            ->assertSeeInOrder(['By fee', 'Admission Fees', 'First Installment', '4 150 000'], false)
            ->assertSee('This school sends its fees for the year instead');
    }

    public function test_the_school_page_leads_with_the_year(): void
    {
        $this->push('SAHIK', $this->yearReport());

        $this->asSecretary()
            ->get(route('body.institutions.show', ['institution' => $this->schools['SAHIK']['school'], 'period' => '2026-10']))
            ->assertOk()
            ->assertSee('Fees collected, 2026/2027')
            ->assertSee('55% of the 9 260 000 expected is paid')
            ->assertSee('Fees still owed, 2026/2027')
            ->assertSee('10 students have paid nothing yet');
    }

    public function test_the_overview_sets_the_schools_side_by_side_and_marks_the_older_figures(): void
    {
        $this->push('SAHIK', $this->yearReport());
        $this->push('St Jerome', $this->runningReport());

        $this->asSecretary()
            ->get(route('body.dashboard', ['period' => '2026-10']))
            ->assertOk()
            ->assertSee('Fees for the school year, as at the end of October 2026')
            ->assertSeeInOrder(['SAHIK', '2026/2027', '9 260 000', '5 125 000', '4 150 000', '55%'], false)
            // St Jerome's owed comes from its books, which it does not send.
            ->assertSeeInOrder(['St Jerome', '*', '455 000', '300 000'], false)
            ->assertSee('does not send its fees for the year yet');
    }

    public function test_a_school_that_never_sent_the_year_says_so_on_the_month(): void
    {
        $this->push('St Jerome', $this->runningReport());

        $this->asSecretary()
            ->get(route('body.institutions.monthly', ['institution' => $this->schools['St Jerome']['school'], 'period' => '2026-10']))
            ->assertOk()
            ->assertSee("St Jerome doesn't send its fees for the school year");
    }

    // ------------- one set of fee totals, and what makes the other differ

    /** St Jerome sends both: its fees for the year, and what it was billed and paid since it started. */
    private function bothReport(string $billed, string $received): array
    {
        $m = fn (string $v) => Money::of($v);

        return PayloadBuilder::for($this->schools['St Jerome']['school']->uuid, '2026-11')
            ->status('provisional')
            ->sequence(1)
            ->generatedAt(now()->toIso8601String())
            ->currency('XAF')
            ->enrolment(30, $m($billed), $m($received), '0.80', '0.97')
            ->fees('2026/2027', [
                ['level' => 'Form 1', 'category' => 'Tuition Fee', 'expected' => $m('1005000.00'), 'collected' => $m('721200.00'), 'owed' => $m('283800.00'), 'overpaid' => $m('0.00')],
            ], ['paid' => 10, 'part_paid' => 10, 'not_paid' => 10, 'not_charged' => 0])
            ->build();
    }

    private function november(): \Illuminate\Testing\TestResponse
    {
        return $this->asSecretary()
            ->get(route('body.institutions.monthly', ['institution' => $this->schools['St Jerome']['school'], 'period' => '2026-11']))
            ->assertOk();
    }

    public function test_what_was_received_beyond_the_fees_is_its_own_line_not_a_second_set_of_totals(): void
    {
        $this->push('St Jerome', $this->bothReport('1005000.00', '806200.00'));

        $this->november()
            ->assertSeeInOrder(['Received, but not set against any fee', '806 200 in all, and 721 200 of it is set against the fees above', '85 000'], false)
            ->assertDontSee('Fees billed so far')->assertDontSee('Collected so far')
            ->assertSee('Of the fees collected up to the end of November 2026 whose way of paying is known.')
            ->assertSee('97%');
    }

    public function test_fees_paid_by_less_money_than_was_received_say_so(): void
    {
        $this->push('St Jerome', $this->bothReport('1005000.00', '700000.00'));

        $this->november()
            ->assertSeeInOrder(['Set against fees, but not among the payments received', '21 200'], false)
            ->assertDontSee('-21 200');
    }

    public function test_when_the_two_count_different_years_the_page_says_they_need_not_agree(): void
    {
        $this->push('St Jerome', $this->bothReport('3005000.00', '2806200.00'));

        $this->november()
            ->assertSee('These amounts count every year since the school started using its system. The fees above count the 2026/2027 year alone')
            ->assertSeeInOrder(['Fees billed so far', '3 005 000', 'Collected so far', '2 806 200'], false)
            ->assertDontSee('not set against any fee');
    }

    /**
     * What a school received in fees also counts money paid ahead or held as a
     * credit; the share paid is what is no longer owed of what was billed.
     */
    private function novemberWithCredit(string $received): array
    {
        $m = fn (string $v) => Money::of($v);

        return PayloadBuilder::for($this->schools['St Jerome']['school']->uuid, '2026-11')
            ->status('provisional')->sequence(1)->generatedAt(now()->toIso8601String())->currency('XAF')
            ->enrolment(30, $m('1000000.00'), $m($received), '0.60', '0.97')
            ->fees('2026/2027', [
                ['level' => 'Form 1', 'category' => 'Tuition Fee', 'expected' => $m('1000000.00'), 'collected' => $m('750000.00'), 'owed' => $m('400000.00'), 'overpaid' => $m('150000.00')],
            ], ['paid' => 10, 'part_paid' => 10, 'not_paid' => 10, 'not_charged' => 0])
            ->build();
    }

    public function test_money_paid_ahead_is_not_called_set_against_a_fee_although_the_two_totals_agree(): void
    {
        $this->push('St Jerome', $this->novemberWithCredit('750000.00'));

        $this->november()
            ->assertDontSee('Everything received is set against a fee')
            ->assertSee('150 000 of what was received is set against no fee: it is what was paid beyond what was charged')
            ->assertDontSee('Ask what the rest is for');
    }

    public function test_all_that_is_set_against_no_fee_is_named_the_credit_with_it(): void
    {
        $this->push('St Jerome', $this->novemberWithCredit('800000.00'));

        // 600 000 of the fees are paid. 800 000 was received.
        $this->november()
            ->assertSeeInOrder(['Received, but not set against any fee', '800 000 in all, and 600 000 of it is set against the fees above', '200 000'], false)
            ->assertDontSee('Everything received is set against a fee');
    }

    public function test_everything_is_set_against_a_fee_when_nothing_is_ahead_and_the_totals_agree(): void
    {
        // A third of a fee: under one franc is rounding, not money.
        $this->push('St Jerome', $this->bothReport('1005000.00', '721200.33'));

        $this->november()->assertSee('Everything received is set against a fee.')->assertDontSee('not set against any fee');
    }

    public function test_the_share_paid_is_of_what_is_no_longer_owed_not_of_what_came_in(): void
    {
        $this->push('St Jerome', $this->novemberWithCredit('750000.00'));

        // 750 000 came in for 1 000 000 billed, and 400 000 is still owed: 60 of 100 is paid.
        $this->november()
            ->assertSee('60% of what is expected is paid')
            ->assertSeeInOrder(['By class', 'Form 1', '1 000 000', '750 000', '400 000', '60%'], false)
            ->assertDontSee('75%');

        $school = $this->schools['St Jerome']['school'];
        $this->get(route('body.institutions.show', ['institution' => $school, 'period' => '2026-11']))->assertOk()
            ->assertSee('60% of the 1 000 000 expected is paid')->assertDontSee('75%');

        $this->get(route('body.dashboard', ['period' => '2026-11']))->assertOk()
            ->assertSee('Share paid')
            ->assertSee('Money paid ahead is in what was collected and not in the share paid')
            ->assertSeeInOrder(['St Jerome', '1 000 000', '750 000', '400 000', '60%'], false)
            ->assertDontSee('75%');
    }

    /** The school works the share out itself: it alone knows what is still owed of all it ever billed. */
    public function test_a_school_that_sends_no_year_gives_the_share_itself(): void
    {
        $this->push('St Jerome', PayloadBuilder::for($this->schools['St Jerome']['school']->uuid, '2026-11')
            ->status('provisional')->sequence(1)->generatedAt(now()->toIso8601String())->currency('XAF')
            ->enrolment(30, Money::of('1000000.00'), Money::of('1100000.00'), '0.60', '0.40')->build());

        $this->november()
            ->assertSeeInOrder(['Collected so far', '1 100 000', 'Paid, of the fees billed', '60%'], false)
            ->assertSee('More was received than was billed: some of it may be paid ahead or held as a credit.')
            ->assertDontSee('110%');

        $this->get(route('body.dashboard', ['period' => '2026-11']))->assertOk()
            ->assertSeeInOrder(['Share paid', 'St Jerome', '60%'], false)->assertDontSee('110%');

        $question = \App\Models\Finding::withoutBodyScope()->where('rule', 'collection_gap')->sole();
        $this->assertSame('60% of the fees billed so far is paid', $question->title);
        $this->assertStringContainsString('about 400 000 is still owed', $question->explanation);
        $this->assertStringContainsString('It received 1 100 000 in fees in all, which also counts money paid ahead or held as a credit.', $question->explanation);
        $this->assertStringNotContainsString('shortfall', $question->explanation);
        $this->assertStringNotContainsString("\u{2014}", $question->explanation);
        $this->assertEqualsWithDelta(400000, (float) $question->figures['shortfall'], 0.01);
        $this->assertSame('60%', $question->figureLines()['Paid, of the fees billed']);
        $this->assertSame('400 000', $question->figureLines()['Still owed']);
    }

    public function test_the_question_gives_what_is_owed_to_the_franc_where_the_report_has_it(): void
    {
        $this->push('St Jerome', $this->novemberWithCredit('800000.00'));

        $question = \App\Models\Finding::withoutBodyScope()->where('rule', 'collection_gap')->sole();
        $this->assertStringContainsString('60% of that is paid and 400 000 is still owed.', $question->explanation);
    }
}
