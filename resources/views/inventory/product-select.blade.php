<label>製品
    <select name="product_id" @required(!$searchProducts)>
        @if ($searchProducts)
            <option value="">すべての製品</option>
            <option value="0" @selected($filter === '0')>製品未設定</option>
        @else
            <option value="">製品を選択してください</option>
        @endif
        @foreach ($products as $product)
            <option value="{{ $product->id }}" @selected(($searchProducts ? $filter : old('product_id')) == $product->id)>
                {{ $product->label() }}
            </option>
        @endforeach
    </select>
</label>
