<?php

namespace App\Services;

use App\Models\ComplianceCase;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Models\Regulation;
use App\Models\RegulationAttestation;
use App\Models\RegulationMapping;
use App\Models\RegulationWaiver;
use App\Models\User;
use Carbon\Carbon;
use EdutrustPay\Contract\Capability;
use EdutrustPay\Contract\Money;
use Illuminate\Support\Collection;

/**
 * Compares what schools report with the rules their body set.
 *
 * A school can never look compliant by saying nothing. Silence is "cannot be
 * checked", the same reasoning that keeps a missing figure from reading as zero.
 * And a fee the schedule does not recognise is not assumed to be fine or wrong:
 * it waits for a person to say which line it counts as.
 *
 * This sees what is recorded in a school's system. A levy collected off the books
 * looks compliant here, so a clean board is not proof of a clean school.
 */
class ComplianceService
{
    public const COMPLIES = 'complies';

    public const BREACH = 'breach';

    public const UNKNOWN = 'unknown';

    public const WAIVED = 'waived';

    public const NOT_LIVE = 'not_live';

    /** Fee figures older than this many months say little about today. */
    private const STALE_AFTER_MONTHS = 3;

    /**
     * Every regulation in force over these institutions, against each of them.
     *
     * notChecked holds the rules that bind one of them but have not started or
     * have ended, so that nobody takes their absence for a clean result.
     *
     * @param  Collection<int, Institution>  $institutions
     * @return array{regulations: Collection, rows: array<int, object>, totals: array<string, int>, notChecked: Collection}
     */
    public function board(Collection $institutions): array
    {
        $institutions->loadMissing('body');

        $bodyIds = $institutions->flatMap(fn (Institution $i) => $i->body?->pathIds() ?? [])->unique()->all();

        $regulations = Regulation::withoutBodyScope()
            ->with('feeItems')
            ->whereIn('body_id', $bodyIds)
            ->where('is_active', true)
            ->orderBy('area')->orderBy('title')
            ->get();

        [$regulations, $others] = $regulations->partition(fn (Regulation $r) => $r->isInForce());
        $regulations = $regulations->values();

        $totals = [self::COMPLIES => 0, self::BREACH => 0, self::UNKNOWN => 0, self::WAIVED => 0, self::NOT_LIVE => 0];
        $rows = [];
        $records = $this->records($regulations, $institutions);

        foreach ($institutions as $institution) {
            $cells = [];

            foreach ($regulations as $regulation) {
                if (! $regulation->coversInstitution($institution)) {
                    $cells[$regulation->id] = null;

                    continue;
                }

                $cells[$regulation->id] = $this->check($regulation, $institution, $records);
                $totals[$cells[$regulation->id]->state]++;
            }

            $rows[] = (object) ['institution' => $institution, 'cells' => $cells];
        }

        return ['regulations' => $regulations, 'rows' => $rows, 'totals' => $totals, 'notChecked' => $others
            ->filter(fn (Regulation $r) => $institutions->contains(fn (Institution $i) => $r->coversInstitution($i)))
            ->sortBy(fn (Regulation $r) => $r->effective_from->timestamp)
            ->values()];
    }

    /**
     * What people decided about these rules at these institutions, and the fee
     * figures they are held against, read once for all of them. The keys are
     * "rule|institution"; of several waivers or confirmations the newest stands.
     *
     * @param  Collection<int, Regulation>  $regulations
     * @param  Collection<int, Institution>  $institutions
     */
    private function records(Collection $regulations, Collection $institutions): object
    {
        $rules = $regulations->pluck('id');
        $ids = $institutions->pluck('id');
        $pair = fn ($record) => $record->regulation_id.'|'.$record->institution_id;
        $here = fn ($query) => $query->whereIn('regulation_id', $rules)->whereIn('institution_id', $ids)->orderBy('id');

        return (object) [
            'waivers' => $here(RegulationWaiver::query()->active())->with('grantor')->get()->keyBy($pair),
            'attestations' => $here(RegulationAttestation::query())->with('attester')->get()->keyBy($pair),
            'mappings' => $here(RegulationMapping::query())->get()->groupBy($pair),
            'reports' => $this->latestFeeReports($regulations->contains('check_type', Regulation::FEE_SCHEDULE) ? $ids->all() : []),
        ];
    }

    /**
     * One rule against one institution.
     *
     * @param  object|null  $records  from records(), when many are checked at once
     */
    public function check(Regulation $regulation, Institution $institution, ?object $records = null): object
    {
        $records ??= $this->records(collect([$regulation]), collect([$institution]));
        $waiver = $records->waivers->get($regulation->id.'|'.$institution->id);

        $result = $regulation->check_type === Regulation::FEE_SCHEDULE
            ? $this->checkFees($regulation, $institution, $records)
            : $this->checkAttestation($regulation, $institution, $records);

        // What the rule found stays visible underneath, so a waiver never hides it.
        $result->found = $result->state;
        $result->waiver = $waiver;

        if (! $institution->isLive()) {
            $result->state = self::NOT_LIVE;
            $result->summary = __('Being migrated. Judged from :date.', ['date' => $institution->live_from->translatedFormat('j F Y')]);
        } elseif ($waiver) {
            $result->state = self::WAIVED;
            $result->summary = __('Waived until :date: :reason', [
                'date' => $waiver->expires_on->translatedFormat('j F Y'),
                'reason' => $waiver->reason,
            ]);
        }

        return $result;
    }

