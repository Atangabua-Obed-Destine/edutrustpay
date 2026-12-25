<?php

namespace App\Services;

use App\Models\Finding;
use App\Models\Institution;
use App\Models\PeriodReport;
use App\Models\User;
use App\Support\ReportingState;
use App\Support\Sector;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * What the activity bubble shows a body's person, in three groups:
 *
 *   now         serious alerts from the last 30 days still open: a maternal
 *               death, a notifiable disease, a cash shortfall (one already
 *               asked about waits quietly until its reply is late);
 *   unfinished  follow-ups given to this person or overdue, replies that did
 *               not come by the day expected, institutions gone quiet, and
 *               those with a month missing;
 *   progress    reports that came in today.
 *
 * Every query goes through the body scope, so a person sees their body's
 * institutions only, in the panel they are in, and money alerts only with
 * "See the money". Each line has a stable id, so the page can tell a new
 * alert from one it has already shown.
 */
class ActivityService
{
    public const MAX_PER_GROUP = 8;

    public function __construct(private ConsolidationService $consolidation, private WaitingService $waiting) {}

    /**
     * @return array{items: list<array<string, mixed>>, needs: int, total: int, poll: int, at: string}
     */
    public function for(User $user): array
    {
        $items = [];
        $needs = 0;

        if ($user->can('finding.view')) {
            $serious = Finding::query()->open()->where('awaiting_reply', false)
                ->whereIn('severity', ['critical', 'high'])
                ->where('last_seen_at', '>=', now()->subDays(30))
                ->with('institution:id,name')
                ->orderByRaw("CASE severity WHEN 'critical' THEN 0 ELSE 1 END")
                ->orderByDesc('last_seen_at')
                ->get();

            $needs = $serious->count();

            foreach ($serious->take(self::MAX_PER_GROUP) as $finding) {
                $items[] = [
                    'id' => 'finding:'.$finding->id.':'.$finding->occurrences,
                    'group' => 'now',
                    'tone' => $finding->severity === 'critical' ? 'critical' : 'serious',
                    'title' => $finding->title,
                    'text' => trim(($finding->institution?->name ?? '').' · '.Finding::severityLabel($finding->severity), ' ·'),
                    'at' => optional($finding->last_seen_at)->toIso8601String(),
                    'url' => route('body.findings.show', $finding),
                    'action' => __('See'),
                    'icon' => self::findingIcon((string) $finding->rule),
                    'color' => $finding->severity === 'critical' ? '#d92d20' : '#dc6803',
                    'peek' => __('Needs you now'),
                ];
            }
        }

        // A business body: what to look into in its branches, from what they send each day.
        if ($user->can('institution.view') && Sector::isBusiness()) {
            $urgent = array_values(array_filter(app(BusinessService::class)->checks(7), fn ($c) => $c['level'] === 'high'));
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
        } elseif ($user->can('institution.view')) {
            $institutions = Institution::query()->active()->orderBy('name')->get();
            $isHealth = Sector::isHealth();

            // Work given to this person by name, before what concerns everybody.
            foreach ($this->waiting->for($user)->take(self::MAX_PER_GROUP) as $line) {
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

            // Judged as on the list of institutions and the Overview: the same months, the same words.
            $states = ReportingState::forMany($institutions);

            // Gone quiet: a month missing and past the body's silence threshold, or never reported.
            $silent = $this->consolidation->notReporting($institutions, $states);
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

            // Whoever has a month missing, or sent one only in part. In the first
            // days of a month the one just finished is not asked for yet.
            $last = ReportingState::lastDueMonth();
            $owing = $institutions->filter(fn ($i) => ! in_array($states[$i->id]->key, [ReportingState::OFF, ReportingState::NOT_LIVE], true))->values();
            $missing = $owing->filter(fn ($i) => $states[$i->id]->needsACall())->values();

            if ($missing->isNotEmpty()) {
                $words = ['n' => $missing->count(), 'total' => $owing->count(), 'month' => period_text($last)];
                // One month and nothing of it: said plainly. Else each name says which.
                $plain = $missing->every(fn ($i) => $states[$i->id]->key === ReportingState::NEVER || $states[$i->id]->missing === [$last]);
                $items[] = [
                    'id' => 'missing:'.$last.':'.$missing->count(),
                    'group' => 'unfinished',
                    'tone' => 'warning',
                    'title' => $plain ? __(':n of :total have not sent :month yet', $words) : __(':n of :total have a month missing', $words),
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
                ->where('received_at', '>=', now(config('platform.timezone'))->startOfDay()->utc())
                ->with('institution')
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
        }

        return [
            'items' => $items,
            'needs' => $needs,
            'total' => count($items),
            // Health alerts are worth seeing within the half-minute; the rest can wait a minute.
            'poll' => $needs > 0 ? 30 : 60,
            'at' => now()->toIso8601String(),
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
