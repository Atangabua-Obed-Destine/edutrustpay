<?php

namespace App\Services;

use App\Models\Headcount;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Models\StaffMember;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Pupils and staff over all the schools, for one month.
 *
 * Missing is not zero. A school that sent no number is named and left out, and
 * every total carries how many schools it covers. A change is worked out only
 * for the schools that sent both months, so one more school reporting is never
 * read as growth.
 */
class PeopleService
{
    /** How far back the month by month table looks. */
    public const MONTHS = 12;

    /**
     * @param  Collection<int, Institution>  $institutions
     * @return object  the totals (each a value, the schools it is from and how many there are), one row per school, who sent nothing, and who is still being set up
     */
    public function overview(Collection $institutions, string $period): object
    {
        $before = self::monthsBack($period, 1);
        $ids = $institutions->pluck('id');

        $counts = Headcount::query()
            ->whereIn('institution_id', $ids)
            ->whereBetween('period', [self::monthsBack($period, self::MONTHS - 1), $period])
            ->orderBy('period')
            ->get()
            ->groupBy('institution_id');

        $reported = PeriodReport::query()->current()->forPeriod($period)->whereIn('institution_id', $ids)->pluck('institution_id')->flip();

        $rows = $institutions->map(fn (Institution $institution) => $this->row(
            $institution,
            $counts->get($institution->id, collect())->keyBy('period'),
            $period,
            $before,
            $reported->has($institution->id),
        ))->values();

        // One still being set up is not one of "of 40 schools", nor one that failed to send.
        $settingUp = Institution::settingUp($institutions)->reject(fn (Institution $i) => $counts->has($i->id))->values();
        $counted = $rows->whereNotIn('institution.id', $settingUp->pluck('id'));

        $total = fn (string $key) => (object) [
            'value' => $rows->whereNotNull($key)->isEmpty() ? null : (int) $rows->sum($key),
            'from' => $rows->whereNotNull($key)->count(),
            'of' => $counted->count(),
        ];

        return (object) [
            'period' => $period,
            'before' => $before,
            'rows' => $rows,
            'pupils' => $total('pupils'),
            'staff' => $total('staff'),
            'never_charged' => $total('never_charged'),
            'change' => $total('change'),
            'staff_change' => $total('staff_change'),
            'year' => $total('year_change'),
            // One month when every school's year opened in the same one.
            'year_from' => $rows->whereNotNull('year_change')->pluck('year_from')->unique()->pipe(fn ($m) => $m->count() === 1 ? $m->first() : null),
            'new_year' => $rows->where('new_year', true)->count(),
            'departments' => $this->departments($rows),
            'no_pupils' => $counted->whereNull('pupils')->values(),
            'no_staff' => $counted->whereNull('staff')->values(),
            'counted' => $counted->count(),
            'setting_up' => $settingUp,
        ];
    }

    /** @param  Collection<string, Headcount>  $months  this school's counts by month, oldest first */
    private function row(Institution $institution, Collection $months, string $period, string $before, bool $reported): object
    {
        $now = $months->get($period);
        $last = $months->get($before);

        // A new school year starts the count again as pupils enrol, so the two
        // months are not set against each other.
        $newYear = $now?->session !== null && $last?->session !== null && $now->session !== $last->session;

        // The school year opens, for this purpose, with the first month the
        // school sent under the session it names now.
        $start = $now?->session === null || $now->pupils === null ? null
            : $months->first(fn (Headcount $h) => $h->session === $now->session && $h->pupils !== null && $h->period < $period);

        $less = fn (?int $a, ?int $b) => $a === null || $b === null ? null : $a - $b;

        return (object) [
            'institution' => $institution,
            'reported' => $reported,
            'pupils' => $now?->pupils,
            'session' => $now?->session,
            'classes' => $now?->classes,
            'before' => $last?->pupils,
            'new_year' => $newYear,
            'change' => $newYear ? null : $less($now?->pupils, $last?->pupils),
            'year_from' => $start?->period,
            'year_change' => $start === null ? null : $now->pupils - $start->pupils,
            'never_charged' => $now?->never_charged,
            'staff' => $now?->staff,
            'staff_change' => $less($now?->staff, $last?->staff),
            'departments' => $now?->departments,
            'per_staff' => $now?->pupils !== null && $now->staff ? $now->pupils / $now->staff : null,
        ];
    }

