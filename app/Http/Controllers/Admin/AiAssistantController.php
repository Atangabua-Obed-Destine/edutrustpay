<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\Ai\AiSettings;
use App\Support\Ai\BodyAssistant;
use App\Support\Ai\ProviderUnavailable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The operator's screen for the AI assistant, as PosInnova's superadmin one:
 * on or off, the services (Gemini, Grok) with their keys, models and order,
 * the daily limits, a test of each service, and the usage.
 */
class AiAssistantController extends Controller
{
    public function settings()
    {
        // By the clock in Cameroon, as the daily limits are.
        $today = now(config('platform.timezone'))->startOfDay();
        $usage = [
            'today' => DB::table('ai_questions')->where('created_at', '>=', $today->copy()->utc())->count(),
            'today_ok' => DB::table('ai_questions')->where('created_at', '>=', $today->copy()->utc())->where('ok', true)->count(),
            'month' => DB::table('ai_questions')->where('created_at', '>=', $today->copy()->startOfMonth()->utc())->count(),
            'by_body' => DB::table('ai_questions as q')->leftJoin('bodies as b', 'b.id', '=', 'q.body_id')
                ->where('q.created_at', '>=', $today->copy()->subDays(29)->utc())->groupBy('q.body_id', 'b.name')
                ->selectRaw('b.name, COUNT(*) as n, SUM(CASE WHEN q.ok THEN 1 ELSE 0 END) as ok')->orderByDesc('n')->limit(10)->get(),
            'by_provider' => DB::table('ai_questions')->where('created_at', '>=', $today->copy()->subDays(29)->utc())->where('ok', true)->groupBy('provider')
                ->selectRaw('provider, COUNT(*) as n, ROUND(AVG(ms)) as ms')->get(),
            'errors' => DB::table('ai_questions')->where('ok', false)->orderByDesc('id')->limit(8)->get(['created_at', 'error']),
        ];

        return view('admin.ai.settings', ['s' => AiSettings::all(), 'usage' => $usage]);
    }

    public function save(Request $request)
    {
        $request->validate([
            'per_user_daily' => ['required', 'integer', 'min:1', 'max:500'],
            'per_body_daily' => ['required', 'integer', 'min:5', 'max:10000'],
            'first' => ['required', 'in:'.implode(',', array_keys(AiSettings::PROVIDERS))],
            '*_model' => ['nullable', 'string', 'max:60', 'regex:/^[A-Za-z0-9._\-]*$/'],
            '*_key' => ['nullable', 'string', 'max:300'],
        ]);

        AiSettings::set('enabled', $request->boolean('enabled') ? 1 : 0);
        AiSettings::set('per_user_daily', (int) $request->input('per_user_daily'));
        AiSettings::set('per_body_daily', (int) $request->input('per_body_daily'));
        AiSettings::set('order', $request->input('first') === 'grok' ? 'grok,gemini' : 'gemini,grok');

        $changed = [];
        foreach (array_keys(AiSettings::PROVIDERS) as $name) {
            AiSettings::set($name.'_enabled', $request->boolean($name.'_enabled') ? 1 : 0);
            AiSettings::set($name.'_model', trim((string) $request->input($name.'_model')));
            $key = trim((string) $request->input($name.'_key'));
            if ($request->boolean($name.'_key_clear')) {
                AiSettings::setKey($name, '');
                $changed[] = $name.' key removed';
            } elseif ($key !== '') {
                AiSettings::setKey($name, $key);
                $changed[] = $name.' key replaced';
            }
        }

        // What changed, never the key itself.
        AuditLog::log('ai.settings_changed', null, null, null, ['enabled' => $request->boolean('enabled'), 'first' => $request->input('first'), 'keys' => $changed]);

        return redirect()->route('admin.ai.settings')->with('success', __('AI assistant settings saved.'));
    }

    /** Ask one service to say OK: proves the key and the model. */
    public function test(Request $request)
    {
        $name = $request->input('provider') === 'grok' ? 'grok' : 'gemini';
        $p = collect(AiSettings::all()['providers'])->firstWhere('name', $name);
        $t = microtime(true);
        try {
            $out = BodyAssistant::parse(AiSettings::client($name)->complete('Reply with JSON only: {"answer": "OK"}', 'Say OK.', $p['key'], $p['model']));

            return response()->json(['ok' => true, 'msg' => __(':service answered in :ms ms (":answer").', [
                'service' => $p['label'], 'ms' => (int) ((microtime(true) - $t) * 1000), 'answer' => mb_substr($out['answer'], 0, 40),
            ])]);
        } catch (ProviderUnavailable $e) {
            return response()->json(['ok' => false, 'msg' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'msg' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }
}
