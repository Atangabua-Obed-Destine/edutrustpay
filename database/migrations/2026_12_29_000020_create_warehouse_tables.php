<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What an owner's warehouse keeps in the console: its product list and which
 * product of each branch is which, its stock and every entry that changed it,
 * what it bought, what is owed and paid, and its counts.
 *
 * Nothing here is ever deleted with something else (restrictOnDelete): this is
 * the only place where it is written. A person may go; their name stays beside.
 *
 * None of these tables but the product list and the suppliers has a body_id:
 * the owner is reached through the warehouse or the product, so nothing has to
 * be rewritten when a place moves (InstitutionMoveService rewrites every table
 * that has both).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouse_products', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('body_id')->constrained()->restrictOnDelete();
            $table->string('sku', 64);
            $table->string('sku_key', 64);
            $table->string('name', 200);
            $table->string('category', 200)->nullable();
            $table->string('unit', 200)->nullable();
            // What a branch that does not know the product sells it for.
            $table->decimal('price', 18, 2)->nullable();
            $table->decimal('alert', 16, 3)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['body_id', 'sku_key']);
        });

        Schema::create('product_matches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_product_id')->constrained()->restrictOnDelete();
            // The branch. Its matches say nothing once it is gone.
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->string('sku', 64);
            $table->string('sku_key', 64);
            $table->string('name', 200);
            $table->string('item_id', 64)->nullable();
            $table->string('doubt', 12)->nullable();
            $table->json('seen')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('confirmed_by_name', 191)->nullable();
            $table->timestamps();
            $table->unique(['institution_id', 'sku_key']);
            $table->unique(['warehouse_product_id', 'institution_id']);
        });

        Schema::create('warehouse_stock', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_product_id')->constrained()->restrictOnDelete();
            $table->decimal('qty', 16, 3)->default(0);
            $table->decimal('value', 18, 2)->default(0);
            $table->decimal('last_cost', 18, 2)->nullable();
            $table->timestamps();
            $table->unique(['institution_id', 'warehouse_product_id']);
        });

        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('body_id')->constrained()->restrictOnDelete();
            $table->string('name', 191);
            $table->string('name_key', 191);
            $table->string('phone', 60)->nullable();
            $table->string('note', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['body_id', 'name_key']);
        });

        Schema::create('purchases', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('institution_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained()->restrictOnDelete();
            // goods; before: owed from before the warehouse was in the console, no goods with it; opening: what was in it on the first day.
            $table->string('kind', 12)->default('goods');
            $table->date('bought_on');
            $table->date('due_on')->nullable();
            $table->string('invoice', 100)->nullable();
            $table->string('note', 500)->nullable();
            $table->decimal('total', 18, 2)->default(0);
            $table->decimal('paid', 18, 2)->default(0);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_name', 191)->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_by_name', 191)->nullable();
            $table->string('cancelled_why', 500)->nullable();
            $table->timestamps();
            $table->index(['institution_id', 'bought_on']);
            $table->index(['supplier_id', 'cancelled_at']);
        });

        Schema::create('purchase_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_id')->constrained()->restrictOnDelete();
            $table->foreignId('institution_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_product_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('position');
            $table->decimal('qty', 16, 3);
            $table->decimal('unit_cost', 18, 2);
            $table->decimal('total', 18, 2);
            // Each correction: when, who, what it was, what it became, why.
            $table->json('corrections')->nullable();
            $table->timestamps();
            $table->unique(['purchase_id', 'position']);
        });

        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            // One sum given to a supplier: the same uuid on each purchase it was split over.
            $table->uuid('uuid');
            $table->foreignId('purchase_id')->constrained()->restrictOnDelete();
            $table->foreignId('institution_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained()->restrictOnDelete();
            $table->decimal('amount', 18, 2);
            $table->date('paid_on');
            $table->string('method', 16);
            $table->string('note', 500)->nullable();
            // Who handed the money over, when it was typed with the purchase itself.
            $table->boolean('with_purchase')->default(false);
            $table->string('paid_by', 191)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_name', 191)->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_by_name', 191)->nullable();
            $table->string('cancelled_why', 500)->nullable();
            $table->timestamps();
            $table->unique(['uuid', 'purchase_id']);
            $table->index(['supplier_id', 'paid_on']);
        });

        Schema::create('warehouse_counts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('institution_id')->constrained()->restrictOnDelete();
            // The warehouse while the count is open, nothing afterwards: one open count at a time.
            $table->unsignedBigInteger('open_at')->nullable()->unique();
            $table->string('note', 500)->nullable();
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('opened_by_name', 191)->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('closed_by_name', 191)->nullable();
            $table->timestamp('closed_at')->nullable();
            // What came of it: how many counted, equal, posted, and the products to count again.
            $table->json('result')->nullable();
            $table->timestamps();
        });

        Schema::create('warehouse_count_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_count_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_product_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_name', 191)->nullable();
            $table->decimal('qty', 16, 3);
            // What the books said when this number was typed, and their last entry then.
            $table->decimal('balance', 16, 3);
            $table->unsignedBigInteger('after_entry')->default(0);
            $table->timestamp('counted_at', 3);
            $table->unique(['warehouse_count_id', 'warehouse_product_id', 'user_id'], 'count_line_unique');
        });

        Schema::create('warehouse_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_product_id')->constrained()->restrictOnDelete();
            $table->string('kind', 24);
            $table->decimal('qty', 16, 3);
            $table->decimal('value', 18, 2);
            $table->decimal('qty_after', 16, 3);
            $table->decimal('value_after', 18, 2);
            $table->string('reason', 24)->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('purchase_line_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('branch_move_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('move_line')->nullable();
            $table->foreignId('warehouse_count_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_name', 191)->nullable();
            $table->date('happened_on');
            // Names the step: written a second time, it is refused.
            $table->string('once', 120)->unique();
            $table->timestamp('created_at', 3)->nullable();
            $table->index(['institution_id', 'warehouse_product_id', 'id'], 'entries_product');
            $table->index(['institution_id', 'happened_on'], 'entries_day');
            $table->index(['branch_move_id', 'kind']);
        });
    }

    public function down(): void
    {
        foreach (['warehouse_entries', 'warehouse_count_lines', 'warehouse_counts', 'supplier_payments', 'purchase_lines', 'purchases', 'suppliers', 'warehouse_stock', 'product_matches', 'warehouse_products'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
