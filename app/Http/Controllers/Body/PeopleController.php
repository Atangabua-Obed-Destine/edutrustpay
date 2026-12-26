<?php

namespace App\Http\Controllers\Body;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Headcount;
use App\Models\Institution;
use App\Models\StaffMember;
use App\Services\PeopleService;
use App\Support\Excel\Workbook;
use App\Support\InstitutionFilter;
use App\Support\InstitutionType;
use App\Support\Sector;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The people of all the schools at once.
 *
 * index() counts: pupils and staff per school, class and department, with what
 * changed. It names nobody and is open to whoever reads the monthly reports.
 * staff() names: one list of everybody on the staff of every school, behind
 * staff.view like each school's own list, and every opening is recorded.
 */
class PeopleController extends Controller
{
    /** @return array<string, string> how the table of schools can be ordered */
    private function orders(bool $money): array
    {
        return array_filter([
            'name' => __('by name'),
            'pupils' => __('most pupils first'),
            'fall' => __('biggest fall in pupils first'),
            'rise' => __('biggest rise in pupils first'),
            'uncharged' => $money ? __('most pupils never charged first') : null,
            'staff' => __('most staff first'),
            'ratio' => __('most pupils for each member of staff first'),
        ]);
    }

    public function index(Request $request, PeopleService $people)
    {
        // Counting pupils is for schools; the health panel has its own pages.
        abort_unless(Sector::isSchools(), 404);

        [$institutions, $filter] = $this->schools($request);
        $period = $this->period($request);
        $money = (bool) $request->user()->can('finance.view');
        $overview = $people->overview($institutions, $period);
        $orders = $this->orders($money);
        $order = array_key_exists((string) $request->query('order'), $orders) ? (string) $request->query('order') : 'name';

        return view('body.people.index', [
            'period' => $period,
            'filter' => $filter,
            'overview' => $overview,
            'rows' => $this->ordered($overview->rows, $order),
            'orders' => $orders,
            'order' => $order,
            'trend' => $people->trend($institutions, $period),
            'money' => $money,
        ]);
    }

