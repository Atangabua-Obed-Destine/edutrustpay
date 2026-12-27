<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Licences of the schools that run EduTrust.
 *
 *   licence_books  one school's secret, from which all its codes are worked
 *                  out, its prices and the parts it buys apart
 *   licence_sales  what was given to a school and what it paid
 *   licence_items  what is sold beside the pupils
 *
 * Adds only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('licence_books', function (Blueprint $t) {
            $t->id();
            $t->foreignId('institution_id')->unique()->constrained()->cascadeOnDelete();
            $t->text('secret_ciphertext');
            $t->unsignedSmallInteger('first_year');
            $t->unsignedInteger('rate_primary')->nullable();   // null: the price of everybody
            $t->unsignedInteger('rate_secondary')->nullable();
            $t->text('apart')->nullable();
            $t->foreignId('made_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('licence_items', function (Blueprint $t) {
            $t->id();
            $t->string('name', 120);
            $t->string('part', 30)->nullable();                // a part of EduTrust it opens (LicenceCode::ITEMS)
            $t->unsignedInteger('price');
            $t->boolean('per_pupil')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('licence_sales', function (Blueprint $t) {
            $t->id();
            $t->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $t->text('opens');                                 // what the codes given open, never the codes
            $t->unsignedSmallInteger('year')->nullable();
            $t->unsignedTinyInteger('part')->nullable();
            $t->unsignedInteger('size')->nullable();
            $t->unsignedInteger('pupils_primary')->default(0);
            $t->unsignedInteger('pupils_secondary')->default(0);
            $t->text('lines')->nullable();                     // what was charged, item by item
            $t->unsignedBigInteger('amount')->default(0);
            $t->unsignedBigInteger('paid')->default(0);
            $t->date('paid_on')->nullable();
            $t->string('note', 191)->nullable();
            $t->foreignId('made_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['institution_id', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('licence_sales');
        Schema::dropIfExists('licence_items');
        Schema::dropIfExists('licence_books');
    }
};
