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
        Schema::table('findings', function (Blueprint $table) {
            $table->boolean('awaiting_reply')->default(false)->after('status');
            $table->string('asked_who')->nullable()->after('awaiting_reply');
            $table->text('asked_note')->nullable()->after('asked_who');
            $table->timestamp('asked_at')->nullable()->after('asked_note');
            $table->foreignId('asked_by')->nullable()->after('asked_at')->constrained('users')->nullOnDelete();
            $table->date('reply_by')->nullable()->after('asked_by');
        });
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
