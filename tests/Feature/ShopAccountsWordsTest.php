<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyInstitutionSignature as Sig;
use App\Models\Body;
use App\Models\Institution;
use App\Models\InstitutionCredential;
use App\Models\User;
use App\Support\BodyContext;
use EdutrustPay\Contract\BudgetSheet;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Daybook;
use EdutrustPay\Contract\Money;
use EdutrustPay\Contract\PayloadBuilder;
use EdutrustPay\Contract\Signer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSchools;
use Tests\TestCase;

/**
 * A shop that keeps its accounts sends them each month as a school does. Its
 * pages said "school year", and its month had students, classes and fees; the
 * downloads spoke of the school's budget, for a hospital too.
 */
class ShopAccountsWordsTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startSchoolsConsole();
    }

    /** One institution of this kind with everything its system can send for October 2026, and somebody who may read it all. */
    private function sent(string $sector, string $type): array
    {
        $body = Body::create(['name' => 'Maison Bois', 'type' => $sector === 'business' ? 'Business' : 'Diocese', 'sector' => $sector, 'country' => 'Cameroon', 'currency' => 'XAF', 'fiscal_year_start_month' => 1]);
        $one = Institution::withoutBodyScope()->create(['body_id' => $body->id, 'name' => 'Maison Bois Akwa', 'type' => $type, 'system' => 'posinnova']);
        $key = InstitutionCredential::issue($one, 'Test');
        $m = fn (string $v) => Money::of($v);
        $at = now()->utc()->format('Y-m-d\TH:i:s\Z');
        $ageing = ['0_30' => $m('210000.00'), '31_60' => $m('90000.00'), '61_90' => $m('40000.00'), '90_plus' => $m('0.00')];

        $report = fn (int $sequence) => PayloadBuilder::for($one->uuid, '2026-10')->status('final')->sequence($sequence)->generatedAt($at)->currency('XAF')
            ->ledger(['70' => $m('7450000.00')], ['60' => $m('5980000.00')], $m('1470000.00'),
                ['opening' => $m('820000.00'), 'movement' => $m('1470000.00'), 'closing' => $m('2290000.00')],
                ['total_debits' => $m('13430000.00'), 'total_credits' => $m('13430000.00'), 'journal_entry_count' => 500 + $sequence, 'unposted_count' => 0])
            ->receivables($m('340000.00'), $ageing)->payables($m('340000.00'), $ageing)
            ->payroll($m('0.00'), $m('0.00'))->bankRecon($m('700000.00'), $m('650000.00'), 'S-1')
            ->integrity('sha256:'.hash('sha256', 'books'.$sequence), 120, 2, 1)
            ->staff([['number' => 'A1', 'name' => 'Paul N.', 'department' => 'Sales', 'designation' => 'Seller']])
            ->build();
        $line = fn (string $code, string $name, string $section, string $budget, string $soFar) => ['code' => $code, 'name' => $name, 'section' => $section, 'heading' => false, 'budget' => $m($budget), 'month' => $m('50000.00'), 'to_date' => $m($soFar)];

        foreach ([['reports', $report(1)], ['reports', $report(2)],
            ['daybook', Daybook::build($one->uuid, '2026-10', 1, $at, 'XAF', [
                ['date' => '2026-10-02', 'ref' => 'R-1', 'description' => 'Sofa', 'party' => 'A customer', 'heading' => 'Sales', 'kind' => 'income', 'direction' => 'in', 'amount' => $m('150000.00'), 'method' => 'cash', 'source_id' => 'sell:1'],
                ['date' => '2026-10-03', 'ref' => 'E-1', 'description' => 'Rent', 'heading' => 'Rent', 'kind' => 'expense', 'direction' => 'out', 'amount' => $m('40000.00'), 'source_id' => 'expense:1'],
            ])],
            ['budget-sheet', BudgetSheet::build($one->uuid, '2026-10', 1, $at, 'XAF', ['title' => '2026', 'starts' => '2026-01-01', 'ends' => '2026-12-31'],
                [$line('6.1', 'Fuel', 'expenditure', '600000.00', '700000.00'), $line('7.1', 'Sales', 'income', '5000000.00', '2000000.00')])]] as [$path, $document]) {
            $json = Canonical::encode($document);
            $ts = gmdate('Y-m-d\TH:i:s\Z');
            $this->call('POST', '/api/v1/'.$path, [], [], [], [
                'HTTP_'.str_replace('-', '_', strtoupper(Sig::KEY_HEADER)) => $key['credential']->key_id,
                'HTTP_'.str_replace('-', '_', strtoupper(Sig::TIMESTAMP_HEADER)) => $ts,
                'HTTP_'.str_replace('-', '_', strtoupper(Sig::SIGNATURE_HEADER)) => Signer::signRaw($json, $ts, $key['secret']),
                'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            ], $json)->assertSuccessful();
        }
        $this->app['auth']->forgetGuards();
        BodyContext::flush();

        return [$one->fresh(), $this->person('The owner', 'body_admin', $body)];
    }

    /** @return array<string, list<string>> page or download => the words in it that are not for this reader */
    private function wrongWords(User $reader, Institution $one, string $words): array
    {
        config(['platform.page_help' => true]);
        $found = [];
        $at = ['institution' => $one, 'period' => '2026-10'];
        $pages = ['body.institutions.show', 'body.institutions.annual', 'body.institutions.monthly', 'body.institutions.daybook', 'body.institutions.budget', 'body.institutions.staff'];
        $this->as($reader);
        foreach ($pages as $page) {
            $html = $this->get(route($page, $at))->assertOk()->getContent();
            $text = html_entity_decode(preg_replace('~\s+~u', ' ', strip_tags(str_replace('<', ' <', preg_replace('~<(script|style)\b.*?</\1>|<!--.*?-->~s', '', $html)))), ENT_QUOTES);
            preg_match_all('~.{0,60}\b(?:'.$words.')\b.{0,40}~iu', $text, $m);
            $found[$page] = $m[0];
        }
        foreach (['daybook', 'staff', 'budget'] as $file) {
            $text = json_encode($this->workbook($this->get(route('body.institutions.'.$file.'.xlsx', $at))->assertOk()->streamedContent()), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            preg_match_all('~.{0,60}\b(?:'.$words.')\b.{0,40}~iu', $text, $m);
            $found[$file.'.xlsx'] = $m[0];
        }

        return array_filter($found);
    }

    public function test_nothing_a_shop_sends_is_shown_in_the_words_of_a_school_or_a_hospital(): void
    {
        [$shop, $owner] = $this->sent('business', 'business');

        $this->assertSame([], $this->wrongWords($owner, $shop, 'schools?|pupils?|students?|fees?|tuition|bursars?|bursar(?:y|ies)|patients?|hospitals?|health|facilit(?:y|ies)|deaner(?:y|ies)|dioces\w*'));
        $this->get(route('body.institutions.annual', $shop))->assertSee('financial year starting January 2026');
    }

    public function test_a_hospitals_downloads_do_not_call_it_a_school(): void
    {
        [$hospital, $reader] = $this->sent('health', 'health');

        $this->assertSame([], $this->wrongWords($reader, $hospital, 'schools?|pupils?|students?|fees?|tuition'));
    }
}
