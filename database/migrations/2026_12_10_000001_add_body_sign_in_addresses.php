<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each body's own sign-in page, at its own address: a sub-address of the
 * console's ("bamenda-health.edutrustpay.innovakickstarter.com") and, if the
 * body has one, its own domain. The line under its name on that page is its
 * own too. All three are set by the superadmin; nothing is guessed for the
 * bodies that exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bodies', function (Blueprint $table) {
            $table->string('subdomain', 63)->nullable()->unique()->after('slug');
            $table->string('custom_domain', 190)->nullable()->unique()->after('subdomain');
            $table->string('login_tagline', 150)->nullable()->after('custom_domain');
        });
    }

    public function down(): void
    {
        Schema::table('bodies', function (Blueprint $table) {
            $table->dropUnique(['subdomain']);
            $table->dropUnique(['custom_domain']);
            $table->dropColumn(['subdomain', 'custom_domain', 'login_tagline']);
        });
    }
};
