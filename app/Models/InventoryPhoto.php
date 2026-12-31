<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class InventoryPhoto extends Model
{
    public const SERIAL_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9._\/-]{0,79}\z/';
    public const REVIEW_PROMPT = '番号を確認してください。';
    public const LEGACY_REVIEW_PROMPT = '試験運用中です。写真と認識候補を照合してください。';

    protected $fillable = [
        'capture_id', 'path', 'status', 'serial', 'serial_key', 'candidate', 'reason', 'model', 'recognition_ms',
        'recognition_cost_jpy',
    ];

    protected $casts = ['recognition_cost_jpy' => 'decimal:8'];

    public function batch(): BelongsTo
    {
        return $this->belongsTo(InventoryBatch::class, 'inventory_batch_id');
    }

    public function receivedUnit(): HasOne
    {
        return $this->hasOne(InventoryUnit::class, 'inbound_photo_id');
    }

    public function inboundSerial(): ?string
    {
        if ($this->status === 'registered') {
            return $this->serial;
        }

        // 入荷時の一括確認に、旧方式の認識候補と要確認の候補も含める。
        if ($this->status === 'review' && in_array($this->reason, [null, self::REVIEW_PROMPT, self::LEGACY_REVIEW_PROMPT], true)
            && preg_match(self::SERIAL_PATTERN, $this->candidate ?? '')) {
            return $this->candidate;
        }

        return null;
    }

    public function register(string $serial): bool
    {
        $key = hash('sha256', $serial);
        $duplicate = static::query()->where('inventory_batch_id', $this->inventory_batch_id)
            ->where('serial_key', $key)->whereKeyNot($this->id)->exists();
        if ($duplicate) {
            return false;
        }

        $this->fill(['status' => 'registered', 'serial' => $serial, 'serial_key' => $key, 'reason' => null]);

        return true;
    }
}
