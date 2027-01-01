<?php

namespace App\Http\Controllers;

use App\Jobs\RecognizeInventoryPhoto;
use App\Models\InventoryBatch;
use App\Models\InventoryPhoto;
use App\Services\StockLedger;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class InventoryController extends Controller
{
    public function index(Request $request, string $type)
    {
        $company = $request->user()->company;
        $products = $company->products()->get();
        $filter = $request->query('product_id');
        $query = $company->inventoryBatches()->where('type', $type)->with('product')
            ->withCount(['photos as registered_count' => fn ($query) => $query->where('status', 'registered')])
            ->latest('id');
        if ($type === 'inbound') {
            $query->withCount(['photos', 'receivedPhotos']);
        }
        if ($type === 'stocktake') {
            $query->withCount(['targets', 'targets as matched_count' => fn ($targets) => $targets
                ->whereExists(fn ($photos) => $photos->from('inventory_photos')
                    ->whereColumn('inventory_photos.inventory_batch_id', 'inventory_batches.id')
                    ->whereColumn('inventory_photos.serial_key', 'inventory_units.serial_key')
                    ->where('inventory_photos.status', 'registered'))]);
        }

        $history = (clone $query)->whereNotNull('completed_at');
        if ($filter !== null) {
            abort_unless($products->contains('id', $filter), 404);
            $history->where('product_id', $filter);
        }

        $active = (clone $query)->whereNull('completed_at')->get();
        $stocktakes = $type === 'stocktake' ? $active : $company->activeStocktakes()->get();

        return view('inventory.index', [
            'products' => $products,
            'filter' => $filter,
            'type' => $type,
            'label' => InventoryBatch::TYPES[$type],
            'active' => $active,
            'history' => $history->paginate(15)->withQueryString(),
            'stocktakeProductIds' => $stocktakes->pluck('product_id')->unique(),
            'stockCount' => $company->units()->whereNotNull('active_key')->count(),
            'deleteNotice' => $request->session()->pull('inventory.batch_delete'),
        ]);
    }

    public function create(Request $request, StockLedger $ledger)
    {
        $input = $request->validate([
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('company_id', $request->user()->company_id)],
            'type' => ['sometimes', 'required', Rule::in(array_keys(InventoryBatch::TYPES))],
            'stocktake_name' => ['exclude_unless:type,stocktake', 'required', 'string', 'max:100'],
            'destination' => ['exclude_unless:type,outbound', 'nullable', 'string', 'max:100'],
            'recognition_method' => ['sometimes', 'required', 'string', Rule::in(array_keys(InventoryBatch::RECOGNITION_METHODS))],
        ], ['product_id.required' => '製品を選択してください。', 'product_id.exists' => '自社の製品を選択してください。']);
        $input['type'] ??= 'inbound';
        $batch = $ledger->start($request->user(), $input);

        return redirect()->route('inventory.show', $batch);
    }

    public function receive(Request $request, InventoryBatch $batch, InventoryPhoto $photo, StockLedger $ledger)
    {
        $input = $request->validate(['serial' => ['required', 'string', 'regex:'.InventoryPhoto::SERIAL_PATTERN]]);
        $ledger->receiveOne($request->user(), $batch, $photo, $input['serial']);

        return response()->noContent();
    }

    public function complete(Request $request, InventoryBatch $batch, StockLedger $ledger)
    {
        $input = $request->validate(['revision' => ['sometimes', 'required', 'string', 'size:64']]);
        $ledger->complete($request->user(), $batch, $input['revision'] ?? null);

        return redirect()->route('inventory.show', $batch)->with('success', $batch->label().'を完了しました。');
    }

    public function differences(Request $request, InventoryBatch $batch)
    {
        abort_unless($batch->type === 'stocktake', 404);
        $difference = $request->query('view', 'missing');
        abort_unless(in_array($difference, ['missing', 'extra'], true), 404);
        $query = $difference === 'missing' ? $batch->missing() : $batch->extra()->with('receivedUnit');

        return view('inventory.differences', [
            'batch' => $batch,
            'adjustBlocked' => $batch->completed_at && $batch->company->hasActiveStocktakeFor($batch->product_id),
            'difference' => $difference,
            'records' => $query->orderBy('serial')->paginate(30)->withQueryString(),
        ]);
    }

    public function decision(Request $request, InventoryBatch $batch)
    {
        abort_unless($batch->type === 'stocktake', 404);
        $input = $request->validate([
            'difference' => ['required', 'in:missing,extra'],
            'id' => ['required', 'integer'],
            'serial' => ['required', 'string'],
            'apply' => ['required', 'boolean'],
        ]);
        DB::transaction(function () use ($batch, $input) {
            $batch = InventoryBatch::lockForUpdate()->findOrFail($batch->id);
            $batch->assertOpen();
            $missing = $input['difference'] === 'missing';
            $query = $missing ? $batch->missing() : $batch->extra();
            $record = $query->find($input['id']);
            abort_unless($record && $record->serial === $input['serial'], 409, '照合結果が変わりました。最新の内容を確認してください。');
            if ($missing) {
                $record->pivot->update(['remove_on_completion' => $input['apply']]);
            } else {
                $record->add_on_completion = $input['apply'];
                $record->save();
            }
        });

        return response()->noContent();
    }

    public function adjust(Request $request, InventoryBatch $batch, StockLedger $ledger)
    {
        $input = $request->validate(['difference' => ['required', 'in:missing,extra'], 'id' => ['required', 'integer']]);
        $ledger->adjust($request->user(), $batch, $input['difference'], $input['id']);

        return back()->with('success', '在庫台帳を修正しました。');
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
            $batch->assertOpen();
            abort_if($batch->receivedPhotos()->exists(), 409, '入荷済みの製品があるため、この作業は削除できません。');
            $paths = $batch->photos()->pluck('path')->all();
            $batch->delete();

            return $paths;
        });

        $cleanupFailed = ! Storage::disk('local')->delete($paths);
        if ($cleanupFailed) {
            Log::warning('作業の削除後、写真ファイルの削除に失敗しました。', ['batch_id' => $batch->id, 'paths' => $paths]);
        }

        $request->session()->put('inventory.batch_delete', ['cleanup_failed' => $cleanupFailed]);

        return redirect()->route($batch->listRoute());
    }

    public function capture(InventoryBatch $batch)
    {
        if ($batch->completed_at) {
            return redirect()->route('inventory.show', $batch);
        }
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
                $batch->assertOpen();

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
            $batch->assertOpen();
            $photo = $batch->photos()->findOrFail($photo->id);
            abort_if($photo->receivedUnit()->exists(), 409, '入荷済みの番号は変更できません。');
            abort_if($photo->status === 'pending', 409, '認識処理が終わるまでお待ちください。');

            if ($reviewOnly && $photo->status !== 'review') {
                abort_unless($photo->status === 'registered' && $photo->serial === $serial, 409, '確認状態が変わりました。最新の結果を確認してください。');

                return;
            }

            if ($error = $batch->serialError($serial, $photo->id)) {
                throw ValidationException::withMessages(['serial' => $error]);
            }
            $batch->registerPhoto($photo, $serial);
        });

        return response()->noContent();
    }

    public function retry(InventoryBatch $batch, InventoryPhoto $photo)
    {
        DB::transaction(function () use ($batch, $photo) {
            $batch = InventoryBatch::lockForUpdate()->findOrFail($batch->id);
            $batch->assertOpen();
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

    public function remove(Request $request, InventoryBatch $batch, InventoryPhoto $photo, StockLedger $ledger)
    {
        $path = DB::transaction(function () use ($batch, $photo, $request, $ledger) {
            $batch = InventoryBatch::lockForUpdate()->findOrFail($batch->id);
            $batch->assertOpen();
            $photo = $batch->photos()->findOrFail($photo->id);
            abort_if($photo->receivedUnit()->exists(), 409, '入荷済みの写真は削除できません。');
            abort_if($photo->status === 'pending', 409, '認識処理が終わるまでお待ちください。');
            $photo->delete();
            $batch->recheckDuplicate($photo->serial);
            $ledger->finishIfReceived($request->user(), $batch);

            return $photo->path;
        });
        Storage::disk('local')->delete($path);

        return response()->noContent();
    }

    private function batchSummary(InventoryBatch $batch): array
    {
        $counts = $batch->photos()->select('status')->selectRaw('COUNT(*) AS total')
            ->groupBy('status')->pluck('total', 'status');

        $latest = $batch->photos()->withExists('receivedUnit')->whereIn('status', ['registered', 'review'])->latest('updated_at')->latest('id')->first();

        $received = $batch->type === 'inbound' ? $batch->receivedPhotos()->count() : null;

        return [
            ...$this->summaryCounts($counts, $received),
            'latest' => $latest ? [
                'received' => (bool) $latest->received_unit_exists,
                'serial' => $latest->serial ?? $latest->candidate,
                'status' => $latest->status,
                'match' => $batch->type === 'stocktake' && $latest->status === 'registered'
                    ? ($batch->targets()->where('inventory_units.serial_key', $latest->serial_key)->exists() ? 'matched' : 'extra')
                    : null,
                'reason' => $latest->reason,
            ] : null,
        ];
    }

    private function summaryCounts(Collection $counts, ?int $received): array
    {
        $saved = (int) $counts->sum();
        $pending = (int) $counts->get('pending', 0);

        return [
            'saved' => $saved,
            'pending' => $pending,
            'review' => $received === null ? (int) $counts->get('review', 0) : $saved - $pending - $received,
            'received' => $received ?? 0,
            'registered' => (int) $counts->get('registered', 0),
        ];
    }

    private function batchState(InventoryBatch $batch, bool $aiDetails = false): array
    {
        $photos = $batch->photos()->withExists('receivedUnit')->latest('id')->get();
        $received = $batch->type === 'inbound' ? $photos->where('received_unit_exists', true)->count() : null;
        $summary = $this->summaryCounts($photos->countBy('status'), $received);
        $targets = $batch->type === 'stocktake' ? $batch->targets()->get()->keyBy('serial_key') : null;
        $registered = $photos->where('status', 'registered')->keyBy('serial_key');
        $missing = $targets?->diffKeys($registered)->sortBy('serial', SORT_STRING);
        $matched = $targets ? $targets->count() - $missing->count() : 0;
        $adjustBlocked = $targets && $batch->completed_at && $batch->company->hasActiveStocktakeFor($batch->product_id);
        $blocked = $batch->type === 'outbound' && $batch->company->hasActiveStocktakeFor($batch->product_id);
        $ready = $summary['registered'] === $summary['saved'];
        if ($batch->type === 'inbound') {
            $remaining = $photos->where('received_unit_exists', false);
            $serials = $remaining->map->inboundSerial();
            $ready = $remaining->isNotEmpty() && ! $serials->containsStrict(null)
                && $serials->uniqueStrict()->count() === $remaining->count();
        }

        return [
            ...$summary,
            'completed' => (bool) $batch->completed_at,
            'blocked' => (bool) $blocked,
            'can_complete' => ! $batch->completed_at && ! $blocked && $ready
                && ($summary['saved'] > 0 || $targets !== null),
            'revision' => $batch->revision($photos, $targets),
            'adjust_blocked' => $adjustBlocked,
            'missing_items' => $missing?->map(fn ($unit) => [
                'id' => $unit->id,
                'serial' => $unit->serial,
                'history' => route('inventory.unit', $unit),
                'apply' => (bool) $unit->pivot->remove_on_completion,
                'adjusted' => (bool) $unit->shipped_at,
            ])->values(),
            'targets' => $targets?->count(),
            'matched' => $matched,
            'missing' => $targets ? $targets->count() - $matched : 0,
            'extra' => $targets ? $summary['registered'] - $matched : 0,
            'auto_register' => $batch->type === 'stocktake' || (bool) config('inventory.auto_register'),
            'photos' => $photos->where('status', 'review')->concat($photos->where('status', 'registered')->values())->map(
                fn (InventoryPhoto $photo) => [
                    'id' => $photo->id,
                    'status' => $photo->status,
                    'received' => $batch->type === 'inbound' && (bool) $photo->received_unit_exists,
                    'receive' => $batch->type === 'inbound' && ! $photo->received_unit_exists && $photo->inboundSerial() !== null
                        ? route('inventory.receive', [$batch, $photo]) : null,
                    'serial' => $photo->serial,
                    'apply' => (bool) $photo->add_on_completion,
                    'adjusted' => (bool) $photo->received_unit_exists,
                    'match' => $targets && $photo->status === 'registered' ? ($targets->has($photo->serial_key) ? 'matched' : 'extra') : null,
                    'candidate' => $photo->candidate,
                    'reason' => $photo->reason === InventoryPhoto::LEGACY_REVIEW_PROMPT ? null : $photo->reason,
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
