<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Asked, waiting": somebody at the school was asked about a question, and a
 * reply is expected by a day.
 *
 * The status stays "open": nobody has explained anything yet, so it must keep
 * counting wherever open questions are counted. awaiting_reply is what sets it
 * apart. It goes back to false when the question is answered, while whom was
 * asked and when stay on the record.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Guarded column by column, so a run stopped half way (MySQL keeps each
        // one that was added) can simply be run again and goes on from there.
        $columns = [
            'awaiting_reply' => fn (Blueprint $table) => $table->boolean('awaiting_reply')->default(false)->after('status'),
            'asked_who' => fn (Blueprint $table) => $table->string('asked_who')->nullable()->after('awaiting_reply'),
            'asked_note' => fn (Blueprint $table) => $table->text('asked_note')->nullable()->after('asked_who'),
            'asked_at' => fn (Blueprint $table) => $table->timestamp('asked_at')->nullable()->after('asked_note'),
            'asked_by' => fn (Blueprint $table) => $table->foreignId('asked_by')->nullable()->after('asked_at'),
            'reply_by' => fn (Blueprint $table) => $table->date('reply_by')->nullable()->after('asked_by'),
        ];

        $new = ! Schema::hasColumn('findings', 'asked_by');

        foreach ($columns as $column => $add) {
            if (! Schema::hasColumn('findings', $column)) {
                Schema::table('findings', $add);
            }
        }

        // The link to the people is a step of its own on MySQL.
        if ($new || ! in_array(['asked_by'], array_column(Schema::getForeignKeys('findings'), 'columns'), true)) {
            Schema::table('findings', function (Blueprint $table) {
                $table->foreign('asked_by')->references('id')->on('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::table('findings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('asked_by');
        });

        Schema::table('findings', function (Blueprint $table) {
            $table->dropColumn(['awaiting_reply', 'asked_who', 'asked_note', 'asked_at', 'reply_by']);
        });
    }
};
