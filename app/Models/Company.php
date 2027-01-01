<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Company extends Model
{
    protected $fillable = ['code', 'name'];

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function inventoryBatches(): HasMany
    {
        return $this->hasMany(InventoryBatch::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class)->orderBy('name')->orderBy('model_number');
    }

    public function units(): HasMany
    {
        return $this->hasMany(InventoryUnit::class);
    }

    public function activeStocktakes(): HasMany
    {
        return $this->inventoryBatches()->where('type', 'stocktake')->whereNull('completed_at');
    }

    public function hasActiveStocktakeFor(int $productId): bool
    {
        return $this->activeStocktakes()->where('product_id', $productId)->exists();
    }
}
