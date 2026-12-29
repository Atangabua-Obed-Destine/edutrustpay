<?php

namespace App\Services;

use App\Models\Finding;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Models\BranchMove;
use App\Models\User;
use App\Services\Warehouse\Here;
use App\Services\Warehouse\Owner;
use App\Support\ReportingState;
use App\Support\Sector;
use EdutrustPay\Contract\Move;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * What the activity bubble shows a body's person, in three groups:
 *
 *   now         open questions that need action, one line for each institution
 *               and kind, as the Overview counts them: a maternal death, a
 *               notifiable disease, a cash shortfall (one already asked about
 *               waits quietly until its reply is late);
 *   unfinished  follow-ups given to this person or overdue, other replies that
 *               did not come by the day expected, institutions gone quiet, and
 *               those with a month missing;
 *   progress    reports that came in today.
 *
 * Every query goes through the body scope, so a person sees their body's
 * institutions only, in the panel they are in, and money alerts only with
 * "See the money". Each line has a stable id, so the page can tell a new
 * alert from one it has already shown.
 *
 * A list longer than MAX_PER_GROUP is cut, and its last line then says how
 * many more there are and leads to them. The counts are of all of them, so
 * the number on the bubble is the true one.
 */
class ActivityService
{
    public const MAX_PER_GROUP = 8;

    public function __construct(private ConsolidationService $consolidation, private WaitingService $waiting) {}