    public function export(Request $request, PeopleService $people): StreamedResponse
    {
        abort_unless(Sector::isSchools(), 404);

        [$institutions, $filter] = $this->schools($request);
        $period = $this->period($request);
        $month = period_text($period);
        $money = (bool) $request->user()->can('finance.view');
        $o = $people->overview($institutions, $period);
        $trend = $people->trend($institutions, $period);

        AuditLog::log('people.exported', null, null, null, array_filter(['period' => $period, 'only' => $filter->label()]));

        $of = fn (object $total) => $total->value === null
            ? __('not sent')
            : count_text($total->value).' · '.__('from :from of :of :many', ['from' => $total->from, 'of' => $total->of] + institution_words_of($total->of));

        $book = new Workbook(__('Pupils and staff').' · '.$month, __('Pupils and staff'));
        $book->about(
            __('Pupils and staff'),
            __('How many pupils and staff each school had at the end of :month, as its own system sent it. No pupil and no member of staff is named.', ['month' => $month]),
            [
                __('Month') => $month,
                __('Which schools') => $filter->label() ?? __('all'),
                __('Pupils') => $of($o->pupils),
                __('Staff') => $of($o->staff),
                __('Pupils never charged') => $money ? $of($o->never_charged) : null,
                __('No pupil numbers from') => $o->no_pupils->map(fn ($row) => $row->institution->name)->implode(', '),
                __('Still being set up') => $o->setting_up->pluck('name')->implode(', '),
            ],
            array_values(array_filter([
                __('An empty cell was not sent. It does not mean none.'),
                __('A change is given only where the school sent both months. When a school year begins, the count starts again as pupils enrol, so no change is given for that month.'),
                __('"Since the year began" counts from the first month the school sent for the school year it is in; that month is in the next column.'),
                $money ? __('"Never charged" is pupils enrolled for the year who have been given no fee at all.') : null,
                __('Staff is everybody on the school\'s staff list, not teachers alone.'),
            ])),
            [
                __('Schools') => __('One row for each school, with the totals at the foot.'),
                __('Classes') => __('Each school\'s pupils, class by class.'),
                __('Departments') => __('Each school\'s staff, department by department.'),
                __('Month by month') => __('The total for each month, and the total of the same schools throughout.'),
            ],
        );

        $s = $book->sheet(__('Schools'));
        $s->heading(__('Pupils and staff').' · '.$month, $filter->label(), 6);
        $s->header(array_values(array_filter([
            __('School'), __('Type'), __('Pupils'), __('Since :month', ['month' => period_text($o->before)]), __('Since the year began'), __('Counted from'),
            $money ? __('Never charged') : null, __('Staff'), __('Pupils for each member of staff'), __('Note'),
        ])));
        foreach ($o->rows as $row) {
            $cells = [
                $row->institution->name, InstitutionType::shortLabel($row->institution->type), $row->pupils, $row->change, $row->year_change,
                $row->year_from ? period_text($row->year_from) : null,
            ];
            if ($money) {
                $cells[] = $row->never_charged;
            }
            $s->row([...$cells, $row->staff, $row->per_staff === null ? null : ['v' => round($row->per_staff, 1), 'fmt' => '0.0'], $this->note($row, $period)]);
        }
        $foot = [__('Total'), null, $o->pupils->value, $o->change->value, $o->year->value, null];
        if ($money) {
            $foot[] = $o->never_charged->value;
        }
        $s->row([...$foot, $o->staff->value, null, __('Pupils from :from of :of :many', ['from' => $o->pupils->from, 'of' => $o->pupils->of] + institution_words_of($o->pupils->of))], 'total');
        $s->widths($money ? [38, 24, 11, 14, 14, 18, 13, 10, 16, 44] : [38, 24, 11, 14, 14, 18, 10, 16, 44]);
        $s->finish(1);

        $c = $book->sheet(__('Classes'));
        $c->heading(__('Pupils by class').' · '.$month, null, 3);
        $c->header([__('School'), __('Class'), __('Pupils')]);
        foreach ($o->rows as $row) {
            foreach ($row->classes ?? [] as $class) {
                $c->row([$row->institution->name, $class['name'], $class['pupils']]);
            }
        }
        $c->widths([38, 40, 12]);
        $c->finish(1, portrait: true);

        $d = $book->sheet(__('Departments'));
        $d->heading(__('Staff by department').' · '.$month, null, 3);
        $d->header([__('School'), __('Department'), __('Staff')]);
        foreach ($o->rows as $row) {
            foreach ($row->departments ?? [] as $department) {
                $d->row([$row->institution->name, $department['name'] ?? ['v' => __('not recorded'), 'muted' => true], $department['staff']]);
            }
        }
        $d->widths([38, 40, 12]);
        $d->finish(1, portrait: true);

        $t = $book->sheet(__('Month by month'));
        $t->heading(__('Pupils month by month'), $trend->from ? trans_choice('{1}The same :one throughout: 1 that sent every month since :from.|[2,*]The same :many throughout: the :count that sent every month since :from.', $trend->same, institution_words() + ['count' => $trend->same, 'from' => period_text($trend->from)]) : null, 4);
        $t->header([__('Month'), __('Pupils, all that was sent'), __('Schools that sent'), __('Pupils, the same schools')]);
        foreach ($trend->months as $m) {
            $t->row([period_text($m->period), $m->pupils, $m->schools, $m->same]);
        }
        $t->widths([22, 18, 14, 18]);
        $t->finish(1, filter: false, portrait: true);

        return $book->download(Workbook::filename(__('Pupils and staff'), (string) $filter->label(), $period));
    }

    public function staff(Request $request, PeopleService $people)
    {
        abort_if(Sector::isBusiness(), 404);

        [$institutions, $filter, $all] = $this->withStaff($request);
        $period = $this->period($request);
        $filters = $this->staffFilters($request, $institutions);
        $names = $all->pluck('name', 'id');
        $ids = $filters['school'] ? collect([$filters['school']->id]) : $institutions->pluck('id');

        $query = $people->staff($ids, $period, $names->keys(), $filters);
        $list = $query->join('institutions', 'institutions.id', '=', 'staff_members.institution_id')
            ->select('staff_members.*')
            ->when($filters['order'] === 'school', fn ($q) => $q->orderBy('institutions.name'))
            ->orderBy('staff_members.name')->orderBy('institutions.name')->orderBy('staff_members.id')
            ->paginate(50)->withQueryString();

        $sent = $this->sentStaff($period, $institutions);
        $settingUp = $this->settingUp($institutions, $sent);

        AuditLog::log('all_staff.viewed', null, null, null, array_filter(['period' => $period, 'search' => $filters['q'] ?: null, 'only' => $filters['school']?->name ?? $filter->label(), 'institution_id' => $filters['school']?->id]));

        return view('body.people.staff', [
            'period' => $period,
            'filter' => $filter,
            'filters' => $filters,
            'institutions' => $institutions,
            'names' => $names,
            'list' => $list,
            'marks' => $people->marks($list->getCollection(), $period, $names),
            'uuids' => $all->pluck('uuid', 'id'),
            'total' => StaffMember::query()->where('period', $period)->whereIn('institution_id', $institutions->pluck('id'))->count(),
            'sent' => $sent->count(),
            'counted' => $institutions->count() - $settingUp->count(),
            'missing' => $institutions->reject(fn (Institution $i) => $sent->has($i->id) || $settingUp->contains('id', $i->id))->values(),
            'settingUp' => $settingUp,
            // Counted once each, however many lists they are on.
            'worth' => DB::query()->fromSub($people->staff($institutions->pluck('id'), $period, $names->keys(), ['mark' => 'both'])
                ->select(['name_key', 'number_key'])->distinct(), 'people')->count(),
        ]);
    }