    /**
     * Staff by department over all the schools. Each school names its own
     * departments, so only names written the same way are added together.
     *
     * @param  Collection<int, object>  $rows
     * @return Collection<int, object{name: ?string, staff: int, schools: int}>
     */
    private function departments(Collection $rows): Collection
    {
        return $rows->flatMap(fn ($row) => $row->departments ?? [])
            ->groupBy(fn ($d) => $d['name'] === null ? '' : (implode(' ', StaffMember::words($d['name'])) ?: mb_strtolower($d['name'])))
            ->map(fn (Collection $same) => (object) [
                'name' => $same->first()['name'],
                'staff' => (int) $same->sum('staff'),
                'schools' => $same->count(),
            ])
            ->sortBy([fn ($a, $b) => ($a->name === null) <=> ($b->name === null) ?: $b->staff <=> $a->staff ?: strnatcasecmp((string) $a->name, (string) $b->name)])
            ->values();
    }

    /**
     * Pupils month by month, up to the month shown: all that was sent, and the
     * same schools throughout.
     *
     * The second is the one to read as growth or loss. It goes back only as far
     * as at least half of the schools that sent the month shown also sent every
     * month between.
     *
     * @param  Collection<int, Institution>  $institutions
     * @return object{months: Collection, same: int, from: ?string}
     */
    public function trend(Collection $institutions, string $period): object
    {
        $sent = Headcount::query()
            ->whereIn('institution_id', $institutions->pluck('id'))
            ->whereBetween('period', [self::monthsBack($period, self::MONTHS - 1), $period])
            ->whereNotNull('pupils')
            ->get(['institution_id', 'period', 'pupils'])
            ->groupBy('period')
            ->map(fn (Collection $rows) => $rows->pluck('pupils', 'institution_id'));

        $same = $sent->get($period, collect())->keys();
        $enough = max(1, (int) ceil($same->count() / 2));
        $from = $same->isEmpty() ? null : $period;

        for ($i = 1; $from !== null && $i < self::MONTHS; $i++) {
            $month = self::monthsBack($period, $i);
            $still = $same->intersect($sent->get($month, collect())->keys());

            if ($still->count() < $enough) {
                break;
            }

            [$same, $from] = [$still, $month];
        }

        $months = $sent->keys()->sort()->values()->map(fn (string $month) => (object) [
            'period' => $month,
            'pupils' => (int) $sent[$month]->sum(),
            'schools' => $sent[$month]->count(),
            'same' => $from !== null && $month >= $from ? (int) $sent[$month]->only($same)->sum() : null,
        ]);

        return (object) ['months' => $months, 'same' => $same->count(), 'from' => $from];
    }

