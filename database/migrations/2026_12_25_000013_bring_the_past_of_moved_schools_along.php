<?php

use App\Services\InstitutionMoveService;
use Illuminate\Database\Migrations\Migration;

/**
 * Schools moved to another deanery before now left their reports, daybooks,
 * budget sheets, questions and notes in the old one. Each row goes to the body
 * its school is in today. Only the body it is filed under changes: no figure,
 * no text and no date.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(InstitutionMoveService::class)->repair();
    }

    public function down(): void
    {
        // Where each row was filed before was the fault, and is not kept.
    }
};
