<?php

namespace App\Support;

use App\Models\Body;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * "Which of them?": one deanery, or one type of school, on a page that lists
 * them all.
 *
 * With forty schools "how is this deanery doing" cannot be read off one long
 * list. A page takes its institutions, passes them through apply(), and shows
 * <x-institution-filter :filter="$filter" />; everything it then lists or adds
 * up covers the chosen ones only. The choice travels in the address (?part=
 * and ?kind=), so a link, a print or a download says the same as the screen.
 *
 * It never widens anything: the choices are read from the institutions the
 * page already had, which the body scope chose.
 */
final class InstitutionFilter
{
    /** @var Collection<int, string> body id => name */
    private Collection $parts;

    /** @var Collection<int, string> of these, the ones other parts belong to: body id => name */
    private Collection $above;

    /** @var Collection<string, string> type => label */
    private Collection $kinds;

    private ?int $part = null;

    private ?string $kind = null;

    private int $total = 0;

    private function __construct() {}

    /**
     * @param  Collection<int, \App\Models\Institution>  $institutions  all the page could show
     */
    public static function from(Request $request, Collection $institutions): self
    {
        $filter = new self;
        $filter->total = $institutions->count();

        $ids = $institutions->pluck('body_id')->filter()->unique();
        $bodies = $ids->count() > 1 ? Body::withoutGlobalScopes()->whereIn('id', $ids)->orderBy('name')->get(['id', 'name', 'path']) : collect();
        // One with other parts beneath it is chosen for its own institutions
        // alone. Under its bare name a print of two schools reads as the
        // figures of the whole archdiocese.
        $filter->above = $bodies->filter(fn (Body $body) => $bodies->contains(fn (Body $other) => $other->id !== $body->id && str_starts_with((string) $other->path, (string) $body->path)))->pluck('name', 'id');
        $filter->parts = $bodies->mapWithKeys(fn (Body $body) => [$body->id => $filter->above->has($body->id) ? __('Directly under :name', ['name' => $body->name]) : $body->name]);

        $types = $institutions->pluck('type')->filter()->unique();
        $filter->kinds = $types->count() > 1
            ? $types->mapWithKeys(fn ($type) => [$type => InstitutionType::plurals()[$type] ?? InstitutionType::label($type)])->sort()
            : collect();

        // An address naming a part or a type that is not there shows everything,
        // rather than an empty page that reads as "they sent nothing".
        $part = $request->query('part');
        $kind = $request->query('kind');
        $filter->part = is_scalar($part) && $filter->parts->has((int) $part) ? (int) $part : null;
        $filter->kind = is_string($kind) && $filter->kinds->has($kind) ? $kind : null;

        return $filter;
    }

    /**
     * @template T of Collection
     *
     * @param  T  $institutions
     * @return T
     */
    public function apply(Collection $institutions): Collection
    {
        return $institutions
            ->when($this->part !== null, fn ($all) => $all->where('body_id', $this->part))
            ->when($this->kind !== null, fn ($all) => $all->where('type', $this->kind))
            ->values();
    }

    /** Is there anything to choose between? */
    public function offers(): bool
    {
        return $this->parts->isNotEmpty() || $this->kinds->isNotEmpty();
    }

    public function isOn(): bool
    {
        return $this->part !== null || $this->kind !== null;
    }

    /** What is chosen, in words for a heading or a printed page: "Njinikom · Secondary and high schools". */
    public function label(): ?string
    {
        return $this->isOn()
            ? collect([$this->part !== null ? $this->parts[$this->part] : null, $this->kind !== null ? $this->kinds[$this->kind] : null])->filter()->implode(' · ')
            : null;
    }

    /** The same inside a sentence: "Only the schools directly under Archdiocese of Bamenda." */
    public function inWords(): ?string
    {
        return $this->part !== null && $this->above->has($this->part)
            ? collect([__('the :many directly under :name', institution_words() + ['name' => $this->above[$this->part]]), $this->kind !== null ? $this->kinds[$this->kind] : null])->filter()->implode(' · ')
            : $this->label();
    }

    /** For links that must keep the choice: route('…', ['period' => $p] + $filter->query()). */
    public function query(): array
    {
        return array_filter(['part' => $this->part, 'kind' => $this->kind], fn ($v) => $v !== null);
    }

    public function part(): ?int
    {
        return $this->part;
    }

    public function kind(): ?string
    {
        return $this->kind;
    }

    /** @return Collection<int, string> */
    public function parts(): Collection
    {
        return $this->parts;
    }

    /** @return Collection<string, string> */
    public function kinds(): Collection
    {
        return $this->kinds;
    }

    public function total(): int
    {
        return $this->total;
    }
}
