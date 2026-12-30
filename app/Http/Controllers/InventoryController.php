<?php

namespace App\Http\Controllers;

use App\Jobs\RecognizeInventoryPhoto;
use App\Models\InventoryBatch;
use App\Models\InventoryPhoto;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Throwable;

class InventoryController extends Controller
{
    public function index(Request $request)
    {
        $batches = $request->user()->company->inventoryBatches()
            ->withCount(['photos as registered_count' => fn ($query) => $query->where('status', 'registered')])
            ->latest('id')->paginate(15);

        return view('inventory.index', [
            'batches' => $batches,
            'deleteNotice' => $request->session()->pull('inventory.batch_delete'),
        ]);
    }

    public function create(Request $request)
    {
        $batch = $request->user()->company->inventoryBatches()->create($request->validate([
            'name' => ['required', 'string', 'max:100'],
            'recognition_method' => ['sometimes', 'required', 'string', Rule::in(array_keys(InventoryBatch::RECOGNITION_METHODS))],
        ]));

        return redirect()->route('inventory.show', $batch);
    }

    public function show(Request $request, InventoryBatch $batch)
    {
        return view('inventory.show', [
            'batch' => $batch,
            'state' => $this->batchState($batch),
            'aiDetails' => $request->query('ai_details') === '1',
        ]);
    }

    public function destroy(Request $request, InventoryBatch $batch)
    {
        $paths = DB::transaction(function () use ($batch) {
            $batch = InventoryBatch::lockForUpdate()->findOrFail($batch->id);
            $paths = $batch->photos()->pluck('path')->all();
            $batch->delete();

            return $paths;
        });

        $cleanupFailed = ! Storage::disk('local')->delete($paths);
        if ($cleanupFailed) {
            Log::warning('入荷情報の削除後、写真ファイルの削除に失敗しました。', ['batch_id' => $batch->id, 'paths' => $paths]);
        }

        $request->session()->put('inventory.batch_delete', ['cleanup_failed' => $cleanupFailed]);

        return redirect()->route('inventory.index');
    }

    public function capture(InventoryBatch $batch)
    {
        return view('inventory.capture', ['batch' => $batch, 'state' => $this->batchSummary($batch)]);
    }

    public function summary(InventoryBatch $batch)
    {
        return response()->json($this->batchSummary($batch));
    }

    public function state(Request $request, InventoryBatch $batch)
    {
        return response()->json($this->batchState($batch, $request->query('ai_details') === '1'));
    }

    public function upload(Request $request, InventoryBatch $batch)
    {
        $request->validate([
            'capture_id' => ['required', 'uuid'],
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ]);

        $path = null;
        try {
            $result = DB::transaction(function () use ($request, $batch, &$path) {
                $batch = InventoryBatch::lockForUpdate()->findOrFail($batch->id);
                $captureId = strtolower($request->string('capture_id')->toString());
                $existing = $batch->photos()->where('capture_id', $captureId)->first();
                $saved = $batch->photos()->count();
                if ($existing) {
                    return ['photo_id' => $existing->id, 'saved' => $saved];
                }

                $image = $request->file('image');
                $filename = $captureId.'.'.$image->extension();
                $path = $image->storeAs('inventory/'.$batch->id, $filename, 'local');
                abort_unless($path, 500, '写真を保存できませんでした。');

                $photo = $batch->photos()->create(['capture_id' => $captureId, 'path' => $path]);
                Bus::dispatch(new RecognizeInventoryPhoto($batch->id, $photo->id));

                return ['photo_id' => $photo->id, 'saved' => $saved + 1];
            });
        } catch (Throwable $exception) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }

