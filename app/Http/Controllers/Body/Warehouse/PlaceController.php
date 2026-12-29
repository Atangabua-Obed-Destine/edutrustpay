<?php

namespace App\Http\Controllers\Body\Warehouse;

use App\Http\Controllers\Controller;
use App\Http\Requests\InstitutionRequest;
use App\Models\Institution;
use App\Services\Warehouse\Here;
use App\Services\Warehouse\Owner;
use App\Support\InstitutionType;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The warehouse as a place: adding one to the owner's business, and its name,
 * its town and whom to call. It has nothing else to set up, for no system
 * connects to it.
 */
class PlaceController extends Controller
{
    /** The menu's way in: the first warehouse this person may open, else what to do about there being none. */
    public function index(Request $request)
    {
        abort_unless($owner = Owner::current(), 404);
        if ($first = $owner->warehousesFor($request->user())->first()) {
            return redirect()->route('body.warehouse.home', $first);
        }

        return $request->user()->can('institution.create') ? redirect()->route('body.warehouse.create') : view('body.business.nothing-to-open');
    }

    public function create()
    {
        abort_unless($owner = Owner::current(), 404);

        return view('body.warehouse.place', ['place' => new Institution, 'owner' => $owner]);
    }

    public function store(Request $request)
    {
        abort_unless($owner = Owner::current(), 404);
        $data = $this->said($request, $owner, null);

        // The same form sent twice makes one warehouse.
        $place = Institution::withoutBodyScope()->where('uuid', $data['id'])->first();
        abort_if($place && ! $owner->warehouses()->contains('id', $place->id), 404);
        $place ??= Institution::create(collect($data)->except('id')->all() + [
            'uuid' => $data['id'], 'body_id' => $owner->root->id, 'type' => InstitutionType::BUSINESS,
            'system' => Institution::CONSOLE, 'warehouse_since' => now(), 'is_active' => true,
        ]);

        return redirect()->route('body.warehouse.home', $place)->with('success', __(':name was added. The steps below fill it.', ['name' => $place->name]));
    }

    public function edit(Here $here)
    {
        return view('body.warehouse.place', ['place' => $here->warehouse, 'owner' => $here->owner]);
    }

    public function update(Request $request, Here $here)
    {
        $here->warehouse->update(collect($this->said($request, $here->owner, $here->warehouse))->except('id')->all());

        return redirect($here->url('home'))->with('success', __('Saved.'));
    }

    /** @return array<string, ?string> */
    private function said(Request $request, Owner $owner, ?Institution $place): array
    {
        return $request->validate([
            'id' => [$place ? 'nullable' : 'required', 'uuid'],
            'name' => ['required', 'string', 'max:191', function (string $a, $value, \Closure $fail) use ($request, $owner, $place) {
                // Sent a second time, the first one has the name.
                $same = $place ?? $owner->warehouses()->firstWhere('uuid', strtolower((string) $request->input('id')));
                if ($why = InstitutionRequest::nameTaken((string) $value, $owner->root, InstitutionType::BUSINESS, Str::squish((string) $request->input('city')), $same)) {
                    $fail($why);
                }
            }],
            'city' => ['nullable', 'string', 'max:100'],
            'contact_name' => ['nullable', 'string', 'max:191'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
            'contact_email' => ['nullable', 'email', 'max:191'],
        ], [], ['contact_name' => __('name'), 'contact_phone' => __('phone'), 'contact_email' => __('email')]);
    }
}
