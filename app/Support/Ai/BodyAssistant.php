<?php

namespace App\Support\Ai;

use App\Models\Finding;
use App\Models\Institution;
use App\Models\User;
use App\Services\ComplianceService;
use App\Services\ConsolidationService;
use App\Services\HealthOverviewService;
use App\Services\OverviewService;
use App\Support\BodyContext;
use App\Support\ConsoleMenu;
use App\Support\FigureAggregate;
use App\Support\Sector;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * "Ask about your body": the AI assistant in the activity bubble, PosInnova's
 * BusinessAssistant brought to the console.
 *
 * It answers from the console's own figures only, the ones this person may
 * already see: a compact brief of who reported, the findings to look into,
 * the rules, the health statistics (in the health panel) and the money (with
 * "See the money" only). Institutions are named; people never are. Gemini
 * first, Grok if Gemini cannot answer: the order, keys and limits are the
 * operator's (AiSettings), and a body can have it switched off.
 */
final class BodyAssistant
{
    public const BRIEF_MINUTES = 15;

    /** May this person use the assistant now? On for the platform, a key set, not off for the body, a body's own person. */
    public static function available(?User $user): bool
    {
        try {
            if (! $user || BodyContext::isOperatorAccount()) {
                return false;
            }
            $body = BodyContext::currentBody();

            return $body !== null && ! $body->ai_off && AiSettings::ready();
        } catch (\Throwable) {
            return false;
        }
    }

    /** Questions left today for this person: the smaller of their limit and the body's. */
    public static function left(User $user): int
    {
        $s = AiSettings::all();
        $today = today();
        $mine = DB::table('ai_questions')->where('user_id', $user->id)->where('created_at', '>=', $today)->count();
        $body = DB::table('ai_questions')->where('body_id', BodyContext::current())->where('created_at', '>=', $today)->count();

        return max(0, min($s['per_user_daily'] - $mine, $s['per_body_daily'] - $body));
    }

    // ------------------------------------------------------------------ the brief

    /** The body's figures for the model, as this person may see them; kept a quarter of an hour. */
    public function brief(User $user): array
    {
        $key = 'etp_ai_brief:'.BodyContext::current().':'.Sector::panel().':'.md5(json_encode($user->permissionNames()))
            .':'.app()->getLocale().':'.today()->format('Y-m-d');

        return Cache::remember($key, now()->addMinutes(self::BRIEF_MINUTES), fn () => $this->buildBrief($user));
    }

