<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Body;
use App\Models\Institution;
use App\Models\InstitutionCapability;
use App\Models\Role;
use App\Models\User;
use App\Support\BodyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The record of who did what is read by the people of the body it is about.
 *
 * The page read the whole table: an auditor of one diocese could see who signed
 * in, and which school's daybook was opened, in every other one.
 */
class ActivityPageTest extends TestCase
{
    use RefreshDatabase;

    private Body $bamenda;

    private Body $deanery;

    private Body $buea;

    protected function setUp(): void
    {
        parent::setUp();
        BodyContext::flush();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->bamenda = Body::create(['name' => 'Archdiocese of Bamenda', 'type' => 'archdiocese', 'sector' => 'schools']);
        $this->deanery = Body::create(['name' => 'Njinikom Deanery', 'type' => 'Deanery', 'parent_body_id' => $this->bamenda->id])->fresh();
        $this->buea = Body::create(['name' => 'Diocese of Buea', 'type' => 'diocese', 'sector' => 'schools']);
    }

    private function person(string $name, Body $body, ?Institution $only = null, string $role = 'auditor'): User
    {
        $user = User::create(['body_id' => $body->id, 'institution_id' => $only?->id, 'name' => $name, 'email' => str($name)->slug().'@example.test', 'password' => 'password', 'role' => $role]);
        $user->roles()->sync([Role::where('name', $role)->value('id')]);

        return $user;
    }

    private function school(string $name, Body $body): Institution
    {
        return Institution::withoutBodyScope()->create(['body_id' => $body->id, 'name' => $name, 'type' => 'school_secondary', 'system' => 'edutrustshsm']);
    }

    /** Written with a body when the console knew it, and without one when it did not. */
    private function opened(User $who, Institution $school, ?Body $body): void
    {
        $entry = AuditLog::log('daybook.viewed', Institution::class, $school->id, null, ['period' => '2026-10'], $body?->id);
        $entry->update(['user_id' => $who->id]);
    }

    private function as(User $user): self
    {
        $this->actingAs($user->fresh());
        BodyContext::flush();

        return $this;
    }

    public function test_a_body_reads_its_own_record_and_not_that_of_another(): void
    {
        $ours = $this->person('Our Auditor', $this->bamenda);
        $below = $this->person('Deanery Auditor', $this->deanery);
        $theirs = $this->person('Buea Auditor', $this->buea);

        $this->opened($ours, $this->school('St Bede', $this->bamenda), $this->bamenda);
        $this->opened($below, $this->school('St Jerome', $this->deanery), null);
        $this->opened($theirs, $this->school('St Joseph', $this->buea), $this->buea);
        $this->opened($theirs, Institution::withoutBodyScope()->where('name', 'St Joseph')->sole(), null);

        $page = $this->as($ours)->get(route('body.activity'))->assertOk();
        $this->assertSame(2, $page->viewData('entries')->total(), 'Theirs and that of the deanery inside it.');
        $page->assertSee('opened the daybook of St Bede for October 2026')->assertSee('opened the daybook of St Jerome for October 2026')
            ->assertDontSee('Buea Auditor');

        // Asking for somebody else's by number does not widen it.
        $this->assertSame(0, $this->get(route('body.activity', ['who' => $theirs->id]))->viewData('entries')->total());

        // A deanery reads neither the diocese's nor Buea's.
        $page = $this->as($below)->get(route('body.activity'))->assertOk()->assertDontSee('Our Auditor');
        $this->assertSame(1, $page->viewData('entries')->total());
    }

    /** What the console does by itself carries no body, so it is shown to the body whose school it is about. */
    public function test_what_the_console_did_by_itself_goes_to_the_school_it_is_about(): void
    {
        $mine = $this->school('St Bede', $this->bamenda);
        $other = $this->school('St Joseph', $this->buea);

        foreach ([$mine, $other] as $school) {
            InstitutionCapability::create(['institution_id' => $school->id, 'capability' => 'staff', 'source' => 'observed', 'declared_at' => now()]);
        }

        $this->assertSame(2, AuditLog::where('model_type', InstitutionCapability::class)->whereNull('body_id')->count());

        $entries = $this->as($this->person('Our Auditor', $this->bamenda))->get(route('body.activity', ['system' => 1]))->viewData('entries');
        $about = collect($entries->items())->where('model_type', InstitutionCapability::class)->pluck('new_values.institution_id')->all();
        $this->assertSame([$mine->id], $about);
    }

