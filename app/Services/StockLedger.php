<?php

namespace App\Services;

use App\Models\Company;
use App\Models\InventoryBatch;
use App\Models\InventoryPhoto;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockLedger
{
    public function start(User $user, array $input): InventoryBatch
    {
        return DB::transaction(function () use ($user, $input) {
            $company = Company::lockForUpdate()->findOrFail($user->company_id);
            $this->checkAvailability($company, $input['type']);
            $batch = $company->inventoryBatches()->create($input);

            if ($batch->type === 'stocktake') {
                DB::table('stocktake_targets')->insertUsing(
                    ['inventory_batch_id', 'inventory_unit_id'],
                    $company->units()->where('product_id', $batch->product_id)->whereNotNull('active_key')
                        ->selectRaw('? as inventory_batch_id, id', [$batch->id])
                );
            }

            return $batch;
        });
    }

    private function checkAvailability(Company $company, string $type): void
    {
        if ($type === 'inbound' || ! $company->activeStocktake()) {
            return;
        }

        $message = $type === 'stocktake' ? '作業中の棚卸しがあります。' : '棚卸し中は出庫できません。棚卸しの完了後に出庫してください。';
        throw ValidationException::withMessages(['type' => $message]);
    }

    public function complete(User $user, InventoryBatch $batch, ?string $revision): void
    {
        DB::transaction(function () use ($user, $batch, $revision) {
            $company = Company::lockForUpdate()->findOrFail($user->company_id);
            $batch = $company->inventoryBatches()->lockForUpdate()->findOrFail($batch->id);
            if ($batch->completed_at) {
                return;
            }
            if ($batch->type === 'outbound') {
                $this->checkAvailability($company, $batch->type);
            }

            $photos = $batch->photos()->get();
            if ($revision !== null && $revision !== $batch->revision($photos)) {
                throw ValidationException::withMessages(['photos' => '撮影結果が変わりました。最新の内容を確認してください。']);
            }
            if ($batch->type === 'inbound' && $revision !== null) {
                foreach ($photos->where('status', 'review') as $photo) {
                    $serial = $photo->inboundSerial();
                    if ($serial === null || ! $photo->register($serial)) {
                        throw ValidationException::withMessages(['photos' => '番号を確認してください。重複や空欄がある場合は修正してください。']);
                    }
                    $photo->save();
                }
            }
            if ($photos->contains(fn ($photo) => $photo->status !== 'registered')) {
                throw ValidationException::withMessages(['photos' => '認識待ち・要確認の写真をすべて処理してください。']);
            }
            if ($batch->type !== 'stocktake' && $photos->isEmpty()) {
                throw ValidationException::withMessages(['photos' => '製品を1台以上撮影してください。']);
            }
            $now = now();
            foreach ($photos as $photo) {
                if ($batch->type === 'inbound') {
                    $this->receive($company, $batch, $photo, $user, $now);
                } elseif ($batch->type === 'outbound') {
                    $unit = $company->units()->where('product_id', $batch->product_id)
                        ->where('active_key', $photo->serial_key)->first();
                    if (! $unit) {
                        throw ValidationException::withMessages(['photos' => $photo->serial.' は現在在庫にありません。写真を確認してください。']);
                    }
                    $unit->update([
                        'active_key' => null, 'outbound_photo_id' => $photo->id,
                        'shipped_by' => $user->id, 'shipped_at' => $now,
                    ]);
                }
            }
            $batch->completed_at = $now;
            $batch->completed_by = $user->id;
            $batch->save();
        });
    }

    private function receive(Company $company, InventoryBatch $batch, InventoryPhoto $photo, User $user, Carbon $now): void
    {
        if ($company->units()->where('product_id', $batch->product_id)->where('active_key', $photo->serial_key)->exists()) {
            throw ValidationException::withMessages(['photos' => $photo->serial.' はすでに在庫中です。']);
        }

        $company->units()->create([
            'product_id' => $batch->product_id,
            'serial' => $photo->serial, 'serial_key' => $photo->serial_key, 'active_key' => $photo->serial_key,
            'inbound_photo_id' => $photo->id, 'received_at' => $now, 'received_by' => $user->id,
        ]);
    }

    public function adjust(User $user, InventoryBatch $batch, string $difference, int $id): void
    {
        DB::transaction(function () use ($user, $batch, $difference, $id) {
            $company = Company::lockForUpdate()->findOrFail($user->company_id);
            $batch = $company->inventoryBatches()->where('type', 'stocktake')->whereNotNull('completed_at')->findOrFail($batch->id);
            if ($company->activeStocktake()) {
                throw ValidationException::withMessages(['adjust' => '作業中の棚卸しを完了してから台帳を修正してください。']);
            }

            if ($difference === 'missing') {
                $unit = $batch->missing()->where('inventory_units.company_id', $company->id)->findOrFail($id);
                if ($unit->shipped_at) {
                    throw ValidationException::withMessages(['adjust' => 'この製品はすでに在庫から外れています。']);
                }
                $unit->update([
                    'active_key' => null, 'removed_by_stocktake_id' => $batch->id,
                    'shipped_by' => $user->id, 'shipped_at' => now(),
                ]);
                return;
            }

            $photo = $batch->extra()->findOrFail($id);
            if ($company->units()->where('product_id', $batch->product_id)->where('serial_key', $photo->serial_key)
                ->where('received_at', '>=', $batch->created_at)->exists()) {
                throw ValidationException::withMessages(['adjust' => '棚卸し開始後にこの番号の入荷記録があります。台帳を確認してください。']);
            }
            $this->receive($company, $batch, $photo, $user, now());
        });
    }
}
