<?php

namespace App\Providers;

use App\Hashing\InventoryPasswordHasher;
use App\Models\InventoryBatch;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Hash::extend('inventory', fn ($app) => new InventoryPasswordHasher($app['config']->get('hashing.argon')));

        Gate::define('access-inventory', fn (User $user): bool => $user->company_id !== null);

        Route::bind('batch', fn (string $id): InventoryBatch => InventoryBatch::query()
            ->where('company_id', request()->user()?->company_id)
            ->findOrFail($id));
    }
}
