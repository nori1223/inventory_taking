<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\InventoryPhoto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LedgerController extends Controller
{
    public function index(Request $request)
    {
        $company = $request->user()->company;
        $status = $request->query('status', 'active');
        abort_unless(in_array($status, ['active', 'shipped', 'all'], true), 404);
        $search = trim($request->string('serial')->toString());
        $products = $company->products()->get();
        $filter = $request->query('product_id');
        $query = $company->units()
            ->with(['product', 'removal', 'stocktakes' => fn ($q) => $q
                ->whereNotNull('completed_at')->latest('completed_at')->limit(1)])
            ->latest('id');

        if ($filter !== null) {
            abort_unless($filter === '0' || $products->contains('id', $filter), 404);
            $query->where('product_id', $filter === '0' ? null : $filter);
        }
        if ($status === 'active') {
            $query->whereNull('shipped_at');
        } elseif ($status === 'shipped') {
            $query->whereNotNull('shipped_at');
        }
        if ($search !== '') {
            $query->whereRaw("serial LIKE ? ESCAPE '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%']);
        }

        $units = $query->paginate(25)->withQueryString();
        $this->loadMatches($units->getCollection());

        return view('inventory.ledger', [
            'products' => $products, 'filter' => $filter,
            'units' => $units, 'status' => $status, 'search' => $search,
            'stocktake' => $company->activeStocktake(),
        ])->fragmentIf($request->header('X-Ledger-Results') === '1', 'results');
    }

    public function show(Request $request, int $unit)
    {
        $company = $request->user()->company;
        $record = $company->units()->findOrFail($unit);
        $history = $company->units()->where('product_id', $record->product_id)->where('serial_key', $record->serial_key)
            ->with(['inboundPhoto.batch', 'outboundPhoto.batch', 'receiver', 'shipper', 'removal',
                'stocktakes' => fn ($query) => $query->latest('id')])
            ->latest('id')->get();
        $this->loadMatches($history);

        return view('inventory.unit', [
            'unit' => $record, 'history' => $history,
            'products' => $record->product_id === null ? $company->products()->get() : null,
        ]);
    }

    public function assignProduct(Request $request, int $unit)
    {
        $input = $request->validate(['product_id' => ['required', 'integer']]);
        DB::transaction(function () use ($request, $unit, $input) {
            $company = Company::lockForUpdate()->findOrFail($request->user()->company_id);
            $record = $company->units()->findOrFail($unit);
            abort_if($record->product_id !== null, 409);
            $product = $company->products()->findOrFail($input['product_id']);
            $history = $company->units()->whereNull('product_id')->where('serial_key', $record->serial_key);
            if ((clone $history)->whereNull('shipped_at')->exists()) {
                if ($company->activeStocktake()) {
                    throw ValidationException::withMessages(['product_id' => '棚卸しの完了後に製品を設定してください。']);
                }
                if ($product->units()->where('active_key', $record->serial_key)->exists()) {
                    throw ValidationException::withMessages(['product_id' => 'この製品には同じ番号の在庫があります。']);
                }
            }
            $history->update(['product_id' => $product->id]);
        });

        return back()->with('success', '製品を設定しました。');
    }

    private function loadMatches($units): void
    {
        $batches = $units->flatMap(fn ($unit) => $unit->stocktakes)->pluck('id')->unique();
        $photos = InventoryPhoto::whereIn('inventory_batch_id', $batches)
            ->whereIn('serial_key', $units->pluck('serial_key'))->where('status', 'registered')
            ->get()->keyBy(fn ($photo) => $photo->inventory_batch_id.':'.$photo->serial_key);
        foreach ($units as $unit) {
            foreach ($unit->stocktakes as $batch) {
                $batch->setRelation('match', $photos->get($batch->id.':'.$unit->serial_key));
            }
        }
    }
}
