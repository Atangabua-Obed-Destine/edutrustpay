<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How each school's backups stand, as its check-in last said (2027-01-02):
 * when the last backup was made, when it reached the cloud, what went wrong.
 * For the operator's list of backups, not for the bodies.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('institutions', function (Blueprint $table) {
            $table->json('backup')->nullable();
            $table->timestamp('backup_reported_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('institutions', function (Blueprint $table) {
            $table->dropColumn(['backup', 'backup_reported_at']);
        });
    }
};