    private function checkFees(Regulation $regulation, Institution $institution, object $records): object
    {
        $report = $records->reports->get($institution->id);

        if (! $report) {
            return $this->result(self::UNKNOWN, __('No fee figures have been received from this :one.', institution_words()));
        }

        if ($report->period < $regulation->effective_from->format('Y-m')) {
            return $this->result(self::UNKNOWN, __('The latest fee figures are for :period, before this rule began.', ['period' => period_text($report->period)]), report: $report);
        }

        if (Carbon::createFromFormat('!Y-m', $report->period)->startOfMonth()->lt(local_today()->startOfMonth()->subMonths(self::STALE_AFTER_MONTHS))) {
            return $this->result(self::UNKNOWN, __('The latest fee figures are for :period, too old to rely on.', ['period' => period_text($report->period)]), report: $report);
        }

        $block = $report->decodedPayload()['operational']['fees_charged'] ?? null;
        $lines = $this->compare($regulation, $records->mappings->get($regulation->id.'|'.$institution->id, collect()), (array) ($block['rows'] ?? []));

        $over = $lines->where('state', 'over')->count();
        $under = $lines->where('state', 'under')->count();
        $unmatched = $lines->where('state', 'unmatched')->count();
        $checked = $lines->whereIn('state', ['ok', 'over', 'under'])->count();

        $state = match (true) {
            $over + $under > 0 => self::BREACH,
            $unmatched > 0 || $checked === 0 => self::UNKNOWN,
            default => self::COMPLIES,
        };

        $parts = [];

        if ($over > 0) {
            $parts[] = trans_choice('{1}1 fee is above the schedule|[2,*]:count fees are above the schedule', $over, ['count' => $over]);
        }

        if ($under > 0) {
            $parts[] = trans_choice('{1}1 fee is below the schedule|[2,*]:count fees are below the schedule', $under, ['count' => $under]);
        }

        if ($unmatched > 0) {
            $parts[] = trans_choice('{1}1 fee is not matched to the schedule yet|[2,*]:count fees are not matched to the schedule yet', $unmatched, ['count' => $unmatched]);
        }

        if ($parts === []) {
            $parts[] = $checked > 0
                ? trans_choice('{1}1 fee checked, within the schedule|[2,*]:count fees checked, all within the schedule', $checked, ['count' => $checked])
                : __('No fee here falls under this rule.');
        }

        return $this->result($state, __(':summary. Figures for :period.', ['summary' => implode('; ', $parts), 'period' => period_text($report->period)]), $lines, $report);
    }

    private function checkAttestation(Regulation $regulation, Institution $institution, object $records): object
    {
        $latest = $records->attestations->get($regulation->id.'|'.$institution->id);

        if (! $latest) {
            return $this->result(self::UNKNOWN, __('Nobody has confirmed this yet.'));
        }

        if ($latest->valid_until->lt(local_today())) {
            return $this->result(self::UNKNOWN, __('The last confirmation ran out on :date.', ['date' => $latest->valid_until->translatedFormat('j F Y')]), attestation: $latest);
        }

        $name = $latest->attester?->name ?? __('someone');

        return $this->result(
            $latest->outcome === self::COMPLIES ? self::COMPLIES : self::BREACH,
            $latest->outcome === self::COMPLIES
                ? __('Confirmed by :name, not checked by the system.', ['name' => $name])
                : __('Reported as not followed by :name.', ['name' => $name]),
            attestation: $latest
        );
    }

