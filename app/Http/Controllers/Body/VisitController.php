<?php

namespace App\Http\Controllers\Body;

use App\Http\Controllers\Controller;
use App\Models\Institution;
use App\Models\InstitutionNote;
use App\Models\User;
use App\Support\InstitutionFilter;
use App\Support\Sector;
use App\Support\Term;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * The visits, calls and meetings written on every school's page, in one place:
 * what was written, newest first, and when each school was last visited or
 * called, so the ones nobody has been to this term can be seen.
 *
 * The same notes, for the same people: whoever may open a school may read its
 * notes, and institution.note writes them.
 */
class VisitController extends Controller
{
    /** The kinds that mean somebody was in touch; a plain note does not. */
    private const CONTACT = ['visit', 'call', 'meeting'];

    public function index(Request $request)
    {
        abort_if(Sector::isBusiness(), 404);

        $all = Institution::query()->reporting()->orderBy('name')->get();
        $active = $all->where('is_active', true)->values();
        $filter = InstitutionFilter::from($request, $active);
        $institutions = $filter->apply($active);
        $term = Term::current(! Sector::isHealth());

        $text = fn (string $key) => is_string($request->query($key)) ? $request->query($key) : '';
        $school = $all->firstWhere('uuid', $text('school'));
        $kind = array_key_exists($text('type'), InstitutionNote::KINDS) ? $text('type') : '';
        $author = (int) $text('by');

        // A school switched off keeps its notes, and they are listed until a part or a type is chosen.
        $within = $filter->isOn() ? $institutions->pluck('id') : $all->pluck('id');
        $notes = InstitutionNote::query()
            ->with(['author:id,name', 'institution:id,uuid,name'])
            ->whereIn('institution_id', $within)
            ->when($school, fn ($q) => $q->where('institution_id', $school->id))
            ->when($author, fn ($q) => $q->where('user_id', $author))
            ->when($kind !== '', fn ($q) => $q->where('kind', $kind))
            ->orderByDesc('noted_on')->orderByDesc('id')
            ->paginate(25)->withQueryString();

        $rows = $this->lastContact($institutions, $term);
        // One still being set up can be visited too, but is not one of "of 40 schools".
        $settingUp = Institution::settingUp($institutions)->pluck('id');
        foreach ($rows as $row) {
            $row->counted = ! $settingUp->contains($row->institution->id);
        }

        return view('body.visits.index', [
            'view' => $text('view') === 'schools' ? 'schools' : 'notes',
            'filter' => $filter,
            'term' => $term,
            'rows' => $rows,
            'counted' => $rows->where('counted', true)->count(),
            'settingUp' => $settingUp->count(),
            'reached' => $rows->where('counted', true)->where('reached', true)->count(),
            'notes' => $notes,
            'institutions' => $all,
            'writable' => $active,
            'authors' => User::query()->whereIn('id', InstitutionNote::query()->whereNotNull('user_id')->distinct()->pluck('user_id'))->orderBy('name')->pluck('name', 'id'),
            'chosen' => ['school' => $school, 'by' => $author ?: null, 'type' => $kind],
        ]);
    }

    public function store(Request $request)
    {
        abort_if(Sector::isBusiness(), 404);

        // The body scope decides which schools can be written on.
        $school = is_string($request->input('school')) ? Institution::query()->reporting()->where('uuid', $request->input('school'))->first() : null;
        $data = $request->validate(['school' => ['required', function ($attribute, $value, $fail) use ($school) {
            if (! $school) {
                $fail(__('Choose which :one the note is about.', institution_words()));
            }
        }]] + InstitutionNoteController::rules(), ['school.required' => __('Choose which :one the note is about.', institution_words())] + InstitutionNoteController::messages());

        InstitutionNoteController::write($request, $school, $data);

        return redirect()->route('body.visits.index')->with('success', __('Note saved on :name.', ['name' => $school->name]));
    }

    /**
     * When each school was last visited, and last called or met. Those nobody
     * reached this term come first, the longest waiting at the top.
     *
     * @param  Collection<int, Institution>  $institutions
     */
    private function lastContact(Collection $institutions, Term $term): Collection
    {
        $last = InstitutionNote::query()
            ->whereIn('institution_id', $institutions->pluck('id'))
            ->whereIn('kind', self::CONTACT)
            ->selectRaw('institution_id, kind, MAX(noted_on) as last_on')
            ->selectRaw('SUM(CASE WHEN noted_on >= ? THEN 1 ELSE 0 END) as this_term', [$term->from->toDateString()])
            ->groupBy('institution_id', 'kind')
            ->toBase()->get()->groupBy('institution_id');

        return $institutions->map(function (Institution $institution) use ($last) {
            $of = $last->get($institution->id, collect());
            $day = fn (?string $on) => $on === null ? null : \Illuminate\Support\Carbon::parse($on);

            return (object) [
                'institution' => $institution,
                'visit' => $day($of->where('kind', 'visit')->max('last_on')),
                'call' => $day($of->where('kind', '!=', 'visit')->max('last_on')),
                'latest' => $of->max('last_on'),
                'this_term' => (int) $of->sum('this_term'),
                'reached' => $of->sum('this_term') > 0,
            ];
        })->sort(fn ($a, $b) => [$a->reached, (string) $a->latest, $a->institution->name] <=> [$b->reached, (string) $b->latest, $b->institution->name])->values();
    }
}