    public function test_a_person_of_one_school_reads_that_school_and_themselves(): void
    {
        $mine = $this->school('St Bede', $this->bamenda);
        $other = $this->school('St Agnes', $this->bamenda);
        $all = $this->person('Diocese Auditor', $this->bamenda);
        $one = $this->person('School Auditor', $this->bamenda, $mine);

        $this->opened($all, $mine, $this->bamenda);
        $this->opened($all, $other, $this->bamenda);

        $page = $this->as($one)->get(route('body.activity'))->assertOk()->assertDontSee('St Agnes');
        $this->assertSame(1, $page->viewData('entries')->total());
        $this->assertSame(['School Auditor'], $page->viewData('people')->pluck('name')->all());
    }

    /** An entry names what was opened, and is the same in the Schools panel, the Health panel and for every reader. */
    public function test_an_entry_says_what_was_opened_whoever_reads_it(): void
    {
        $this->bamenda->update(['sector' => 'both']);
        $this->school('St Bede', $this->bamenda);
        $school = $this->school('St Jerome', $this->deanery);
        Institution::withoutBodyScope()->create(['body_id' => $this->bamenda->id, 'name' => 'St Blaise Hospital', 'type' => 'health', 'system' => 'posinnova']);
        $period = ['period' => '2026-10'];

        $this->as($this->person('Diocese Secretary', $this->bamenda, null, 'education_secretary'))->get(route('body.people.staff', $period))->assertOk();
        $this->get(route('body.people.staff', $period + ['part' => $this->deanery->id]))->assertOk();
        $this->get(route('body.people.staff', $period + ['school' => $school->uuid]))->assertOk();
        $this->get(route('body.people.export', $period))->assertOk();
        $this->as($this->person('Deanery Secretary', $this->deanery, null, 'education_secretary'))->get(route('body.people.staff', $period))->assertOk();
        $this->as($this->person('School Reader', $this->bamenda, $school, 'education_secretary'))->get(route('body.people.staff', $period))->assertOk();
        // From before what was covered was written down.
        AuditLog::log('all_staff.viewed', null, null, null, $period, $this->bamenda->id)->update(['new_values' => $period, 'user_id' => auth()->id()]);
        AuditLog::log('consolidation.exported', null, null, null, $period, $this->bamenda->id)->update(['new_values' => $period, 'user_id' => auth()->id()]);

        $expected = [
            'Diocese Secretary opened the staff lists of all schools for October 2026',
            'Diocese Secretary opened the staff lists of some schools (Njinikom Deanery) for October 2026',
            'Diocese Secretary opened the staff lists of St Jerome for October 2026',
            'Diocese Secretary downloaded Pupils and staff for October 2026: all schools',
            'Deanery Secretary opened the staff lists of the schools of Njinikom Deanery for October 2026',
            'School Reader opened the staff lists of St Jerome for October 2026',
            'School Reader opened the page of staff lists for October 2026',
            'School Reader downloaded All institutions together for October 2026',
        ];

        $this->as($this->person('Reader', $this->bamenda));
        $read = [];
        foreach (['schools', 'health'] as $panel) {
            $this->post(route('body.panel', $panel));
            $read[$panel] = $this->lines();
            foreach ($expected as $line) {
                $this->assertContains($line, $read[$panel], $panel);
            }
        }
        $this->assertSame($read['schools'], $read['health']);

        // Looking for one school finds what was opened of it alone.
        $this->post(route('body.panel', 'schools'));
        $this->assertCount(2, array_filter($this->lines(['school' => $school->uuid]), fn ($line) => str_contains($line, 'staff lists of St Jerome')));
    }