    /**
     * Each fee the school charges, against the schedule.
     *
     * @param  Collection<int, RegulationMapping>  $mappings  what people said this school's own names stand for
     * @param  array<int, array<string, mixed>>  $rows
     * @return Collection<int, object>
     */
    private function compare(Regulation $regulation, Collection $mappings, array $rows): Collection
    {
        $items = $regulation->feeItems;
        $byName = $items->keyBy(fn ($item) => $this->key($item->level, $item->category));

        $mappings = $mappings
            ->keyBy(fn (RegulationMapping $m) => $this->key($m->school_level, $m->school_category));

        // Two amounts for one class and fee mean people in a class pay differently.
        $amountsPerFee = collect($rows)->groupBy(fn ($r) => $this->key($r['level'], $r['category']))->map->count();

        return collect($rows)->map(function (array $row) use ($regulation, $items, $byName, $mappings, $amountsPerFee) {
            $key = $this->key($row['level'], $row['category']);
            $mapping = $mappings->get($key);
            $amount = Money::of((string) $row['amount']);

            $item = $mapping?->regulation_fee_item_id
                ? $items->firstWhere('id', $mapping->regulation_fee_item_id)
                : ($mapping?->ignored ? null : $byName->get($key));

            $state = 'unmatched';
            $allowed = null;
            $difference = null;

            if ($mapping?->ignored) {
                $state = 'ignored';
            } elseif ($item) {
                $allowed = Money::of((string) $item->amount);
                $difference = $amount->subtract($allowed);
                $compare = $amount->compare($allowed);

                $state = match (true) {
                    $compare > 0 => 'over',
                    $compare < 0 && $regulation->fee_mode === 'exact' => 'under',
                    default => 'ok',
                };
            }

            return (object) [
                'level' => (string) $row['level'],
                'category' => (string) $row['category'],
                'amount' => $amount->value(),
                'students' => (int) ($row['students'] ?? 0),
                'allowed' => $allowed?->value(),
                'difference' => $difference?->value(),
                'state' => $state,
                'varies' => ($amountsPerFee[$key] ?? 1) > 1,
                'item_id' => $mapping?->regulation_fee_item_id,
                'mapped_by_hand' => $mapping !== null,
            ];
        })->values();
    }

    /**
     * The newest report carrying fee figures. Older months keep theirs for the
     * record, so only the latest says what is being charged now.
     */
    public function latestFeeReport(Institution $institution): ?PeriodReport
    {
        return $this->latestFeeReports([$institution->id])->get($institution->id);
    }

    /**
     * The same for many institutions at once: first which report it is, from
     * each one's six newest, then those reports alone, because a report is
     * large and all the others would only fill the memory.
     *
     * @param  array<int, int>  $institutionIds
     * @return Collection<int, PeriodReport>  keyed by institution id
     */
    private function latestFeeReports(array $institutionIds): Collection
    {
        $newest = PeriodReport::withoutBodyScope()
            ->whereIn('institution_id', $institutionIds)
            ->where('is_current', true)
            ->orderByDesc('period')
            ->get(['id', 'institution_id', 'period', 'capabilities'])
            ->groupBy('institution_id')
            ->map(fn (Collection $own) => $own->take(6)->first(fn (PeriodReport $r) => $r->declares(Capability::FEES_CHARGED))?->id)
            ->filter();

        return PeriodReport::withoutBodyScope()->whereIn('id', $newest->values())->get()->keyBy('institution_id');
    }

    /**
     * @param  Collection<int, Institution>  $institutions
     * @return Collection<int, ComplianceCase>
     */
    public function openCases(Collection $institutions): Collection
    {
        return ComplianceCase::query()->open()
            ->whereIn('institution_id', $institutions->pluck('id'))
            ->with('regulation', 'institution', 'assignee')
            ->orderByRaw('due_on IS NULL')->orderBy('due_on')
            ->get();
    }

    /**
     * The follow-ups that concern one person: those he was given, whatever
     * their date, and of those whose date has passed the ones he opened and,
     * for whoever may follow up, the ones given to nobody: else a late one
     * without a name is nobody's. Only at the institutions he can see, soonest
     * first.
     *
     * @return Collection<int, ComplianceCase>
     */
    public function followUpsFor(User $user): Collection
    {
        if (! $user->can('compliance.view')) {
            return collect();
        }

        return ComplianceCase::query()->open()
            ->where(fn ($q) => $q->where('assigned_to', $user->id)
                ->orWhere(fn ($w) => $w->whereDate('due_on', '<', local_today())
                    ->where(fn ($late) => $late->where('opened_by', $user->id)
                        ->when($user->can('compliance.follow_up'), fn ($any) => $any->orWhereNull('assigned_to')))))
            ->whereIn('institution_id', Institution::query()->pluck('id'))
            ->with('regulation', 'institution', 'assignee', 'opener')
            ->orderByRaw('due_on IS NULL')->orderBy('due_on')
            ->get();
    }

    /**
     * Who a follow-up at this institution can be given to: people within reach
     * who can open its compliance page. Giving it to anybody else would only
     * look like handing it over.
     *
     * @return Collection<int, User>
     */
    public function peopleFor(Institution $institution): Collection
    {
        $institution->loadMissing('body');

        return User::query()->accessible()->active()
            ->whereIn('body_id', $institution->body?->pathIds() ?? [])
            ->where(fn ($q) => $q->whereNull('institution_id')->orWhere('institution_id', $institution->id))
            ->whereHas('roles.permissions', fn ($q) => $q->where('name', 'compliance.view'))
            ->orderBy('name')
            ->get();
    }

    private function key(string $level, string $category): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/', ' ', $level))).'|'.mb_strtolower(trim(preg_replace('/\s+/', ' ', $category)));
    }

    private function result(string $state, string $summary, ?Collection $lines = null, ?PeriodReport $report = null, ?RegulationAttestation $attestation = null): object
    {
        return (object) [
            'state' => $state,
            'summary' => $summary,
            'lines' => $lines ?? collect(),
            'report' => $report,
            'attestation' => $attestation,
        ];
    }
}
