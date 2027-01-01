<?php

namespace App\Http\Controllers;

use App\Models\InventoryPhoto;
use Illuminate\Http\Request;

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
            abort_unless($products->contains('id', $filter), 404);
            $query->where('product_id', $filter);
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
            'hasStocktakes' => $company->activeStocktakes()->exists(),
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
        ]);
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
