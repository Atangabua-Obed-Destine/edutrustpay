<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Headcount;
use App\Models\Institution;
use App\Models\LicenceBook;
use App\Models\LicenceItem;
use App\Models\LicenceSale;
use App\Models\User;
use App\Support\Licence\LicenceCode;
use App\Support\Licence\LicenceKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsSchools;
use Tests\TestCase;

/** Licences of the schools that run EduTrust. "Today" is 15 December 2026. */
class LicencesTest extends TestCase
{
    use BuildsSchools, RefreshDatabase;

    private Institution $school;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startSchoolsConsole();
        $this->body = $this->makeBody('Diocese');
        $this->school = $this->makeSchool($this->body, 'St Mary');
        $this->operator = User::create(['name' => 'Op', 'email' => 'op@example.test', 'password' => 'password', 'role' => 'super_admin']);
    }

    private $body;

    private function sell(array $with = [])
    {
        return $this->actingAs($this->operator)->post(route('admin.licences.sell', $this->school), $with + ['year' => 2026, 'part' => 3, 'pupils_primary' => 200, 'pupils_secondary' => 120, 'paid' => 220000, 'paid_on' => '2026-12-14']);
    }

    public function test_a_code_is_worked_out_the_same_way_as_edutrust_reads_it(): void
    {
        // The same example stands in edutrustshsm (LicenceTest). Never change one alone.
        $this->assertSame('371Z-RWAN-XG3Q-3W1T', LicenceCode::show(LicenceCode::make('example-secret', LicenceCode::year(2026, 3, 350))));
        $this->assertSame('PXF3FP', LicenceCode::seal('example-word', '2026-12-15', 200, 120, 0));
        $this->assertSame([350, 50, 1100, 0], array_map(LicenceCode::sizeFor(...), [320, 1, 1001, 3001]));
    }

    public function test_the_operator_makes_the_key_the_list_and_a_code(): void
    {
        $this->actingAs($this->operator)->get(route('admin.licences.index'))->assertOk()->assertSee('Make the signing key first')->assertSee('St Mary');
        $this->post(route('admin.licences.key'))->assertSessionHas('success');
        $kept = DB::table('platform_settings')->where('key', 'licence_private_key')->value('value');
        $this->assertStringNotContainsString('PRIVATE', $kept);
        $this->post(route('admin.licences.key'))->assertSessionHas('error');
        $this->assertSame($kept, DB::table('platform_settings')->where('key', 'licence_private_key')->value('value'), 'never replaced');
        $this->get(route('admin.licences.key.public'))->assertOk()->assertSee('BEGIN PUBLIC KEY')->assertDontSee('PRIVATE');

        $this->put(route('admin.licences.book', $this->school), ['apart' => ['whatsapp']])->assertSessionHas('success');
        $book = LicenceBook::sole();
        $file = $this->get(route('admin.licences.file', $this->school))->assertOk()->getContent();
        [$first, $head, $prints, $signature] = explode("\n", trim($file));
        $this->assertSame(LicenceCode::FIRST_LINE, $first);
        $this->assertSame(1, openssl_verify($head."\n".$prints, base64_decode($signature), LicenceKey::public(), OPENSSL_ALGO_SHA256));
        $about = json_decode(base64_decode($head), true);
        $this->assertSame(['St Mary', $this->school->uuid, 2025, 101, ['whatsapp'], ['nursery_primary' => 500, 'secondary' => 1000]], [$about['name'], $about['school'], $about['first'], $about['years'], $about['apart'], $about['rates']]);
        $this->assertStringNotContainsString($book->secret(), $file.base64_decode($head));

        // New prices do not make new codes.
        $code = LicenceCode::make($book->secret(), LicenceCode::year(2030, 3, 100));
        $this->put(route('admin.licences.book', $this->school), ['rate_primary' => 400])->assertSessionHas('success');
        $this->assertSame($code, LicenceCode::make($book->fresh()->secret(), LicenceCode::year(2030, 3, 100)));

        $train = LicenceItem::create(['name' => 'Training', 'price' => 30000]);
        $wa = LicenceItem::create(['name' => 'WhatsApp', 'part' => 'whatsapp', 'price' => 100, 'per_pupil' => true]);
        $this->sell(['items' => [$train->id, $wa->id]])->assertSessionHas('success');
        $sale = LicenceSale::sole();
        $this->assertSame(['Y|2026|3|350', 'I|2026|whatsapp'], $sale->opens);
        $this->assertSame(200 * 400 + 120 * 1000 + 30000 + 320 * 100, $sale->amount);
        $shown = LicenceCode::show(LicenceCode::make($book->secret(), 'Y|2026|3|350'));
        $page = $this->get(route('admin.licences.show', $this->school))->assertOk()->assertSee($shown)->assertSee('2026/2027 until 31 August 2027, for up to 350 pupils')->assertSee('42 000 still to pay')->assertSee('wa.me');
        $this->get(route('admin.licences.index'))->assertSee('42 000')->assertSee('31 August 2027');

        // The code is nowhere in the tables.
        $this->assertStringNotContainsString(str_replace('-', '', $shown), json_encode(DB::table('licence_sales')->get()->concat(DB::table('audit_logs')->get())));

        $this->put(route('admin.licences.payment', [$this->school, $sale]), ['amount' => 250000, 'paid' => 250000])->assertSessionHas('success');
        $this->assertSame(0, max(0, $sale->fresh()->amount - $sale->fresh()->paid));
    }

    public function test_a_photo_with_other_figures_is_found_out(): void
    {
        $this->actingAs($this->operator)->put(route('admin.licences.book', $this->school));
        $letters = LicenceCode::seal(LicenceCode::word(LicenceBook::sole()->secret()), '2026-12-15', 200, 120, 3);
        $ask = ['day' => '2026-12-15', 'p' => 200, 's' => 120, 'u' => 3, 'letters' => strtolower($letters)];
        $this->get(route('admin.licences.show', [$this->school] + $ask))->assertOk()->assertSee('those EduTrust printed');
        $this->get(route('admin.licences.show', [$this->school] + ['s' => 20] + $ask))->assertOk()->assertSee('the page was changed');
    }

    public function test_the_last_report_says_how_many_pupils_there_are(): void
    {
        $report = $this->sendReport($this->school)->id;
        Headcount::withoutBodyScope()->create(['body_id' => $this->body->id, 'institution_id' => $this->school->id, 'period_report_id' => $report, 'period' => '2026-11', 'pupils' => 412, 'classes' => [['name' => 'Form 1', 'pupils' => 412]]]);
        $this->actingAs($this->operator)->put(route('admin.licences.book', $this->school));
        $this->get(route('admin.licences.show', $this->school))->assertOk()->assertSee('412 pupils')->assertSee('Form 1');
        $this->get(route('admin.licences.index'))->assertOk()->assertSee('412');
    }

    public function test_clock_codes_run_out_and_each_is_another(): void
    {
        $this->actingAs($this->operator)->put(route('admin.licences.book', $this->school));
        for ($i = 0; $i < LicenceCode::CLOCKS; $i++) {
            $this->post(route('admin.licences.clock', $this->school))->assertSessionHas('success');
        }
        $this->post(route('admin.licences.clock', $this->school))->assertSessionHas('error');
        $this->assertCount(LicenceCode::CLOCKS, LicenceSale::pluck('opens')->flatten()->unique());
        $this->get(route('admin.licences.show', $this->school))->assertOk();
    }

    public function test_only_the_operator_and_only_schools_that_run_edutrust(): void
    {
        $head = $this->person('Head', 'body_admin', $this->body);
        $this->actingAs($head)->get(route('admin.licences.index'))->assertForbidden();
        $this->actingAs($head)->post(route('admin.licences.sell', $this->school), [])->assertForbidden();
        $this->actingAs($this->operator)->get(route('admin.licences.show', $this->makeSchool($this->body, 'Other', ['system' => 'paxhitestbed'])))->assertNotFound();

        // What a school pays for EduTrust is not told to its body.
        $this->put(route('admin.licences.book', $this->school));
        $this->sell(['paid' => 777]);
        $this->assertTrue(AuditLog::where('action', 'licence.code_given')->exists());
        \App\Support\BodyContext::flush();
        $this->actingAs($head);
        \App\Support\BodyContext::set($this->body->id);
        $this->assertFalse(AuditLog::visible()->where('action', 'like', 'licence%')->exists());
    }

    public function test_what_does_not_fit_is_refused_in_words(): void
    {
        $this->actingAs($this->operator)->put(route('admin.licences.book', $this->school));
        $this->sell(['pupils_primary' => 0, 'pupils_secondary' => 0])->assertSessionHasErrors('pupils_primary');
        $this->sell(['year' => 2010])->assertSessionHasErrors('year');
        $this->sell(['paid_on' => '2027-01-01'])->assertSessionHasErrors('paid_on');
        $this->sell(['amount' => 100000])->assertSessionHasNoErrors();
        $this->assertSame(100000, LicenceSale::sole()->amount, 'what was agreed');
        $this->sell(['pupils_primary' => 5000])->assertSessionHasNoErrors();
        $this->assertSame(0, LicenceSale::latest('id')->first()->size, 'any number');
    }

    public function test_prices_and_items_are_the_operators(): void
    {
        $this->actingAs($this->operator)->put(route('admin.licences.rates'), ['rate_primary' => 600, 'rate_secondary' => 1200])->assertSessionHas('success');
        $this->assertSame(['nursery_primary' => 600, 'secondary' => 1200], LicenceItem::rates());
        $this->post(route('admin.licences.items.store'), ['name' => 'Visit', 'price' => 10000, 'is_active' => 1])->assertSessionHas('success');
        $this->put(route('admin.licences.items.update', LicenceItem::sole()), ['name' => 'Visit', 'price' => 15000])->assertSessionHas('success');
        $this->assertSame([15000, false], [LicenceItem::sole()->price, LicenceItem::sole()->is_active]);
        $this->get(route('admin.licences.index'))->assertOk()->assertSee('Visit');
    }
}
