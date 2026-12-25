<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBody;
use App\Support\InstitutionType;
use App\Support\Sector;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A rule a body has set for its schools.
 *
 * It belongs to the body that made it and applies to institutions in that body
 * and in the bodies nested inside it, so a diocese's fee schedule also binds the
 * schools in its deaneries.
 */
class Regulation extends Model
{
    use Auditable;
    use BelongsToBody;

    public const FEE_SCHEDULE = 'fee_schedule';

    public const ATTESTATION = 'attestation';

    /** Applies to every school, of whatever type, and to no hospital: said where a body has both. */
    public const ALL_SCHOOLS = 'schools';

    public const AREAS = [
        'fees' => 'Fees',
        'calendar' => 'School calendar',
        'budget' => 'Budgets',
        'staff' => 'Staff postings',
        'other' => 'Other',
    ];

    protected $fillable = [
        'body_id', 'area', 'check_type', 'title', 'description', 'applies_to', 'fee_mode',
        'effective_from', 'effective_to', 'is_active', 'created_by',
    ];

    /** As the database has it: a rule just made is active, before it is read back. */
    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'effective_to' => 'date',
            'is_active' => 'boolean',
        ];
    }

    public function feeItems()
    {
        return $this->hasMany(RegulationFeeItem::class)->orderBy('level')->orderBy('category');
    }

    public function mappings()
    {
        return $this->hasMany(RegulationMapping::class);
    }

    /**
     * The day the same rule for the next year would start: the day after this
     * one ends, or a year after it began, and never a day already gone.
     */
    public function nextStart(): Carbon
    {
        $start = $this->effective_to ? $this->effective_to->copy()->addDay() : $this->effective_from->copy()->addYear();

        while ($start->lte(local_today()) || $start->lte($this->effective_from)) {
            $start->addYear();
        }

        return Carbon::instance($start);
    }

    /** The title with its year moved on: "Secondary fees 2026/2027" becomes "Secondary fees 2027/2028". */
    public function nextTitle(): string
    {
        $moved = preg_replace_callback(
            '~(?<!\d)(20\d\d)(?:(\s*[/-]\s*)((?:20)?\d\d))?(?!\d)~',
            fn ($m) => ($m[1] + 1).(isset($m[2]) ? $m[2].str_pad((string) (((int) $m[3]) + 1), strlen($m[3]), '0', STR_PAD_LEFT) : ''),
            $this->title, -1, $count
        );

        return $count > 0 && $moved !== null ? $moved : __(':title, from :year', ['title' => $this->title, 'year' => $this->nextStart()->year]);
    }

    /**
     * The same rule for the next year: its lines, and the matching done by hand
     * at every school, so that neither is typed again. This one ends the day
     * before. Waivers, confirmations and follow-ups stay with the year they
     * were given for.
     */
    public function copyForNextYear(string $title, Carbon $from, User $by): self
    {
        return DB::transaction(function () use ($title, $from, $by) {
            $next = self::withoutBodyScope()->create([
                'body_id' => $this->body_id,
                'area' => $this->area,
                'check_type' => $this->check_type,
                'title' => $title,
                'description' => $this->description,
                'applies_to' => $this->applies_to,
                'fee_mode' => $this->fee_mode,
                'effective_from' => $from->format('Y-m-d'),
                'created_by' => $by->id,
            ]);

            $lines = [];

            foreach ($this->feeItems()->get() as $item) {
                $lines[$item->id] = $next->feeItems()->create($item->only(['level', 'category', 'amount']))->id;
            }

            foreach ($this->mappings()->get() as $mapping) {
                // Matched to a line that was since removed: there is nothing to match it to.
                if (! $mapping->ignored && ! isset($lines[$mapping->regulation_fee_item_id])) {
                    continue;
                }

                $next->mappings()->create([
                    'institution_id' => $mapping->institution_id,
                    'school_level' => $mapping->school_level,
                    'school_category' => $mapping->school_category,
                    'regulation_fee_item_id' => $lines[$mapping->regulation_fee_item_id] ?? null,
                    'ignored' => $mapping->ignored,
                ]);
            }

            $last = $from->copy()->subDay();

            if ($this->effective_to === null || $this->effective_to->gt($last)) {
                $this->update(['effective_to' => $last->format('Y-m-d')]);
            }

            return $next;
        });
    }

    /** A regulation concerns many institutions, so it is not narrowed to one. */
    public function getInstitutionColumn(): ?string
    {
        return null;
    }

    public function isInForce(): bool
    {
        return $this->is_active
            && $this->effective_from->lte(local_today())
            && (! $this->effective_to || $this->effective_to->gte(local_today()));
    }

    public const RETIRED = 'retired';

    public const UPCOMING = 'upcoming';

    public const IN_FORCE = 'in_force';

    public const ENDED = 'ended';

    /** Where the rule stands today, by its dates. Only one in force is checked. */
    public function standing(): string
    {
        return match (true) {
            ! $this->is_active => self::RETIRED,
            $this->effective_from->gt(local_today()) => self::UPCOMING,
            $this->effective_to !== null && $this->effective_to->lt(local_today()) => self::ENDED,
            default => self::IN_FORCE,
        };
    }

    /** The standing in a list: "starts on 1 September 2027", "in force", "ended on 31 August 2026". */
    public function standingText(): string
    {
        return match ($this->standing()) {
            self::RETIRED => __('retired'),
            self::UPCOMING => __('starts on :date', ['date' => $this->effective_from->translatedFormat('j F Y')]),
            self::ENDED => __('ended on :date', ['date' => $this->effective_to->translatedFormat('j F Y')]),
            default => __('in force'),
        };
    }

    /** The same as the end of a sentence that begins "This rule". */
    public function standingPhrase(): string
    {
        return match (true) {
            $this->standing() === self::RETIRED => __('has been retired and is no longer checked'),
            $this->standing() === self::UPCOMING => __('starts on :date and is not checked before then', ['date' => $this->effective_from->translatedFormat('j F Y')]),
            $this->standing() === self::ENDED => __('ended on :date and is no longer checked', ['date' => $this->effective_to->translatedFormat('j F Y')]),
            $this->effective_to !== null => __('is in force from :from to :to', ['from' => $this->effective_from->translatedFormat('j F Y'), 'to' => $this->effective_to->translatedFormat('j F Y')]),
            default => __('has been in force since :from', ['from' => $this->effective_from->translatedFormat('j F Y')]),
        };
    }

    /**
     * Does this rule bind this institution? A fee schedule for all of them is
     * for all the schools: a hospital or a shop has no school fees to compare.
     */
    public function coversInstitution(Institution $institution): bool
    {
        return match ($this->applies_to) {
            null, $institution->type => true,
            self::ALL_SCHOOLS => InstitutionType::isSchool($institution->type),
            default => false,
        } && ($this->check_type !== self::FEE_SCHEDULE || InstitutionType::isSchool($institution->type))
            && in_array($this->body_id, $institution->body?->pathIds() ?? [], true);
    }

    /**
     * The types a rule can be for on the page being read, or null when nothing
     * is narrowed. The Health panel offers and lists health facilities only,
     * and the Schools panel of a body over both leaves those out.
     *
     * @return list<string>|null
     */
    public static function typesHere(): ?array
    {
        return match (true) {
            Sector::isHealth() => [InstitutionType::HEALTH],
            Sector::hasPanels() => [self::ALL_SCHOOLS, ...Sector::types(Sector::SCHOOLS)],
            default => null,
        };
    }

    /** Whom a rule written here is for until somebody says otherwise: in a body over both, this panel's. */
    public static function forHere(): ?string
    {
        return Sector::hasPanels() ? self::typesHere()[0] : null;
    }

    /**
     * What a form offers under "Applies to". Null, no type at all, is every
     * institution: in a body over both that is schools and hospitals, so there
     * it is called that.
     *
     * @return array<string, string>
     */
    public static function typeOptions(): array
    {
        $names = [self::ALL_SCHOOLS => __('All schools')] + InstitutionType::plurals();

        return array_intersect_key($names, array_flip(self::typesHere() ?? InstitutionType::all()));
    }

    public static function forAllText(string $checkType): string
    {
        return match (true) {
            ! Sector::hasPanels() => __('All :many', ['many' => institution_words()['many']]),
            $checkType === self::FEE_SCHEDULE => __('All schools'),
            default => __('All institutions'),
        };
    }

    public function appliesToText(): string
    {
        return $this->applies_to === null
            ? self::forAllText($this->check_type)
            : ([self::ALL_SCHOOLS => __('All schools')] + InstitutionType::plurals())[$this->applies_to] ?? $this->applies_to;
    }

    public function isForSchools(): bool
    {
        return $this->applies_to === self::ALL_SCHOOLS || InstitutionType::isSchool($this->applies_to);
    }

    /** Whether the rule belongs on the page being read: its type is, and in the Health panel it is no fee schedule. */
    public function belongsHere(): bool
    {
        return ($this->applies_to === null || in_array($this->applies_to, self::typesHere() ?? [$this->applies_to], true))
            && ! ($this->check_type === self::FEE_SCHEDULE && Sector::isHealth());
    }

    /**
     * Whether this person writes fee schedules here. They are amounts of money,
     * so only for those who may see the money, and a health facility has none.
     */
    public static function feeSchedulesFor(User $user): bool
    {
        return ! Sector::isHealth() && $user->can('finance.view');
    }

    /** @return array<string, string> the areas, in the words of the page being read */
    public static function areas(): array
    {
        return array_map(fn ($area) => __($area), Sector::isHealth()
            ? ['fees' => 'Charges to patients', 'calendar' => 'Calendar'] + self::AREAS
            : self::AREAS);
    }
}
