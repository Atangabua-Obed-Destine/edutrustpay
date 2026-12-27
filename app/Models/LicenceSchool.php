<?php

namespace App\Models;

use App\Support\InstitutionType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * A school that runs EduTrust, as the licences know it.
 *
 * Many of them belong to no body and send no reports: they are a name, a town
 * and a telephone number here, and stand nowhere else on this platform. A
 * school that is enrolled gets its row when its list of codes is made; until
 * then it is a model that is not saved.
 *
 * Its uuid is part of every one of its codes and never changes, also when an
 * independent school is enrolled later.
 */
class LicenceSchool extends Model
{
    public const LEVELS = ['both', 'primary', 'secondary'];

    protected $fillable = ['uuid', 'institution_id', 'name', 'town', 'phone', 'contact', 'levels', 'made_by'];

    protected static function booted(): void
    {
        static::creating(fn (self $school) => $school->uuid ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /** By its own address, or by that of the enrolled school. */
    public function resolveRouteBinding($value, $field = null)
    {
        return self::where('uuid', $value)->first()
            ?? (($i = self::enrolled()->where('uuid', $value)->first()) ? self::of($i) : null);
    }

    public function institution()
    {
        return $this->belongsTo(Institution::class)->withoutGlobalScopes();
    }

    public function book()
    {
        return $this->hasOne(LicenceBook::class);
    }

    public function sales()
    {
        return $this->hasMany(LicenceSale::class);
    }

    /** The enrolled schools that run EduTrust. */
    public static function enrolled()
    {
        return Institution::withoutBodyScope()->where('system', 'edutrustshsm');
    }

    public static function of(Institution $institution): self
    {
        $school = self::firstOrNew(['institution_id' => $institution->id], ['uuid' => $institution->uuid, 'name' => $institution->name,
            'town' => $institution->city, 'phone' => $institution->contact_phone, 'contact' => $institution->contact_name]);

        return $school->setRelation('institution', $institution);
    }

    /** Every school there can be a licence for, by name. @return Collection<int, self> */
    public static function everyone(): Collection
    {
        $own = self::with(['institution.body', 'book', 'sales'])->get();
        $new = self::enrolled()->with('body')->whereNotIn('id', $own->pluck('institution_id')->filter())->get()
            ->map(fn (Institution $i) => self::of($i)->setRelation('book', null)->setRelation('sales', new \Illuminate\Database\Eloquent\Collection));

        return $own->toBase()->concat($new)->sortBy(fn (self $s) => Str::lower(Str::ascii($s->called())))->values();
    }

    /** What an enrolled school is called is kept where it is enrolled. */
    public function called(): string
    {
        return $this->institution?->name ?? $this->name;
    }

    public function place(): ?string
    {
        return $this->institution?->city ?: $this->town;
    }

    public function person(): ?string
    {
        return $this->institution?->contact_name ?: $this->contact;
    }

    /** As WhatsApp wants it; empty when there is none, and WhatsApp then asks whom to send to. */
    public function whatsapp(): string
    {
        $digits = preg_replace('/^00/', '', preg_replace('/\D/', '', (string) ($this->institution?->contact_phone ?: $this->phone)));

        return strlen($digits) === 9 ? '237'.$digits : $digits;
    }

    public function primaryOnly(): bool
    {
        return $this->institution ? $this->institution->type === InstitutionType::PRIMARY : $this->levels === 'primary';
    }

    /** The name of a school of the same name in the same town, or in a town nobody gave. */
    public static function twin(string $name, ?string $town, ?self $but = null): ?string
    {
        $plain = fn (?string $words) => preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii((string) $words)));
        $other = self::everyone()->first(fn (self $s) => ! ($but && $s->uuid === $but->uuid) && $plain($s->called()) === $plain($name)
            && (blank($town) || blank($s->place()) || $plain($s->place()) === $plain($town)));

        return $other ? $other->called().($other->place() ? ', '.$other->place() : '') : null;
    }
}
