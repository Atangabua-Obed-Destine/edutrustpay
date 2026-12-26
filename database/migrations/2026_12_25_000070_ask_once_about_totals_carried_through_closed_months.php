<?php

use App\Services\CarriedTotalsCheck;
use App\Services\FindingEngine;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One payment recorded late changed the totals of every closed month since, and
 * each of them was asked about as a refiled month. Those still open are put
 * together: one question, under the first such month, and the others closed by
 * the console with a note that says where it is asked. Answers stay as they are.
 * What changed after an answer, or came after it, is asked about from there, also
 * where every question of a school had been answered.
 *
 * The other open questions about a changed month are told again: they name every
 * figure that changed, and count the days to the version that changed it. So are
 * the open ones that give a share: 99.6% was written as 100%, and the cash share
 * was said to be of all the money received. Going back leaves these words.
 *
 * Who was asked, and when, stays with the question that is left; a reply awaited
 * about one that is closed is awaited there.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(CarriedTotalsCheck::class)->all();
        app(FindingEngine::class)->tellAgain();
    }

    /** Asked month by month again, as the console before this knew them. Nothing is deleted. */
    public function down(): void
    {
        foreach (DB::table('findings')->whereIn('rule', ['final_restated', 'carried_totals'])->orderBy('id')->get() as $finding) {
            $figures = (array) json_decode((string) $finding->figures, true);
            $values = [];

            if (isset($figures['asked_under'])) {
                unset($figures['asked_under']);
                $values = ['figures' => json_encode($figures), 'status' => 'open', 'resolved_at' => null, 'resolution_note' => null];
            }

            // The older console knows one kind of question about a month that changed, and one a month.
            if ($finding->rule === 'carried_totals' && ! DB::table('findings')->where(['institution_id' => $finding->institution_id, 'period' => $finding->period, 'rule' => 'final_restated'])->exists()) {
                $values['rule'] = 'final_restated';
            }

            if ($values !== []) {
                DB::table('findings')->where('id', $finding->id)->update($values);
            }
        }
    }
};