    /**
     * @return array{items: list<array<string, mixed>>, needs: int, total: int, silent: int, poll: int, at: string}
     */
    public function for(User $user): array
    {
        $items = [];
        $needs = 0;
        $quiet = 0;
        $serious = collect();

        if ($user->can('finding.view')) {
            $serious = Finding::needingAction();
            $needs = $serious->count();
            $shown = $serious->take(self::MAX_PER_GROUP);

            // Their months, without the long texts.
            $months = $shown->isEmpty() ? collect() : Finding::query()->open()
                ->whereIn('institution_id', $shown->pluck('institution_id')->unique())->whereIn('rule', $shown->pluck('rule')->unique())
                ->with('institution:id,name')
                ->orderByDesc('period')->orderByDesc('id')
                ->get(['id', 'body_id', 'institution_id', 'period', 'rule', 'severity', 'title', 'status', 'awaiting_reply', 'asked_who', 'asked_at', 'reply_by', 'last_seen_at', 'occurrences'])
                ->groupBy(fn (Finding $f) => $f->institution_id.'|'.$f->rule);

            foreach ($shown as $question) {
                $open = $months->get($question->institution_id.'|'.$question->rule);

                if ($open === null) {
                    continue; // Answered this very moment.
                }

                // No reply by the day it was expected: that is what to act on. Else its latest month.
                $late = $question->overdue ? $open->filter(fn (Finding $f) => $f->isReplyOverdue())->sortBy('reply_by')->first() : null;
                $finding = $late ?? $open->first();
                $name = $finding->institution?->name ?? '';

                $items[] = [
                    'id' => 'finding:'.$finding->id.':'.$finding->occurrences,
                    'group' => 'now',
                    'tone' => $question->severity === 'critical' ? 'critical' : 'serious',
                    'title' => $late ? __('No reply yet: :name', ['name' => $name]) : $finding->title,
                    'text' => implode(' · ', array_filter($late
                        ? [$finding->kindLabel(), $finding->askedLine()]
                        : [$name, Finding::severityLabel($question->severity), $question->months > 1 && $finding->period ? __(':count months', ['count' => $question->months]) : null])),
                    'at' => optional($finding->last_seen_at)->toIso8601String(),
                    'url' => route('body.findings.show', $finding),
                    'action' => __('See'),
                    'icon' => self::findingIcon((string) $finding->rule),
                    'color' => $question->severity === 'critical' ? '#d92d20' : '#dc6803',
                    'peek' => __('Needs you now'),
                ];
            }

            $items[] = $this->more('now', 'findings', $needs - self::MAX_PER_GROUP, __(':n more under To look into'), route('body.findings.index'));
        }

        // A business body: what to look into in its branches, from what they send each day.
        if ($user->can('institution.view') && Sector::isBusiness()) {
            $urgent = array_values(array_filter(app(BusinessService::class)->checks(7, $user->can('finance.view')), fn ($c) => $c['level'] === 'high'));
            $needs += count($urgent);
            foreach (array_slice($urgent, 0, self::MAX_PER_GROUP) as $i => $c) {
                $items[] = [
                    'id' => 'shop:'.md5($c['shop'].$c['what'].$c['date']),
                    'group' => 'now',
                    'tone' => 'critical',
                    'title' => $c['what'].' · '.$c['shop'],
                    'text' => $c['detail'],
                    'at' => null,
                    'url' => route('body.business.checks'),
                    'action' => __('See'),
                    'icon' => 'alert-triangle',
                    'color' => '#d92d20',
                    'snooze' => true,
                ];
            }
            $items[] = $this->more('now', 'shops', count($urgent) - self::MAX_PER_GROUP, __(':n more to look into'), route('body.business.checks'));
        }

        // What waits in the warehouse this person runs.
        foreach (Sector::isBusiness() ? (Owner::current()?->warehousesFor($user) ?? []) : [] as $w) {
            foreach ($this->warehouse($w, $user) as [$id, $title, $show, $icon, $late]) {
                $needs++;
                $items[] = [
                    'id' => 'warehouse:'.$w->id.':'.$id, 'group' => 'now', 'tone' => $late ? 'serious' : 'warning', 'title' => $title, 'text' => $w->name, 'at' => null,
                    'url' => $show === 'suppliers' ? route('body.warehouse.suppliers', $w) : route('body.warehouse.moves', ['warehouse' => $w, 'show' => $show]),
                    'action' => __('Open'), 'icon' => $icon, 'color' => $late ? '#d92d20' : '#dc6803', 'snooze' => true,
                ];
            }
        }

        if ($user->can('institution.view') && ! Sector::isBusiness()) {
            $institutions = Institution::query()->reporting()->active()->orderBy('name')->get();
            $isHealth = Sector::isHealth();

            // Work given to this person by name, before what concerns everybody.
            // A late reply that needs action is in the first group already.
            $counted = $serious->mapWithKeys(fn ($q) => [$q->institution_id.'|'.$q->rule => true]);
            $waiting = $this->waiting->for($user)->reject(fn ($line) => $counted->has($line->question ?? ''))->values();
            foreach ($waiting->take(self::MAX_PER_GROUP) as $line) {
                $items[] = [
                    'id' => $line->id,
                    'group' => 'unfinished',
                    'tone' => $line->overdue ? 'serious' : 'warning',
                    'title' => $line->title,
                    'text' => $line->text,
                    'at' => null,
                    'url' => $line->url,
                    'action' => __('Open'),
                    'icon' => 'list-check',
                    'color' => $line->overdue ? '#d92d20' : '#dc6803',
                    'snooze' => true,
                ];
            }

            // Those cut off, by the page that has them.
            [$cases, $replies] = $waiting->skip(self::MAX_PER_GROUP)->partition(fn ($line) => str_starts_with($line->id, 'case:'));
            $items[] = $this->more('unfinished', 'cases', $cases->count(), __(':n more follow-ups, at the foot of Compliance'), route('body.compliance.index'));
            $items[] = $this->more('unfinished', 'replies', $replies->count(), __(':n more with no reply yet, under To look into'), route('body.findings.index', ['status' => 'waiting']));

            // Judged as on the list of institutions and the Overview: the same months, the same words.
            $states = ReportingState::forMany($institutions);

            // Gone quiet: a month missing and past the body's silence threshold, or never reported.
            $silent = $this->consolidation->notReporting($institutions, $states);
            $quiet = count($silent);
            foreach (array_slice($silent, 0, self::MAX_PER_GROUP) as $row) {
                $items[] = [
                    'id' => 'silent:'.$row->institution->id,
                    'group' => 'unfinished',
                    'tone' => 'warning',
                    'title' => $row->institution->name,
                    'text' => $row->never_reported
                        ? __('Has never sent a report.')
                        : Str::ucfirst($states[$row->institution->id]->text).'. '.trans_choice('{0}No report received.|{1}No report for 1 day.|[2,*]No report for :count days.', (int) $row->days_silent, ['count' => (int) $row->days_silent]),
                    'at' => null,
                    'url' => route('body.institutions.show', $row->institution),
                    'action' => __('See'),
                    'icon' => 'clock',
                    'color' => '#dc6803',
                    // Put off until tomorrow on this device ("Later").
                    'snooze' => true,
                ];
            }
            $items[] = $this->more('unfinished', 'silent', $quiet - self::MAX_PER_GROUP, __(':n more without a report for a long time'), route('body.institutions.index'));

            // Whoever has a month missing, or sent one only in part. In the first
            // days of a month the one just finished is not asked for yet.
            $last = ReportingState::lastDueMonth();
            $owing = $institutions->filter(fn ($i) => ! in_array($states[$i->id]->key, [ReportingState::OFF, ReportingState::NOT_LIVE], true))->values();
            $missing = $owing->filter(fn ($i) => $states[$i->id]->needsACall())->values();

            if ($missing->isNotEmpty()) {
                $words = ['n' => $missing->count(), 'total' => $owing->count(), 'month' => period_text($last)];
                // One month and nothing of it: said plainly. Else each name says which.
                $plain = $missing->every(fn ($i) => $states[$i->id]->owesOnly($last));
                // One that never sent anything and whose first month is not over has missed none.
                $noneOwed = $missing->contains(fn ($i) => $states[$i->id]->key === ReportingState::NEVER && ! $states[$i->id]->owesOnly($last));
                $items[] = [
                    'id' => 'missing:'.$last.':'.$missing->count(),
                    'group' => 'unfinished',
                    'tone' => 'warning',
                    'title' => match (true) {
                        $plain => __(':n of :total have not sent :month yet', $words),
                        $noneOwed => __(':n of :total need a call about their reports', $words),
                        default => __(':n of :total have a month missing', $words),
                    },
                    'text' => $missing->take(4)->map(fn ($i) => $i->name.($plain ? '' : ' ('.$states[$i->id]->text.')'))->implode(', ').($missing->count() > 4 ? ' …' : ''),
                    'at' => null,
                    // The list of schools, those that sent nothing first, each with whom to call.
                    'url' => route('body.dashboard', ['period' => $last]).($isHealth ? '' : '#schools'),
                    'action' => __('See'),
                    'icon' => 'list-check',
                    'color' => '#dc6803',
                    'snooze' => true,
                ];
            }

            // Today: the reports that came in.
            $today = PeriodReport::query()->where('is_current', true)
                ->where('received_at', '>=', now(config('platform.timezone'))->startOfDay()->utc());
            $came = (clone $today)->count();
            $today = $today->with('institution')
                ->orderByDesc('received_at')
                ->limit(self::MAX_PER_GROUP)
                ->get();

            foreach ($today as $report) {
                $month = Carbon::createFromFormat('!Y-m', $report->period)->translatedFormat('F Y');
                $items[] = [
                    'id' => 'report:'.$report->id,
                    'group' => 'progress',
                    'tone' => 'good',
                    'title' => __(':institution sent :month', ['institution' => $report->institution?->name ?? '?', 'month' => $month]),
                    'text' => $report->sequence > 1 ? __('Sent again (#:n): the latest replaces the one before.', ['n' => $report->sequence]) : ($isHealth ? __('Its figures are in the reports.') : __('Its figures are in the totals.')),
                    'at' => optional($report->received_at)->toIso8601String(),
                    'url' => $report->institution ? route('body.institutions.monthly', [$report->institution, $report->period]) : route('body.dashboard'),
                    'action' => __('Open'),
                    'icon' => 'circle-check',
                    'color' => '#039855',
                ];
            }
            $items[] = $this->more('progress', 'reports', $came - self::MAX_PER_GROUP, __(':n more reports came in today'), route('body.institutions.index'));
        }

        $items = array_values(array_filter($items));

        return [
            'items' => $items,
            'needs' => $needs,
            // Every line, those cut off included: a line saying "8 more" stands for eight.
            'total' => array_sum(array_map(fn ($item) => $item['more'] ?? 1, $items)),
            'silent' => $quiet,
            // Health alerts are worth seeing within the half-minute; the rest can wait a minute.
            'poll' => $needs > 0 && ! Sector::isBusiness() ? 30 : 60,
            'at' => now()->toIso8601String(),
        ];
    }

