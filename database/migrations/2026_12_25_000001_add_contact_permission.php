<?php

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Two rights the monthly round needs. The Education Secretary, the Bursary
 * Head and the Health Coordinator are told to call an institution that has gone
 * quiet, so they may now record whom to call (institution.contact) without the
 * right to change its set-up or see its keys. And the Bursary Head, who can be
 * given a follow-up, may now record and close one. The seeder holds both and is
 * safe to re-run; a body's own roles are not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new RolesAndPermissionsSeeder)->run();
    }

    public function down(): void
    {
        // The rights stay: taking them back would only hide a form.
    }
};