    public function test_a_part_is_named_only_to_those_who_may_see_it(): void
    {
        $south = Body::create(['name' => 'Mbengwi Deanery', 'type' => 'Deanery', 'parent_body_id' => $this->bamenda->id])->fresh();
        $school = $this->school('St Jerome', $this->deanery);
        $admin = $this->person('Diocese Admin', $this->bamenda, null, 'body_admin');

        $this->as($admin)->put(route('body.manage.institutions.update', $school), ['name' => 'St Jerome', 'type' => 'school_secondary', 'system' => 'edutrustshsm', 'body_id' => $south->id, 'is_active' => '1', 'connectivity_mode' => 'push', 'contract_version' => '1.10'])->assertSessionHasNoErrors();
        // One written before the names were kept.
        AuditLog::log('institution.moved', Institution::class, $school->id, ['body_id' => $south->id], ['body_id' => $this->deanery->id, 'institution_id' => $school->id], $this->bamenda->id);

        $lines = $this->lines();
        $this->assertContains('Diocese Admin moved St Jerome from Njinikom Deanery to Mbengwi Deanery', $lines);
        $this->assertContains('Diocese Admin moved St Jerome from Mbengwi Deanery to Njinikom Deanery', $lines);
        $this->assertContains('Diocese Admin changed the details of St Jerome', $lines);
        $this->assertCount(3, $this->lines(['kind' => 'changes', 'school' => $school->uuid]), 'A move is a change.');

        // The deanery it left knows its own name and not where the school went.
        $page = $this->as($this->person('Njinikom Auditor', $this->deanery))->get(route('body.activity'))->assertOk()->assertDontSee('Mbengwi')->assertDontSee('St Jerome');
        $page->assertSee('moved a school from Njinikom Deanery to another part');

        // A choice kept in words is shown to those who may see the part, and is otherwise only "some".
        $entry = AuditLog::log('owed.exported', null, null, null, ['period' => '2026-10', 'only' => 'Mbengwi Deanery', 'covers' => ['panel' => 'schools']], $this->deanery->id);
        $this->assertContains('Njinikom Auditor downloaded What is owed for October 2026: some schools', $this->lines());
        $this->as($admin);
        $this->assertContains('Njinikom Auditor downloaded What is owed for October 2026: some schools (Mbengwi Deanery)', $this->lines());

        // The person of one school reads of its move, without the name of a part that is not its own.
        $this->as($this->person('School Auditor', $this->bamenda, $school->fresh()));
        $this->assertContains('Diocese Admin moved St Jerome from another part to Mbengwi Deanery', $this->lines());
    }

    /** The statistics pages have a choice of their own: a part, or one school. */
    public function test_a_statistics_file_says_which_part_or_school_it_was_for(): void
    {
        $school = $this->school('St Jerome', $this->deanery);
        $form = \App\Models\IndicatorDataset::withoutGlobalScopes()->create(['body_id' => $this->bamenda->id, 'code' => 'FORM', 'name_en' => 'Our form', 'name_fr' => 'Notre fiche', 'period_type' => 'monthly', 'sector' => 'schools', 'is_active' => true]);
        $form->indicators()->create(['code' => 'A', 'name_en' => 'Line', 'name_fr' => 'Ligne', 'value_type' => 'integer', 'disaggregation' => 'none', 'sort_order' => 1, 'is_active' => true]);
        \App\Models\IndicatorDatasetAssignment::create(['indicator_dataset_id' => $form->id, 'body_id' => $this->bamenda->id]);

        $this->as($this->person('Secretary', $this->bamenda, null, 'education_secretary'));
        foreach ([null, 'b'.$this->deanery->id, 'i'.$school->id, 'b'.$this->bamenda->id, 'b'.$this->buea->id] as $unit) {
            $this->get(route('body.indicators.export', array_filter(['dataset' => $form, 'period' => '2026-10', 'unit' => $unit])))->assertOk();
        }

        $lines = array_values(array_filter($this->as($this->person('Reader', $this->bamenda))->lines(), fn ($line) => str_contains($line, 'statistics')));
        $this->assertSame(['all schools', 'all schools', 'St Jerome', 'the schools of Njinikom Deanery', 'all schools'], array_map(fn ($line) => substr($line, strrpos($line, ': ') + 2), $lines), 'Newest first; a part that is not there is everything.');
    }

    /** @return list<string> "who did what", as the page says it */
    private function lines(array $query = []): array
    {
        $html = $this->get(route('body.activity', $query))->assertOk()->getContent();
        preg_match_all('#<tr>\s*<td[^>]*>[^<]*</td>\s*<td[^>]*>([^<]*)</td>\s*<td[^>]*>([^<]*)</td>#', $html, $rows, PREG_SET_ORDER);

        return array_map(fn ($row) => html_entity_decode(trim($row[1]).' '.trim($row[2]), ENT_QUOTES), $rows);
    }
}
