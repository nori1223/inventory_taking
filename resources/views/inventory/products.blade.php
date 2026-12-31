@extends('inventory.layout')

@section('title', '製品マスタ')

@section('content')
    <div class="page-heading"><h1>製品マスタ</h1></div>
    <div class="home-stack">
        <section class="panel">
            <h2>製品の登録</h2>
            <form method="post" action="{{ route('inventory.products.store') }}" class="new-batch-form">
                @csrf
                <label>製品名<input name="name" required maxlength="100" value="{{ old('name') }}"></label>
                <label>型番（任意）<input name="model_number" maxlength="80" value="{{ old('model_number') }}"></label>
                <button class="primary" type="submit">登録する</button>
            </form>
        </section>
        <section class="panel">
            <h2>登録済みの製品</h2>
            @forelse ($products as $product)
                <details class="product-row">
                    <summary>
                        <strong>{{ $product->label() }}</strong>
                        <span>在庫 {{ $product->stock_count }}台</span>
                        <span>編集</span>
                    </summary>
                    <form method="post" action="{{ route('inventory.products.update', $product) }}" class="new-batch-form">
                        @csrf
                        @method('PATCH')
                        <label>製品名<input name="name" required maxlength="100" value="{{ $product->name }}"></label>
                        <label>型番（任意）<input name="model_number" maxlength="80" value="{{ $product->model_number }}"></label>
                        <button type="submit">更新する</button>
                    </form>
                    <div class="actions">
                        <a class="button" href="{{ route('inventory.ledger', ['product_id' => $product->id]) }}">在庫台帳を見る</a>
                    </div>
                </details>
            @empty
                <p class="muted">登録済みの製品はありません。</p>
            @endforelse
            @include('inventory.pagination', ['pages' => $products])
        </section>
    </div>
@endsection
