<?php

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a body manages: schools, health facilities, or both in separate
 * panels. Until now the console guessed from the institutions a body held,
 * and a health service read like a school board. A body that holds
 * institutions is told what it already is; one that holds none says nothing,
 * and inherits from above or is set by the superadmin.
 *
 * Also "See the money" (finance.view): cash, ledgers, fees, budgets and
 * insurers become something a role is given, so a health coordinator can
 * oversee statistics without the money, and an auditor can have both. Every
 * role that could see the totals before keeps seeing them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bodies', function (Blueprint $table) {
            $table->string('sector', 16)->nullable()->after('type');
        });

        foreach (DB::table('bodies')->get(['id', 'path']) as $body) {
            $types = DB::table('institutions')
                ->join('bodies', 'bodies.id', '=', 'institutions.body_id')
                ->where('bodies.path', 'like', $body->path.'%')
                ->distinct()->pluck('institutions.type');

            if ($types->isEmpty()) {
                continue;
            }

            $health = $types->contains('health');
            $schools = $types->contains(fn ($t) => str_starts_with((string) $t, 'school_'));

            DB::table('bodies')->where('id', $body->id)->update(['sector' => match (true) {
                $health && $schools => 'both',
                $health => 'health',
                default => 'schools',
            }]);
        }

        (new RolesAndPermissionsSeeder)->run();

        // A body's own roles that could see the totals keep seeing the money.
        $finance = DB::table('permissions')->where('name', 'finance.view')->value('id');
        $totals = DB::table('permissions')->where('name', 'consolidation.view')->value('id');

        if ($finance && $totals) {
            $roles = DB::table('role_permission')->where('permission_id', $totals)->pluck('role_id');
            $have = DB::table('role_permission')->where('permission_id', $finance)->pluck('role_id');

            foreach ($roles->diff($have) as $roleId) {
                DB::table('role_permission')->insert(['permission_id' => $finance, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('bodies', fn (Blueprint $t) => $t->dropColumn('sector'));
    }
};
