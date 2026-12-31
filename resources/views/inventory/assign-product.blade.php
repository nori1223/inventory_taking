<section class="panel">
    <h2>製品未設定</h2>
    @if ($products->isEmpty())
        <a href="{{ route('inventory.products') }}">製品マスタで製品を登録してください。</a>
    @else
        <form method="post" action="{{ $action }}" class="new-batch-form product-form">
            @csrf
            @method('PATCH')
            @include('inventory.product-select', ['searchProducts' => false])
            <button type="submit">製品を設定</button>
        </form>
    @endif
</section>
