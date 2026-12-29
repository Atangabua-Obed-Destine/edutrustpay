<?php

namespace App\Http\Requests;

use App\Models\Body;
use App\Models\Institution;
use App\Support\BodyContext;
use EdutrustPay\Contract\ContractVersion;
use EdutrustPay\Contract\Shop;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class InstitutionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can($this->route('institution') ? 'institution.update' : 'institution.create') ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $institution = $this->route('institution');

        return [
            // Never into a body this person cannot see.
            'body_id' => ['required', Rule::in(self::bodyIds($this))],
            'name' => ['required', 'string', 'max:191', fn (string $attribute, $value, \Closure $fail) => $this->tellApart((string) $value, $fail)],
            'slug' => ['nullable', 'string', 'max:191', 'alpha_dash', Rule::unique('institutions', 'slug')->ignore($institution?->id)],

            // The type decides the edition, and the edition decides which
            // capabilities are even applicable — a business has no enrolment.
            'type' => ['required', Rule::in(\App\Support\InstitutionType::all()), function (string $attribute, $value, \Closure $fail) {
                // A health service holds health facilities, a school board schools: never a mix-up.
                $body = \App\Models\Body::find($this->input('body_id'));
                $sector = \App\Support\Sector::ofBody($body);

                if ($body && ! in_array($value, \App\Support\Sector::types($sector), true)) {
                    $fail(__(':body manages :what, so it cannot hold this type of institution. Change what the body manages first if this is right.', ['body' => $body->name, 'what' => mb_strtolower(\App\Support\Sector::options()[$sector])]));
                }
            }],
            // A shop, or the warehouse that sends goods to the owner's shops (contract 1.12).
            'place' => ['nullable', Rule::in(Shop::ROLES), function (string $attribute, $value, \Closure $fail) {
                if ($value === Shop::WAREHOUSE && ($this->input('type') !== \App\Support\InstitutionType::BUSINESS
                    || \App\Support\Sector::ofBody(Body::find($this->input('body_id'))) !== \App\Support\Sector::BUSINESS)) {
                    $fail(__('Only a business can have a warehouse beside its branches.'));
                }
            }],
            'system' => ['required', Rule::in(['edutrustshsm', 'paxhitestbed', 'posinnova'])],

            'endpoint' => ['nullable', 'url', 'max:191'],
            'connectivity_mode' => ['required', Rule::in(['push', 'tunnel'])],
            // A version this server cannot read is not a staged rollout, it is a
            // typo that goes unnoticed until the institution's reports bounce.
            'contract_version' => ['required', Rule::in(ContractVersion::SUPPORTED)],
            'city' => ['nullable', 'string', 'max:100'],
            'dhis2_code' => ['nullable', 'string', 'max:64'],
            'contact_name' => ['nullable', 'string', 'max:191'],
            'contact_email' => ['nullable', 'email', 'max:191'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
            'not_reporting_days' => ['nullable', 'integer', 'between:1,365'],
            // Nullable means "inherit the body's"; the form says so.
            'fiscal_year_start_month' => ['nullable', 'integer', 'between:1,12'],
            'live_from' => ['nullable', 'date'],
            'is_active' => ['boolean'],
        ];
    }

    /**
     * What to save. A warehouse is kept as the moment it became one, which a
     * later change of its name or contact leaves as it is. Without the field
     * (a form that does not show it) nothing changes; a person held to one
     * place does not decide what it is, for a warehouse reads what the others sell.
     *
     * @return array<string, mixed>
     */
    public function fields(): array
    {
        $fields = Arr::except($this->validated(), 'place');
        $institution = $this->route('institution');

        if ($fields['type'] !== \App\Support\InstitutionType::BUSINESS) {
            $fields['warehouse_since'] = null;
        } elseif ($this->filled('place') && ! $this->user()->seesOneInstitution()) {
            $fields['warehouse_since'] = $this->input('place') === Shop::WAREHOUSE
                ? ($institution instanceof Institution && $institution->warehouse_since ? $institution->warehouse_since : now())
                : null;
        }

        return $fields;
    }

    /**
     * Where this person may put an institution: this body and the ones inside
     * it. A person held to one school does not decide which part it is in.
     *
     * @return array<int, int>
     */
    public static function bodyIds(Request $request): array
    {
        $institution = $request->route('institution');

        return $request->user()?->seesOneInstitution() && $institution instanceof Institution
            ? [(int) $institution->body_id]
            : BodyContext::accessibleIds();
    }

    /**
     * Two schools of one name cannot be told apart in a list, a total or a
     * question, so a new name (or a new spelling of the old one) has to differ
     * from every other in the whole body, not only in this part of it. Capital
     * letters, accents, spaces and full stops do not make a different name.
     * A school that already shares its name is left alone until it is renamed,
     * and a hospital may share one with a school: they are never listed together.
     */
    private function tellApart(string $name, \Closure $fail): void
    {
        $plain = fn (string $text) => preg_replace('/[^a-z0-9]+/', '', Str::lower(Str::ascii($text)));
        $institution = $this->route('institution');
        $type = (string) $this->input('type');
        // Only for a body this person may see: the answer names a school in it.
        $body = in_array((string) $this->input('body_id'), array_map('strval', self::bodyIds($this)), true)
            ? Body::withoutGlobalScopes()->find((int) $this->input('body_id'))
            : null;

        if (! $body || $plain($name) === '' || ($institution && $plain($institution->name) === $plain($name))) {
            return;
        }

        $whole = Body::withoutGlobalScopes()->find($body->pathIds()[0] ?? $body->id) ?? $body;
        $taken = Institution::withoutBodyScope()
            ->whereIn('body_id', Body::withoutGlobalScopes()->where('path', 'like', $whole->path.'%')->select('id'))
            ->when($institution, fn ($q) => $q->whereKeyNot($institution->id))
            ->get(['name', 'type'])
            ->first(fn (Institution $other) => institution_words_for($other->type) === institution_words_for($type) && $plain($other->name) === $plain($name));

        if ($taken === null) {
            return;
        }

        $words = institution_words_for($type) + ['name' => $taken->name, 'body' => $whole->name];
        $town = Str::squish((string) $this->input('city'));

        $fail($town !== ''
            ? __('There is already :a_one called :name in :body. Add the town so that the two can be told apart, for example: :example.', $words + ['example' => $name.', '.$town])
            : __('There is already :a_one called :name in :body. Add the town to the name so that the two can be told apart.', $words));
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'body_id' => __('body'),
            'not_reporting_days' => __('silence threshold'),
            'fiscal_year_start_month' => __('fiscal year start'),
            'connectivity_mode' => __('connectivity'),
            'place' => __('branch or warehouse'),
        ];
    }
}
