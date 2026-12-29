<?php

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A warehouse beside an owner's shops (contract 1.12): it buys and sends goods
 * to the shops, and never sells.
 *
 * institutions.warehouse_since: null is a shop. Set by the people of the
 * console, never by what the place's own system says (role_said keeps that, so
 * that a difference can be shown): a shop that called itself a warehouse would
 * leave the comparison and read what the other shops sell.
 *
 * branch_moves: an order the owner gave on the console ("origin" owner), who
 * gave it, and what was ordered, which stays when less is sent.
 *
 * The right goods.order comes with the seeder; a body's own roles are not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('institutions', function (Blueprint $table) {
            $table->timestamp('warehouse_since')->nullable()->after('type');
            $table->string('role_said', 12)->nullable()->after('warehouse_since');
        });

        Schema::table('branch_moves', function (Blueprint $table) {
            $table->string('origin', 8)->nullable()->after('state');
            $table->foreignId('ordered_by')->nullable()->after('started_by_institution_id')->constrained('users')->nullOnDelete();
            $table->json('ordered_lines')->nullable()->after('lines');
        });

        (new RolesAndPermissionsSeeder)->run();
    }

    public function down(): void
    {
        Schema::table('branch_moves', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ordered_by');
            $table->dropColumn(['origin', 'ordered_lines']);
        });
        Schema::table('institutions', fn (Blueprint $table) => $table->dropColumn(['warehouse_since', 'role_said']));
    }
};
