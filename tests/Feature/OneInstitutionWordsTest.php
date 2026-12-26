<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\BudgetSheet;
use App\Models\DaybookFiling;
use App\Models\DaybookLine;
use App\Models\IndicatorDataset;
use App\Models\IndicatorDatasetAssignment;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Models\ShopPosition;
use App\Models\TradeDay;
use App\Models\User;
use App\Services\ReportIngestService;
use EdutrustPay\Contract\Canonical;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\BuildsSchools;
use Tests\TestCase;

/**
 * A body with one institution read "0 of 1 schools", "from 0 of 1 facilities"
 * and "from 0 of 1 branches". Every page and every Excel file of the console is
 * read here for a body with one of each kind: with nothing sent, with a month
 * behind, and with everything sent.
 */
class OneInstitutionWordsTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    private const WRONG = '~(?<![\d.,])1 (?:\w+ )?(?:schools|facilities|branches|institutions)\b|(?<![\d.,])1 (?:school|health facility|facility|branch|institution) (?:are|have|send|do)\b~i';

    protected function setUp(): void
    {
        parent::setUp();
        config(['platform.page_help' => true]);
        $this->startSchoolsConsole();
    }

    public function test_a_body_with_one_school_reads_one_school(): void
    {
        $body = $this->makeBody('Diocese of One School');
        $school = $this->makeSchool($body, 'St Jerome College');
        $school->forceFill(['created_at' => '2026-09-01 08:00:00'])->saveQuietly();
        $this->form($body, 'schools');
        $this->schedule($body);
        $who = $this->person('Secretary', 'body_admin', $body);

        $this->assertReadsOne($who, $school, 'nothing sent');

        foreach (['2026-09', '2026-10'] as $month) {
            $this->arrives($school, 'full-capability', $month);
        }
        $this->daybook($school, '2026-10');
        $this->budget($school, '2026-10');
        $this->assertReadsOne($who, $school, 'November missing');

        $this->arrives($school, 'full-capability', '2026-11');
        $this->daybook($school, '2026-11');
        $this->budget($school, '2026-11');
        $this->assertReadsOne($who, $school, 'everything sent');
    }

    public function test_a_body_with_one_health_facility_reads_one_facility(): void
    {
        $body = $this->makeBody('Health Service of One', null, ['sector' => 'health', 'type' => 'health_service']);
        $facility = $this->makeSchool($body, 'St Blaise Hospital', ['type' => 'health', 'system' => 'posinnova']);
        $facility->forceFill(['created_at' => '2026-09-01 08:00:00'])->saveQuietly();
        $this->form($body, 'health');
        $who = $this->person('Health Director', 'body_admin', $body);

        $this->assertReadsOne($who, $facility, 'nothing sent');

        foreach (['2026-09', '2026-10'] as $month) {
            $this->arrives($facility, 'health-facility', $month);
        }
        $this->assertReadsOne($who, $facility, 'November missing');

        $this->arrives($facility, 'health-daily', '2026-11');
        $this->assertReadsOne($who, $facility, 'everything sent');
    }

    public function test_an_owner_with_one_branch_reads_one_branch(): void
    {
        $body = $this->makeBody('Owner of One Shop', null, ['sector' => 'business', 'type' => 'Business']);
        $shop = $this->makeSchool($body, 'Owner of One Shop Douala', ['type' => 'business', 'system' => 'posinnova']);
        $who = $this->person('Owner', 'body_admin', $body);

        $this->assertReadsOne($who, $shop, 'nothing sent');

        $this->trades($shop, '2026-11-20', '2026-12-13');
        $this->assertReadsOne($who, $shop, 'not heard from for two days');

        $this->trades($shop, '2026-12-14', '2026-12-15');
        $this->assertReadsOne($who, $shop, 'everything sent');
    }

    /** The word follows the number: with two of them nothing changes. */
    public function test_the_helper_gives_the_word_for_the_number(): void
    {
        $words = ['one' => 'school', 'many' => 'schools', 'a_one' => 'a school'];

        $this->assertSame('school', institution_words_of(1, $words)['many']);
        $this->assertSame('schools', institution_words_of(0, $words)['many']);
        $this->assertSame($words, institution_words_of(2, $words));
    }

    // -------------------------------------------------------------- helpers

    private function assertReadsOne(User $who, Institution $only, string $stage): void
    {
        $wrong = [];
        Cache::flush();
        $this->as($who);

        foreach ($this->addresses($only) as $url) {
            $answer = $this->get($url);
            if (! in_array($answer->getStatusCode(), [200, 302, 403, 404], true)) {
                $wrong[] = "{$url}: answers {$answer->getStatusCode()}";
            }
            if ($answer->getStatusCode() === 200 && preg_match_all(self::WRONG, $this->readable($answer), $found)) {
                $wrong[] = "{$url}: ".implode(' | ', array_unique($found[0]));
            }
        }

        $this->assertSame([], $wrong, "{$only->name}, {$stage}:\n".implode("\n", $wrong));
    }

    /** @return list<string> every page and file of a body that can be opened with what this body has */
    private function addresses(Institution $only): array
    {
        $with = ['{institution}' => (string) $only->getRouteKey(), '{period}' => '2026-10'];
        $dataset = IndicatorDataset::withoutGlobalScopes()->where('body_id', $only->body_id)->first();
        if ($dataset) {
            $with['{dataset}'] = (string) $dataset->getRouteKey();
        }

        $urls = collect(Route::getRoutes())->filter(fn ($r) => str_starts_with((string) $r->getName(), 'body.') && in_array('GET', $r->methods(), true) && $r->getName() !== 'body.consolidation.export')
            ->map(fn ($r) => '/'.strtr($r->uri(), array_filter($with)))->reject(fn ($uri) => str_contains($uri, '{'))->values();

        foreach (['/body', '/body/health/dashboard', '/body/budgets', '/body/daybook/compare', '/body/owed', '/body/consolidation', '/body/pupils-and-staff', '/body/all-staff'] as $page) {
            $urls->push($page.'?period=2026-10', $page.'?period=2026-11', $page.'?from=2026-10&to=2026-11');
        }
        if ($dataset) {
            foreach (['units', 'reporting'] as $view) {
                $urls->push("/body/statistics/{$with['{dataset}']}/analyse?view={$view}");
            }
        }

        return $urls->unique()->all();
    }

    /** What a person reads: the words of a page with those of its charts and hints, or the cells of an Excel file. */
    private function readable(\Illuminate\Testing\TestResponse $answer): string
    {
        $base = $answer->baseResponse;
        if ($base instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse || $base instanceof \Symfony\Component\HttpFoundation\StreamedResponse || str_contains((string) $answer->headers->get('Content-Type'), 'spreadsheet')) {
            $file = $base instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse ? $base->getFile()->getPathname() : tempnam(sys_get_temp_dir(), 'one');
            if (! $base instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse) {
                file_put_contents($file, $base instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? $answer->streamedContent() : $answer->getContent());
            }
            $zip = new \ZipArchive;
            $text = '';
            if ($zip->open($file) === true) {
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $text .= ' '.$zip->getFromIndex($i);
                }
                $zip->close();
            }

            return html_entity_decode(strip_tags(str_replace('<', ' <', $text)), ENT_QUOTES);
        }

        $html = (string) preg_replace('#<style\b.*?</style>#si', ' ', (string) $answer->getContent());
        preg_match_all('#(?:title|aria-label|data-label|placeholder)="([^"]*)"#', $html, $hints);

        return html_entity_decode((string) preg_replace('/\s+/', ' ', strip_tags(str_replace('<', ' <', $html)).' '.implode(' . ', $hints[1])), ENT_QUOTES);
    }

    /** A month of a fixture of the contract, kept and processed as the queue would. */
    private function arrives(Institution $institution, string $fixture, string $month): void
    {
        $payload = json_decode((string) file_get_contents(base_path("packages/reporting-contract/fixtures/{$fixture}.json")), true)['payload'];
        $from = $payload['period'];
        $payload = json_decode(str_replace($from.'-', $month.'-', json_encode($payload)), true);
        $payload = ['institution_ref' => $institution->uuid, 'period' => $month, 'status' => 'final', 'sequence' => 1, 'generated_at' => now()->toIso8601String()] + $payload;
        $json = Canonical::encode($payload);
        $report = PeriodReport::withoutBodyScope()->create([
            'institution_id' => $institution->id, 'body_id' => $institution->body_id, 'period' => $month, 'status' => 'final', 'sequence' => 1, 'is_current' => false,
            'contract_version' => $payload['contract_version'], 'currency' => 'XAF', 'capabilities' => $payload['capabilities'], 'payload' => $json,
            'payload_hash' => hash('sha256', $json), 'signature' => 'x', 'generated_at' => now(), 'received_at' => now(),
        ]);
        app(ReportIngestService::class)->process($report);
        $institution->forceFill(['last_report_at' => now()])->saveQuietly();
    }

    private function daybook(Institution $school, string $month): void
    {
        $filing = DaybookFiling::withoutBodyScope()->create([
            'body_id' => $school->body_id, 'institution_id' => $school->id, 'period' => $month, 'sequence' => 1, 'is_current' => true, 'currency' => 'XAF',
            'money_in' => 500000, 'money_out' => 0, 'line_count' => 1, 'payload_hash' => hash('sha256', $month), 'generated_at' => now(), 'received_at' => now(),
        ]);
        DaybookLine::withoutBodyScope()->create([
            'daybook_filing_id' => $filing->id, 'body_id' => $school->body_id, 'institution_id' => $school->id, 'line_date' => $month.'-05', 'ref' => 'R', 'description' => 'Fees',
            'heading' => 'Fees', 'kind' => 'fee', 'direction' => 'in', 'amount' => 500000, 'method' => 'cash', 'source_id' => 'S'.$month,
        ]);
    }

    private function budget(Institution $school, string $month): void
    {
        $part = fn (string $budget, string $done) => ['budget' => $budget, 'month' => '0.00', 'to_date' => $done];
        BudgetSheet::withoutGlobalScopes()->create([
            'body_id' => $school->body_id, 'institution_id' => $school->id, 'period' => $month, 'sequence' => 1, 'is_current' => true, 'currency' => 'XAF',
            'budget_title' => '2026/2027', 'budget_starts' => '2026-09-01', 'budget_ends' => '2027-08-31',
            'income_budget' => 1000000, 'income_to_date' => 200000, 'expenditure_budget' => 900000, 'expenditure_to_date' => 300000,
            'payload' => json_encode(['totals' => ['income' => $part('1000000.00', '200000.00'), 'expenditure' => $part('900000.00', '300000.00'), 'capital' => $part('0.00', '0.00')], 'lines' => []]),
            'payload_hash' => hash('sha256', 'b'.$month), 'generated_at' => now(), 'received_at' => now(),
        ]);
    }

    private function form(Body $body, string $sector): void
    {
        $form = IndicatorDataset::withoutGlobalScopes()->create(['body_id' => $body->id, 'code' => 'TRY', 'sector' => $sector, 'name_en' => 'Monthly form', 'name_fr' => 'Formulaire', 'period_type' => 'monthly', 'is_active' => true]);
        IndicatorDatasetAssignment::create(['indicator_dataset_id' => $form->id, 'body_id' => $body->id]);
        $form->indicators()->create(['code' => 'A1', 'name_en' => 'Visits', 'name_fr' => 'Visites', 'value_type' => 'integer', 'sort_order' => 1]);
    }

    private function trades(Institution $shop, string $first, string $last): void
    {
        $fixture = fn (string $name) => json_decode((string) file_get_contents(base_path("packages/reporting-contract/fixtures/shops/{$name}.json")), true);
        $now = \Carbon\Carbon::parse($last.' 09:00');
        for ($d = \Carbon\Carbon::parse($first); $d->toDateString() <= $last; $d->addDay()) {
            TradeDay::withoutGlobalScopes()->create([
                'institution_id' => $shop->id, 'date' => $d->toDateString(), 'body_id' => $shop->body_id, 'ended' => $d->toDateString() < '2026-12-15', 'currency' => 'XAF', 'sales_count' => 6, 'sales_amount' => 1640000, 'cost' => 984000,
                'discounts' => 0, 'returns' => 0, 'profit' => 656000, 'units' => 9, 'received_cash' => 1640000, 'received_total' => 1640000, 'categories' => [], 'sellers' => [],
                'checks' => $fixture('trade')['days'][1]['checks'], 'generated_at' => $now, 'received_at' => $now,
            ]);
        }
        ShopPosition::withoutGlobalScopes()->updateOrCreate(['institution_id' => $shop->id], ['body_id' => $shop->body_id, 'timezone' => 'Africa/Douala', 'currency' => 'XAF', 'generated_at' => $now, 'received_at' => $now, 'as_of' => $now, 'figures' => $fixture('trade')['now']]);
    }
}