    /**
     * What waits for the people of a warehouse, each only for who may do it.
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: bool}> an id that changes with what it is about, the words, where it leads, icon, pressing
     */
    private function warehouse(Institution $w, User $user): array
    {
        $here = new Here(Owner::of($w), $w, $user);
        $open = $here->moves()->whereIn('state', Move::OPEN)->get();
        $id = fn ($some) => md5($some->pluck('id')->sort()->implode(','));
        $toAnswer = $open->filter(fn (BranchMove $m) => $m->state === Move::ASKED && $m->from_institution_id === $w->id);
        $toReceive = $open->filter(fn (BranchMove $m) => $m->state === Move::SENT && $m->to_institution_id === $w->id);
        $late = $open->filter(fn (BranchMove $m) => $m->state === Move::SENT && $m->from_institution_id === $w->id && app(BusinessService::class)->isLate($m));
        $overdue = $here->may('pay') && $here->costs() ? $here->purchases()->owing()->get()->filter->isOverdue() : collect();

        return array_values(array_filter([
            $toAnswer->isNotEmpty() && $here->may('send') ? ['answer:'.$id($toAnswer), trans_choice('{1}1 request or order to answer|[2,*]:count requests and orders to answer', $toAnswer->count()), 'to_answer', 'clipboard-list', $toAnswer->contains(fn (BranchMove $m) => app(BusinessService::class)->isLate($m))] : null,
            $toReceive->isNotEmpty() && $here->may('receive') ? ['receive:'.$id($toReceive), trans_choice('{1}1 load sent back, to count and receive|[2,*]:count loads sent back, to count and receive', $toReceive->count()), 'to_receive', 'package', false] : null,
            $late->isNotEmpty() && $here->may('send') ? ['late:'.$id($late), trans_choice('{1}1 delivery has been on the way for more than 5 days|[2,*]:count deliveries have been on the way for more than 5 days', $late->count()), 'road', 'clock', true] : null,
            $overdue->isNotEmpty() ? ['pay:'.$id($overdue), trans_choice('{1}1 purchase should have been paid by now|[2,*]:count purchases should have been paid by now', $overdue->count()), 'suppliers', 'coins', true] : null,
        ]));
    }

