<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\DaybookFiling;
use App\Models\DaybookLine;
use App\Models\Institution;
use App\Models\User;
use App\Support\PageHelp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSchools;
use Tests\TestCase;

/**
 * A hospital has no fees and no pupils: what its patients pay is called that.
 * Its system sends no line as "fee", so what patients paid cannot be told from
 * the rest, and that is said instead of a nought.
 */
class HealthDaybookWordsTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    private Body $body;

    private User $treasurer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startSchoolsConsole();
        $this->body = $this->makeBody('Bamenda Health Services', null, ['sector' => 'health']);
        $this->treasurer = $this->person('The treasurer', 'bursary_head', $this->body);
    }

    /** @param  list<array{0: string, 1: string, 2: int, 3: string}>  $lines  kind, direction, amount, heading */
    private function facility(string $name, array $lines): Institution
    {
        $facility = $this->makeSchool($this->body, $name, ['type' => 'health', 'system' => 'posinnova']);
        $filing = DaybookFiling::withoutBodyScope()->create([
            'body_id' => $facility->body_id, 'institution_id' => $facility->id, 'period' => '2026-11', 'sequence' => 1, 'is_current' => true, 'currency' => 'XAF',
            'money_in' => 0, 'money_out' => 0, 'line_count' => count($lines), 'payload_hash' => hash('sha256', $name), 'generated_at' => now(), 'received_at' => now(),
        ]);
        foreach ($lines as $n => [$kind, $direction, $amount, $heading]) {
            DaybookLine::withoutBodyScope()->create([
                'daybook_filing_id' => $filing->id, 'body_id' => $facility->body_id, 'institution_id' => $facility->id, 'line_date' => '2026-11-05', 'ref' => 'R'.$n,
                'description' => 'A line', 'heading' => $heading, 'kind' => $kind, 'direction' => $direction, 'amount' => $amount, 'method' => 'cash', 'source_id' => $kind.':'.$n,
            ]);
        }

        return $facility;
    }

    public function test_compare_health_facilities_says_paid_by_patients_and_never_a_nought_it_does_not_know(): void
    {
        $blaise = $this->facility('St Blaise Hospital', [['income', 'in', 430000, '411 Customers'], ['expense', 'out', 80000, '401 Suppliers']]);
        $november = ['from' => '2026-11', 'to' => '2026-11'];

        $html = $this->as($this->treasurer)->get(route('body.daybook.compare', $november))->assertOk()
            ->assertSee('Paid by patients')->assertSee('Income from patients')
            ->assertSeeInOrder(['St Blaise Hospital', '430 000', '80 000', '350 000', 'not shown apart'])->getContent();
        $words = preg_replace('/\s+/', ' ', strip_tags(preg_replace('#<(script|style)\b.*?</\1>#s', '', $html)));
        $this->assertDoesNotMatchRegularExpression('/\bfees?\b/i', $words);
        $this->assertDoesNotMatchRegularExpression('/\bschools?\b/i', $words);

        $sheet = $this->workbook($this->get(route('body.daybook.compare.xlsx', $november))->assertOk()->streamedContent())['Side by side'];
        $this->assertWorkbookRow($sheet, ['St Blaise Hospital', 1, 1, 430000, 80000, 350000, 'not shown apart']);
        $this->assertDoesNotMatchRegularExpression('/\bfees?\b/i', json_encode($sheet));

        // One whose system does say which money came from patients.
        $this->facility('St Camillus Clinic', [['fee', 'in', 61000, 'Consultations'], ['income', 'in', 39000, 'Rent']]);
        $this->get(route('body.daybook.compare', $november))->assertOk()
            ->assertSeeInOrder(['St Camillus Clinic', '100 000', '61 000', 'Total, every', '530 000', 'not every health facility shows it'])
            ->assertSee('61%');

        // The daybook page and its workbook use the same word.
        $page = $this->get(route('body.institutions.daybook', ['institution' => $blaise, 'period' => '2026-11']))->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/>\s*Fees\s*</', $page);
    }

    public function test_the_help_of_that_page_has_no_fees_in_it(): void
    {
        $this->as($this->treasurer);
        $help = json_encode(PageHelp::for('body.daybook.compare', 'health'), JSON_UNESCAPED_UNICODE);
        $this->assertDoesNotMatchRegularExpression('/\b(fees?|schools?|pupils?)\b/i', $help);
        $this->assertStringContainsString('what patients paid', $help);
    }

    public function test_a_school_that_took_no_fees_still_reads_nought(): void
    {
        $body = $this->makeBody('Archdiocese of Bamenda');
        $facility = $this->facility('St Mary', [['income', 'in', 5000, 'Rent']]);
        $facility->forceFill(['type' => 'school_secondary', 'body_id' => $body->id])->saveQuietly();
        DaybookFiling::withoutBodyScope()->update(['body_id' => $body->id]);
        DaybookLine::withoutBodyScope()->update(['body_id' => $body->id]);

        $this->as($this->person('Fr Bursar', 'bursary_head', $body))->get(route('body.daybook.compare', ['from' => '2026-11', 'to' => '2026-11']))->assertOk()
            ->assertSee('Fees')->assertDontSee('Paid by patients')->assertDontSee('not shown apart');
    }
}
