<?php

namespace App\Http\Controllers\Body;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Finding;
use App\Models\Institution;
use App\Support\InstitutionFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Findings — the controls that fired, and what was done about them.
 */
class FindingController extends Controller
{
    private const PER_PAGE = 50;

    /** The tab for questions already put to somebody. Not a status: they are still open. */
    public const WAITING = 'waiting';

    public function index(Request $request)
    {
        $status = (string) $request->query('status', Finding::OPEN);

        // One deanery, one type, one school or one kind of question, when asked:
        // the body scope already limits the choice to this body.
        $institutions = Institution::query()->reporting()->orderBy('name')->get(['id', 'uuid', 'name', 'body_id', 'type']);
        $filter = InstitutionFilter::from($request, $institutions);
        $institutions = $filter->apply($institutions);
        $school = $institutions->firstWhere('uuid', (string) $request->query('institution'));
        $kind = is_string($request->query('rule')) ? $request->query('rule') : null;

        // One row for each question in each state it is in, for everything this
        // person may see. The tabs, the pages and the foot are all counted from
        // these, so they cannot say different numbers.
        $all = $this->questions();
        $ids = $institutions->pluck('id')->flip();
        $here = $all->filter(fn ($row) => (! $filter->isOn() || $ids->has($row->institution_id)) && (! $school || (int) $row->institution_id === $school->id));
        $chosen = $here->when($kind, fn ($rows) => $rows->where('rule', $kind));
        $count = fn (Collection $rows) => $rows->unique(fn ($row) => $this->key($row))->count();

        $order = $this->inOrder($this->inTab($chosen, $status), $status, $institutions->pluck('name', 'id'));
        $page = $this->page($order, $status, $request);

        return view('body.findings.index', [
            'findings' => $page,
            'groups' => collect($page->items()),
            // On every page of the list, not only on this one.
            'askedCount' => $order->where('waiting', true)->count(),
            'status' => $status,
            'filter' => $filter,
            'institutions' => $institutions,
            'school' => $school,
            'kind' => $kind,
            'kinds' => $this->kinds($this->inTab($here, $status), $kind),
            // Hidden from this person, and said so: an empty list must not read as "all is well".
            'hidden' => match (true) {
                ! in_array($status, [Finding::OPEN, 'all'], true) || $request->user()->can('finance.view') => 0,
                $filter->isOn() && ! $school => Finding::hiddenOpenCounts($institutions->pluck('id'))->sum(),
                default => Finding::hiddenOpenCount($school?->id),
            },
            'openFindingCount' => $count($this->inTab($all, Finding::OPEN)),
            'counts' => collect([Finding::OPEN, self::WAITING, Finding::EXPLAINED, Finding::ACCEPTED])
                ->mapWithKeys(fn (string $s) => [$s => $count($this->inTab($chosen, $s))])->all(),
        ]);
    }

    /**
     * A question is one kind of question at one institution, however many
     * months it covers. The months are grouped by the database: with a hundred
     * schools and three years there are fifteen thousand of them, and a page
     * shows fifty questions.
     *
     * @return Collection<int, object{institution_id: int, rule: string, status: string, awaiting_reply: int, worst: int, reply_by: ?string}>
     */
    private function questions(): Collection
    {
        $worst = collect(Finding::SEVERITIES)->map(fn (string $severity, int $rank) => "WHEN '$severity' THEN $rank")->implode(' ');

        return Finding::query()->toBase()
            ->selectRaw("institution_id, rule, status, awaiting_reply, MIN(CASE severity $worst ELSE 9 END) AS worst, MIN(reply_by) AS reply_by")
            ->groupBy('institution_id', 'rule', 'status', 'awaiting_reply')
            ->get();
    }

    private function key(object $row): string
    {
        return $row->institution_id.'|'.$row->rule;
    }

    private function inTab(Collection $rows, string $tab): Collection
    {
        return match ($tab) {
            'all' => $rows,
            self::WAITING => $rows->filter(fn ($row) => $row->status === Finding::OPEN && $row->awaiting_reply),
            default => $rows->where('status', $tab),
        };
    }

    /**
     * The questions of a tab, in the order they are read: the most serious
     * first, and those already put to somebody after all the others, the reply
     * expected soonest first.
     *
     * @param  Collection<int, string>  $names  institution id => name
     * @return Collection<int, object{institution_id: int, rule: string, worst: int, waiting: bool, reply_by: ?string}>
     */
    private function inOrder(Collection $rows, string $status, Collection $names): Collection
    {
        $apart = in_array($status, [Finding::OPEN, self::WAITING], true);

        return $rows->groupBy(fn ($row) => $this->key($row))
            ->map(function (Collection $states) {
                $open = $states->where('status', Finding::OPEN);

                return (object) [
                    'institution_id' => (int) $states->first()->institution_id,
                    'rule' => $states->first()->rule,
                    'worst' => (int) $states->min('worst'),
                    // One month nobody has raised yet keeps the question new.
                    'waiting' => $open->isNotEmpty() && $open->every(fn ($row) => (bool) $row->awaiting_reply),
                    'reply_by' => $open->filter(fn ($row) => $row->awaiting_reply)->min('reply_by'),
                ];
            })
            ->sortBy(fn ($q) => $apart && $q->waiting
                ? '1|'.($q->reply_by ?? '9').'|'.$names->get($q->institution_id).'|'.$q->rule
                : '0|'.$q->worst.'|'.$names->get($q->institution_id).'|'.$q->rule)
            ->values();
    }

