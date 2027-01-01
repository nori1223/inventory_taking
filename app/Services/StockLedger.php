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
            if (! $company->products()->whereKey($input['product_id'])->exists()) {
                throw ValidationException::withMessages(['product_id' => '自社の製品を選択してください。']);
            }
            $this->checkAvailability($company, $input['type'], $input['product_id']);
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

    private function checkAvailability(Company $company, string $type, int $productId): void
    {
        if ($type === 'inbound' || ! $company->hasActiveStocktakeFor($productId)) {
            return;
        }

        $message = $type === 'stocktake' ? 'この製品はすでに棚卸し中です。' : 'この製品は棚卸しの完了後に出庫できます。';
        throw ValidationException::withMessages(['type' => $message]);
    }

    public function receiveOne(User $user, InventoryBatch $batch, InventoryPhoto $photo, string $serial): void
    {
        DB::transaction(function () use ($user, $batch, $photo, $serial) {
            $company = Company::lockForUpdate()->findOrFail($user->company_id);
            $batch = $company->inventoryBatches()->where('type', 'inbound')->lockForUpdate()->findOrFail($batch->id);
            $photo = $batch->photos()->findOrFail($photo->id);
            if ($photo->receivedUnit()->exists()) {
                return;
            }
            $batch->assertOpen();
            abort_unless($photo->inboundSerial() === $serial, 409, '番号が変わりました。最新の認識結果を確認してください。');
            $this->receive($company, $batch, $photo, $user, now());
            $this->finishIfReceived($user, $batch);
        });
    }

    public function finishIfReceived(User $user, InventoryBatch $batch): void
    {
        if ($batch->type === 'inbound' && $batch->receivedPhotos()->exists()
            && ! $batch->photos()->doesntHave('receivedUnit')->exists()) {
            $this->finish($user, $batch, now());
        }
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
                $this->checkAvailability($company, $batch->type, $batch->product_id);
            }

            $photos = $batch->photos()->withExists('receivedUnit')->get();
            if (($revision !== null || $batch->type === 'stocktake') && $revision !== $batch->revision($photos)) {
                throw ValidationException::withMessages(['photos' => '撮影結果または対応が変わりました。最新の内容を確認してください。']);
            }
            if (($batch->type !== 'inbound' || $revision === null)
                && $photos->contains(fn ($photo) => $photo->status !== 'registered')) {
                throw ValidationException::withMessages(['photos' => '認識待ち・要確認の写真をすべて処理してください。']);
            }
            if ($batch->type !== 'stocktake' && $photos->isEmpty()) {
                throw ValidationException::withMessages(['photos' => '製品を1台以上撮影してください。']);
            }
            $now = now();
            if ($batch->type === 'stocktake') {
                foreach ($batch->missing()->wherePivot('remove_on_completion', true)->get() as $unit) {
                    $this->removeMissing($user, $batch, $unit, $now);
                }
                foreach ($batch->extra()->where('add_on_completion', true)->get() as $photo) {
                    $this->addExtra($user, $company, $batch, $photo, $now);
                }
            }
            foreach ($photos as $photo) {
                if ($batch->type === 'inbound') {
                    if (! $photo->received_unit_exists) {
                        $this->receive($company, $batch, $photo, $user, $now);
                    }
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
            $this->finish($user, $batch, $now);
        });
    }

    private function finish(User $user, InventoryBatch $batch, Carbon $now): void
    {
        $batch->completed_at = $now;
        $batch->completed_by = $user->id;
        $batch->save();
    }

    private function receive(Company $company, InventoryBatch $batch, InventoryPhoto $photo, User $user, Carbon $now): void
    {
        if ($photo->status !== 'registered') {
            $serial = $photo->inboundSerial();
            if ($serial === null || ! $photo->register($serial)) {
                throw ValidationException::withMessages(['photos' => '番号を確認してください。重複や空欄がある場合は修正してください。']);
            }
            $photo->save();
        }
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
            if ($company->hasActiveStocktakeFor($batch->product_id)) {
                throw ValidationException::withMessages(['adjust' => 'この製品の棚卸しを完了してから台帳を修正してください。']);
            }

            if ($difference === 'missing') {
                $unit = $batch->missing()->where('inventory_units.company_id', $company->id)->findOrFail($id);
                $this->removeMissing($user, $batch, $unit, now());
                return;
            }

            $photo = $batch->extra()->findOrFail($id);
            $this->addExtra($user, $company, $batch, $photo, now());
        });
    }

    private function removeMissing(User $user, InventoryBatch $batch, \App\Models\InventoryUnit $unit, Carbon $now): void
    {
        if ($unit->shipped_at) {
            throw ValidationException::withMessages(['adjust' => $unit->serial.' はすでに在庫から外れています。']);
        }
        $unit->update([
            'active_key' => null, 'removed_by_stocktake_id' => $batch->id,
            'shipped_by' => $user->id, 'shipped_at' => $now,
        ]);
    }

    private function addExtra(User $user, Company $company, InventoryBatch $batch, InventoryPhoto $photo, Carbon $now): void
    {
        if ($company->units()->where('product_id', $batch->product_id)->where('serial_key', $photo->serial_key)
            ->where('received_at', '>=', $batch->created_at)->exists()) {
            throw ValidationException::withMessages(['adjust' => $photo->serial.' は棚卸し開始後に入荷しています。台帳を確認してください。']);
        }
        $this->receive($company, $batch, $photo, $user, $now);
    }
}
