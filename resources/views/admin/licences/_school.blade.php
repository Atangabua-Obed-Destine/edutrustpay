{{-- What is written down of a school that belongs to no body. $school: null for a new one. --}}
<x-field name="school" :label="__('Name of the school')" required><x-input name="school" required maxlength="191" :value="$school?->name" /></x-field>
<x-field name="town" :label="__('Town')"><x-input name="town" maxlength="100" :value="$school?->town" /></x-field>
<x-field name="phone" :label="__('Telephone')" :hint="__('The code is sent to this number on WhatsApp.')"><x-input name="phone" type="tel" maxlength="30" :value="$school?->phone" /></x-field>
<x-field name="contact" :label="__('Whom to ask for')"><x-input name="contact" maxlength="150" :value="$school?->contact" /></x-field>
<x-field name="levels" :label="__('Levels')">
    <select name="levels" id="levels" class="w-full rounded border border-rule-strong bg-surface px-3 py-2 text-sm text-ink">
        @foreach (['both' => __('Primary and secondary'), 'primary' => __('Nursery and primary'), 'secondary' => __('Secondary and high school')] as $level => $says)
            <option value="{{ $level }}" @selected(old('levels', $school?->levels ?? 'both') === $level)>{{ $says }}</option>
        @endforeach
    </select>
</x-field>