    /** One page of questions, each with all its months of this tab. */
    private function page(Collection $order, string $status, Request $request): LengthAwarePaginator
    {
        $last = max(1, (int) ceil($order->count() / self::PER_PAGE));
        $number = min($last, max(1, (int) $request->query('page', 1)));
        $shown = $order->forPage($number, self::PER_PAGE);

        $months = $shown->isEmpty() ? collect() : Finding::query()
            // Not the figures and the texts of every month: the question's own page shows them.
            ->select(['id', 'body_id', 'institution_id', 'period', 'rule', 'severity', 'title', 'status', 'resolved_by', 'resolved_at', 'awaiting_reply', 'asked_who', 'asked_at', 'reply_by', 'last_seen_at'])
            ->with('institution')
            ->where(fn (Builder $q) => $shown->groupBy('institution_id')->each(fn ($kinds, $id) => $q->orWhere(fn (Builder $w) => $w->where('institution_id', $id)->whereIn('rule', $kinds->pluck('rule')))))
            ->when($status === self::WAITING, fn (Builder $q) => $q->waiting(), fn (Builder $q) => $q->when($status !== 'all', fn ($w) => $w->where('status', $status)))
            ->get();
        $groups = Finding::grouped($months)->keyBy(fn ($group) => $this->key($group->latest));

        // The line opens on the text of its latest month.
        $texts = Finding::query()->whereKey($groups->pluck('latest.id'))->pluck('explanation', 'id');
        $groups->each(fn ($group) => $group->latest->setAttribute('explanation', $texts->get($group->latest->id)));

        return new LengthAwarePaginator(
            $shown->map(fn ($q) => $groups->get($this->key($q)))->filter()->values(),
            $order->count(), self::PER_PAGE, $number,
            ['path' => $request->url(), 'query' => $request->query()],
        );
    }

    /**
     * The kinds of question in the list, to choose one.
     *
     * @return Collection<string, string> rule => label
     */
    private function kinds(Collection $rows, ?string $chosen): Collection
    {
        return $rows->pluck('rule')->unique()
            // One chosen, but none left in this tab: it stays in the list, so the page says what it is showing.
            ->when($chosen, fn ($rules) => $rules->push($chosen)->unique())
            ->mapWithKeys(fn (string $rule) => [$rule => (new Finding(['rule' => $rule]))->kindLabel()
                // A kind with no words here yet is called by the title of its latest question.
                ?: (Finding::query()->where('rule', $rule)->orderByDesc('id')->value('title') ?? __('This kind of question'))])
            ->sort();
    }

    public function show(Finding $finding)
    {
        AuditLog::viewed(Finding::class, $finding->id, array_filter(['rule' => $finding->rule, 'institution_id' => $finding->institution_id, 'period' => $finding->period]));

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
        $data = $request->validate([
            'asked_who' => ['required', 'string', 'min:2', 'max:191'],
            'reply_by' => ['required', 'date', 'after_or_equal:'.local_today()->format('Y-m-d')],
            'asked_note' => ['nullable', 'string', 'max:2000'],
        ], ['reply_by.after_or_equal' => __('The day you expect the reply cannot be in the past.')], [
            'asked_who' => __('person asked'),
            'reply_by' => __('day you expect the reply'),
            'asked_note' => __('note'),
        ]);

        $recorded = $this->record($request, $finding, fn (Finding $f) => $f->ask($request->user(), $data['asked_who'], Carbon::parse($data['reply_by']), $data['asked_note'] ?? null));

        if ($recorded instanceof RedirectResponse) {
            return $recorded;
        }

        [$months, $left, $before] = $recorded;

        return redirect()
            ->route('body.findings.show', $finding)
            ->with('success', trans_choice($before
                ? '{1}Recorded for one other month. It is now under "Asked, waiting" until you answer it.|[2,*]Recorded for :count other months. They are now under "Asked, waiting" until you answer them.'
                : '{1}Recorded. It is now under "Asked, waiting" until you answer it.|[2,*]Recorded for :count months. They are now under "Asked, waiting" until you answer them.', $months->count(), ['count' => $months->count()]))
            ->with($this->saying($left, $before));
    }

