<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBody;
use App\Support\FormCalendar;
use App\Support\InstitutionType;
use App\Support\Sector;
use Illuminate\Database\Eloquent\Model;

/**
 * A set of indicators a body defines, such as "CHS-MONTHLY" or a project set
 * like "GF-MALARIA". Assigned to a body (every institution beneath it) or to
 * named institutions.
 *
 * It is made for schools or for health facilities (sector), and is only ever
 * given to those, even when a body over both gives it to everyone. It is filled
 * every month, quarter, term or school year (period_type, see FormCalendar).
 */
class IndicatorDataset extends Model
{
    use Auditable;
    use BelongsToBody;

    protected $fillable = ['body_id', 'code', 'starter', 'sector', 'name_en', 'name_fr', 'period_type', 'dhis2_code', 'due_day', 'dhis2_coc_map', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'due_day' => 'integer', 'dhis2_coc_map' => 'array'];
    }

    /** A form is of the body and filled by many institutions: its table names none, so it is not narrowed to one. */
    public function getInstitutionColumn(): ?string
    {
        return null;
    }

    public function indicators()
    {
        return $this->hasMany(Indicator::class)->orderBy('sort_order')->orderBy('code');
    }

    public function assignments()
    {
        return $this->hasMany(IndicatorDatasetAssignment::class);
    }

    public function validationRules()
    {
        return $this->hasMany(IndicatorValidationRule::class);
    }

    /**
     * The DHIS2 category option combo for one of our cells ("m.lt1"), only as
     * entered in the dataset's map: never guessed. A value with no breakdown
     * takes the map's "default" if given, else none, which DHIS2 reads as its
     * default combo. Null for a cell nobody has mapped.
     */
    public function dhis2Coc(?string $cell): ?string
    {
        $map = $this->dhis2_coc_map ?? [];

        if ($cell === null) {
            return filled($map['default'] ?? null) ? (string) $map['default'] : '';
        }

        return filled($map[$cell] ?? null) ? (string) $map[$cell] : null;
    }

    /** When a month's figures are due: the due day of the following month, end of day in Cameroon. Null while no due day is set. */
    public function deadline(string $period): ?\Illuminate\Support\Carbon
    {
        if (! $this->due_day) {
            return null;
        }

        $next = \Illuminate\Support\Carbon::createFromFormat('!Y-m-d', $period.'-01', config('platform.timezone'))->addMonthNoOverflow();

        return $next->setDay(min(max(1, (int) $this->due_day), $next->daysInMonth))->endOfDay();
    }

    public function submissions()
    {
        return $this->hasMany(IndicatorSubmission::class);
    }

    /**
     * Whom the form is for: "schools", "health", or null when nothing says so.
     * A form with no mark that counts anything out of a health record is for
     * health, whoever it was given to.
     */
    public function madeFor(): ?string
    {
        return $this->sector ?? ($this->indicators->contains(fn (Indicator $line) => $line->countsHealth()) ? Sector::HEALTH : null);
    }

    /**
     * Whether an institution may be asked to fill it: a health form is for
     * health facilities (and the other institutions of a health service, such
     * as its pharmacies), a schools form for everything else.
     */
    public function suits(Institution $institution): bool
    {
        $madeFor = $this->madeFor();
        if ($madeFor === null) {
            return true;
        }

        $isHealth = $institution->type === InstitutionType::HEALTH
            || (! InstitutionType::isSchool((string) $institution->type) && Sector::ofBody(Body::withoutGlobalScopes()->find($institution->body_id)) === Sector::HEALTH);

        return $isHealth === ($madeFor === Sector::HEALTH);
    }

    /**
     * How often it is filled. A form left at "every month" whose lines are all
     * given once a term or once a year is filled as often as its lines are:
     * nobody is late with a month in which it asks for nothing.
     */
    public function frequency(): string
    {
        $own = $this->period_type ?: FormCalendar::MONTHLY;
        if ($own !== FormCalendar::MONTHLY) {
            return $own;
        }

        $lines = $this->indicators->where('is_active', true)->map(fn (Indicator $line) => $line->frequency ?? FormCalendar::MONTHLY)->unique();

        return match (true) {
            $lines->isEmpty(), $lines->diff(FormCalendar::CONSOLE_ONLY)->isNotEmpty() => FormCalendar::MONTHLY,
            $lines->contains(FormCalendar::TERMLY) => FormCalendar::TERMLY,
            default => FormCalendar::YEARLY,
        };
    }

    /** The month its figures are kept under for the month, quarter, term or year holding this month. */
    public function periodOf(string $month): string
    {
        return FormCalendar::periodOf($this->frequency(), $month);
    }

    /** "November 2026", or "September to December 2026" on a termly form. */
    public function periodName(string $period): string
    {
        return FormCalendar::name($this->frequency(), $period);
    }

    /** Whether figures may be typed in for it yet: once its first day has come. */
    public function hasStarted(string $period): bool
    {
        return FormCalendar::start($this->frequency(), $period) <= local_time(now(), 'Y-m');
    }

    /** A quarter, term or year not over yet, for which nobody is late. A month is judged as it always was. */
    public function isOpen(string $period): bool
    {
        return $this->frequency() !== FormCalendar::MONTHLY && $period >= local_time(now(), 'Y-m');
    }

    /** The name in the reader's language. */
    public function name(): string
    {
        return app()->getLocale() === 'fr' ? $this->name_fr : $this->name_en;
    }

    /**
     * Every active institution this dataset is assigned to, directly or through
     * a body above it, and that it is made for: a health form given to a whole
     * archdiocese goes to its health facilities, not to its schools. For a
     * person held to one institution, that one alone.
     *
     * @return \Illuminate\Support\Collection<int, Institution>
     */
    public function assignedInstitutions()
    {
        $assignments = $this->assignments()->get();
        $bodyIds = $assignments->pluck('body_id')->filter()->all();
        $institutionIds = $assignments->pluck('institution_id')->filter()->all();

        $subtree = Body::withoutGlobalScopes()->whereIn('id', $bodyIds)->get()
            ->flatMap(fn (Body $b) => Body::withoutGlobalScopes()->where('path', 'like', $b->path.'%')->pluck('id'))
            ->unique()->all();

        return Institution::withoutBodyScope()->reporting()
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereIn('body_id', $subtree ?: [0])->orWhereIn('id', $institutionIds ?: [0]))
            ->when(auth()->user()?->institution_id, fn ($q, $only) => $q->whereKey($only))
            ->orderBy('name')
            ->get()
            ->filter(fn (Institution $i) => $this->suits($i))
            ->values();
    }
}
