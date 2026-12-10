<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Computed indicators, as DHIS2 has them: a rate worked out from the lines a
 * data set already carries, such as malaria positivity (positive tests over
 * tests done, times 100) or maternal deaths per 100 000 live births. Nothing
 * is reported for them; they are read from what was.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('computed_indicators', function (Blueprint $table) {
            $table->id();
            $table->foreignId('indicator_dataset_id')->constrained()->cascadeOnDelete();
            $table->string('code', 64);
            $table->string('name_en', 200);
            $table->string('name_fr', 200);
            // Lists of the data set's own line codes, added up.
            $table->json('numerator');
            $table->json('denominator');
            $table->unsignedInteger('factor')->default(100);
            $table->unsignedTinyInteger('decimals')->default(1);
            $table->string('unit_en', 60)->nullable();
            $table->string('unit_fr', 60)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['indicator_dataset_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('computed_indicators');
    }
};
