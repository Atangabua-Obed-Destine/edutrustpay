<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A business body's shops (contract 1.11): one owner's branches, each its own
 * install. What each shop says of its days (trade_days), where it stands now
 * (shop_positions), what it holds (shop_stocks, shop_stock_items), and the
 * goods moving between two shops of the same owner (branch_moves).
 *
 * bodies.share_stock: whether the shops may see each other's quantities (the
 * owner may turn it off). Business bodies only; nothing else reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bodies', function (Blueprint $table) {
            $table->boolean('share_stock')->default(true)->after('sector');
        });

        Schema::create('trade_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('body_id')->constrained()->cascadeOnDelete();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->boolean('ended')->default(false);
            $table->string('currency', 3);
            $table->unsignedInteger('sales_count')->default(0);
            $table->decimal('sales_amount', 18, 2)->default(0);
            $table->decimal('cost', 18, 2)->default(0);
            $table->decimal('discounts', 18, 2)->default(0);
            $table->decimal('returns', 18, 2)->default(0);
            $table->decimal('profit', 18, 2)->default(0);
            $table->decimal('units', 16, 3)->default(0);
            foreach (['cash', 'mobile_money', 'bank', 'cheque', 'card', 'other'] as $method) {
                $table->decimal('received_'.$method, 18, 2)->default(0);
            }
            $table->decimal('received_total', 18, 2)->default(0);
            $table->decimal('debts_collected', 18, 2)->default(0);
            $table->decimal('deposits_taken', 18, 2)->default(0);
            $table->decimal('on_credit', 18, 2)->default(0);
            $table->decimal('expenses', 18, 2)->default(0);
            $table->json('categories');
            // Sellers by staff number and name: the owner chose to see sales by name. Never pay.
            $table->json('sellers');
            $table->json('checks');
            $table->string('generated_at', 32);
            $table->timestamp('received_at')->nullable();
            $table->unique(['institution_id', 'date']);
            $table->index(['body_id', 'date']);
        });

        Schema::create('shop_positions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('body_id')->constrained()->cascadeOnDelete();
            $table->foreignId('institution_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('timezone', 64)->nullable();
            $table->string('currency', 3)->nullable();
            $table->timestamp('as_of')->nullable();
            $table->json('figures')->nullable();
            $table->string('generated_at', 32)->nullable();
            $table->timestamp('received_at')->nullable();
        });

        Schema::create('shop_stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('body_id')->constrained()->cascadeOnDelete();
            $table->foreignId('institution_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('item_count')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->decimal('value', 18, 2)->default(0);
            $table->string('generated_at', 32);
            $table->timestamp('received_at')->nullable();
        });

        Schema::create('shop_stock_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_stock_id')->constrained()->cascadeOnDelete();
            $table->foreignId('body_id')->constrained()->cascadeOnDelete();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->string('sku', 64);
            $table->string('sku_key', 64);
            $table->string('name', 200);
            $table->string('category', 200)->nullable();
            $table->string('unit', 200)->nullable();
            $table->decimal('qty', 16, 3)->default(0);
            $table->decimal('cost', 18, 2)->default(0);
            $table->decimal('price', 18, 2)->default(0);
            $table->decimal('alert', 16, 3)->nullable();
            $table->decimal('sold_30', 16, 3)->default(0);
            $table->decimal('sold_90', 16, 3)->default(0);
            $table->date('last_sold')->nullable();
            $table->date('in_stock_since')->nullable();
            $table->decimal('on_order', 16, 3)->default(0);
            $table->index(['body_id', 'sku_key']);
            $table->index(['institution_id', 'sku_key']);
        });

        Schema::create('branch_moves', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('body_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 8);
            $table->string('state', 12);
            $table->foreignId('from_institution_id')->constrained('institutions')->cascadeOnDelete();
            $table->foreignId('to_institution_id')->constrained('institutions')->cascadeOnDelete();
            $table->foreignId('started_by_institution_id')->constrained('institutions')->cascadeOnDelete();
            $table->json('lines');
            $table->string('note', 500)->nullable();
            $table->json('by')->nullable();
            // Each step as it came: state, shop, staff, note, moment.
            $table->json('history');
            $table->string('at', 32);
            $table->timestamp('asked_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps(3);
            $table->index(['body_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_moves');
        Schema::dropIfExists('shop_stock_items');
        Schema::dropIfExists('shop_stocks');
        Schema::dropIfExists('shop_positions');
        Schema::dropIfExists('trade_days');
        Schema::table('bodies', fn (Blueprint $table) => $table->dropColumn('share_stock'));
    }
};
