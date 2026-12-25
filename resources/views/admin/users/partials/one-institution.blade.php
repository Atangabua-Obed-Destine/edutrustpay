{{-- Holding a person to one school, whatever their roles (User::seesOneInstitution). --}}
@php $words = request()->routeIs('admin.*') ? institution_words_for(null) : institution_words(); @endphp
<x-card :title="__('One :one only, or all of them', $words)"
        :subtitle="__('Choose :a_one here and this person sees that :one and nothing of the others, whatever their roles. Leave it empty for someone who looks after all of them.', $words)">
    <x-field name="institution_id" :label="__('Sees only')"
             :hint="__('An Institution Liaison must have one. A person who sees only one cannot add :many or people, change roles or set rules, because those are for all of them.', $words)">
        <x-select name="institution_id" :selected="$user->institution_id" :placeholder="__('— all of them —')"
                  :options="$institutions->mapWithKeys(fn ($i) => [$i->id => $oneBody ? $i->name : $i->name . ' (' . $i->body?->name . ')'])->all()" />
    </x-field>
</x-card>
