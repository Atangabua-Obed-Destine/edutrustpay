<?php

namespace App\Http\Controllers\Body;

use App\Http\Controllers\Controller;
use App\Models\ComplianceCase;
use App\Models\Institution;
use App\Models\Regulation;
use App\Models\RegulationAttestation;
use App\Models\RegulationMapping;
use App\Models\RegulationWaiver;
use App\Models\User;
use App\Services\ComplianceService;
use App\Support\InstitutionFilter;
use App\Support\Sector;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The compliance board, and acting on what it shows.
 *
 * Institutions come through the tenancy scope, so another diocese's school is a
 * 404. A regulation may belong to a body above this one, so it is looked up
 * unscoped and then required to bind the institution in the URL.
 */
class ComplianceController extends Controller
{
    public function __construct(private ComplianceService $compliance)
    {
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $institutions = Institution::query()->reporting()->with('body')->where('is_active', true)->orderBy('name')->get();
        $filter = InstitutionFilter::from($request, $institutions);
        $institutions = $filter->apply($institutions);
        $board = $this->compliance->board($institutions);

        // A rule for a type of school that is not in the list would be a column
        // of "does not apply": it is named under the table instead.
        [$shown, $elsewhere] = $board['regulations']->partition(
            fn (Regulation $rule) => collect($board['rows'])->contains(fn ($row) => $row->cells[$rule->id] !== null)
        );

        return view('body.compliance.index', [
            'filter' => $filter,
            'regulations' => $shown->values(),
            // Never a rule for schools named to somebody reading about hospitals, nor the other way round.
            'elsewhere' => $user->institution_id !== null ? collect() : $elsewhere
                ->filter(fn (Regulation $rule) => $rule->applies_to === null || $rule->isForSchools() !== Sector::isHealth())->values(),
            'notChecked' => $board['notChecked'],
            'totals' => $board['totals'],
            // Whoever breaks a rule first, then whoever cannot be checked; by name within each.
            'rows' => collect($board['rows'])->sortBy(fn ($row) => match (true) {
                collect($row->cells)->contains(fn ($cell) => $cell?->state === ComplianceService::BREACH) => 0,
                collect($row->cells)->contains(fn ($cell) => $cell?->state === ComplianceService::UNKNOWN) => 1,
                default => 2,
            })->values(),
            // Not checked yet, so not one of "at 2 of 40 schools" either.
            'settingUp' => Institution::settingUp($institutions)->count(),
            'oneSchool' => $user->institution_id !== null,
            'feeSchedules' => Regulation::feeSchedulesFor($user),
            'onlyHisOwn' => $this->onlyHisOwn($user),
            'cases' => $this->compliance->openCases($institutions)
                ->when($this->onlyHisOwn($user), fn ($cases) => $cases->where('assigned_to', $user->id)->values()),
        ]);
    }

    public function show(Request $request, int $regulation, Institution $institution)
    {
        $rule = $this->rule($regulation, $institution);
        $user = $request->user();

        return view('body.compliance.show', [
            'regulation' => $rule,
            'institution' => $institution,
            'result' => $this->compliance->check($rule, $institution),
            'cases' => ComplianceCase::query()->where('regulation_id', $rule->id)->where('institution_id', $institution->id)
                // The notes are written by the body's people for each other. The
                // school's own person reads the ones he was given.
                ->when($this->onlyHisOwn($user), fn ($q) => $q->where('assigned_to', $user->id))
                ->with('assignee', 'opener', 'closer')->latest('id')->get(),
            // Fees are money: without that permission the page says above, within or below, not the amounts.
            'seesAmounts' => $user->can('finance.view'),
            'onlyHisOwn' => $this->onlyHisOwn($user),
            'people' => $user->can('compliance.follow_up') ? $this->compliance->peopleFor($institution) : collect(),
        ]);
    }

