<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\Institution;
use App\Support\BodyContext;
use App\Support\InstitutionFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/** Pieces several pages share: which of them to show, whom to call, months and times in words. */
class SharedConsolePiecesTest extends TestCase
{
    use RefreshDatabase;

    private Body $top;

    private Body $deanery;

    protected function setUp(): void
    {
        parent::setUp();
        BodyContext::flush();
        $this->top = Body::create(['name' => 'Archdiocese', 'type' => 'archdiocese']);
        $this->deanery = Body::create(['name' => 'Njinikom', 'type' => 'deanery', 'parent_body_id' => $this->top->id]);
    }

    private function school(string $name, Body $body, string $type = 'school_secondary'): Institution
    {
        return Institution::withoutBodyScope()->create(['body_id' => $body->id, 'name' => $name, 'type' => $type, 'system' => 'edutrustshsm']);
    }

    private function all()
    {
        return Institution::withoutBodyScope()->orderBy('name')->get();
    }

    public function test_a_list_can_be_narrowed_to_one_deanery_and_one_type(): void
    {
        $this->school('A', $this->top);
        $this->school('B', $this->deanery);
        $this->school('C', $this->deanery, 'school_primary');

        $filter = InstitutionFilter::from(Request::create('/x?part='.$this->deanery->id), $this->all());
        $this->assertTrue($filter->isOn());
        $this->assertSame(['B', 'C'], $filter->apply($this->all())->pluck('name')->all());
        $this->assertSame('Njinikom', $filter->label());
        $this->assertSame(['part' => $this->deanery->id], $filter->query());

        $filter = InstitutionFilter::from(Request::create('/x?part='.$this->deanery->id.'&kind=school_primary'), $this->all());
        $this->assertSame(['C'], $filter->apply($this->all())->pluck('name')->all());
    }

    public function test_the_body_itself_is_offered_as_those_directly_under_it(): void
    {
        $this->school('A', $this->top);
        $this->school('B', $this->deanery);

        $filter = InstitutionFilter::from(Request::create('/x?part='.$this->top->id), $this->all());
        $under = 'Directly under '.$this->top->name;
        $this->assertSame(['A'], $filter->apply($this->all())->pluck('name')->all());
        $this->assertEqualsCanonicalizing([$under, 'Njinikom'], $filter->parts()->values()->all());
        $this->assertSame($under, $filter->label());

        $html = (string) $this->blade('<x-institution-filter :filter="$filter" />', ['filter' => $filter]);
        $this->assertStringContainsString('>'.$under.'</option>', $html);
        $this->assertStringContainsString('Only the schools directly under '.$this->top->name.'. Every figure', $html);
        $this->assertStringNotContainsString('>'.$this->top->name.'<', $html);

        // On a page and in the name of its download.
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $user = \App\Models\User::create(['body_id' => $this->top->id, 'name' => 'X', 'email' => 'x@example.test', 'password' => 'password', 'role' => 'bursary_head']);
        $user->roles()->sync([\App\Models\Role::where('name', 'bursary_head')->value('id')]);
        $this->actingAs($user);
        \App\Support\BodyContext::flush();
        $this->get(route('body.dashboard', ['part' => $this->top->id]))->assertOk()->assertSee($under);
        $this->get(route('body.owed.xlsx', ['part' => $this->top->id]))->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename='.\App\Support\Excel\Workbook::filename(__('What is owed'), $under, \App\Support\ReportingState::lastFinishedMonth()));
        $this->get(route('body.dashboard'))->assertOk()->assertDontSee('Only the schools');
    }

    public function test_an_unknown_choice_shows_everything_and_a_single_part_offers_no_choice(): void
    {
        $this->school('A', $this->top);
        $filter = InstitutionFilter::from(Request::create('/x?part=999&kind[]=x'), $this->all());

        $this->assertFalse($filter->isOn());
        $this->assertFalse($filter->offers());
        $this->assertCount(1, $filter->apply($this->all()));
        $this->assertNull($filter->label());
        $this->assertSame('', trim((string) $this->blade('<x-institution-filter :filter="$filter" />', ['filter' => $filter])));
    }

    public function test_whom_to_call_is_a_number_to_tap_or_says_there_is_none(): void
    {
        $school = $this->school('A', $this->top);
        $this->blade('<x-who-to-call :institution="$i" />', ['i' => $school])->assertSee('no number recorded');

        $school->update(['contact_name' => 'Sr Example', 'contact_phone' => '+237 670 00 00 00']);
        $this->blade('<x-who-to-call :institution="$i" />', ['i' => $school])
            ->assertSee('Sr Example')->assertSee('href="tel:+237670000000"', false);
    }

    public function test_an_unreadable_month_is_shown_as_it_stands_and_times_follow_the_local_clock(): void
    {
        $this->assertSame('October 2026', period_text('2026-10'));
        $this->assertSame('nonsense', period_text('nonsense'));
        $this->assertSame('2026-13', period_text('2026-13'));
        $this->assertSame('25 December 2026, 07:18', local_time(new \DateTimeImmutable('2026-12-25 06:18:00 UTC')));
        $this->assertSame('', local_time(null));
    }
}
