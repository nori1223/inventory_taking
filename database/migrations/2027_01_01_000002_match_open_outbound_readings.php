<?php

use App\Models\InventoryBatch;
use App\Models\InventoryPhoto;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        InventoryBatch::where('type', 'outbound')->whereNull('completed_at')->eachById(function (InventoryBatch $batch) {
            DB::transaction(function () use ($batch) {
                $batch = InventoryBatch::whereNull('completed_at')->lockForUpdate()->find($batch->id);
                if (! $batch) {
                    return;
                }

                $photos = $batch->photos()->where('status', 'review')->whereNotNull('candidate')
                    ->where(fn ($query) => $query->whereNull('reason')->orWhereIn('reason', [
                        InventoryPhoto::REVIEW_PROMPT, InventoryPhoto::LEGACY_REVIEW_PROMPT,
                    ]))->orderBy('id')->get();
                foreach ($photos as $photo) {
                    if (preg_match(InventoryPhoto::SERIAL_PATTERN, $photo->candidate)) {
                        $batch->applyReading($photo);
                    }
                }
            });
        });
    }

    public function down(): void
    {
        // 後から修正された番号と区別できないため、照合結果を保持する。
    }
};
