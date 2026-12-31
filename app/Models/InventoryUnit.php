<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class InventoryUnit extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'product_id', 'serial', 'serial_key', 'active_key', 'inbound_photo_id', 'outbound_photo_id',
        'received_at', 'shipped_at', 'received_by', 'shipped_by', 'removed_by_stocktake_id',
    ];

    protected $casts = ['received_at' => 'datetime', 'shipped_at' => 'datetime'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function inboundPhoto(): BelongsTo
    {
        return $this->belongsTo(InventoryPhoto::class);
    }

    public function outboundPhoto(): BelongsTo
    {
        return $this->belongsTo(InventoryPhoto::class);
    }

    public function stocktakes(): BelongsToMany
    {
        return $this->belongsToMany(InventoryBatch::class, 'stocktake_targets');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function shipper(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shipped_by');
    }

    public function removal(): BelongsTo
    {
        return $this->belongsTo(InventoryBatch::class, 'removed_by_stocktake_id');
    }
}