    /**
     * Say which line of the schedule each of the school's own fees counts as.
     */
    public function saveMappings(Request $request, int $regulation, Institution $institution)
    {
        $rule = $this->rule($regulation, $institution);
        $itemIds = $rule->feeItems()->pluck('id')->map(fn ($id) => (string) $id)->all();

        $data = $request->validate([
            'mappings' => ['required', 'array'],
            'mappings.*.level' => ['required', 'string', 'max:191'],
            'mappings.*.category' => ['required', 'string', 'max:191'],
            'mappings.*.target' => ['nullable', Rule::in(array_merge($itemIds, ['ignore', '']))],
            // One click for many: what is left unmatched, in one class or in all of them, is outside the rule.
            'outside' => ['nullable', Rule::in(['class', 'all'])],
            'outside_class' => ['nullable', 'required_if:outside,class', 'string', 'max:191'],
        ], [], ['outside_class' => __('class')]);

        foreach ($data['mappings'] as $row) {
            $target = $row['target'] ?? '';
            $where = [
                'regulation_id' => $rule->id,
                'institution_id' => $institution->id,
                'school_level' => $row['level'],
                'school_category' => $row['category'],
            ];

            if ($target === '') {
                RegulationMapping::where($where)->delete();

                continue;
            }

            RegulationMapping::updateOrCreate($where, [
                'regulation_fee_item_id' => $target === 'ignore' ? null : (int) $target,
                'ignored' => $target === 'ignore',
            ]);
        }

        if (empty($data['outside'])) {
            return back()->with('success', __('Saved. The comparison has been updated.'));
        }

        $count = $this->leaveOutside($rule, $institution, $data['outside'] === 'class' ? $data['outside_class'] : null);

        return back()->with('success', trans_choice('{0}Saved. No fee was left unmatched there.|{1}Saved. 1 fee is now outside this rule and is not checked. To undo it, choose "match by name" beside it and save.|[2,*]Saved. :count fees are now outside this rule and are not checked. To undo one, choose "match by name" beside it and save.', $count, ['count' => $count]));
    }

    /**
     * Put every fee still unmatched outside the rule: those of one class, or all
     * of them. Read again after the choices above were saved, so a fee somebody
     * has just matched stays matched.
     *
     * @return int how many
     */
    private function leaveOutside(Regulation $rule, Institution $institution, ?string $class): int
    {
        $left = $this->compliance->check($rule, $institution)->lines
            ->where('state', 'unmatched')
            ->when($class !== null, fn ($lines) => $lines->where('level', $class))
            ->unique(fn ($line) => $line->level.'|'.$line->category);

        foreach ($left as $line) {
            RegulationMapping::updateOrCreate([
                'regulation_id' => $rule->id,
                'institution_id' => $institution->id,
                'school_level' => $line->level,
                'school_category' => $line->category,
            ], ['regulation_fee_item_id' => null, 'ignored' => true]);
        }

        return $left->count();
    }

