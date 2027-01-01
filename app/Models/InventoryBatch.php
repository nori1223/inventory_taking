<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class InventoryBatch extends Model
{
    public const RECOGNITION_METHODS = [
        'tesseract' => 'Tesseract.js',
        'llm' => 'LLM',
    ];

    public const TYPES = ['stocktake' => '棚卸し', 'inbound' => '入荷', 'outbound' => '出庫'];

    protected $attributes = ['recognition_method' => 'tesseract', 'type' => 'inbound'];

    protected $fillable = ['stocktake_name', 'destination', 'recognition_method', 'type', 'product_id'];

    protected $casts = ['completed_at' => 'datetime'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function targets(): BelongsToMany
    {
        return $this->belongsToMany(InventoryUnit::class, 'stocktake_targets')->withPivot('remove_on_completion');
    }

    public function missing(): BelongsToMany
    {
        return $this->targets()->whereNotIn('inventory_units.serial_key', $this->photos()
            ->where('status', 'registered')->select('serial_key'));
    }

    public function extra(): HasMany
    {
        return $this->photos()->where('status', 'registered')
            ->whereNotIn('serial_key', $this->targets()->select('inventory_units.serial_key'));
    }

    public function label(): string
    {
        return self::TYPES[$this->type];
    }

    public function title(): string
    {
        return match ($this->type) {
            'stocktake' => $this->stocktake_name,
            'outbound' => $this->destination ?? '出庫先未入力',
            'inbound' => $this->product->label().' · '.$this->created_at->format('Y/m/d H:i'),
        };
    }

    public function listRoute(): string
    {
        return $this->type === 'stocktake' ? 'inventory.index' : 'inventory.'.$this->type;
    }

    public function assertOpen(): void
    {
        abort_if($this->completed_at, 409, 'この作業はすでに完了しています。');
    }

    public function revision(Collection $photos, ?Collection $targets = null): string
    {
        $data = $photos->sortBy('id')->values()->map(fn ($photo) => [
            $photo->id, $photo->status, $photo->serial, $photo->candidate, (bool) $photo->received_unit_exists,
            (bool) $photo->add_on_completion,
        ]);
        if ($this->type === 'stocktake') {
            $targets ??= $this->targets()->get();
            $data->push($targets->filter(fn ($unit) => $unit->pivot->remove_on_completion)->pluck('id')->sort()->values());
        }

        return hash('sha256', $data->toJson());
    }

    public function registerPhoto(InventoryPhoto $photo, string $serial): void
    {
        $previous = $photo->serial;
        if ($this->type === 'stocktake' && $photo->serial !== $serial) {
            $photo->add_on_completion = false;
            $this->targets()->wherePivot('remove_on_completion', true)
                ->where('inventory_units.serial_key', hash('sha256', $serial))
                ->get()->each(fn ($unit) => $unit->pivot->update(['remove_on_completion' => false]));
        }
        $photo->register($serial);
        $photo->save();
        if ($previous !== $serial) {
            $this->recheckDuplicate($previous);
        }
    }

    public function applyStocktakeReading(InventoryPhoto $photo): void
    {
        if ($error = $this->serialError($photo->candidate, $photo->id)) {
            $photo->reason = $error;
            $photo->save();
            return;
        }
        $this->registerPhoto($photo, $photo->candidate);
    }

    public function recheckDuplicate(?string $serial): void
    {
        if ($this->type !== 'stocktake' || $serial === null) {
            return;
        }
        $duplicate = $this->photos()->where('status', 'review')->where('candidate', $serial)
            ->orderBy('id')->get()->first(fn ($photo) => $photo->candidate === $serial);
        if ($duplicate) {
            $this->applyStocktakeReading($duplicate);
        }
    }

    public function serialError(string $serial, ?int $photoId = null): ?string
    {
        $key = hash('sha256', $serial);
        if ($this->photos()->where('serial_key', $key)->whereKeyNot($photoId)->exists()) {
            return $this->type === 'stocktake' ? '同じ番号の写真があります。番号を修正するか、重複した写真を削除してください。'
                : 'この'.$this->label().'で同じ番号が登録されています。';
        }
        if ($this->type === 'stocktake') {
            return null;
        }

        $units = InventoryUnit::where('company_id', $this->company_id)->where('product_id', $this->product_id);
        $active = (clone $units)->where('active_key', $key)->exists();
        if ($this->type === 'inbound') {
            return $active ? 'この番号はすでに在庫中です。' : null;
        }
        if ($active) {
            return null;
        }

        return $units->where('serial_key', $key)->exists() ? 'この番号は出庫済みです。' : 'この番号は台帳にありません。';
    }

    public function recognitionLabel(): string
    {
        return self::RECOGNITION_METHODS[$this->recognition_method];
    }

    public function photos(): HasMany
    {
        return $this->hasMany(InventoryPhoto::class);
    }

    public function receivedPhotos(): HasMany
    {
        return $this->photos()->has('receivedUnit');
    }
}
