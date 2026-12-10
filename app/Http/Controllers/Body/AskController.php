<?php

namespace App\Http\Controllers\Body;

use App\Http\Controllers\Controller;
use App\Support\Ai\BodyAssistant;
use Illuminate\Http\Request;

/** A question asked from the activity bubble's "Ask about your body" (BodyAssistant). */
class AskController extends Controller
{
    public function __invoke(Request $request, BodyAssistant $assistant)
    {
        $history = array_slice(array_values(array_filter(array_map(
            fn ($h) => is_array($h) ? ['q' => (string) ($h['q'] ?? ''), 'a' => (string) ($h['a'] ?? '')] : null,
            (array) $request->input('history', [])
        ))), -3);

        $r = $assistant->ask(
            $request->user(),
            (string) $request->input('question'),
            mb_substr((string) $request->input('page'), 0, 80) ?: null,
            mb_substr((string) $request->input('url'), 0, 300) ?: null,
            $history
        );

        if (! $r['ok']) {
            $r['message'] = match ($r['error'] ?? 'busy') {
                'empty' => __('Type a question first.'),
                'off' => __('The AI assistant is not available for this body.'),
                'limit' => __('The questions of today are used up. Come back tomorrow.'),
                default => __('The AI service is busy or unreachable. Try again in a minute.'),
            };
        }

        return response()->json($r)->header('Cache-Control', 'no-store');
    }
}
