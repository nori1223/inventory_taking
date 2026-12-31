<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    protected $fillable = ['name', 'model_number'];

    public function units(): HasMany
    {
        return $this->hasMany(InventoryUnit::class);
    }

    public function label(): string
    {
        return $this->model_number === '' ? $this->name : $this->name.'（'.$this->model_number.'）';
    }
}
