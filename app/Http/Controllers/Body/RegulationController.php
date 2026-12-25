<?php

namespace App\Http\Controllers\Body;

use App\Http\Controllers\Controller;
use App\Models\Institution;
use App\Models\Regulation;
use App\Services\ComplianceService;
use App\Support\BodyContext;
use App\Support\InstitutionType;
use App\Support\Sector;
use EdutrustPay\Contract\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The rules themselves.
 *
 * A body writes its own rules; there are none built in, because they differ from
 * one body to the next. Route binding is tenancy scoped, so a deanery can read its
 * diocese's rules on the board but only change its own here.
 */
class RegulationController extends Controller
{
    public function index(Request $request)
    {
        // A person of one school reads the rules set for that school, by its own
        // body or by one above it, and no others.
        $school = $request->user()->institution_id ? Institution::query()->with('body')->find($request->user()->institution_id) : null;

        $rules = $request->user()->institution_id === null
            ? Regulation::query()
            : Regulation::withoutBodyScope()->where('is_active', true)->whereIn('body_id', $school?->body?->pathIds() ?: [0]);

        return view('body.compliance.regulations', [
            'regulations' => $rules->with('feeItems')->withCount('feeItems')
                ->orderByDesc('is_active')->orderBy('area')->orderBy('title')->get()
                ->when($request->user()->institution_id !== null, fn ($all) => $all->filter(fn (Regulation $r) => $school && $r->coversInstitution($school)))
                // The schools' rules are not read, changed or retired from the Health panel.
                ->filter(fn (Regulation $r) => $r->belongsHere())->values(),
            'school' => $school,
            'feeSchedules' => Regulation::feeSchedulesFor($request->user()),
        ]);
    }

    /** A fee schedule is amounts of money, so only those who may see the money write or change one. */
    private function amountsAreFor(Request $request, string $checkType): void
    {
        abort_if($checkType === Regulation::FEE_SCHEDULE && ! $request->user()->can('finance.view'), 403);
    }

    /** A rule of the other panel is not found from here, and a fee schedule opens for those who may see the money. */
    private function opens(Request $request, Regulation $regulation): void
    {
        abort_unless($regulation->belongsHere(), 404);
        $this->amountsAreFor($request, $regulation->check_type);
    }

