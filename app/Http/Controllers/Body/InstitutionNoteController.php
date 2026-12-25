<?php

namespace App\Http\Controllers\Body;

use App\Http\Controllers\Controller;
use App\Models\Institution;
use App\Models\InstitutionNote;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InstitutionNoteController extends Controller
{
    public function store(Request $request, Institution $institution)
    {
        self::write($request, $institution, $request->validate(self::rules(), self::messages()));

        return redirect()
            ->to(route('body.institutions.show', $institution).'#notes')
            ->with('success', __('Note saved.'));
    }

    /** What a note must carry, wherever it is written from. */
    public static function rules(): array
    {
        return [
            'kind' => ['required', Rule::in(array_keys(InstitutionNote::KINDS))],
            'noted_on' => ['required', 'date', 'before_or_equal:'.local_today()->format('Y-m-d')],
            'body' => ['required', 'string', 'min:3', 'max:5000'],
        ];
    }

    /** What is said when one of them is not right. @return array<string, string> */
    public static function messages(): array
    {
        return ['noted_on.before_or_equal' => __('The date cannot be in the future.')];
    }

    /** @param  array<string, mixed>  $data  as validated by rules() */
    public static function write(Request $request, Institution $institution, array $data): InstitutionNote
    {
        return InstitutionNote::create([
            'kind' => $data['kind'],
            'noted_on' => $data['noted_on'],
            'body' => $data['body'],
            'body_id' => $institution->body_id,
            'institution_id' => $institution->id,
            'user_id' => $request->user()->id,
        ]);
    }
}
