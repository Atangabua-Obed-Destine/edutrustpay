<?php

namespace App\Http\Controllers\Body;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Finding;
use App\Models\Institution;
use App\Support\InstitutionFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Findings — the controls that fired, and what was done about them.
 */
class FindingController extends Controller
{
    /** The tab for questions already put to somebody. Not a status: they are still open. */
    public const WAITING = 'waiting';

    public function index(Request $request)
    {
        $status = (string) $request->query('status', Finding::OPEN);

        // One deanery, one type, one school or one kind of question, when asked:
        // the body scope already limits the choice to this body.
        $institutions = Institution::query()->orderBy('name')->get(['id', 'uuid', 'name', 'body_id', 'type']);
        $filter = InstitutionFilter::from($request, $institutions);
        $institutions = $filter->apply($institutions);
        $school = $institutions->firstWhere('uuid', (string) $request->query('institution'));
        $kind = is_string($request->query('rule')) ? $request->query('rule') : null;

        $here = fn (Builder $q) => $q
            ->when($filter->isOn(), fn ($w) => $w->whereIn('institution_id', $institutions->pluck('id')))
            ->when($school, fn ($w) => $w->where('institution_id', $school->id));
        $tab = fn (Builder $q, string $s) => match ($s) {
            'all' => $q,
            self::WAITING => $q->waiting(),
            default => $q->where('status', $s),
        };
        // Issues, not months: one question seen in twelve months counts once.
        $count = fn (Builder $q) => $q->toBase()->distinct()->get(['institution_id', 'rule'])->count();

        $findings = $tab($here(Finding::query()), $status)
            ->with('institution', 'resolver')
            ->when($kind, fn ($q) => $q->where('rule', $kind))
            ->bySeverity()
            ->paginate(200)
            ->withQueryString();

        return view('body.findings.index', [
            'findings' => $findings,
            'groups' => Finding::grouped($findings->getCollection()),
            'status' => $status,
            'filter' => $filter,
            'institutions' => $institutions,
            'school' => $school,
            'kind' => $kind,
            'kinds' => $this->kinds($tab($here(Finding::query()), $status), $kind),
            // Hidden from this person, and said so: an empty list must not read as "all is well".
            'hidden' => match (true) {
                ! in_array($status, [Finding::OPEN, 'all'], true) || $request->user()->can('finance.view') => 0,
                $filter->isOn() && ! $school => $institutions->sum(fn (Institution $i) => Finding::hiddenOpenCount($i->id)),
                default => Finding::hiddenOpenCount($school?->id),
            },
            'openFindingCount' => $count(Finding::query()->open()),
            'counts' => collect([Finding::OPEN, self::WAITING, Finding::EXPLAINED, Finding::ACCEPTED])->mapWithKeys(fn (string $s) => [
                $s => $count($tab($here(Finding::query()), $s)->when($kind, fn ($q) => $q->where('rule', $kind))),
            ])->all(),
        ]);
    }

    /**
     * The kinds of question in the list, to choose one.
     *
     * @return Collection<string, string> rule => label
     */
    private function kinds(Builder $query, ?string $chosen): Collection
    {
        return $query->orderByDesc('id')->get(['id', 'rule', 'title'])->unique('rule')
            ->mapWithKeys(fn (Finding $f) => [$f->rule => $f->kindLabel()])
            // Chosen, but none left in this tab: it stays in the list, so the page says what it is showing.
            ->when($chosen, fn ($all) => $all->has($chosen) ? $all : $all->put($chosen, (new Finding(['rule' => $chosen, 'title' => __('This kind of question')]))->kindLabel()))
            ->sort();
    }

    public function show(Finding $finding)
    {
        AuditLog::viewed(Finding::class, $finding->id, ['rule' => $finding->rule]);

        return view('body.findings.show', [
            'finding' => $finding->load('institution', 'periodReport', 'resolver', 'asker'),
            'otherMonths' => $finding->isOpen()
                ? Finding::query()->open()->sameQuestion($finding)->orderByDesc('period')->get()
                : collect(),
        ]);
    }

    /**
     * Record that the school was asked, by whom, and by when a reply is expected.
     *
     * Under the same permission as answering: it takes the question off the
     * list of what nobody has raised yet, and that is for those accountable.
     */
    public function ask(Request $request, Finding $finding)
    {
        if (! $finding->isOpen()) {
            return redirect()->route('body.findings.show', $finding)->with('warning', __('This was answered meanwhile. The answer is below.'));
        }

        $data = $request->validate([
            'asked_who' => ['required', 'string', 'min:2', 'max:191'],
            'reply_by' => ['required', 'date', 'after_or_equal:today'],
            'asked_note' => ['nullable', 'string', 'max:2000'],
        ], [], [
            'asked_who' => __('person asked'),
            'reply_by' => __('day you expect the reply'),
            'asked_note' => __('note'),
        ]);

        $months = $this->months($request, $finding);
        $months->each(fn (Finding $f) => $f->ask($request->user(), $data['asked_who'], Carbon::parse($data['reply_by']), $data['asked_note'] ?? null));

        return redirect()
            ->route('body.findings.show', $finding)
            ->with('success', trans_choice('{1}Recorded. It is now under "Asked, waiting" until you answer it.|[2,*]Recorded for :count months. They are now under "Asked, waiting" until you answer them.', $months->count(), ['count' => $months->count()]));
    }

    /**
     * This month alone, or every open month of the same question when the box is ticked.
     *
     * @return Collection<int, Finding>
     */
    private function months(Request $request, Finding $finding): Collection
    {
        $all = collect([$finding]);

        return $request->boolean('all_months')
            ? $all->concat(Finding::query()->open()->sameQuestion($finding)->get())
            : $all;
    }

    /**
     * Answer a finding.
     *
     * A note is REQUIRED, not optional. An "accepted" with nothing written
     * against it is indistinguishable from someone clearing their inbox, and the
     * whole value of a finding is that a named person decided something.
     */
    public function resolve(Request $request, Finding $finding)
    {
        $data = $request->validate([
            'status' => ['required', 'in:'.Finding::EXPLAINED.','.Finding::ACCEPTED],
            'note' => ['required', 'string', 'min:10', 'max:2000'],
        ], [], [
            'note' => __('explanation'),
        ]);

        // Each month keeps its own record: the same words, under its own figures.
        $months = $this->months($request, $finding);
        $months->each(fn (Finding $f) => $f->resolve($data['status'], $request->user(), $data['note']));

        return redirect()
            ->route('body.findings.index')
            ->with('success', $months->count() === 1
                ? __('Finding recorded as :status.', ['status' => __($data['status'])])
                : __('Answer recorded for :count months as :status.', ['count' => $months->count(), 'status' => __($data['status'])]));
    }
}
