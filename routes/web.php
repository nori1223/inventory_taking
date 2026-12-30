<?php

use App\Http\Controllers\InventoryController;
use App\Http\Controllers\LoginController;
use App\Http\Controllers\PasswordController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::view('/login', 'auth.login')->name('login')->middleware('cache.headers:private;no_store');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:10,1');
});
Route::post('/logout', [LoginController::class, 'destroy'])->name('logout')->middleware('auth');

Route::middleware(['auth', 'auth.session', 'can:access-inventory', 'cache.headers:private;no_store'])->group(function () {
    Route::view('/password', 'auth.password')->name('password.edit');
    Route::patch('/password', [PasswordController::class, 'update'])->name('password.update')->middleware('throttle:10,1');
});

Route::controller(InventoryController::class)
    ->middleware(['auth', 'auth.session', 'can:access-inventory', 'cache.headers:private;no_store'])
    ->name('inventory.')->scopeBindings()->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/batches', 'create')->name('create');
        Route::get('/batches/{batch}', 'show')->name('show');
        Route::delete('/batches/{batch}', 'destroy')->name('destroy');
        Route::get('/batches/{batch}/capture', 'capture')->name('capture');
        Route::get('/batches/{batch}/summary', 'summary')->name('summary');
        Route::get('/batches/{batch}/state', 'state')->name('state');
        Route::post('/batches/{batch}/photos', 'upload')->name('upload');
        Route::get('/batches/{batch}/photos/{photo}', 'image')->name('image');
        Route::patch('/batches/{batch}/photos/{photo}', 'register')->name('register');
        Route::post('/batches/{batch}/photos/{photo}/retry', 'retry')->name('retry');
        Route::delete('/batches/{batch}/photos/{photo}', 'remove')->name('remove');
        Route::get('/batches/{batch}/csv', 'csv')->name('csv');
        Route::get('/batches/{batch}/excel', 'excel')->name('excel');
    });