    /** The last line of a list that was cut, or null when all of it is shown. */
    private function more(string $group, string $list, int $more, string $title, string $url): ?array
    {
        return $more <= 0 ? null : [
            'id' => 'more:'.$list,
            'group' => $group,
            'more' => $more,
            'tone' => 'muted',
            'title' => str_replace(':n', (string) $more, $title),
            'text' => '',
            'at' => null,
            'url' => $url,
            'action' => __('See'),
            'icon' => 'list-check',
            'color' => '#64748b',
        ];
    }

    /** The round icon beside an alert, from what it is about. */
    public static function findingIcon(string $rule): string
    {
        return match (true) {
            str_contains($rule, 'death') => 'heart-broken',
            str_contains($rule, 'disease') || str_contains($rule, 'notifiable') || str_contains($rule, 'outbreak') => 'bug',
            str_contains($rule, 'stock') || str_contains($rule, 'drug') || str_contains($rule, 'medicine') => 'pill',
            str_contains($rule, 'cash') || str_contains($rule, 'fee') || str_contains($rule, 'ledger') || str_contains($rule, 'bank') || str_contains($rule, 'insur') => 'cash',
            default => 'alert-triangle',
        };
    }

    /** Every icon a line can carry, drawn once in the page for the bubble to use. */
    public const ICONS = ['heart-broken', 'bug', 'pill', 'cash', 'alert-triangle', 'clock', 'list-check', 'circle-check'];
}