            throw $exception;
        }

        return response()->json($result, 201);
    }

    public function image(InventoryBatch $batch, InventoryPhoto $photo)
    {
        return Storage::disk('local')->response($photo->path);
    }

    public function register(Request $request, InventoryBatch $batch, InventoryPhoto $photo)
    {
        $input = $request->validate([
            'serial' => ['required', 'string', 'regex:'.InventoryPhoto::SERIAL_PATTERN],
            'review_only' => ['sometimes', 'boolean'],
        ], ['serial.regex' => 'シリアル番号の形式が正しくありません。']);
        $serial = $input['serial'];
        $reviewOnly = $input['review_only'] ?? false;
        DB::transaction(function () use ($batch, $photo, $serial, $reviewOnly) {
            $batch = InventoryBatch::lockForUpdate()->findOrFail($batch->id);
            $photo = $batch->photos()->findOrFail($photo->id);
            abort_if($photo->status === 'pending', 409, '認識処理が終わるまでお待ちください。');

            if ($reviewOnly && $photo->status !== 'review') {
                abort_unless($photo->status === 'registered' && $photo->serial === $serial, 409, '確認状態が変わりました。最新の結果を確認してください。');

                return;
            }

            if (! $photo->register($serial)) {
                throw ValidationException::withMessages(['serial' => 'この入荷分に同じ番号が登録されています。']);
            }

            $photo->save();
        });

        return response()->noContent();
    }

    public function retry(InventoryBatch $batch, InventoryPhoto $photo)
    {
        DB::transaction(function () use ($batch, $photo) {
            $batch = InventoryBatch::lockForUpdate()->findOrFail($batch->id);
            $photo = $batch->photos()->findOrFail($photo->id);
            abort_unless($photo->status === 'review', 409, '現在の状態では再認識できません。');
            $photo->update([
                'status' => 'pending',
                'candidate' => null,
                'reason' => null,
                'model' => null,
                'recognition_ms' => null,
                'recognition_cost_jpy' => null,
            ]);
            Bus::dispatch(new RecognizeInventoryPhoto($batch->id, $photo->id));
        });

        return response()->noContent();
    }

    public function remove(InventoryBatch $batch, InventoryPhoto $photo)
    {
        $path = DB::transaction(function () use ($batch, $photo) {
            $batch = InventoryBatch::lockForUpdate()->findOrFail($batch->id);
            $photo = $batch->photos()->findOrFail($photo->id);
            abort_if($photo->status === 'pending', 409, '認識処理が終わるまでお待ちください。');
            $photo->delete();

            return $photo->path;
        });
        Storage::disk('local')->delete($path);

        return response()->noContent();
    }

    public function csv(InventoryBatch $batch)
    {
        $records = $this->exportSerials($batch);

        return response()->streamDownload(function () use ($records) {
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, ['連番', 'シリアル番号'], escape: '', eol: "\r\n");
            foreach ($records as $index => $serial) {
                fputcsv($output, [$index + 1, $serial], escape: '', eol: "\r\n");
            }
            fclose($output);
        }, 'inventory-'.$batch->id.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function excel(InventoryBatch $batch)
    {
        $records = $this->exportSerials($batch);

        return response()->streamDownload(function () use ($records) {
            $workbook = new Spreadsheet;
            try {
                $sheet = $workbook->getActiveSheet();
                $sheet->setTitle('シリアル番号');
                $sheet->fromArray(['連番', 'シリアル番号'], startCell: 'A1');
                $sheet->getStyle('A1:B1')->getFont()->setBold(true);
                $sheet->freezePane('A2');
                $sheet->getColumnDimension('A')->setWidth(10);
                $sheet->getColumnDimension('B')->setAutoSize(true);

                foreach ($records as $index => $serial) {
                    $row = $index + 2;
                    $sheet->setCellValue('A'.$row, $index + 1);
                    $sheet->setCellValueExplicit('B'.$row, $serial, DataType::TYPE_STRING);
                }

                (new Xlsx($workbook))->save('php://output');
            } finally {
                $workbook->disconnectWorksheets();
            }
        }, 'inventory-'.$batch->id.'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function exportSerials(InventoryBatch $batch): Collection
    {
        return DB::transaction(function () use ($batch) {
            $batch = InventoryBatch::lockForUpdate()->findOrFail($batch->id);
            $records = $batch->photos()->where('status', 'registered')->oldest('id')->pluck('serial');
            abort_unless(
                $records->isNotEmpty() && $records->count() === $batch->photos()->count(),
                409,
                '出力するには、写真を1枚以上保存し、すべてのシリアル番号を登録してください。',
            );

            return $records;
        });
    }

    private function batchSummary(InventoryBatch $batch): array
    {
        $counts = $batch->photos()->select('status')->selectRaw('COUNT(*) AS total')
            ->groupBy('status')->pluck('total', 'status');

        return $this->summaryCounts($counts);
    }

    private function summaryCounts(Collection $counts): array
    {
        return [
            'saved' => (int) $counts->sum(),
            'pending' => (int) $counts->get('pending', 0),
            'review' => (int) $counts->get('review', 0),
            'registered' => (int) $counts->get('registered', 0),
        ];
    }

    private function batchState(InventoryBatch $batch, bool $aiDetails = false): array
    {
        $photos = $batch->photos()->latest('id')->get();
        $summary = $this->summaryCounts($photos->countBy('status'));
        $registered = $summary['registered'];

        return [
            ...$summary,
            'can_export' => $registered > 0 && $registered === $summary['saved'],
            'auto_register' => (bool) config('inventory.auto_register'),
            'photos' => $photos->where('status', 'review')->concat($photos->where('status', 'registered')->values())->map(
                fn (InventoryPhoto $photo) => [
                    'id' => $photo->id,
                    'status' => $photo->status,
                    'serial' => $photo->serial,
                    'candidate' => $photo->candidate,
                    'reason' => $photo->reason === '試験運用中です。写真と認識候補を照合してください。' ? null : $photo->reason,
                    'recognition_ms' => $photo->recognition_ms,
                    ...($aiDetails ? ['recognition_cost_jpy' => $photo->recognition_cost_jpy] : []),
                    'image' => route('inventory.image', [$batch, $photo]),
                    'register' => route('inventory.register', [$batch, $photo]),
                    'retry' => route('inventory.retry', [$batch, $photo]),
                    'remove' => route('inventory.remove', [$batch, $photo]),
                ],
            )->values(),
        ];
    }
}
