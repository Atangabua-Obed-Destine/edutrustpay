<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The people part of the monthly reports, set out so it can be read across all
 * the schools at once.
 *
 * Until now a school's pupils per class and its staff list lived only inside
 * the signed report, so a page over forty schools had to open every report and
 * nobody could be searched for. Two tables hold the same facts, one row per
 * school and month and one row per person on a list. They are a copy: the
 * signed report stays the evidence, and when a corrected report arrives its
 * rows replace the ones before.
 *
 * Nothing new is collected. A staff row is a number, a name, a department and
 * a post, as the report carries them, and never pay.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Guarded, so a run stopped half way (MySQL cannot undo a created table)
        // can simply be run again.
        if (! Schema::hasTable('headcounts')) {
            Schema::create('headcounts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('body_id')->constrained('bodies')->cascadeOnDelete();
                $table->foreignId('institution_id')->constrained('institutions')->cascadeOnDelete();
                $table->foreignId('period_report_id')->constrained('period_reports')->cascadeOnDelete();
                $table->string('period', 7);

                // Every count may be null: null is "not sent", 0 is "none".
                $table->unsignedInteger('pupils')->nullable();
                $table->string('session', 120)->nullable();
                $table->json('classes')->nullable();
                $table->unsignedInteger('never_charged')->nullable();
                $table->unsignedInteger('staff')->nullable();
                $table->json('departments')->nullable();
                $table->timestamps();

                $table->unique(['institution_id', 'period']);
                $table->index(['body_id', 'period']);
            });
        }

        if (! Schema::hasTable('staff_members')) {
            Schema::create('staff_members', function (Blueprint $table) {
                $table->id();
                $table->foreignId('body_id')->constrained('bodies')->cascadeOnDelete();
                $table->foreignId('institution_id')->constrained('institutions')->cascadeOnDelete();
                $table->foreignId('period_report_id')->constrained('period_reports')->cascadeOnDelete();
                $table->string('period', 7);
                $table->string('number', 120)->nullable();
                $table->string('name', 120);
                $table->string('department', 120)->nullable();
                $table->string('designation', 120)->nullable();

                // The name and number as they are compared: no accents, no
                // capitals, the words of the name in one order.
                $table->string('name_key', 160);
                $table->string('number_key', 120)->nullable();
                $table->timestamps();

                $table->index(['institution_id', 'period']);
                $table->index(['period', 'name_key']);
                $table->index(['period', 'number_key']);
            });
        }
    }

    public function down(): void
    {
        // Only the copy goes; the reports it was made from are untouched.
        Schema::dropIfExists('staff_members');
        Schema::dropIfExists('headcounts');
    }
};
