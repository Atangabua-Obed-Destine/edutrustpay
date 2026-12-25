<?php

namespace App\Services;

use App\Models\ComplianceCase;
use App\Models\Finding;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What waits for one person by name, for the Overview and the activity bubble:
 *
 *   follow-ups given to him, and those whose date has passed that he opened
 *   or, when he may follow up, that were given to nobody;
 *   questions somebody at a school was asked about, with no reply by the day
 *   it was expected, for those who may answer them.
 *
 * Both pages read it from here, so the two cannot say different things.
 */
class WaitingService
{
    public function __construct(private ComplianceService $compliance) {}

    /**
     * @param  Collection<int, \App\Models\Institution>|null  $institutions  only these, when a page shows a part of them
     * @return Collection<int, object{id: string, overdue: bool, title: string, text: string, url: string}>
     */
    public function for(User $user, ?Collection $institutions = null): Collection
    {
        $ids = $institutions?->pluck('id')->all();
        $here = fn ($row) => $ids === null || in_array($row->institution_id, $ids, true);

        return $this->compliance->followUpsFor($user)->filter($here)->map(fn (ComplianceCase $case) => $this->followUp($case, $user))
            ->concat($this->repliesOverdue($user)->filter($here)->map(fn (Finding $finding) => $this->reply($finding)))
            // What is late comes first; each list is already soonest first.
            ->sortBy(fn ($line) => $line->overdue ? 0 : 1)
            ->values();
    }

    private function followUp(ComplianceCase $case, User $user): object
    {
        $mine = $case->assigned_to === $user->id;
        $overdue = $case->isOverdue();
        $school = ['name' => $case->institution->name];
        $due = $case->due_on?->translatedFormat('j F Y');

        return (object) [
            // Given to another person or moved to another day, it is a new line.
            'id' => 'case:'.$case->id.':'.$case->assigned_to.':'.$case->due_on?->format('Ymd').($overdue ? ':late' : ''),
            'overdue' => $overdue,
            'title' => match (true) {
                $mine && $overdue => __('Overdue follow-up, given to you: :name', $school),
                $mine => __('Follow-up given to you: :name', $school),
                $case->assigned_to === null => __('Overdue follow-up, given to nobody: :name', $school),
                default => __('Overdue follow-up you opened: :name', $school),
            },
            'text' => implode(' · ', array_filter([
                Str::limit($case->note, 160),
                $due ? ($overdue ? __('was due :date', ['date' => $due]) : __('due :date', ['date' => $due])) : null,
                $mine || $case->assigned_to === null ? null : __('with :name', ['name' => $case->assignee?->name ?? __('nobody yet')]),
            ])),
            'url' => route('body.compliance.show', [$case->regulation_id, $case->institution]).'#follow-up',
        ];
    }

    /**
     * One line a question, however many months it covers.
     *
     * @return Collection<int, Finding>
     */
    private function repliesOverdue(User $user): Collection
    {
        if (! $user->can('finding.view') || ! $user->can('finding.resolve')) {
            return collect();
        }

        return Finding::query()->replyOverdue()->with('institution')->orderBy('reply_by')->orderByDesc('period')->get()
            ->unique(fn (Finding $f) => $f->institution_id.'|'.$f->rule)
            ->values();
    }

    private function reply(Finding $finding): object
    {
        return (object) [
            'id' => 'reply:'.$finding->id.':'.$finding->reply_by->format('Ymd'),
            'overdue' => true,
            'title' => __('No reply yet: :name', ['name' => $finding->institution->name]),
            'text' => $finding->kindLabel().' · '.$finding->askedLine(),
            'url' => route('body.findings.show', $finding),
            'question' => $finding->institution_id.'|'.$finding->rule,
        ];
    }
}