    public function create(Request $request, ComplianceService $compliance)
    {
        // A health facility has no fee schedule: its rules are confirmed by a person.
        $type = $request->query('type') === Regulation::ATTESTATION || Sector::isHealth() ? Regulation::ATTESTATION : Regulation::FEE_SCHEDULE;
        $this->amountsAreFor($request, $type);

        $institutions = Institution::query()->orderBy('name')->get();
        $copyFrom = $request->filled('copy_from') ? $institutions->firstWhere('uuid', $request->query('copy_from')) : null;

        return view('body.compliance.regulation-form', [
            'regulation' => new Regulation([
                'area' => $type === Regulation::ATTESTATION ? 'other' : 'fees',
                'check_type' => $type,
                'fee_mode' => 'maximum',
                'effective_from' => today(),
                'applies_to' => $copyFrom?->type,
            ]),
            'items' => $copyFrom ? $this->itemsFrom($compliance, $copyFrom) : [],
            'institutions' => $institutions,
            'copyFrom' => $copyFrom,
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $this->amountsAreFor($request, $data['fields']['check_type']);

        $regulation = Regulation::create($data['fields'] + [
            'body_id' => BodyContext::current(),
            'created_by' => $request->user()->id,
        ]);

        $this->syncItems($regulation, $data['items']);

        return redirect()->route('body.compliance.index')->with('success', match ($regulation->standing()) {
            Regulation::IN_FORCE => __(':title is now in force. Checking begins today.', ['title' => $regulation->title]),
            default => $this->whenChecked($regulation),
        });
    }

    /** What a rule that is not in force today will do, so that "saved" is not read as "being checked". */
    private function whenChecked(Regulation $regulation): string
    {
        $words = ['title' => $regulation->title, 'from' => $regulation->effective_from->translatedFormat('j F Y'), 'to' => $regulation->effective_to?->translatedFormat('j F Y')];

        return match ($regulation->standing()) {
            Regulation::UPCOMING => __(':title is saved. Checking begins on :from. Until then nothing is compared with it.', $words),
            Regulation::ENDED => __(':title is saved, but it ended on :to, so nothing is compared with it.', $words),
            Regulation::RETIRED => __(':title is saved. It is retired, so nothing is compared with it.', $words),
            default => __(':title is in force and is being checked.', $words),
        };
    }

    public function edit(Request $request, Regulation $regulation)
    {
        $this->opens($request, $regulation);

        return view('body.compliance.regulation-form', [
            'regulation' => $regulation,
            'items' => $regulation->feeItems->map(fn ($i) => ['level' => $i->level, 'category' => $i->category, 'amount' => $i->amount])->all(),
            'institutions' => collect(),
            'copyFrom' => null,
        ]);
    }

    public function update(Request $request, Regulation $regulation)
    {
        $this->opens($request, $regulation);

        $data = $this->validated($request, $regulation);

        $regulation->update($data['fields']);

        $this->syncItems($regulation, $data['items']);

        return redirect()->route('body.compliance.regulations.index')->with('success', $this->whenChecked($regulation->refresh()));
    }

    /**
     * The same rule for the next year: when it starts, and what it is called.
     */
    public function next(Request $request, Regulation $regulation)
    {
        $this->opens($request, $regulation);

        $mappings = $regulation->mappings()->get(['institution_id']);

        return view('body.compliance.regulation-next', [
            'regulation' => $regulation->loadCount('feeItems'),
            'matched' => $mappings->count(),
            'matchedAt' => $mappings->unique('institution_id')->count(),
        ]);
    }

    public function copy(Request $request, Regulation $regulation)
    {
        $this->opens($request, $regulation);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:191'],
            'effective_from' => ['required', 'date', 'after:'.$regulation->effective_from->format('Y-m-d')],
        ], [
            'effective_from.after' => __('The new rule has to start after :date, the day this one began.', ['date' => $regulation->effective_from->translatedFormat('j F Y')]),
        ], ['effective_from' => __('start date')]);

        $from = Carbon::parse($data['effective_from'])->startOfDay();

        // A second click would leave two rules checking the same fees.
        if (Regulation::query()->where('body_id', $regulation->body_id)->where('title', $data['title'])->whereDate('effective_from', $from)->exists()) {
            throw ValidationException::withMessages(['title' => __('There is already a rule with this title starting on that day.')]);
        }

        $next = $regulation->copyForNextYear($data['title'], $from, $request->user());

        return redirect()->route('body.compliance.regulations.edit', $next)->with('success', __(':title starts on :from, and :old ends on :to. Now change what is different for the new year, then save.', [
            'title' => $next->title,
            'from' => $next->effective_from->translatedFormat('j F Y'),
            'old' => $regulation->title,
            'to' => $regulation->effective_to->translatedFormat('j F Y'),
        ]));
    }

    /**
     * Retire or restore. Never deleted: a follow-up or waiver may point at it.
     */
    public function toggle(Regulation $regulation)
    {
        abort_unless($regulation->belongsHere(), 404);

        $regulation->update(['is_active' => ! $regulation->is_active]);

        return back()->with('success', $regulation->is_active
            ? ($regulation->isInForce() ? __(':title is back in force.', ['title' => $regulation->title]) : $this->whenChecked($regulation))
            : __(':title has been retired.', ['title' => $regulation->title]));
    }

