<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Body;
use App\Models\ComplianceCase;
use App\Models\Institution;
use App\Models\ProductMatch;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A school moves to another part of its body, and takes its past with it.
 *
 * Every report, daybook line, budget sheet, question and note names both the
 * school and the body it was in when it came, and the body scope reads the
 * body. Changing the body on the school alone left all of it behind: the new
 * deanery saw a school that had never sent anything, and the old one still
 * added up the reports of a school it no longer had.
 *
 * What stays where it is: rules and statistics forms, which belong to a body;
 * and the record of who did what, which says what happened at the time.
 */
final class InstitutionMoveService
{
    /** @var list<string>|null */
    private ?array $tables = null;

    /**
     * Bring everything of this school to the body it is in now.
     *
     * @return array<string, int>  rows brought along, by table
     */
    public function bringAlong(Institution $institution): array
    {
        return DB::transaction(function () use ($institution) {
            $moved = [];

            foreach ($this->tables() as $table) {
                $moved[$table] = DB::table($table)
                    ->where('institution_id', $institution->id)
                    ->whereNotNull('body_id')
                    ->where('body_id', '!=', $institution->body_id)
                    ->update(['body_id' => $institution->body_id]);
            }

            $moved['users'] = $this->bringPeople($institution);
            ProductMatch::leaveBehind($institution);
            $this->endFollowUpsOfRulesLeftBehind($institution);

            return array_filter($moved);
        });
    }

    /**
     * The same for every school, for those moved before this existed.
     *
     * @return array<int, array<string, int>>  rows brought along, by school
     */
    public function repair(): array
    {
        $moved = [];

        foreach (Institution::withoutBodyScope()->orderBy('id')->get() as $institution) {
            $moved[$institution->id] = $this->bringAlong($institution);
        }

        return array_filter($moved);
    }

    /**
     * Every table that names both a school and a body, asked of the database
     * itself: one added later moves too, without anybody remembering to say so.
     *
     * A form given to named schools (indicator_dataset_assignments) names one or
     * the other, never both, so it has no body to change and stays as it is.
     *
     * @return list<string>
     */
    public function tables(): array
    {
        // Asked once: repair() goes through every school, and MySQL is slow to answer.
        return $this->tables ??= collect(Schema::getTableListing(Schema::getCurrentSchemaName(), false))
            ->reject(fn (string $table) => $table === 'users')
            ->filter(fn (string $table) => Schema::hasColumns($table, ['institution_id', 'body_id']))
            ->values()->all();
    }

    /**
     * A person held to this school (its own bursar, its liaison) follows it,
     * unless it is still inside the part they look after. Left behind, they
     * would see nothing at all.
     */
    private function bringPeople(Institution $institution): int
    {
        $path = (string) Body::withoutGlobalScopes()->whereKey($institution->body_id)->value('path');
        $count = 0;

        foreach (User::query()->where('institution_id', $institution->id)->whereNotNull('body_id')->with('body')->get() as $person) {
            if ($person->body && str_starts_with($path, (string) $person->body->path)) {
                continue;
            }

            $person->forceFill(['body_id' => $institution->body_id])->save();
            $count++;
        }

        return $count;
    }

    /**
     * A follow-up under a rule of the part it left can no longer be opened or
     * closed by anybody, because the rule does not apply to it any more. It is
     * closed here, saying why.
     */
    private function endFollowUpsOfRulesLeftBehind(Institution $institution): void
    {
        $above = Body::withoutGlobalScopes()->find($institution->body_id)?->pathIds() ?? [];

        $left = ComplianceCase::query()->open()->where('institution_id', $institution->id)->with('regulation.body')->get()
            ->filter(fn (ComplianceCase $case) => $case->regulation && ! in_array($case->regulation->body_id, $above, true));

        foreach ($left as $case) {
            $case->update([
                'status' => ComplianceCase::CLOSED,
                'closed_at' => now(),
                'closed_by' => auth()->id(),
                'outcome' => __(':school is no longer part of :body, whose rule this was.', [
                    'school' => $institution->name,
                    'body' => $case->regulation->body?->name ?? __('the body'),
                ]),
            ]);
        }
    }
}
