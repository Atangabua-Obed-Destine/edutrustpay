<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\Body;
use App\Models\IndicatorDataset;
use App\Models\Institution;
use Illuminate\Support\Collection;

/**
 * What an entry of the activity record was about, said the same to everybody.
 *
 * "Opened the staff lists of all schools" was worked out from the reader: one
 * who read it in the Health panel saw "all health facilities", and it said "all"
 * for somebody who can only see one deanery. A record of who opened lists of
 * names has to say what was opened. So what a page or a file covered is written
 * into the entry (now()), and read from there (which()). An older entry does not
 * have it, and then says less rather than something that may not be true.
 *
 * A part or an institution is named only to a reader who may see it.
 */
final class ActivityScope
{
    /** @var Collection<int, string> body id => name, those the reader may see */
    private Collection $parts;

    /** @var Collection<int, Institution> those the reader may see, in either panel */
    private Collection $institutions;

    public function __construct()
    {
        $only = auth()->user()?->institution_id;
        $ids = BodyContext::scopeIds() ?: [0];

        $this->institutions = Institution::withoutBodyScope()->whereIn('body_id', $ids)
            ->when($only, fn ($q) => $q->whereKey($only))
            ->get(['id', 'name', 'type', 'body_id'])->keyBy('id');

        // A person held to one institution sees that one, so of the parts only the one it is in.
        $this->parts = Body::withoutGlobalScopes()->whereIn('id', $only ? $this->institutions->pluck('body_id') : $ids)->pluck('name', 'id');
    }

    /**
     * What this request covers, for an entry about several institutions at once.
     *
     * @return array<string, mixed>
     */
    public static function now(string $action, ?string $modelType): array
    {
        if (! preg_match('/[._](viewed|exported)$/', $action) || ! in_array($modelType, [null, IndicatorDataset::class], true)
            || ! BodyContext::isActive() || BodyContext::isSuperAdmin()) {
            return [];
        }

        $only = auth()->user()->institution_id;
        $body = BodyContext::isSubtree() ? auth()->user()->body : BodyContext::currentBody();

        // The statistics pages have a choice of their own: ?unit=b12 for a part, ?unit=i34 for one institution.
        $unit = $modelType === IndicatorDataset::class && is_string(request()->query('unit')) ? request()->query('unit') : '';

        if (str_starts_with($unit, 'i')) {
            $only ??= Institution::query()->whereKey((int) substr($unit, 1))->value('id');
        } elseif (str_starts_with($unit, 'b') && in_array((int) substr($unit, 1), BodyContext::scopeIds(), true)) {
            $body = Body::withoutGlobalScopes()->find((int) substr($unit, 1));
        }

        return array_filter([
            // Held to one: it is about that one, and is found when looking for it.
            'institution_id' => $only,
            'covers' => array_filter([
                'panel' => Sector::panel(),
                // The body itself is not a part of anything: whoever works there saw all of it.
                'part_id' => $body?->parent_body_id ? $body->id : null,
                'part' => $body?->parent_body_id ? $body->name : null,
            ]),
        ]);
    }

    public function institutionName(AuditLog $entry): ?string
    {
        return $this->institutions->get($this->institutionId($entry))?->name;
    }

    /** What to call an institution in this entry: by what it was about, not by the panel of the reader. */
    public function words(AuditLog $entry): array
    {
        $panel = $entry->new_values['covers']['panel'] ?? null;
        $type = $this->institutions->get($this->institutionId($entry))?->type;

        return match (true) {
            $panel !== null => institution_words_for(self::typeOf($panel)),
            $type !== null => institution_words_for($type),
            // It may have been either, and nothing here says which.
            Sector::hasPanels() => institution_words_for(null),
            default => institution_words(),
        };
    }

    /** "all schools", "the schools of Njinikom Deanery", "St Jerome": what was covered, or null when the entry does not say. */
    public function which(AuditLog $entry): ?string
    {
        $said = $entry->new_values ?? [];
        $words = $this->words($entry);

        if (isset($said['institution_id'])) {
            return $this->institutionName($entry) ?? __('one :one', $words);
        }

        if (! isset($said['covers'])) {
            return null;
        }

        $part = $this->partName($said['covers']['part_id'] ?? null, $said['covers']['part'] ?? null);

        if (isset($said['only'])) {
            $label = $this->maySee((string) $said['only']) ? ' ('.$said['only'].')' : '';

            return ($part ? __('some :many of :part', $words + ['part' => $part]) : __('some :many', $words)).$label;
        }

        return match (true) {
            ! isset($said['covers']['part_id']) => __('all :many', $words),
            $part !== null => __('the :many of :part', $words + ['part' => $part]),
            default => __('some :many', $words),
        };
    }

    /** "moved St Jerome from Njinikom Deanery to Mbengwi Deanery", with "another part" for one the reader may not see. */
    public function moved(AuditLog $entry): string
    {
        $from = $this->partName($entry->old_values['body_id'] ?? null, $entry->old_values['part'] ?? null);
        $to = $this->partName($entry->new_values['body_id'] ?? null, $entry->new_values['part'] ?? null);
        $school = $this->institutionName($entry) ?? $this->words($entry)['a_one'];

        return $from === null && $to === null
            ? __('moved :school to another part', ['school' => $school])
            : __('moved :school from :old to :new', ['school' => $school, 'old' => $from ?? __('another part'), 'new' => $to ?? __('another part')]);
    }

    /** The name it had then, or has now if the entry did not keep it. */
    private function partName(int|string|null $id, ?string $then): ?string
    {
        return $id !== null && $this->parts->has((int) $id) ? ($then ?? $this->parts->get((int) $id)) : null;
    }

    /** A choice made on the page is kept in words ("Njinikom Deanery · Primary schools"): every one of them must be the reader's to see. */
    private function maySee(string $label): bool
    {
        $known = $this->parts->values()->concat($this->parts->map(fn (string $name) => __('Directly under :name', ['name' => $name])))->concat($this->institutions->pluck('name'))->concat(InstitutionType::plurals())->concat(InstitutionType::options());

        return collect(explode(' · ', $label))->every(fn (string $word) => $known->contains($word));
    }

    private function institutionId(AuditLog $entry): int
    {
        return (int) ($entry->model_type === Institution::class ? $entry->model_id : ($entry->new_values['institution_id'] ?? $entry->old_values['institution_id'] ?? 0));
    }

    private static function typeOf(string $panel): string
    {
        return match ($panel) {
            Sector::HEALTH => InstitutionType::HEALTH,
            Sector::BUSINESS => InstitutionType::BUSINESS,
            default => 'school',
        };
    }
}