    /**
     * @return array{fields: array<string, mixed>, items: array<int, array<string, string>>}
     */
    private function validated(Request $request, ?Regulation $existing = null): array
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:191'],
            'description' => ['nullable', 'string', 'max:2000'],
            'area' => ['required', Rule::in(array_keys(Regulation::AREAS))],
            'check_type' => ['required', Rule::in(Sector::isHealth() ? [Regulation::ATTESTATION] : [Regulation::FEE_SCHEDULE, Regulation::ATTESTATION])],
            'applies_to' => ['nullable', Rule::in(Regulation::typesHere() ?? InstitutionType::all())],
            'fee_mode' => ['nullable', Rule::in(['maximum', 'exact'])],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'items' => ['array'],
            'items.*.level' => ['nullable', 'string', 'max:191'],
            'items.*.category' => ['nullable', 'string', 'max:191'],
            'items.*.amount' => ['nullable', 'string', 'max:30'],
        ], [], ['effective_from' => __('start date'), 'effective_to' => __('end date')]);

        // "All facilities", said in the Health panel of a body that also has
        // schools, is every facility and no school. A rule written for
        // everybody stays one.
        $appliesTo = $validated['applies_to'] ?? null;
        if ($appliesTo === null && Sector::isHealth() && Sector::hasPanels() && ($existing === null || $existing->applies_to !== null)) {
            $appliesTo = InstitutionType::HEALTH;
        }

        // A rule's kind decides how it is judged, so it cannot change afterwards.
        $checkType = $existing?->check_type ?? $validated['check_type'];

        $items = collect($validated['items'] ?? [])
            ->filter(fn ($row) => filled($row['level'] ?? null) || filled($row['category'] ?? null) || filled($row['amount'] ?? null))
            ->values();

        if ($checkType === Regulation::FEE_SCHEDULE) {
            $this->checkItems($items->all());
        }

        return [
            'fields' => [
                'title' => $validated['title'],
                'description' => $validated['description'] ?? null,
                'area' => $validated['area'],
                'check_type' => $checkType,
                'applies_to' => $appliesTo,
                'fee_mode' => $validated['fee_mode'] ?? 'maximum',
                'effective_from' => $validated['effective_from'],
                'effective_to' => $validated['effective_to'] ?? null,
            ],
            'items' => $checkType === Regulation::FEE_SCHEDULE ? $items->all() : [],
        ];
    }

    /**
     * @param  array<int, array<string, ?string>>  $items
     */
    private function checkItems(array $items): void
    {
        if ($items === []) {
            throw ValidationException::withMessages(['items' => __('A fee schedule needs at least one fee.')]);
        }

        $seen = [];

        foreach ($items as $row) {
            $label = trim(($row['level'] ?? '').' '.($row['category'] ?? ''));

            if (blank($row['level'] ?? null) || blank($row['category'] ?? null)) {
                throw ValidationException::withMessages(['items' => __('Every fee needs a class and a fee name.')]);
            }

            if (! preg_match('/^\d+(\.\d{1,2})?$/', str_replace([' ', ','], '', (string) ($row['amount'] ?? '')))) {
                throw ValidationException::withMessages(['items' => __('The amount for :fee is not a number.', ['fee' => $label])]);
            }

            $key = mb_strtolower($label);

            if (isset($seen[$key])) {
                throw ValidationException::withMessages(['items' => __(':fee is listed twice.', ['fee' => $label])]);
            }

            $seen[$key] = true;
        }
    }

    /**
     * Keep existing lines by name, so a school's matching survives a price change.
     *
     * @param  array<int, array<string, string>>  $items
     */
    private function syncItems(Regulation $regulation, array $items): void
    {
        $kept = [];

        foreach ($items as $row) {
            $item = $regulation->feeItems()->updateOrCreate(
                ['level' => trim($row['level']), 'category' => trim($row['category'])],
                ['amount' => Money::of(number_format((float) str_replace([' ', ','], '', $row['amount']), 2, '.', ''))->value()]
            );

            $kept[] = $item->id;
        }

        $regulation->feeItems()->whereNotIn('id', $kept)->delete();
    }

    /**
     * Start a schedule from what a school already charges, to type less.
     *
     * @return array<int, array<string, string>>
     */
    private function itemsFrom(ComplianceService $compliance, Institution $institution): array
    {
        $report = $compliance->latestFeeReport($institution);
        $rows = $report?->decodedPayload()['operational']['fees_charged']['rows'] ?? [];

        return collect($rows)
            ->groupBy(fn ($r) => $r['level'].'|'.$r['category'])
            ->map(fn ($group) => [
                'level' => $group->first()['level'],
                'category' => $group->first()['category'],
                'amount' => number_format($group->min(fn ($r) => (float) $r['amount']), 2, '.', ''),
            ])
            ->values()->all();
    }
}
