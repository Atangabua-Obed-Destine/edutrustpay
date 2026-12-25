<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An open follow-up can be given to somebody else and its date changed. Each
 * change is kept on the follow-up itself, so whoever reads it sees who had it
 * before and until when.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Guarded, so a run stopped half way (MySQL keeps an added column) can simply be run again.
        if (! Schema::hasColumn('compliance_cases', 'history')) {
            Schema::table('compliance_cases', function (Blueprint $table) {
                $table->json('history')->nullable()->after('outcome');
            });
        }
    }

    public function down(): void
    {
        Schema::table('compliance_cases', fn (Blueprint $table) => $table->dropColumn('history'));
    }
};
