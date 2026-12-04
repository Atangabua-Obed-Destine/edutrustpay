<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remember which starter a dataset came from, and what each of its lines
 * looked like when loaded, so a revised Ministry form can update the lines
 * the director has not changed and leave his own changes alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('indicator_datasets', function (Blueprint $table) {
            $table->string('starter', 32)->nullable()->after('code');
        });

        Schema::table('indicators', function (Blueprint $table) {
            // The line's fingerprint as the starter last set it; differs once the director edits it.
            $table->string('starter_fingerprint', 80)->nullable()->after('rule');
        });
    }

    public function down(): void
    {
        Schema::table('indicators', fn (Blueprint $t) => $t->dropColumn('starter_fingerprint'));
        Schema::table('indicator_datasets', fn (Blueprint $t) => $t->dropColumn('starter'));
    }
};
