<?php

namespace App\Http\Controllers;

use App\Models\Company;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    public function index(Request $request)
    {
        $company = $request->user()->company;
        $products = $company->products()->withCount(['units as stock_count' => fn ($query) => $query->whereNull('shipped_at')])
            ->paginate(20);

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
