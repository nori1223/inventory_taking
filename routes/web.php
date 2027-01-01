<?php

use App\Http\Controllers\InventoryController;
use App\Http\Controllers\LedgerController;
use App\Http\Controllers\LoginController;
use App\Http\Controllers\PasswordController;
use App\Http\Controllers\ProductController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::view('/login', 'auth.login')->name('login')->middleware('cache.headers:private;no_store');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:10,1');
});
Route::post('/logout', [LoginController::class, 'destroy'])->name('logout')->middleware('auth');

Route::middleware(['auth', 'auth.session', 'can:access-inventory', 'cache.headers:private;no_store'])->group(function () {
    Route::view('/password', 'auth.password')->name('password.edit');
    Route::patch('/password', [PasswordController::class, 'update'])->name('password.update')->middleware('throttle:10,1');
    Route::get('/products', [ProductController::class, 'index'])->name('inventory.products');
    Route::post('/products', [ProductController::class, 'store'])->name('inventory.products.store');
    Route::patch('/products/{product}', [ProductController::class, 'update'])->whereNumber('product')->name('inventory.products.update');
    Route::delete('/products/{product}', [ProductController::class, 'destroy'])->whereNumber('product')->name('inventory.products.destroy');
});

Route::controller(LedgerController::class)
    ->middleware(['auth', 'auth.session', 'can:access-inventory', 'cache.headers:private;no_store'])
    ->name('inventory.')->group(function () {
        Route::get('/ledger', 'index')->name('ledger');
        Route::get('/ledger/{unit}', 'show')->whereNumber('unit')->name('unit');
    });

Route::controller(InventoryController::class)
    ->middleware(['auth', 'auth.session', 'can:access-inventory', 'cache.headers:private;no_store'])
    ->name('inventory.')->scopeBindings()->group(function () {
        Route::get('/', 'index')->defaults('type', 'stocktake')->name('index');
        Route::get('/inbound', 'index')->defaults('type', 'inbound')->name('inbound');
        Route::get('/outbound', 'index')->defaults('type', 'outbound')->name('outbound');
        Route::post('/batches', 'create')->name('create');
        Route::post('/batches/{batch}/complete', 'complete')->name('complete');
        Route::get('/batches/{batch}/differences', 'differences')->name('differences');
        Route::post('/batches/{batch}/adjust', 'adjust')->name('adjust');
        Route::patch('/batches/{batch}/decision', 'decision')->name('decision');
        Route::get('/batches/{batch}', 'show')->name('show');
        Route::delete('/batches/{batch}', 'destroy')->name('destroy');
        Route::get('/batches/{batch}/capture', 'capture')->name('capture');
        Route::get('/batches/{batch}/summary', 'summary')->name('summary');
        Route::get('/batches/{batch}/state', 'state')->name('state');
        Route::post('/batches/{batch}/photos', 'upload')->name('upload');
        Route::get('/batches/{batch}/photos/{photo}', 'image')->name('image');
        Route::patch('/batches/{batch}/photos/{photo}', 'register')->name('register');
        Route::post('/batches/{batch}/photos/{photo}/receive', 'receive')->name('receive');
        Route::post('/batches/{batch}/photos/{photo}/retry', 'retry')->name('retry');
        Route::delete('/batches/{batch}/photos/{photo}', 'remove')->name('remove');
    });