    /**
     * Do this to the question, and to its other months when the box is ticked.
     * Held for that moment: a report being read at the same time waits its turn
     * (FindingEngine), so its figures cannot slip in under the answer.
     *
     * @param  \Closure(Finding): void  $do
     * @return RedirectResponse|array{0: Collection<int, Finding>, 1: int, 2: bool}  those recorded, how many were left, was this very month answered before
     */
    private function record(Request $request, Finding $finding, \Closure $do): RedirectResponse|array
    {
        return DB::transaction(function () use ($request, $finding, $do) {
            $finding = Finding::query()->lockForUpdate()->findOrFail($finding->getKey());

            [$others, $left] = $this->otherMonths($request, $finding);

            // Two people had it open, or one went back and ticked the box: the first
            // answer stands, with the name of who gave it. The other months get this one.
            if (! $finding->isOpen()) {
                if ($others->isEmpty()) {
                    return $left > 0 ? $this->nothingRecorded($finding, $left) : $this->answeredMeanwhile($finding);
                }

                $others->each($do);

                return [$others, $left, true];
            }

            if ($overtaken = $this->overtaken($request, $finding)) {
                return $overtaken;
            }

            $months = collect([$finding])->concat($others)->each($do);

            return [$months, $left, false];
        }, 3);
    }

    private function answeredMeanwhile(Finding $finding): RedirectResponse
    {
        return redirect()->route('body.findings.show', $finding)->with('warning', __('This was answered meanwhile. The answer is below.'));
    }

    /** A colleague was first, and every other month it was meant for has changed: what was written is kept, on one of those still open. */
    private function nothingRecorded(Finding $finding, int $left): RedirectResponse
    {
        return redirect()->route('body.findings.show', Finding::query()->open()->sameQuestion($finding)->orderByDesc('period')->firstOrFail())->withInput()
            ->with('warning', trans_choice('{1}The month you had open was answered meanwhile. Another month of this question is open, with figures you have not seen. It is below, and nothing was recorded for it. Read it first. What you wrote is still here.|[2,*]The month you had open was answered meanwhile. :count other months of this question are open, with figures you have not seen. The latest is below, and nothing was recorded for any of them. Read it first. What you wrote is still here.', $left, ['count' => $left]));
    }

    /**
     * Did the figures change while this person was reading? Then nothing is
     * recorded: he would be answering for figures he never saw, and nobody
     * would be asked about them again.
     */
    private function overtaken(Request $request, Finding $finding): ?RedirectResponse
    {
        $seen = $this->seen($request);

        return $seen === [] || ($seen[$finding->getKey()] ?? null) === $finding->asSeen() ? null
            : redirect()->route('body.findings.show', $finding)->withInput()
                ->with('warning', __('New figures came in while you were reading, so nothing was recorded. Read the question again. What you wrote is still here.'));
    }

    /** @return array<int, string>  what the page showed of each question: nothing from a page opened before it said so */
    private function seen(Request $request): array
    {
        return array_filter((array) $request->input('seen'), is_string(...));
    }

    /**
     * The other open months of the same question, when the box is ticked: those
     * the page listed, with the figures they had then. One that came in or
     * changed since is left open, and counted.
     *
     * @return array{0: Collection<int, Finding>, 1: int}
     */
    private function otherMonths(Request $request, Finding $finding): array
    {
        $others = $request->boolean('all_months') ? Finding::query()->open()->sameQuestion($finding)->lockForUpdate()->get() : collect();
        $seen = $this->seen($request);
        [$listed, $left] = $others->partition(fn (Finding $f) => $seen === [] || ($seen[$f->getKey()] ?? null) === $f->asSeen());

        return [$listed->values(), $left->count()];
    }

    /** @return array<string, string> */
    private function saying(int $left, bool $before): array
    {
        $said = implode(' ', array_filter([
            $before ? __('The month on that page was answered meanwhile, and that answer stays as it is.') : null,
            $left > 0 ? trans_choice('{1}One more month came in or changed while you were reading. It is still open.|[2,*]:count more months came in or changed while you were reading. They are still open.', $left, ['count' => $left]) : null,
        ]));

        return $said === '' ? [] : ['warning' => $said];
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
        $recorded = $this->record($request, $finding, fn (Finding $f) => $f->resolve($data['status'], $request->user(), $data['note']));

        if ($recorded instanceof RedirectResponse) {
            return $recorded;
        }

        [$months, $left, $before] = $recorded;

        return redirect()
            ->route('body.findings.index')
            ->with('success', trans_choice($before
                ? '{1}Answer recorded for one other month as :status.|[2,*]Answer recorded for :count other months as :status.'
                : '{1}Finding recorded as :status.|[2,*]Answer recorded for :count months as :status.', $months->count(), ['count' => $months->count(), 'status' => __($data['status'])]))
            ->with($this->saying($left, $before));
    }
}
