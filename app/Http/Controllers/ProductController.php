<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\InventoryPhoto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    public function index(Request $request)
    {
        $company = $request->user()->company;
        $products = $company->products()
            ->withCount(['units as stock_count' => fn ($query) => $query->whereNull('shipped_at')])
            ->paginate(20);

        if ($products->currentPage() > $products->lastPage()) {
            return redirect()->route('inventory.products', ['page' => $products->lastPage()]);
        }

        return view('inventory.products', ['products' => $products]);
    }

    public function store(Request $request)
    {
        return $this->save($request);
    }

    public function update(Request $request, int $product)
    {
        return $this->save($request, $product);
    }

    public function destroy(Request $request, int $product)
    {
        $paths = DB::transaction(function () use ($request, $product) {
            $company = Company::lockForUpdate()->findOrFail($request->user()->company_id);
            $target = $company->products()->findOrFail($product);
            // 写真の追加・削除と競合しないよう、作業をロックしてから保存先を取得する。
            $batches = $company->inventoryBatches()->where('product_id', $target->id);
            $batchIds = (clone $batches)->lockForUpdate()->pluck('id');
            $paths = InventoryPhoto::whereIntegerInRaw('inventory_batch_id', $batchIds)->pluck('path')->all();

            // 台帳が写真と棚卸しを参照しているため、作業の削除より先に台帳を削除する。
            DB::table('stocktake_targets')->whereIntegerInRaw('inventory_batch_id', $batchIds)->delete();
            $company->units()->where('product_id', $target->id)->delete();
            $batches->delete();
            $target->delete();

            return $paths;
        });

        if (! Storage::disk('local')->delete($paths)) {
            Log::warning('製品の削除後、写真ファイルの削除に失敗しました。', ['product_id' => $product, 'paths' => $paths]);

            return back()->withErrors(['product' => '製品と関連記録を削除しましたが、一部の写真ファイルを削除できませんでした。']);
        }

        return back()->with('success', '製品を削除しました。');
    }

    private function save(Request $request, ?int $id = null)
    {
        DB::transaction(function () use ($request, $id) {
            $company = Company::lockForUpdate()->findOrFail($request->user()->company_id);
            $product = $id ? $company->products()->findOrFail($id) : $company->products()->make();
            $model = $request->validate(['model_number' => ['nullable', 'string', 'max:80']])['model_number'] ?? '';
            $unique = Rule::unique('products', 'name')->where('company_id', $company->id)
                ->where('model_number', $model)->ignore($product->id);
            $input = $request->validate([
                'name' => ['required', 'string', 'max:100', $unique],
            ], ['name.unique' => '同じ製品名と型番の製品が登録されています。']);
            $input['model_number'] = $model;
            $product->fill($input)->save();
        });

        return back()->with('success', $id ? '製品を更新しました。' : '製品を登録しました。');
    }
}
