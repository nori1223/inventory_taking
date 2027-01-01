<label>製品
    <select name="product_id" @required(!$searchProducts)>
        @if ($searchProducts)
            <option value="">すべての製品</option>
        @else
            <option value="">製品を選択してください</option>
        @endif
        @foreach ($products as $product)
            @php($blocked = !$searchProducts && $blockedProductIds->contains($product->id))
            <option value="{{ $product->id }}" @disabled($blocked) @selected(!$blocked && ($searchProducts ? $filter : old('product_id')) == $product->id)>
                {{ $product->label() }}{{ $blocked ? '（棚卸し中）' : '' }}
            </option>
        @endforeach
    </select>
</label>
