<?php

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * A liaison answers for one institution and was never shown the rules it is
 * judged by. The role may now read them (compliance.view): the board, the rules
 * and its own result only, never another institution's, and nothing to change.
 * The seeder holds it and is safe to re-run; a body's own roles are not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new RolesAndPermissionsSeeder)->run();
    }

    public function down(): void
    {
        // The right stays: the seeder is the one place that says what a role may do.
    }
};
