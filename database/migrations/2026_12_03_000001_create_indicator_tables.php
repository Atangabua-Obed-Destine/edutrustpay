<?php

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indicators a body defines and its institutions report (contract 1.6).
 *
 * A body owns datasets of indicators and assigns each dataset to a body (every
 * institution beneath it) or to named institutions (a project). Every catalogue
 * served to an institution is kept as served, by its version, so a report is
 * always read against the definitions it was filled with. Each month's values
 * arrive as a submission per institution and dataset: from a signed report, or
 * typed in on the console for a facility with no system.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('indicator_datasets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('body_id')->constrained()->cascadeOnDelete();
            $table->string('code', 64);
            $table->string('name_en', 200);
            $table->string('name_fr', 200);
            $table->string('period_type', 16)->default('monthly');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['body_id', 'code']);
        });

        Schema::create('indicators', function (Blueprint $table) {
            $table->id();
            $table->foreignId('indicator_dataset_id')->constrained()->cascadeOnDelete();
            $table->string('code', 64);
            $table->string('name_en', 200);
            $table->string('name_fr', 200);
            $table->string('section_en', 120)->nullable();
            $table->string('section_fr', 120)->nullable();
            $table->string('value_type', 16)->default('integer');
            $table->unsignedTinyInteger('scale')->nullable();
            $table->string('disaggregation', 16)->default('none');
            $table->json('rule')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['indicator_dataset_id', 'code']);
        });

        Schema::create('indicator_dataset_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('indicator_dataset_id')->constrained()->cascadeOnDelete();
            // Exactly one of the two: a body (all its institutions) or one institution.
            $table->foreignId('body_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('institution_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('indicator_catalogues', function (Blueprint $table) {
            $table->id();
            $table->string('version', 80)->unique();
            $table->longText('content');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('indicator_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('body_id')->constrained()->cascadeOnDelete();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('indicator_dataset_id')->constrained()->cascadeOnDelete();
            $table->string('period', 7);
            $table->string('status', 16);
            // report: from the facility's signed monthly report. console: typed in here.
            $table->string('channel', 16);
            $table->foreignId('period_report_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('entered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('catalogue_version', 80)->nullable();
            $table->boolean('is_current')->default(true);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
            $table->index(['institution_id', 'indicator_dataset_id', 'period', 'is_current'], 'ind_sub_lookup');
            $table->index(['indicator_dataset_id', 'period', 'is_current'], 'ind_sub_period');
        });

        Schema::create('indicator_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('indicator_submission_id')->constrained()->cascadeOnDelete();
            $table->foreignId('indicator_id')->constrained()->cascadeOnDelete();
            // Exact: integers and decimals up to six places. NULL is missing, never zero.
            $table->decimal('value', 20, 6)->nullable();
            $table->json('by')->nullable();
            $table->string('reason', 32)->nullable();
            $table->string('source', 8);
            $table->unique(['indicator_submission_id', 'indicator_id'], 'ind_value_unique');
        });

        // indicator.view / manage / enter.
        (new RolesAndPermissionsSeeder)->run();
    }

    public function down(): void
    {
        Schema::dropIfExists('indicator_values');
        Schema::dropIfExists('indicator_submissions');
        Schema::dropIfExists('indicator_catalogues');
        Schema::dropIfExists('indicator_dataset_assignments');
        Schema::dropIfExists('indicators');
        Schema::dropIfExists('indicator_datasets');
    }
};
