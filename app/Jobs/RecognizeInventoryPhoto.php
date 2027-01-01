<?php

namespace App\Jobs;

use App\Models\InventoryBatch;
use App\Models\InventoryPhoto;
use App\Services\SerialRecognition;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class RecognizeInventoryPhoto implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;
    public int $backoff = 5;
    public int $timeout = 145;

    public function __construct(public int $batchId, public int $photoId) {}

    public function handle(SerialRecognition $recognition): void
    {
        $batch = InventoryBatch::find($this->batchId);
        $photo = $batch?->photos()->find($this->photoId);
        if ($photo?->status !== 'pending') {
            return;
        }

        try {
            $response = $recognition->analyze(Storage::disk('local')->path($photo->path), $batch->recognition_method);
        } catch (Throwable $exception) {
            if (! InventoryPhoto::whereKey($this->photoId)->exists()) {
                return;
            }

            throw $exception;
        }

        $result = $response['result'];
        $serial = trim($result['serial'] ?? '');
        $valid = preg_match(InventoryPhoto::SERIAL_PATTERN, $serial) === 1;

        DB::transaction(function () use ($response, $result, $serial, $valid) {
            $batch = InventoryBatch::lockForUpdate()->find($this->batchId);
            $photo = $batch?->photos()->find($this->photoId);
            if ($photo?->status !== 'pending') {
                return;
            }

            $photo->fill([
                'candidate' => $valid ? $serial : null,
                'model' => substr($response['model'], 0, 120),
                'recognition_ms' => $response['duration_ms'],
                'recognition_cost_jpy' => $response['cost_jpy'] ?? null,
                'status' => 'review',
                'reason' => $result['status'] === 'unreadable' ? '番号を読み取れませんでした。' : InventoryPhoto::REVIEW_PROMPT,
            ]);

            if ($batch->type === 'stocktake' && $valid && $result['status'] !== 'unreadable') {
                $batch->applyStocktakeReading($photo);
                return;
            }
            if ($valid && $result['status'] === 'clear') {
                if ($error = $batch->serialError($serial, $photo->id)) {
                    $photo->reason = $error;
                } elseif ($batch->type === 'inbound' || config('inventory.auto_register')) {
                    $batch->registerPhoto($photo, $serial);
                    return;
                } else {
                    $photo->reason = null;
                }
            }

            $photo->save();
        });
    }

    public function failed(?Throwable $exception): void
    {
        $reason = match ($exception?->getMessage()) {
            'NOT_AUTHENTICATED' => 'Codexにログインしてから、認識をやり直してください。',
            'INVALID_AI_PROVIDER' => '画像認識の利用経路の設定を確認してください。',
            'TESSERACT_FAILED' => 'Tesseract.jsで読み取れませんでした。再認識するか、番号を入力してください。',
            'OPENAI_NOT_CONFIGURED', 'OPENAI_AUTH_FAILED' => 'OpenAI APIキーと設定を確認してから、認識をやり直してください。',
            'OPENAI_MODEL_UNAVAILABLE' => 'OpenAI APIで利用できるモデルを設定してから、認識をやり直してください。',
            'TIMEOUT' => '画像認識が時間内に終わりませんでした。',
            default => '画像認識に失敗しました。再試行するか、番号を入力してください。',
        };

        InventoryPhoto::whereKey($this->photoId)->where('status', 'pending')
            ->update(['status' => 'review', 'reason' => $reason]);
    }
}
