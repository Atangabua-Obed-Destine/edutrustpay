<?php

use App\Services\FindingEngine;
use Illuminate\Database\Migrations\Migration;

/**
 * Open questions about a changed month said of an update that "the month also
 * changed without an update", also where nothing changed with the update at all.
 * They are told again in the words of today, from the same two versions. Whom
 * was asked, when it was noticed and every answer stay as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(FindingEngine::class)->tellAgain();
    }

    /** Only words changed: the older console can read them. */
    public function down(): void {}
};
