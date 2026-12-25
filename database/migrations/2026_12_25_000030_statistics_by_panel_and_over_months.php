<?php

use App\Models\Body;
use App\Support\Sector;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whom a statistics form was made for, and how each of its lines is read over
 * several months.
 *
 * sector: "schools" or "health", so a form made for one is never given to, or
 * listed among, the other's institutions. Forms already here: those loaded
 * from a health set or counting anything out of a health record are for
 * health; otherwise the body's own sector says. In a body over both, a form
 * with a DHIS2 code is for health, and one that shows no sign of either stays
 * unmarked: each panel shows it where it is given to that panel's
 * institutions, as before.
 *
 * over_months: "sum" or "last", as a person chose. Left empty on every line
 * already here, which keeps being read as it is now.
 */
return new class extends Migration
{
    /** Kinds of counting rule that say nothing about health. */
    private const NEUTRAL = ['none', 'staff', 'finance', 'sum'];

    public function up(): void
    {
        // Guarded, so a run stopped half way (MySQL keeps an added column) can
        // simply be run again: the forms already marked are passed over.
        if (! Schema::hasColumn('indicator_datasets', 'sector')) {
            Schema::table('indicator_datasets', function (Blueprint $table) {
                $table->string('sector', 16)->nullable()->after('starter');
            });
        }

        if (! Schema::hasColumn('indicators', 'over_months')) {
            Schema::table('indicators', function (Blueprint $table) {
                $table->string('over_months', 8)->nullable()->after('frequency');
            });
        }

        foreach (DB::table('indicator_datasets')->whereNull('sector')->get(['id', 'body_id', 'starter', 'dhis2_code']) as $dataset) {
            $lines = DB::table('indicators')->where('indicator_dataset_id', $dataset->id)->get(['rule', 'dhis2_code']);
            $body = Sector::ofBody(Body::withoutGlobalScopes()->find($dataset->body_id));

            $sector = match (true) {
                $dataset->starter !== null, $lines->contains(fn ($line) => $this->countsHealth(json_decode((string) $line->rule, true))) => Sector::HEALTH,
                in_array($body, [Sector::SCHOOLS, Sector::HEALTH], true) => $body,
                filled($dataset->dhis2_code), $lines->contains(fn ($line) => filled($line->dhis2_code)) => Sector::HEALTH,
                default => null,
            };

            if ($sector !== null) {
                DB::table('indicator_datasets')->where('id', $dataset->id)->update(['sector' => $sector]);
            }
        }
    }

    private function countsHealth(mixed $rule): bool
    {
        if (! is_array($rule)) {
            return false;
        }

        return ! in_array($rule['kind'] ?? 'none', self::NEUTRAL, true)
            || collect((array) ($rule['of'] ?? []))->contains(fn ($part) => $this->countsHealth($part));
    }

    public function down(): void
    {
        // Terms and years are not known to the code before this: such a form
        // goes back to monthly, with its figures kept under their month.
        DB::table('indicator_datasets')->where('period_type', '!=', 'monthly')->update(['period_type' => 'monthly']);
        DB::table('indicators')->whereIn('frequency', ['termly', 'yearly'])->update(['frequency' => 'monthly']);

        Schema::table('indicators', fn (Blueprint $t) => $t->dropColumn('over_months'));
        Schema::table('indicator_datasets', fn (Blueprint $t) => $t->dropColumn('sector'));
    }
};
