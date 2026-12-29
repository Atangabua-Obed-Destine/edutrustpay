<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An owner's warehouse, run in the console itself (contract 1.12): it buys and
 * sends goods to his branches, and never sells.
 *
 * institutions.warehouse_since: null is a shop. shop_contract_version: what the
 * shop's last trade, stock or move document said, because its monthly report
 * may still be written by an older packaged version.
 *
 * branch_moves: an order the owner gave on the console ("origin" owner), who
 * gave it and what was ordered, the locations the goods leave and go to,
 * `look_into` for a step that did not come out even, and `unsettled` while a
 * branch's word on which product a line is waits for a person.
 *
 * shop_stocks and items: the shop's locations, the codes it uses beside the
 * list (null: it did not say), its own number of each product, and how much of
 * it stands where.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('institutions', function (Blueprint $table) {
            $table->timestamp('warehouse_since')->nullable()->after('type');
            $table->string('shop_contract_version', 8)->nullable()->after('contract_version');
        });

        Schema::table('branch_moves', function (Blueprint $table) {
            $table->string('origin', 8)->nullable()->after('state');
            $table->foreignId('ordered_by')->nullable()->after('started_by_institution_id')->constrained('users')->nullOnDelete();
            $table->json('ordered_lines')->nullable()->after('lines');
            $table->json('from_place')->nullable()->after('to_institution_id');
            $table->json('to_place')->nullable()->after('from_place');
            $table->string('look_into', 24)->nullable()->after('note');
            $table->boolean('unsettled')->default(false)->after('look_into');
        });

        Schema::table('shop_stocks', function (Blueprint $table) {
            $table->json('places')->nullable()->after('skipped');
            $table->json('taken')->nullable()->after('places');
        });

        Schema::table('shop_stock_items', function (Blueprint $table) {
            $table->string('item_id', 64)->nullable()->after('sku_key');
            $table->json('at')->nullable()->after('qty');
        });
    }

    public function down(): void
    {
        Schema::table('shop_stock_items', fn (Blueprint $table) => $table->dropColumn(['item_id', 'at']));
        Schema::table('shop_stocks', fn (Blueprint $table) => $table->dropColumn(['places', 'taken']));
        Schema::table('branch_moves', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ordered_by');
            $table->dropColumn(['origin', 'ordered_lines', 'from_place', 'to_place', 'look_into', 'unsettled']);
        });
        Schema::table('institutions', fn (Blueprint $table) => $table->dropColumn(['warehouse_since', 'shop_contract_version']));
    }
};
