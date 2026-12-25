<?php

use App\Services\FindingEngine;
use Illuminate\Database\Migrations\Migration;

/**
 * A month changed again after its question was answered used to leave the
 * answer standing for figures nobody had seen. Those already in that state are
 * asked again once here, each with its earlier answer kept beside it. One still
 * open tells the whole change from now on, not only the last step of it.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(FindingEngine::class)->askAgainWhereChangedSinceTheAnswer();
    }

    public function down(): void
    {
        // The questions stay open: closing them again would be answering for somebody.
    }
};
