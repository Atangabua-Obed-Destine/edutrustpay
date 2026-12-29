<?php

use App\Http\Controllers\Body\Warehouse\CountController;
use App\Http\Controllers\Body\Warehouse\HistoryController;
use App\Http\Controllers\Body\Warehouse\HomeController;
use App\Http\Controllers\Body\Warehouse\LossController;
use App\Http\Controllers\Body\Warehouse\MatchingController;
use App\Http\Controllers\Body\Warehouse\MoveController;
use App\Http\Controllers\Body\Warehouse\OpeningController;
use App\Http\Controllers\Body\Warehouse\PlaceController;
use App\Http\Controllers\Body\Warehouse\ProductController;
use App\Http\Controllers\Body\Warehouse\PurchaseController;
use App\Http\Controllers\Body\Warehouse\SendController;
use App\Http\Controllers\Body\Warehouse\SupplierController;
use App\Http\Middleware\OpenWarehouse;
use Illuminate\Support\Facades\Route;

/*
 * An owner's warehouse, kept in this console (contract 1.12). Inside the body
 * group: signed in, name "body.", path "/body".
 *
 * OpenWarehouse reads {warehouse} as one of the owner's warehouses this person
 * may open, and gives the controllers App\Services\Warehouse\Here. The other
 * parameters are read by them through it: nothing here is bound by itself, for
 * a model bound by its uuid alone could be another owner's.
 */
