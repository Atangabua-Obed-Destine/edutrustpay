<?php

namespace App\Http\Controllers\Body;

use App\Http\Controllers\Controller;
use App\Models\Institution;
use Illuminate\Http\Request;

/**
 * Whom to call at a school: the name, the phone number and the e-mail, and
 * nothing else of its set-up. Whoever does the monthly round of calls keeps it
 * right (institution.contact) without the right to change the school or see
 * its keys. The change is recorded like any other (Auditable).
 */
class InstitutionContactController extends Controller
{
    public function update(Request $request, Institution $institution)
    {
        $data = $request->validateWithBag('contact', [
            'contact_name' => ['nullable', 'string', 'max:191'],
            'contact_phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+()\/ .-]*$/'],
            'contact_email' => ['nullable', 'email', 'max:191'],
        ], [
            'contact_phone.regex' => __('Write the phone number with digits only, such as 677 00 00 00.'),
        ], [
            'contact_name' => __('name'), 'contact_phone' => __('phone number'), 'contact_email' => __('e-mail address'),
        ]);

        $institution->update([
            'contact_name' => $data['contact_name'] ?? null,
            'contact_phone' => $data['contact_phone'] ?? null,
            'contact_email' => $data['contact_email'] ?? null,
        ]);

        return redirect()
            ->to(route('body.institutions.show', $institution).'#contact')
            ->with('success', __('Saved whom to call at :name.', ['name' => $institution->name]));
    }
}
