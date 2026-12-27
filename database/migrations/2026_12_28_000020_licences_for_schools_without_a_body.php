<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A licence no longer needs a school enrolled under a body.
 *
 *   licence_schools  the schools that have a licence, enrolled or not
 *
 * The lists of codes and what was sold now belong to it. Lists made before
 * keep their school's uuid, so the codes stay the same.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('licence_schools', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('institution_id')->nullable()->unique()->constrained()->nullOnDelete();
            $t->string('name', 191);
            $t->string('town', 100)->nullable();
            $t->string('phone', 30)->nullable();
            $t->string('contact', 150)->nullable();
            $t->string('levels', 20)->nullable();
            $t->foreignId('made_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        foreach (['licence_books', 'licence_sales'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->foreignId('licence_school_id')->nullable()->after('id'));
        }

        $had = DB::table('licence_books')->pluck('institution_id')->concat(DB::table('licence_sales')->pluck('institution_id'))->unique();
        foreach (DB::table('institutions')->whereIn('id', $had)->orderBy('id')->get() as $i) {
            $id = DB::table('licence_schools')->insertGetId(['uuid' => $i->uuid, 'institution_id' => $i->id, 'name' => $i->name, 'town' => $i->city,
                'phone' => $i->contact_phone, 'contact' => $i->contact_name, 'created_at' => now(), 'updated_at' => now()]);
            foreach (['licence_books', 'licence_sales'] as $table) {
                DB::table($table)->where('institution_id', $i->id)->update(['licence_school_id' => $id]);
            }
        }

        Schema::table('licence_books', function (Blueprint $t) {
            $t->dropForeign(['institution_id']);
            $t->dropUnique(['institution_id']);
        });
        Schema::table('licence_sales', function (Blueprint $t) {
            $t->dropForeign(['institution_id']);
            $t->dropIndex(['institution_id', 'year']);
        });
        foreach (['licence_books', 'licence_sales'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('institution_id'));
            Schema::table($table, fn (Blueprint $t) => $t->unsignedBigInteger('licence_school_id')->nullable(false)->change());
        }
        Schema::table('licence_books', function (Blueprint $t) {
            $t->unique('licence_school_id');
            $t->foreign('licence_school_id')->references('id')->on('licence_schools')->cascadeOnDelete();
        });
        // What was sold is never deleted along with a school.
        Schema::table('licence_sales', function (Blueprint $t) {
            $t->index(['licence_school_id', 'year']);
            $t->foreign('licence_school_id')->references('id')->on('licence_schools')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('licence_schools')->whereNull('institution_id')->exists()) {
            throw new RuntimeException('There are licences of schools without a body, which the version before cannot hold.');
        }
        foreach (['licence_books', 'licence_sales'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->unsignedBigInteger('institution_id')->nullable()->after('id'));
            foreach (DB::table('licence_schools')->get(['id', 'institution_id']) as $s) {
                DB::table($table)->where('licence_school_id', $s->id)->update(['institution_id' => $s->institution_id]);
            }
            Schema::table($table, fn (Blueprint $t) => $t->dropForeign(['licence_school_id']));
        }
        Schema::table('licence_books', fn (Blueprint $t) => $t->dropUnique(['licence_school_id']));
        Schema::table('licence_sales', fn (Blueprint $t) => $t->dropIndex(['licence_school_id', 'year']));
        foreach (['licence_books', 'licence_sales'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('licence_school_id'));
            Schema::table($table, fn (Blueprint $t) => $t->unsignedBigInteger('institution_id')->nullable(false)->change());
            Schema::table($table, function (Blueprint $t) use ($table) {
                $table === 'licence_books' ? $t->unique('institution_id') : $t->index(['institution_id', 'year']);
                $t->foreign('institution_id')->references('id')->on('institutions')->cascadeOnDelete();
            });
        }
        Schema::dropIfExists('licence_schools');
    }
};
