<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InventoryBatch extends Model
{
    public const RECOGNITION_METHODS = [
        'tesseract' => 'Tesseract.js',
        'llm' => 'LLM',
    ];

    protected $attributes = ['recognition_method' => 'tesseract'];

    protected $fillable = ['name', 'recognition_method'];

    public function recognitionLabel(): string
    {
        return self::RECOGNITION_METHODS[$this->recognition_method];
    }

    public function photos(): HasMany
    {
        return $this->hasMany(InventoryPhoto::class);
    }
}
