<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A question answered for one version of a month is asked again when a later
 * version changes the figures. The answer it had is kept here, with the figures
 * it was given for, so nothing somebody wrote is lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('findings', function (Blueprint $table) {
            $table->json('earlier_answers')->nullable()->after('resolution_note');
        });
    }

    public function down(): void
    {
        Schema::table('findings', function (Blueprint $table) {
            $table->dropColumn('earlier_answers');
        });
    }
};
