<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The AI assistant in the activity bubble ("Ask about your body"), after
 * PosInnova's:
 *
 *   platform_settings  the operator's settings for the whole platform: on or
 *                      off, the services (Gemini, Grok) with their keys
 *                      (encrypted), models and order, the daily limits;
 *   ai_questions       every question asked: for the daily limits, the
 *                      operator's usage figures and errors;
 *   bodies.ai_off      a body the assistant is switched off for.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('platform_settings')) {
            Schema::create('platform_settings', function (Blueprint $t) {
                $t->string('key', 80)->primary();
                $t->text('value')->nullable();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('ai_questions')) {
            Schema::create('ai_questions', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('body_id')->nullable()->index();
                $t->unsignedBigInteger('user_id')->index();
                $t->string('page', 80)->nullable();
                $t->text('question');
                $t->mediumText('answer')->nullable();
                $t->string('provider', 20)->nullable();
                $t->string('model', 60)->nullable();
                $t->unsignedInteger('ms')->nullable();
                $t->boolean('ok')->default(false);
                $t->string('error', 255)->nullable();
                $t->timestamps();
                $t->index(['body_id', 'created_at']);
                $t->index(['user_id', 'created_at']);
            });
        }

        if (! Schema::hasColumn('bodies', 'ai_off')) {
            Schema::table('bodies', function (Blueprint $t) {
                $t->boolean('ai_off')->default(false)->after('login_tagline');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('bodies', 'ai_off')) {
            Schema::table('bodies', fn (Blueprint $t) => $t->dropColumn('ai_off'));
        }
        Schema::dropIfExists('ai_questions');
        Schema::dropIfExists('platform_settings');
    }
};
