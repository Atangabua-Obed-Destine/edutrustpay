<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contract 1.7: an indicator broken down its own way (sex, its own age groups,
 * pregnancy), one chosen from a list of options, or reported quarterly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('indicators', function (Blueprint $table) {
            // {"sex": bool, "age_groups": [{key, from, to}], "pregnancy": bool} when disaggregation is "custom".
            $table->json('breakdown')->nullable()->after('disaggregation');
            // [{code, name_en, name_fr}] when value_type is "option".
            $table->json('options')->nullable()->after('breakdown');
            $table->string('frequency', 16)->default('monthly')->after('options');
        });

        Schema::table('indicator_values', function (Blueprint $table) {
            // The chosen option's code; value stays NULL. Missing is both NULL, with a reason.
            $table->string('option', 32)->nullable()->after('value');
        });
    }

    public function down(): void
    {
        Schema::table('indicator_values', fn (Blueprint $t) => $t->dropColumn('option'));
        Schema::table('indicators', fn (Blueprint $t) => $t->dropColumn(['breakdown', 'options', 'frequency']));
    }
};
