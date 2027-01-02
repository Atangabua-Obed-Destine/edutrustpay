<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBody;
use EdutrustPay\Contract\Capability;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * An institution — a school, hospital, pharmacy or shop owned by a body.
 *
 * EdutrustPay holds identity and reporting history for an institution. It does
 * NOT hold its books: the institution keeps those, and this platform receives
 * summaries (brief §4.1). Nothing here should ever grow a row about an
 * identifiable student or patient. Staff are the one exception, approved so a
 * body can check postings person by person: a report carries each member of
 * staff's number, name, department and post, never pay, and only people with
 * staff.view see the list.
 */
class Institution extends Model
{
    use Auditable;
    use BelongsToBody;

    protected $fillable = [
        'body_id', 'uuid', 'name', 'dhis2_code', 'slug', 'type', 'system', 'endpoint',
        'connectivity_mode', 'contract_version', 'city', 'contact_name',
        'contact_email', 'contact_phone', 'not_reporting_days', 'fiscal_year_start_month', 'live_from',
        'last_report_at', 'last_heartbeat_at', 'last_period_received', 'is_active', 'warehouse_since',
        'backup', 'backup_reported_at',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'last_report_at' => 'datetime',
            'last_heartbeat_at' => 'datetime',
            'not_reporting_days' => 'integer',
            'fiscal_year_start_month' => 'integer',
            'live_from' => 'date',
            'warehouse_since' => 'datetime',
            'backup' => 'array',
            'backup_reported_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Institution $institution) {
            $institution->uuid ??= (string) Str::uuid();
            $institution->slug = $institution->slug ?: Str::slug($institution->name);
        });

        // A warehouse stays one, and stays its owner's, whichever form asks for something else.
        static::updating(function (Institution $institution) {
            if (($institution->getOriginal('system') === self::CONSOLE || $institution->system === self::CONSOLE) && $institution->isDirty(self::FIXED_OF_A_WAREHOUSE)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['name' => __('This is a warehouse kept in this console. Only its name, town and contact can be changed.')]);
            }
        });

        // Moved to another part of the body: everything it ever sent goes with it.
        static::updated(function (Institution $institution) {
            if ($institution->wasChanged('body_id')) {
                app(\App\Services\InstitutionMoveService::class)->bringAlong($institution->unsetRelation('body'));
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /** An institution identifies itself by its own primary key. */
    public function getInstitutionColumn(): ?string
    {
        return 'id';
    }

    // ---------------------------------------------------------------
    // Relationships
    // ---------------------------------------------------------------

    public function credentials()
    {
        return $this->hasMany(InstitutionCredential::class);
    }

    public function activeCredential()
    {
        return $this->hasOne(InstitutionCredential::class)->whereNull('revoked_at')->latestOfMany();
    }

    public function capabilities()
    {
        return $this->hasMany(InstitutionCapability::class);
    }

    public function periodReports()
    {
        return $this->hasMany(PeriodReport::class);
    }

    public function currentReports()
    {
        return $this->hasMany(PeriodReport::class)->where('is_current', true);
    }

    public function syncEvents()
    {
        return $this->hasMany(SyncEvent::class);
    }

    public function findings()
    {
        return $this->hasMany(Finding::class);
    }

    public function accountMappings()
    {
        return $this->hasMany(AccountMapping::class);
    }

    // ---------------------------------------------------------------
    // Capabilities
    // ---------------------------------------------------------------

    /**
     * Capabilities this institution is expected to report.
     *
     * @return array<int, string>
     */
    public function declaredCapabilities(): array
    {
        return $this->capabilities->pluck('capability')->all();
    }

    public function declares(string $capability): bool
    {
        return in_array($capability, $this->declaredCapabilities(), true);
    }

    /**
     * Capabilities that could ever apply here.
     *
     * A business has no enrolment, and the console must render that as "not
     * applicable" rather than "not yet reporting" — the difference between a gap
     * that will close and one that never will. Showing a pharmacy as
     * permanently behind on student counts would train people to ignore the
     * capability matrix, which is the one place the group's real reporting
     * coverage is visible.
     *
     * @return array<int, string>
     */
    public function applicableCapabilities(): array
    {
        return Capability::applicableTo($this->type);
    }

    /**
     * How long this institution may be silent before `not_reporting` fires.
     *
     * Institution overrides body, which overrides the platform default. A rural
     * mission that reaches a hotspot once a month and a city hospital on fibre
     * should not share a threshold, or one of the two numbers is wrong.
     */
    public function notReportingDays(): int
    {
        return $this->not_reporting_days
            ?? $this->body?->not_reporting_days
            ?? (int) config('findings.rules.not_reporting.days', 35);
    }

    /**
     * The month this institution's own financial year opens.
     *
     * Institution overrides body, which falls back to January. Same cascade as
     * notReportingDays() above, for the same reason: most institutions match
     * their body and should not have to restate it, but the ones that differ
     * differ for good reasons — a school's year follows its terms, and the
     * Archdiocese that owns it keeps calendar books.
     *
     * This changes no reported figure. Institutions always report calendar
     * months; this only decides which twelve the console adds up, and which
     * month a year-to-date column opens from. Getting it wrong produces a
     * statement that reconciles to nothing the institution itself publishes —
     * which is harder to notice than a wrong number, and worse.
     */
    public function fiscalYearStartMonth(): int
    {
        // With no setting of its own, a school's year is the year its budget
        // runs over, so "year so far" and its budget sheet add up the same months.
        return $this->fiscal_year_start_month
            ?? $this->budgetYearStartMonth()
            ?? $this->body?->fiscal_year_start_month
            ?? 1;
    }

    public function notes()
    {
        return $this->hasMany(InstitutionNote::class)->orderByDesc('noted_on')->orderByDesc('id');
    }

    /** The month its latest budget sheet's year opens, or null with no sheet. */
    public function budgetYearStartMonth(): ?int
    {
        if ($this->budgetYearStartRead !== false) {
            return $this->budgetYearStartRead;
        }

        $starts = BudgetSheet::withoutGlobalScopes()
            ->where('institution_id', $this->id)
            ->where('is_current', true)
            ->orderByDesc('period')
            ->value('budget_starts');

        return $starts ? (int) \Illuminate\Support\Carbon::parse($starts)->month : null;
    }

    /** What readForAll() found for budgetYearStartMonth(); false when it was not asked. */
    protected int|false|null $budgetYearStartRead = false;

    /**
     * Reads for many institutions at once what each would ask for by itself:
     * the month its budget year opens and its own names for the account groups.
     * For a page over the whole body; it lasts as long as these objects do.
     *
     * @param  \Illuminate\Support\Collection<int, Institution>  $institutions
     */
    public static function readForAll(\Illuminate\Support\Collection $institutions): void
    {
        $ids = $institutions->pluck('id');

        // Oldest first, so the latest one wins.
        $starts = BudgetSheet::withoutGlobalScopes()->whereIn('institution_id', $ids)->where('is_current', true)
            ->orderBy('period')->pluck('budget_starts', 'institution_id');
        $names = PeriodReport::query()->whereIn('institution_id', $ids)->where('is_current', true)->whereNotNull('group_names')
            ->orderBy('period')->orderBy('sequence')->get(['institution_id', 'group_names'])->groupBy('institution_id');

        foreach ($institutions as $institution) {
            $start = $starts->get($institution->id);
            $institution->budgetYearStartRead = $start ? (int) \Illuminate\Support\Carbon::parse($start)->month : null;
            $institution->classNamesCache = self::latestNames($names->get($institution->id, collect())->pluck('group_names'));
        }
    }

    /** Not still moving to its system: from this date on it is checked and expected to send. */
    public function isLive(): bool
    {
        return $this->live_from === null || $this->live_from->lte(local_today());
    }

    /**
     * Is it one of the "of 41 schools" a total is measured against? One still
     * being set up is not, until it has sent something.
     */
    public function counts(bool $hasSent): bool
    {
        return $hasSent || $this->isLive();
    }

    /**
     * Those of these that do not count yet: still being set up, and no report
     * has ever come from them. For a page that is about no one month's figures.
     *
     * @param  \Illuminate\Support\Collection<int, self>  $institutions
     * @return \Illuminate\Support\Collection<int, self>
     */
    public static function settingUp(\Illuminate\Support\Collection $institutions): \Illuminate\Support\Collection
    {
        $moving = $institutions->reject(fn (self $i) => $i->isLive());
        $sent = $moving->isEmpty() ? collect()
            : PeriodReport::query()->whereIn('institution_id', $moving->pluck('id'))->distinct()->pluck('institution_id')->flip();

        return $moving->reject(fn (self $i) => $i->counts($sent->has($i->id)))->values();
    }

    /**
     * Does it send a report each month? A school and a health facility do. A
     * shop sends its days instead (contract 1.11, see BusinessService).
     */
    public function reportsMonthly(): bool
    {
        return $this->type !== \App\Support\InstitutionType::BUSINESS;
    }

    /** The system of a warehouse: none of its own, for it is run here. */
    public const CONSOLE = 'console';

    /** What may never change of a warehouse run here: its stock and its debts are kept under it. */
    private const FIXED_OF_A_WAREHOUSE = ['type', 'system', 'warehouse_since', 'body_id'];

    /**
     * Is it an owner's warehouse, kept in this console (contract 1.12)? It buys
     * and sends goods to his shops, and never sells, so it is compared with
     * none of them. It has no system of its own, so no key either, and nothing
     * is ever expected of it.
     */
    public function isWarehouse(): bool
    {
        return $this->type === \App\Support\InstitutionType::BUSINESS && $this->warehouse_since !== null;
    }

    /** What the signed answers call it (contract 1.12). */
    public function shopRole(): string
    {
        return $this->isWarehouse() ? \EdutrustPay\Contract\Shop::WAREHOUSE : \EdutrustPay\Contract\Shop::SHOP;
    }

    /** What kind of place it is, in a word, for a list or under its name. */
    public function typeLabel(): string
    {
        return $this->isWarehouse() ? __('Warehouse') : \App\Support\InstitutionType::shortLabel($this->type);
    }

    /** When its computer was last in touch at all, with a report or a check-in, or, for a shop, a day of sales. */
    public function inTouchAt(): ?\Illuminate\Support\Carbon
    {
        $sales = $this->reportsMonthly() || ! $this->exists ? null
            : TradeDay::withoutGlobalScopes()->where('institution_id', $this->id)->max('received_at');

        return collect([$this->last_report_at, $this->last_heartbeat_at, $sales ? \Illuminate\Support\Carbon::parse($sales) : null])->filter()->max();
    }

    /** The day it could first be expected to send: when it was added here, or went live. */
    public function expectedSince(): ?\Illuminate\Support\Carbon
    {
        return collect([$this->created_at, $this->live_from])->filter()->max();
    }

    /**
     * Days since its last REPORT. A check-in does not count: a computer that
     * says "still here" every day while its reports stopped in August is
     * exactly what the console must not miss.
     *
     * Null means it has never sent one, which is a different problem from
     * having stopped, and the console says so. A shop sends no monthly report,
     * so for a shop it is the days since anything at all.
     */
    public function daysSilent(): ?int
    {
        $last = $this->reportsMonthly() ? $this->last_report_at : $this->inTouchAt();

        return $last ? (int) $last->diffInDays(now()) : null;
    }

    /** Is it longer than its limit of days since a report came, or since it was first expected to send one? */
    public function isPastItsLimit(): bool
    {
        return ($this->daysSilent() ?? (int) ($this->expectedSince()?->diffInDays(now()) ?? 0)) > $this->notReportingDays();
    }

    /**
     * Has it gone quiet: the last month that should be in is missing or came
     * only in part, and it is past its limit since a report came? What is
     * missing is App\Support\ReportingState's answer, the one every page
     * shows; the nightly sweep raises the question from this.
     *
     * @param  \App\Support\ReportingState|null  $state  when the page has it already
     */
    public function isSilent(?\App\Support\ReportingState $state = null): bool
    {
        // Not expected to send, so not late.
        if ($this->is_active === false || ! $this->isLive() || $this->isWarehouse()) {
            return false;
        }

        return $this->isPastItsLimit()
            && (! $this->reportsMonthly() || ($state ?? \App\Support\ReportingState::of($this))->isBehind());
    }

    /** Its computer checks in, and its reports do not come: the reports stopped, not the machine. */
    public function checksInWithoutReporting(): bool
    {
        return $this->last_heartbeat_at !== null
            && $this->last_heartbeat_at->diffInDays(now()) <= \App\Support\ReportingState::IN_TOUCH_DAYS
            && ($this->last_report_at === null || $this->last_heartbeat_at->greaterThan($this->last_report_at));
    }

    // ---------------------------------------------------------------
    // Scopes
    // ---------------------------------------------------------------

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** Those that send something here. An owner's warehouse is kept in this console: no list of who reports, and no count of them, has it. */
    public function scopeReporting(Builder $query): Builder
    {
        return $query->whereNull($this->qualifyColumn('warehouse_since'));
    }

    public function scopeOfSystem(Builder $query, string $system): Builder
    {
        return $query->where('system', $system);
    }

    /**
     * The report that currently stands for a period — the highest sequence
     * received, with any superseded versions retained but not current.
     */
    /** @var array<string, string>|null */
    protected ?array $classNamesCache = null;

    /**
     * The school's own name for each account group, as its latest reports give
     * them ("71" => "Scolarites").
     *
     * Each report carries the school's whole list, and the latest name wins, so
     * a month sent before the school sent names still reads with them; it is the
     * same chart of accounts. A group the school has never named has no entry,
     * and is shown by its number alone.
     *
     * @return array<string, string>
     */
    public function accountClassNames(): array
    {
        if ($this->classNamesCache !== null) {
            return $this->classNamesCache;
        }

        return $this->classNamesCache = self::latestNames($this->periodReports()
            ->where('is_current', true)
            ->whereNotNull('group_names')
            ->orderBy('period')
            ->orderBy('sequence')
            ->pluck('group_names'));
    }

    /**
     * @param  iterable<int, array<string, string>|null>  $lists  oldest first
     * @return array<string, string>
     */
    private static function latestNames(iterable $lists): array
    {
        $names = [];

        foreach ($lists as $list) {
            foreach ((array) $list as $group => $name) {
                $names[(string) $group] = (string) $name;
            }
        }

        return $names;
    }

    public function reportFor(string $period): ?PeriodReport
    {
        return $this->periodReports()
            ->where('period', $period)
            ->where('is_current', true)
            ->first();
    }
}