    public function staffExport(Request $request, PeopleService $people): StreamedResponse
    {
        abort_if(Sector::isBusiness(), 404);

        [$institutions, $filter, $all] = $this->withStaff($request);
        $period = $this->period($request);
        $month = period_text($period);
        $filters = $this->staffFilters($request, $institutions);
        $names = $all->pluck('name', 'id');
        $ids = $filters['school'] ? collect([$filters['school']->id]) : $institutions->pluck('id');
        $words = institution_words();
        $One = \Illuminate\Support\Str::ucfirst($words['one']);

        AuditLog::log('all_staff.exported', null, null, null, array_filter(['period' => $period, 'search' => $filters['q'] ?: null, 'only' => $filters['school']?->name ?? $filter->label(), 'institution_id' => $filters['school']?->id]));

        // Plain rows, not models: a month can hold thousands of people.
        $list = $people->staff($ids, $period, $names->keys(), $filters)->toBase()->get(['id', 'institution_id', 'number', 'name', 'department', 'designation', 'name_key', 'number_key'])
            ->sortBy(fn ($p) => $names[$p->institution_id]."\t".$p->name, SORT_NATURAL | SORT_FLAG_CASE)->values();
        $marks = $people->marks($list, $period, $names);
        $chosen = $filters['school'] ? collect([$filters['school']]) : $institutions;
        $perSchool = $list->groupBy('institution_id')->map->count();
        $sent = $this->sentStaff($period, $chosen);
        $settingUp = $this->settingUp($chosen, $sent);

        $book = new Workbook(__('All staff').' · '.$month, __('All staff'));
        $book->about(
            __('All staff'),
            __('The people on the staff list of each :one at the end of :month, as its own system sent it: number, name, department and post. Never pay.', $words + ['month' => $month]),
            [
                __('Month') => $month,
                __('Which :many', $words) => $filters['school']?->name ?? $filter->label() ?? __('all'),
                __('Searched for') => $filters['q'] ?: null,
                __('Only') => $filters['mark'] ? $this->marksOffered()[$filters['mark']] : null,
                __('Names in this file') => (string) $list->count(),
                __('Lists') => __(':from of :of :many sent a list', institution_words_of($chosen->count() - $settingUp->count(), $words) + ['from' => $sent->count(), 'of' => $chosen->count() - $settingUp->count()]),
                __('Still being set up') => $settingUp->pluck('name')->implode(', '),
            ],
            [
                __('This file names people. Keep it where only those who need it can open it.'),
                __('"Worth checking" is a question, not an accusation. A person can rightly work at two :many.', $words),
                __('The same name alone proves little, because two people can share a name. The same name and number together say more.'),
                __('An empty number, department or post was not recorded by the :one.', $words),
            ],
            [__('Staff') => __('One row for each person on a list.'), __('Lists') => __('How many people each :one\'s list has, and which sent none.', $words)],
        );

        $s = $book->sheet(__('Staff'));
        $s->heading(__('All staff').' · '.$month, $filters['school']?->name ?? $filter->label(), 6);
        $s->header([$One, __('Name'), __('Staff number'), __('Post'), __('Department'), __('Worth checking')]);
        $s->rows($list->map(fn ($p) => [$names[$p->institution_id], $p->name, $p->number, $p->designation, $p->department, collect($marks[$p->id] ?? [])->map(fn ($m) => self::markText($m, 8))->implode(' ')]));
        $s->widths([36, 34, 16, 28, 26, 60]);
        $s->finish(2);

        $l = $book->sheet(__('Lists'));
        $l->heading(__('Lists for :month', ['month' => $month]), null, 2);
        $l->header([$One, $filters['q'] !== '' || $filters['mark'] !== '' ? __('People found') : __('People')]);
        foreach ($chosen as $i) {
            $l->row([$i->name, $sent->has($i->id) ? ($perSchool[$i->id] ?? 0) : ['v' => $settingUp->contains('id', $i->id) ? __('still being set up') : __('no list sent'), 'muted' => true]]);
        }
        $l->widths([44, 16]);
        $l->finish(1, filter: false, portrait: true);

        return $book->download(Workbook::filename(__('All staff'), (string) ($filters['school']?->name ?? $filter->label()), $period));
    }

