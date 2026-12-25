<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Finding;
use App\Models\Institution;
use App\Models\InstitutionCredential;
use App\Models\PeriodReport;
use App\Simulator\PushClient;
use App\Simulator\ScenarioGenerator;
use App\Support\BodyContext;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Capability;
use EdutrustPay\Contract\Fingerprint;
use EdutrustPay\Contract\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What counts as a change to a month that was closed. A discount or a fine is
 * written onto the fee itself, so the amount billed for an old month moves with
 * no entry touched: that is not somebody changing closed books. An entry
 * changed is, and must still be raised as the most serious question there is.
 */
class ClosedMonthTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private PushClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        BodyContext::flush();
        $this->travelTo('2026-09-05 08:00:00');

        $body = Body::create(['name' => 'Archdiocese of Bamenda', 'type' => 'archdiocese']);
        $this->school = Institution::create(['body_id' => $body->id, 'name' => 'St Bede College', 'type' => 'secondary', 'system' => 'edutrustshsm', 'status' => 'active']);
        $issued = InstitutionCredential::issue($this->school, 'Test');
        $this->client = new PushClient($issued['credential'], $issued['secret']);
    }

    public function test_a_discount_given_after_the_month_was_closed_raises_nothing(): void
    {
        $closed = $this->sendClosedMonth();
        $billed = (float) $closed['operational']['expected_fees'];

        $this->sendAgain($closed, fn (array $again) => $this->billed($again, $billed - 40000));

        $this->assertNoQuestion();
        $this->assertSame(2, PeriodReport::withoutBodyScope()->where('is_current', true)->sole()->sequence, 'The newer figures are still the ones in use.');
    }

    public function test_a_fine_added_after_the_month_was_closed_raises_nothing(): void
    {
        $closed = $this->sendClosedMonth();
        $billed = (float) $closed['operational']['expected_fees'];

        $this->sendAgain($closed, fn (array $again) => $this->billed($again, $billed + 5000));

        $this->assertNoQuestion();
    }

    public function test_an_entry_changed_after_the_month_was_closed_still_raises_it(): void
    {
        $closed = $this->sendClosedMonth();

        // The books changed, and a discount was given the same week. The
        // discount must not hide it.
        $this->sendAgain($closed, function (array $again) use ($closed) {
            $again['integrity']['ledger_hash'] = 'sha256:'.str_repeat('a', 64);

            return $this->billed($again, (float) $closed['operational']['expected_fees'] - 40000);
        });

        $finding = $this->question();
        $this->assertNotNull($finding, 'A closed month whose entries changed must be raised.');
        $this->assertSame('critical', $finding->severity);
        $this->assertStringContainsString('reclassified', $finding->explanation);
    }

    public function test_the_question_does_not_speak_of_entries_when_the_entries_are_the_same(): void
    {
        $closed = $this->sendClosedMonth();

        $this->sendAgain($closed, function (array $again) {
            $again['operational']['enrolment'] = (int) $again['operational']['enrolment'] + 3;

            return $again;
        });

        $finding = $this->question();
        $this->assertNotNull($finding);
        $this->assertStringContainsString('entries are the same', $finding->explanation);
        $this->assertStringNotContainsString('reclassified', $finding->explanation);
    }

    public function test_an_open_month_is_still_sent_again_when_what_was_billed_changes(): void
    {
        $payload = $this->month();
        $lower = $this->billed($payload, (float) $payload['operational']['expected_fees'] - 40000);

        $final = Canonical::encode(['status' => 'final'] + $payload);
        $this->assertFalse(Fingerprint::needsRefiling($final, ['status' => 'final'] + $lower));

        $open = Canonical::encode(['status' => 'provisional'] + $payload);
        $this->assertTrue(Fingerprint::needsRefiling($open, ['status' => 'provisional'] + $lower));
        $this->assertFalse(Fingerprint::needsRefiling($open, ['status' => 'provisional'] + $payload));
    }

    /** @return array<string, mixed> */
    private function month(): array
    {
        return Canonical::decode(Canonical::encode((new ScenarioGenerator(1))->build($this->school, '2026-08', 0, 1, 'clean', [Capability::LEDGER, Capability::ENROLMENT, Capability::INTEGRITY])));
    }

    /** @return array<string, mixed> */
    private function sendClosedMonth(): array
    {
        $closed = $this->month();
        $this->assertSame('final', $closed['status']);
        $this->client->pushReport($closed);
        $this->assertNull($this->question());

        return $closed;
    }

    private function sendAgain(array $closed, callable $change): void
    {
        $this->travel(2)->days();
        $closed['sequence'] = 2;
        $closed['generated_at'] = now()->utc()->format('Y-m-d\TH:i:s\Z');
        $this->client->pushReport($change($closed));
        $this->assertSame(2, PeriodReport::withoutBodyScope()->max('sequence'), 'The second version arrived.');
    }

    private function billed(array $payload, float $amount): array
    {
        $payload['operational']['expected_fees'] = Money::of(number_format($amount, 2, '.', ''))->value();
        $payload['operational']['collection_rate'] = number_format(min(1, (float) (string) $payload['operational']['collected'] / $amount), 4, '.', '');

        return $payload;
    }

    private function question(): ?Finding
    {
        return Finding::withoutBodyScope()->where('rule', 'final_restated')->first();
    }

    private function assertNoQuestion(): void
    {
        $this->assertNull($this->question(), 'A change to what was billed is not a change to closed books.');
    }
}