    /**
     * The people on the lists of these institutions for a month.
     *
     * @param  Collection<int, int>  $ids
     * @param  array{q?: string, mark?: string}  $filters
     */
    public function staff(Collection $ids, string $period, Collection $compareWith, array $filters = []): Builder
    {
        $query = StaffMember::query()->where('staff_members.period', $period)->whereIn('staff_members.institution_id', $ids);

        // Every word must be found, in the name, the number, the post or the
        // department, so "paul bursar" finds one person and not two lists.
        foreach (preg_split('/\s+/u', trim($filters['q'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $like = '%'.addcslashes($word, '%_\\').'%';
            $plain = implode('', StaffMember::words($word));
            $query->where(fn ($q) => $q->where('staff_members.name', 'like', $like)
                ->orWhere('staff_members.number', 'like', $like)
                ->orWhere('staff_members.designation', 'like', $like)
                ->orWhere('staff_members.department', 'like', $like)
                ->when($plain !== '', fn ($w) => $w->orWhere('staff_members.name_key', 'like', '%'.$plain.'%')));
        }

        $elsewhere = fn ($sub, array $same) => collect($same)->reduce(
            fn ($s, $column) => $s->whereColumn('other.'.$column, 'staff_members.'.$column),
            $sub->selectRaw('1')->from('staff_members as other')
                ->whereColumn('other.period', 'staff_members.period')
                ->whereColumn('other.institution_id', '!=', 'staff_members.institution_id')
                ->whereIn('other.institution_id', $compareWith)
        );
        // One word alone is not a name two people can be matched by.
        $name = fn ($q) => $q->where('staff_members.name_key', 'like', '% %')->whereExists(fn ($s) => $elsewhere($s, ['name_key']));
        $number = fn ($q) => $q->whereNotNull('staff_members.number_key')->whereExists(fn ($s) => $elsewhere($s, ['number_key']));

        return match ($filters['mark'] ?? '') {
            'both' => $query->whereNotNull('staff_members.number_key')->where('staff_members.name_key', 'like', '% %')
                ->whereExists(fn ($s) => $elsewhere($s, ['name_key', 'number_key'])),
            'number' => $query->where($number),
            'name' => $query->where($name),
            'any' => $query->where(fn ($q) => $q->where($name)->orWhere($number)),
            default => $query,
        };
    }

    /**
     * What else says the same name or number on another school's list that
     * month: for each person, the other schools, strongest match first.
     *
     * A question, never a verdict: people do rightly work at two schools, and
     * two people do share a name.
     *
     * @param  Collection<int, StaffMember|\stdClass>  $people
     * @param  Collection<int, string>  $names  institution id => name, all the reader may see
     * @return array<int, list<object{kind: string, schools: Collection, name: ?string}>>  by StaffMember id
     */
    public function marks(Collection $people, string $period, Collection $names): array
    {
        if ($people->isEmpty() || $names->count() < 2) {
            return [];
        }

        $keys = $people->pluck('name_key')->filter(fn ($k) => StaffMember::comparable($k))->unique()->values();
        $numbers = $people->pluck('number_key')->filter()->unique()->values();
        $columns = ['id', 'institution_id', 'name', 'name_key', 'number_key'];
        $having = fn (string $column, Collection $values) => StaffMember::query()
            ->where('period', $period)->whereIn('institution_id', $names->keys())->whereIn($column, $values->values());
        // First which of them are on two lists at all, usually few, then those people.
        $find = fn (string $column, Collection $values) => $values->chunk(400)->flatMap(function ($some) use ($column, $columns, $having) {
            $twice = $having($column, $some)->groupBy($column)->havingRaw('count(distinct institution_id) > 1')->pluck($column);

            return $twice->isEmpty() ? [] : $having($column, $twice)->toBase()->get($columns)->all();
        })->groupBy($column);

        $byName = $find('name_key', $keys);
        $byNumber = $find('number_key', $numbers);
        $marks = [];

        foreach ($people as $person) {
            $others = fn (Collection $found) => $found->where('institution_id', '!=', $person->institution_id);
            $sameName = StaffMember::comparable($person->name_key) ? $others($byName->get($person->name_key, collect())) : collect();
            $sameNumber = $person->number_key ? $others($byNumber->get($person->number_key, collect())) : collect();

            $sets = [
                'both' => $sameName->filter(fn ($o) => $person->number_key !== null && $o->number_key === $person->number_key),
                'number' => $sameNumber->filter(fn ($o) => $o->name_key !== $person->name_key),
                'name' => $sameName->filter(fn ($o) => $person->number_key === null || $o->number_key !== $person->number_key),
            ];

            foreach ($sets as $kind => $found) {
                if ($found->isNotEmpty()) {
                    $marks[$person->id][] = (object) [
                        'kind' => $kind,
                        'schools' => $found->pluck('institution_id')->unique()->map(fn ($id) => $names[$id])->sort(SORT_NATURAL)->values(),
                        // A shared number under another name: say whose.
                        'name' => $kind === 'number' && $found->pluck('name_key')->unique()->count() === 1 ? $found->first()->name : null,
                    ];
                }
            }
        }

        return $marks;
    }

    /**
     * Who is new and who is gone between two staff lists of one school.
     *
     * A person is the same when the staff number is the same and the names
     * share a word, or when the name is the same. A number that passed to a
     * wholly different name is one person gone and another come, and so shows.
     *
     * @param  list<array<string, ?string>>  $now
     * @param  list<array<string, ?string>>  $before
     * @return object{new: list<int>, gone: list<array<string, ?string>>}  new: places in $now
     */
    public static function changes(array $now, array $before): object
    {
        $key = fn (array $p) => ['number' => StaffMember::numberKey($p['number'] ?? null), 'name' => StaffMember::nameKey((string) $p['name'])];
        $was = array_map($key, $before);
        $is = array_map($key, $now);

        $match = function (callable $same) use (&$is, &$was) {
            foreach ($is as $i => $a) {
                foreach ($was as $j => $b) {
                    if ($same($a, $b)) {
                        unset($is[$i], $was[$j]);
                        break;
                    }
                }
            }
        };

        $match(fn ($a, $b) => $a['number'] !== null && $a === $b);
        $match(fn ($a, $b) => $a['number'] !== null && $a['number'] === $b['number'] && array_intersect(explode(' ', $a['name']), explode(' ', $b['name'])) !== []);
        $match(fn ($a, $b) => $a['name'] === $b['name']);

        return (object) ['new' => array_keys($is), 'gone' => array_values(array_intersect_key($before, $was))];
    }

    /** The month $n months before $period. */
    public static function monthsBack(string $period, int $n): string
    {
        return Carbon::createFromFormat('!Y-m', $period)->subMonthsNoOverflow($n)->format('Y-m');
    }
}
