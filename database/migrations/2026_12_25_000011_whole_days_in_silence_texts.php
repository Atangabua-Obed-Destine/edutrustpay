<?php

use App\Support\EventText;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Reporting resumed after 4.0000925925926 days of silence" is said in whole
 * days, in the lines and notes already stored. Only texts the console wrote
 * itself are touched; the dates and figures beside them stay as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('sync_events')->where('type', 'recovered')->where('summary', 'like', 'Reporting resumed after %')->orderBy('id')
            ->chunkById(500, function ($events) {
                foreach ($events as $event) {
                    if (preg_match('/^Reporting resumed after ([\d.]+) days of silence\.$/', $event->summary, $m)) {
                        DB::table('sync_events')->where('id', $event->id)->update(['summary' => EventText::resumed(max(1, (int) round((float) $m[1])))]);
                    }
                }
            });

        DB::table('findings')->where('rule', 'not_reporting')->whereNull('resolved_by')->where('resolution_note', 'like', 'Reporting resumed automatically%')->orderBy('id')
            ->chunkById(500, function ($findings) {
                foreach ($findings as $finding) {
                    $note = preg_replace_callback('/\((\d+\.\d+) days\)/', function ($m) {
                        $days = max(1, (int) round((float) $m[1]));

                        return $days === 1 ? '(1 day)' : '('.$days.' days)';
                    }, $finding->resolution_note);

                    if ($note !== null && $note !== $finding->resolution_note) {
                        DB::table('findings')->where('id', $finding->id)->update(['resolution_note' => $note]);
                    }
                }
            });
    }

    public function down(): void
    {
        // The fractions are not kept: they said nothing a reader needs.
    }
};