Route::prefix('warehouse')->name('warehouse.')->middleware('permission:warehouse.view')->group(function () {
    Route::get('/', [PlaceController::class, 'index'])->name('index');
    Route::middleware('permission:institution.create')->group(function () {
        Route::get('add', [PlaceController::class, 'create'])->name('create');
        Route::post('/', [PlaceController::class, 'store'])->name('store');
    });

    Route::prefix('{warehouse}')->whereUuid('warehouse')->middleware(OpenWarehouse::class)->group(function () {
        Route::get('/', [HomeController::class, 'show'])->name('home');

        Route::middleware('permission:institution.update')->group(function () {
            Route::get('settings', [PlaceController::class, 'edit'])->name('settings');
            Route::put('settings', [PlaceController::class, 'update'])->name('settings.update');
        });

        // The product list, and what is held of each.
        Route::get('products', [ProductController::class, 'index'])->name('products');
        Route::get('products.xlsx', [ProductController::class, 'export'])->name('products.export');
        Route::middleware('permission:warehouse.products')->group(function () {
            Route::get('products/add', [ProductController::class, 'create'])->name('products.create');
            Route::post('products', [ProductController::class, 'store'])->name('products.store');
            Route::get('products/nearest', [ProductController::class, 'nearest'])->name('products.nearest');
            Route::get('products/import', [ProductController::class, 'import'])->name('products.import');
            Route::post('products/import', [ProductController::class, 'saveImport'])->name('products.import.store');
            Route::get('products/{product}/edit', [ProductController::class, 'edit'])->whereUuid('product')->name('products.edit');
            Route::put('products/{product}', [ProductController::class, 'update'])->whereUuid('product')->name('products.update');

            // Which product of a branch is which of the list.
            Route::get('matching', [MatchingController::class, 'index'])->name('matching');
            Route::post('matching', [MatchingController::class, 'confirm'])->name('matching.confirm');
            Route::post('matching/undo', [MatchingController::class, 'undo'])->name('matching.undo');
            Route::post('matching/settle', [MatchingController::class, 'settle'])->name('matching.settle');
        });
        Route::get('products/{product}', [ProductController::class, 'show'])->whereUuid('product')->name('products.show');

        // The first stock.
        Route::middleware(['permission:warehouse.count', 'permission:warehouse.costs'])->group(function () {
            Route::get('opening', [OpeningController::class, 'create'])->name('opening');
            Route::post('opening', [OpeningController::class, 'store'])->name('opening.store');
        });

        // What it buys.
        Route::get('purchases', [PurchaseController::class, 'index'])->middleware('permission:warehouse.purchase|warehouse.costs')->name('purchases');
        Route::get('purchases.xlsx', [PurchaseController::class, 'export'])->middleware('permission:warehouse.costs')->name('purchases.export');
        Route::middleware('permission:warehouse.purchase')->group(function () {
            Route::get('purchases/add', [PurchaseController::class, 'create'])->name('purchases.create');
            Route::post('purchases', [PurchaseController::class, 'store'])->name('purchases.store');
        });
        Route::get('purchases/{purchase}', [PurchaseController::class, 'show'])->whereUuid('purchase')->middleware('permission:warehouse.purchase|warehouse.costs')->name('purchases.show');
        Route::middleware(['permission:warehouse.purchase', 'permission:warehouse.costs'])->group(function () {
            Route::post('purchases/{purchase}/lines/{line}', [PurchaseController::class, 'correct'])->whereUuid('purchase')->whereNumber('line')->name('purchases.correct');
            Route::post('purchases/{purchase}/cancel', [PurchaseController::class, 'cancel'])->whereUuid('purchase')->name('purchases.cancel');
        });

        // Whom it buys from, and what is owed.
        Route::middleware('permission:warehouse.costs')->group(function () {
            Route::get('suppliers', [SupplierController::class, 'index'])->name('suppliers');
            Route::get('suppliers.xlsx', [SupplierController::class, 'export'])->name('suppliers.export');
            Route::get('suppliers/{supplier}', [SupplierController::class, 'show'])->whereUuid('supplier')->name('suppliers.show');
            Route::middleware('permission:warehouse.purchase')->group(function () {
                Route::post('suppliers', [SupplierController::class, 'store'])->name('suppliers.store');
                Route::put('suppliers/{supplier}', [SupplierController::class, 'update'])->whereUuid('supplier')->name('suppliers.update');
                Route::post('suppliers/{supplier}/owed', [SupplierController::class, 'owed'])->whereUuid('supplier')->name('suppliers.owed');
            });
            Route::middleware('permission:warehouse.pay')->group(function () {
                Route::post('suppliers/{supplier}/pay', [SupplierController::class, 'pay'])->whereUuid('supplier')->name('suppliers.pay');
                Route::post('suppliers/{supplier}/payments/{payment}/cancel', [SupplierController::class, 'cancelPayment'])->whereUuid(['supplier', 'payment'])->name('suppliers.payments.cancel');
            });
        });

        // Goods between it and the branches.
        Route::get('deliveries', [MoveController::class, 'index'])->name('moves');
        Route::get('deliveries.xlsx', [MoveController::class, 'export'])->name('moves.export');
        Route::middleware('permission:warehouse.send')->group(function () {
            Route::get('send', [SendController::class, 'create'])->name('send');
            Route::post('send', [SendController::class, 'store'])->name('send.store');
            Route::post('deliveries/{move}/answer', [MoveController::class, 'answer'])->whereUuid('move')->name('moves.answer');
            Route::post('deliveries/{move}/refuse', [MoveController::class, 'refuse'])->whereUuid('move')->name('moves.refuse');
            Route::post('deliveries/{move}/take-back', [MoveController::class, 'takeBack'])->whereUuid('move')->name('moves.take-back');
            Route::post('deliveries/{move}/came-back', [MoveController::class, 'cameBack'])->whereUuid('move')->name('moves.came-back');
        });
        Route::post('deliveries/{move}/receive', [MoveController::class, 'receive'])->whereUuid('move')->middleware('permission:warehouse.receive')->name('moves.receive');
        Route::get('deliveries/{move}', [MoveController::class, 'show'])->whereUuid('move')->name('moves.show');
        Route::get('deliveries/{move}/note', [MoveController::class, 'note'])->whereUuid('move')->name('moves.note');

        // Counting, and what is lost.
        Route::get('counts', [CountController::class, 'index'])->name('counts');
        Route::get('counts/{count}', [CountController::class, 'show'])->whereNumber('count')->name('counts.show');
        Route::middleware('permission:warehouse.count')->group(function () {
            Route::post('counts', [CountController::class, 'store'])->name('counts.store');
            Route::put('counts/{count}', [CountController::class, 'say'])->whereNumber('count')->name('counts.say');
            Route::post('counts/{count}/again', [CountController::class, 'again'])->whereNumber('count')->name('counts.again');
            Route::post('counts/{count}/close', [CountController::class, 'close'])->whereNumber('count')->name('counts.close');
            Route::post('counts/{count}/drop', [CountController::class, 'drop'])->whereNumber('count')->name('counts.drop');
            Route::get('losses/add', [LossController::class, 'create'])->name('losses.create');
            Route::post('losses', [LossController::class, 'store'])->name('losses.store');
        });

        Route::get('history', [HistoryController::class, 'index'])->name('history');
        Route::get('history.xlsx', [HistoryController::class, 'export'])->name('history.export');
    });
});
