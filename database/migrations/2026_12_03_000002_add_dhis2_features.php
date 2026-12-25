<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Statistics the way DHIS2 works.
 *
 * - DHIS2 codes: a dataset is a DHIS2 data set, an indicator a data element, a
 *   facility or body an org unit, and each sex/age cell a category option combo.
 *   The codes are optional; an export falls back to the console's own codes.
 * - Timeliness: a dataset is due by a day of the following month, so the
 *   console can give DHIS2's "reporting rate" and "reporting rate on time".
 * - Validation rules: one indicator compared with another (positives at most
 *   tested, caesareans at most deliveries), checked on every submission.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('indicator_datasets', function (Blueprint $table) {
            $table->string('dhis2_code', 64)->nullable()->after('period_type');
            // Unset until the service or the district states it: no on-time figure till then.
            $table->unsignedTinyInteger('due_day')->nullable()->after('dhis2_code');
            $table->json('dhis2_coc_map')->nullable()->after('due_day');
        });

        Schema::table('indicators', function (Blueprint $table) {
            $table->string('dhis2_code', 64)->nullable()->after('code');
        });

        Schema::table('institutions', function (Blueprint $table) {
            $table->string('dhis2_code', 64)->nullable()->after('uuid');
        });

        Schema::table('bodies', function (Blueprint $table) {
            $table->string('dhis2_code', 64)->nullable()->after('slug');
        });

        Schema::create('indicator_validation_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('indicator_dataset_id')->constrained()->cascadeOnDelete();
            $table->foreignId('left_indicator_id')->constrained('indicators')->cascadeOnDelete();
            $table->string('operator', 2);
            $table->foreignId('right_indicator_id')->constrained('indicators')->cascadeOnDelete();
            $table->string('description_en', 200)->nullable();
            $table->string('description_fr', 200)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('indicator_validation_rules');
        Schema::table('bodies', fn (Blueprint $t) => $t->dropColumn('dhis2_code'));
        Schema::table('institutions', fn (Blueprint $t) => $t->dropColumn('dhis2_code'));
        Schema::table('indicators', fn (Blueprint $t) => $t->dropColumn('dhis2_code'));
        Schema::table('indicator_datasets', fn (Blueprint $t) => $t->dropColumn(['dhis2_code', 'due_day', 'dhis2_coc_map']));
    }
};