    public function waive(Request $request, int $regulation, Institution $institution)
    {
        $rule = $this->rule($regulation, $institution);

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:191'],
            'expires_on' => ['required', 'date', self::notPast()],
        ], ['expires_on.after_or_equal' => __('The end date cannot be in the past.')], ['expires_on' => __('end date')]);

        RegulationWaiver::create($data + [
            'regulation_id' => $rule->id,
            'institution_id' => $institution->id,
            'granted_by' => $request->user()->id,
        ]);

        return back()->with('success', __('Waiver recorded.'));
    }

    public function revokeWaiver(Request $request, int $regulation, Institution $institution, RegulationWaiver $waiver)
    {
        $rule = $this->rule($regulation, $institution);

        abort_unless($waiver->regulation_id === $rule->id && $waiver->institution_id === $institution->id, 404);

        $waiver->update(['revoked_at' => now(), 'revoked_by' => $request->user()->id]);

        return back()->with('success', __('Waiver ended. The rule applies again.'));
    }

    public function attest(Request $request, int $regulation, Institution $institution)
    {
        $rule = $this->rule($regulation, $institution);

        abort_unless($rule->check_type === Regulation::ATTESTATION, 404);

        $data = $request->validate([
            'outcome' => ['required', Rule::in([ComplianceService::COMPLIES, ComplianceService::BREACH])],
            'note' => ['required', 'string', 'min:5', 'max:191'],
            'valid_until' => ['required', 'date', self::notPast()],
        ], ['valid_until.after_or_equal' => __('The date it is valid until cannot be in the past.')], ['valid_until' => __('valid until')]);

        RegulationAttestation::create($data + [
            'regulation_id' => $rule->id,
            'institution_id' => $institution->id,
            'attested_by' => $request->user()->id,
        ]);

        return back()->with('success', __('Recorded.'));
    }

    /** Today or later, by the reader's own date. */
    private static function notPast(): string
    {
        return 'after_or_equal:'.local_today()->format('Y-m-d');
    }

    public function openCase(Request $request, int $regulation, Institution $institution)
    {
        $rule = $this->rule($regulation, $institution);

        $data = $request->validate([
            'note' => ['required', 'string', 'min:5', 'max:2000'],
            'assigned_to' => ['nullable', 'integer'],
            'due_on' => ['nullable', 'date', self::notPast()],
        ], [
            'note.required' => __('Write a few words: what needs doing.'),
            'note.min' => __('Write a few words: what needs doing.'),
            'due_on.after_or_equal' => __('The due date cannot be in the past.'),
        ], ['note' => __('what needs doing'), 'due_on' => __('due date')]);

        $this->assignee($data['assigned_to'] ?? null, $institution);

        ComplianceCase::create($data + [
            'regulation_id' => $rule->id,
            'institution_id' => $institution->id,
            'status' => ComplianceCase::OPEN,
            'opened_by' => $request->user()->id,
        ]);

        return back()->with('success', __('Follow-up opened.'));
    }

    /**
     * Give an open follow-up to somebody else, or change its date.
     */
    public function changeCase(Request $request, int $regulation, Institution $institution, ComplianceCase $case)
    {
        $this->openCaseOf($case, $this->rule($regulation, $institution), $institution);

        // In a bag of its own: the form to open a new follow-up is on the same page, with the same fields.
        $data = $request->validateWithBag('change', [
            'assigned_to' => ['nullable', 'integer'],
            // A date already past may stay as it is when only the person changes.
            'due_on' => array_merge(['nullable', 'date'], $request->input('due_on') === $case->due_on?->format('Y-m-d') ? [] : [self::notPast()]),
            'why' => ['nullable', 'string', 'max:500'],
        ], ['due_on.after_or_equal' => __('The due date cannot be in the past.')], ['due_on' => __('due date'), 'why' => __('reason')]);

        $to = (int) ($data['assigned_to'] ?? 0) === (int) $case->assigned_to
            ? $case->assignee
            : $this->assignee($data['assigned_to'] ?? null, $institution);

        $changed = $case->change($to, isset($data['due_on']) ? \Illuminate\Support\Carbon::parse($data['due_on']) : null, $request->user(), $data['why'] ?? null);

        return back()->with($changed ? 'success' : 'warning', $changed
            ? __('Saved. The follow-up is with :name.', ['name' => $to?->name ?? __('nobody yet')])
            : __('Nothing was different, so nothing was changed.'));
    }

    /**
     * Say how it ended. Whoever records follow-ups may, and so may the person
     * this one was given to: it is his work, and only he knows how it went.
     */
    public function closeCase(Request $request, int $regulation, Institution $institution, ComplianceCase $case)
    {
        $this->openCaseOf($case, $this->rule($regulation, $institution), $institution);

        abort_unless($request->user()->can('compliance.follow_up') || $case->assigned_to === $request->user()->id, 403);

        $data = $request->validate([
            'outcome' => ['required', 'string', 'min:5', 'max:2000'],
        ], [
            'outcome.required' => __('Write a few words: how it ended.'),
            'outcome.min' => __('Write a few words: how it ended.'),
        ], ['outcome' => __('how it ended')]);

        $case->update($data + [
            'status' => ComplianceCase::CLOSED,
            'closed_by' => $request->user()->id,
            'closed_at' => now(),
        ]);

        return back()->with('success', __('Follow-up closed.'));
    }

    /**
     * Only somebody who can open this institution's compliance page can be given the work.
     */
    private function assignee(mixed $id, Institution $institution): ?User
    {
        if (empty($id)) {
            return null;
        }

        return $this->compliance->peopleFor($institution)->firstWhere('id', (int) $id)
            ?? abort(422, __('That person cannot open this page, so the follow-up would not reach them.'));
    }

    private function openCaseOf(ComplianceCase $case, Regulation $rule, Institution $institution): void
    {
        abort_unless($case->regulation_id === $rule->id && $case->institution_id === $institution->id, 404);

        // Closed meanwhile, by a colleague or by a second click: say so on the page, not on an error page.
        if ($case->status !== ComplianceCase::OPEN) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(back()->with('warning', __('This follow-up is already closed.')));
        }
    }

    /** One institution's own person, who reads only the follow-ups he was given. */
    private function onlyHisOwn(User $user): bool
    {
        return $user->institution_id !== null && ! $user->can('compliance.follow_up');
    }

    private function rule(int $regulation, Institution $institution): Regulation
    {
        $institution->loadMissing('body');

        $rule = Regulation::withoutBodyScope()->with('feeItems')->findOrFail($regulation);

        abort_unless($rule->coversInstitution($institution), 404);

        return $rule;
    }
}