    /** What a mark says, in words: "Same name and number at St Paul." */
    public static function markText(object $mark, int $show = 3): string
    {
        $schools = $mark->schools->count() > $show
            ? $mark->schools->take($show)->implode(', ').' '.__('and :count more', ['count' => $mark->schools->count() - $show])
            : $mark->schools->implode(', ');

        return match (true) {
            $mark->kind === 'both' => __('Same name and number at :schools.', ['schools' => $schools]),
            $mark->kind === 'number' && $mark->name !== null => __('Same number at :schools, for :name.', ['schools' => $schools, 'name' => $mark->name]),
            $mark->kind === 'number' => __('Same number at :schools, for other names.', ['schools' => $schools]),
            default => __('Same name at :schools.', ['schools' => $schools]),
        };
    }

    /** @return array<string, string> */
    public static function marksOffered(): array
    {
        return [
            'both' => __('the same name and number on two lists'),
            'number' => __('the same number on two lists'),
            'name' => __('the same name on two lists'),
            'any' => __('any of these'),
        ];
    }

    /** What to say beside a school in the file: why a figure is empty. */
    private function note(object $row, string $period): string
    {
        return match (true) {
            $row->pupils === null => self::why($row, $period),
            $row->new_year => __('A new school year began.'),
            default => '',
        };
    }

    /** Why a school has no pupil numbers this month. */
    public static function why(object $row, string $period): string
    {
        return match (true) {
            ! $row->institution->isLive() => __('Still being set up.'),
            $row->reported => __('Its report came without them.'),
            $period >= local_today()->format('Y-m') => __('No report yet. The month has not finished.'),
            default => __('No report arrived.'),
        };
    }

    /** @param  Collection<int, object>  $rows */
    private function ordered(Collection $rows, string $order): Collection
    {
        $by = match ($order) {
            'pupils' => fn ($row) => $row->pupils === null ? null : -$row->pupils,
            'fall' => fn ($row) => $row->change,
            'rise' => fn ($row) => $row->change === null ? null : -$row->change,
            'uncharged' => fn ($row) => $row->never_charged === null ? null : -$row->never_charged,
            'staff' => fn ($row) => $row->staff === null ? null : -$row->staff,
            'ratio' => fn ($row) => $row->per_staff === null ? null : -$row->per_staff,
            default => null,
        };

        // A school with no figure goes last: it is not the smallest.
        return $by === null ? $rows : $rows->sort(fn ($a, $b) => [$by($a) === null, $by($a)] <=> [$by($b) === null, $by($b)])->values();
    }

    /** @return array{0: Collection<int, Institution>, 1: InstitutionFilter} */
    private function schools(Request $request): array
    {
        $all = Institution::query()->active()->orderBy('name')->get()->filter(fn (Institution $i) => InstitutionType::isSchool($i->type))->values();
        $filter = InstitutionFilter::from($request, $all);

        return [$filter->apply($all), $filter];
    }

    /** @return array{0: Collection<int, Institution>, 1: InstitutionFilter, 2: Collection<int, Institution>} chosen, the choice, all */
    private function withStaff(Request $request): array
    {
        // A shop sends no staff list, so it is not one that failed to send.
        $all = Institution::query()->active()->where('type', '!=', InstitutionType::BUSINESS)->orderBy('name')->get();
        $filter = InstitutionFilter::from($request, $all);

        return [$filter->apply($all), $filter, $all];
    }

    /** @return array{q: string, mark: string, order: string, school: ?Institution} */
    private function staffFilters(Request $request, Collection $institutions): array
    {
        $text = fn (string $key) => is_string($request->query($key)) ? trim($request->query($key)) : '';

        return [
            'q' => mb_substr($text('q'), 0, 100),
            'mark' => array_key_exists($text('mark'), self::marksOffered()) ? $text('mark') : '',
            'order' => $text('order') === 'school' ? 'school' : 'name',
            'school' => $institutions->firstWhere('uuid', $text('school')),
        ];
    }

    /** @return Collection<int, int> the institutions that sent a staff list for the month, as keys */
    private function sentStaff(string $period, Collection $institutions): Collection
    {
        // A list can hold nobody: the school sent it, so it is not missing.
        return Headcount::query()->where('period', $period)->whereIn('institution_id', $institutions->pluck('id'))
            ->whereNotNull('staff')->pluck('institution_id')->flip();
    }

    /** @return Collection<int, Institution> those still being set up, with no list for the month and no report ever */
    private function settingUp(Collection $institutions, Collection $sent): Collection
    {
        return Institution::settingUp($institutions)->reject(fn (Institution $i) => $sent->has($i->id))->values();
    }

    private function period(Request $request): string
    {
        $period = $request->query('period');

        return is_string($period) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) ? $period : \App\Support\ReportingState::lastFinishedMonth();
    }
}