    private function buildBrief(User $user): array
    {
        $body = BodyContext::currentBody();
        $period = now()->subMonthNoOverflow()->format('Y-m');
        $health = Sector::isHealth();
        $money = $user->can('finance.view');
        $words = institution_words();
        $institutions = Institution::query()->active()->with('capabilities')->orderBy('name')->get();

        $b = ['body' => [
            'name' => $body?->name,
            'kind' => $health ? 'health facilities (Catholic health services)' : 'schools',
            'oversees' => $institutions->count().' '.($health ? 'health facilities' : $words['many']),
            'country' => $body?->country,
            'currency' => 'XAF',
            'today' => today()->format('Y-m-d'),
            'last_complete_month' => $period,
            'person_may_see_money' => $money,
        ]];

        $consolidation = app(ConsolidationService::class);

        // Every institution: has it reported, is it breaking a rule, what to look into.
        try {
            $position = $consolidation->position($institutions, $period);
            $silent = $consolidation->notReporting($institutions);
            $collections = $consolidation->collections($institutions, $period);
            $compliance = $user->can('compliance.view') ? app(ComplianceService::class)->board($institutions) : null;
            $groups = Finding::grouped(Finding::query()->open()->with('institution')->get());
            $ov = app(OverviewService::class)->build($institutions, $period, $position, $collections, $compliance, $groups, $silent);

            $b['headlines'] = array_map(fn ($h) => strip_tags((string) $h->text), $ov->headlines);
            $b['key_figures'] = array_map(fn ($t) => array_filter(['what' => $t->label, 'value' => $t->value, 'note' => $t->hint ? strip_tags((string) $t->hint) : null]), $ov->tiles);
            $b['institutions'] = $ov->rows->map(fn ($row) => array_filter([
                'name' => $row->institution->name,
                'type' => $row->institution->type,
                'report_for_'.$period => trim($row->report->text.($row->report->note ? ' ('.$row->report->note.')' : '')),
                'rules' => $row->rules?->text,
                'open_findings' => $row->issues->count,
                'urgent_findings' => $row->issues->urgent,
                'fees_collected' => $money && $row->collected ? $row->collected->formatted() : null,
                'fees_owed' => $money && $row->owed ? $row->owed->formatted() : null,
            ], fn ($v) => $v !== null && $v !== ''))->values()->all();
            $b['gone_quiet'] = array_map(fn ($r) => [
                'name' => $r->institution->name,
                'never_reported' => (bool) $r->never_reported,
                'days_without_a_report' => $r->never_reported ? null : $r->days_silent,
            ], array_slice($silent, 0, 20));

            $b['findings_to_look_into'] = $groups->take(25)->map(fn ($g) => [
                'title' => $g->latest->title,
                'severity' => $g->severity,
                'institution' => $g->latest->institution?->name,
                'months_seen' => $g->findings->count(),
                'latest_month' => $g->latest->period,
                'why' => Str::limit(strip_tags((string) $g->latest->explanation), 280),
            ])->values()->all();

            if ($money && ! $health) {
                $agg = fn ($a) => $a instanceof FigureAggregate ? ['total' => $a->formatted(), 'from' => $a->coveredCount(), 'of' => $a->total_sources()] : null;
                $b['money_'.$period] = array_filter([
                    'income' => $agg($position['income']),
                    'spending' => $agg($position['expenditure']),
                    'income_less_spending' => $agg($position['surplus']),
                    'cash_at_month_end' => $agg($position['cash_closing']),
                    'fees_collected_so_far' => $agg($collections['collected'] ?? null),
                    'fees_owed' => $agg($collections['receivables'] ?? null),
                    'by_institution' => array_map(fn ($r) => array_filter([
                        'name' => $r->institution->name,
                        'income' => $r->income instanceof FigureAggregate ? $r->income->formatted() : null,
                        'spending' => $r->expenditure instanceof FigureAggregate ? $r->expenditure->formatted() : null,
                        'income_less_spending' => $r->surplus?->formatted(),
                        'cash_at_month_end' => $r->cash_closing?->formatted(),
                        'books_balance' => $r->balanced,
                    ], fn ($v) => $v !== null), $position['rows']),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('AI brief: overview failed', ['error' => $e->getMessage()]);
        }

        // The health panel: patients, births and deaths, disease alerts, medicines, a year month by month.
        if ($health) {
            try {
                $h = app(HealthOverviewService::class)->build($institutions, $period);
                $b['health_'.$period] = [
                    'facilities_reported' => $h->reported.' of '.$h->expected,
                    'not_reported' => $h->missing->pluck('name')->all(),
                    'totals' => $h->totals,
                    'bed_occupancy_pct' => $h->occupancy,
                    'disease_alerts' => $h->alerts->take(15)->map(fn ($a) => ['facility' => $a->institution?->name, 'disease' => $a->disease, 'cases' => $a->cases, 'cases_month_before' => $a->last_month])->all(),
                    'medicines_out_of_stock' => $h->stockouts->take(15)->map(fn ($s) => ['facility' => $s->institution?->name, 'medicine' => $s->drug, 'months_running' => $s->months])->all(),
                    'statistics_forms' => $h->statistics->map(fn ($r) => ['form' => $r->dataset->name, 'complete' => $r->completeness['complete'], 'partial' => $r->completeness['partial'], 'missing' => $r->completeness['missing']])->all(),
                ];
                $b['health_last_12_months'] = collect($h->trends)->map(fn ($months) => array_map(fn ($m) => [$m['period'], $m['value'] === null ? null : (int) $m['value'], $m['from']], $months))->all();
                $b['health_last_12_months_format'] = '[month, total, facilities it comes from]';
            } catch (\Throwable $e) {
                Log::warning('AI brief: health failed', ['error' => $e->getMessage()]);
            }
        }

        return $b;
    }

    // ------------------------------------------------------------------ asking

    /** @return array<string, array{0: string, 1: string}> key => [name, url], the pages this person may open */
    public static function pages(): array
    {
        $out = [];
        foreach (ConsoleMenu::groups() as $group) {
            foreach ($group['items'] as $item) {
                $out[Str::slug($item['label'])] = [$item['label'], $item['url']];
            }
        }

        return $out;
    }

    private function system(string $bodyName, string $lang, bool $money, array $pages): string
    {
        $catalog = implode("\n", array_map(fn ($k, $p) => $k.': '.$p[0], array_keys($pages), $pages));

        return 'You are the adviser built into '.platform_name().', the oversight console of "'.$bodyName.'". '
            .'Each of its institutions (schools or health facilities) has its own management system, which sends the console a report every month (some every day). '
            .'The console compares those reports with the body\'s own rules and raises findings to look into. It never holds money and never writes into an institution\'s system. '
            .'You help the body\'s people understand how their institutions are doing and what to do next.'."\n\n"
            ."PAGES (key: name) this person may open:\n".$catalog."\n\n"
            ."Rules:\n"
            ."0. Know the body: read body in BODY DATA and adapt (health facilities and schools are run differently). For \"how do I…\" or \"where is…\" questions, answer with the page to open.\n"
            ."1. Use ONLY the facts in BODY DATA, PAGE and PAGES. Never invent a figure, an institution, a page or a trend. If they do not hold the answer, say so in one sentence and name the page to open.\n"
            ."1b. PAGE is what the person is looking at now: \"this\", \"here\", \"these figures\" mean that page. CONVERSATION is what was said before: answer follow-ups in that light.\n"
            ."2. Answer first, in plain words, then give at most 3 concrete actions (which institution to call, what to ask, which page to open). Mention the numbers that matter (amounts in XAF, months, how many institutions).\n"
            ."3. Be short: under 150 words unless the person asks for detail. No jargon. Write in ".($lang === 'fr' ? 'French' : 'English').".\n"
            ."4. An institution that has not reported is missing, never zero. When a total comes from only some institutions, say from how many.\n"
            ."5. Findings are things to look into, not proof of wrongdoing: put them as questions to ask the institution.\n"
            .($money ? '' : "6. This person may not see money figures: if asked about money, say it needs the \"See the money\" permission from their administrator.\n")
            ."7. Never give medical, legal or tax-filing advice.\n"
            .'Reply with JSON only: {"answer": "text (you may use **bold** and lines starting with \'- \' for lists)", "pages": [up to 3 keys from PAGES], "follow_up": [up to 3 short questions the person may ask next, in the same language]}';
    }

    /**
     * Ask a question. Returns ['ok' => bool, 'html' => answer, 'text' => answer, 'links' => [[name, url]], 'follow_up' => [], 'left' => n, 'error' => code].
     *
     * @param  list<array{q: string, a: string}>  $history  the last exchanges, for follow-ups
     */
    public function ask(User $user, string $question, ?string $page = null, ?string $url = null, array $history = []): array
    {
        $question = trim(mb_substr(strip_tags($question), 0, 600));
        if ($question === '') {
            return ['ok' => false, 'error' => 'empty'];
        }
        if (! self::available($user)) {
            return ['ok' => false, 'error' => 'off'];
        }
        if (self::left($user) <= 0) {
            return ['ok' => false, 'error' => 'limit', 'left' => 0];
        }

        $body = BodyContext::currentBody();
        $lang = app()->getLocale() === 'fr' ? 'fr' : 'en';
        $pages = self::pages();

        $msg = "BODY DATA (JSON):\n".json_encode($this->brief($user), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($page || $url) {
            $msg .= "\n\nPAGE (JSON): ".json_encode(array_filter(['title' => $page, 'address' => $url]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $history = array_slice(array_values(array_filter($history, fn ($h) => ! empty($h['q']) && ! empty($h['a']))), -3);
        if ($history) {
            $msg .= "\n\nCONVERSATION SO FAR:";
            foreach ($history as $h) {
                $msg .= "\nQ: ".mb_substr(strip_tags((string) $h['q']), 0, 300)."\nA: ".mb_substr(strip_tags((string) $h['a']), 0, 700);
            }
        }
        $msg .= "\n\nQUESTION: ".$question;

        $system = $this->system((string) $body?->name, $lang, $user->can('finance.view'), $pages);
        $row = ['body_id' => BodyContext::current() ?: null, 'user_id' => $user->id, 'page' => $page ? mb_substr($page, 0, 80) : null, 'question' => $question,
            'created_at' => now(), 'updated_at' => now()];
        $errors = [];

        foreach (AiSettings::all()['providers'] as $p) {
            if (! $p['enabled'] || $p['key'] === '' || Cache::has('etp_ai_rest_'.$p['name'])) {
                continue;
            }
            $t = microtime(true);
            try {
                $out = self::parse(AiSettings::client($p['name'])->complete($system, $msg, $p['key'], $p['model']));
                DB::table('ai_questions')->insert($row + ['answer' => $out['answer'], 'provider' => $p['name'], 'model' => $p['model'],
                    'ms' => (int) ((microtime(true) - $t) * 1000), 'ok' => true]);
                $links = [];
                foreach (array_slice($out['pages'], 0, 3) as $k) {
                    if (isset($pages[$k])) {
                        $links[] = $pages[$k];
                    }
                }

                return ['ok' => true, 'html' => self::html($out['answer']), 'text' => $out['answer'], 'links' => $links,
                    'follow_up' => array_slice($out['follow_up'], 0, 3), 'left' => self::left($user), 'provider' => $p['name']];
            } catch (ProviderUnavailable $e) {
                $errors[] = $e->getMessage();
                Cache::put('etp_ai_rest_'.$p['name'], true, min(600, max(30, $e->retryAfter)));
            } catch (\Throwable $e) {
                $errors[] = $p['label'].': '.$e->getMessage();
            }
        }

        DB::table('ai_questions')->insert($row + ['ok' => false, 'error' => mb_substr(implode(' | ', $errors) ?: 'no service available', 0, 255)]);

        return ['ok' => false, 'error' => 'busy', 'left' => self::left($user)];
    }

    /** The model's JSON (or plain text) as answer, pages, follow-up. */
    public static function parse(string $text): array
    {
        $t = trim($text);
        $t = (string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $t);
        $j = json_decode($t, true);
        if (! is_array($j) && preg_match('/\{.*\}/s', $t, $m)) {
            $j = json_decode($m[0], true);
        }
        if (! is_array($j) || ! isset($j['answer'])) {
            return ['answer' => $t, 'pages' => [], 'follow_up' => []];
        }

        return [
            'answer' => (string) $j['answer'],
            'pages' => array_values(array_filter((array) ($j['pages'] ?? $j['reports'] ?? []), 'is_string')),
            'follow_up' => array_values(array_filter(array_map(fn ($x) => is_string($x) ? mb_substr(trim($x), 0, 120) : null, (array) ($j['follow_up'] ?? [])))),
        ];
    }

    /** The answer as safe HTML: **bold**, "- " lists, paragraphs. Everything else is escaped. */
    public static function html(string $answer): string
    {
        $out = '';
        $inList = false;
        foreach (preg_split('/\r?\n/', e($answer)) as $l) {
            $l = (string) preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $l);
            if (preg_match('/^\s*(?:[-*•]|\d+[.)])\s+(.*)$/u', $l, $m)) {
                if (! $inList) {
                    $out .= '<ul>';
                    $inList = true;
                }
                $out .= '<li>'.$m[1].'</li>';

                continue;
            }
            if ($inList) {
                $out .= '</ul>';
                $inList = false;
            }
            if (trim($l) !== '') {
                $out .= '<p>'.$l.'</p>';
            }
        }

        return $out.($inList ? '</ul>' : '');
    }
}
