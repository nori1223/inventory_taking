@extends('inventory.layout')

@section('title', $label.'一覧')

@section('content')
    <div class="page-heading">
        <h1>{{ $label }}一覧</h1>
        @if ($type === 'stocktake')
            <a href="{{ route('inventory.ledger') }}" class="button">現在の在庫 {{ $stockCount }}台</a>
        @endif
    </div>
    <div class="home-stack">
        @if ($deleteNotice)
            <p class="status-success" role="status">{{ $label }}情報を削除しました。</p>
            @if ($deleteNotice['cleanup_failed'])
                <p class="error" role="alert">一部の写真ファイルを削除できませんでした。</p>
            @endif
        @endif

        @if ($active->isNotEmpty())
            <section class="history">
                <h2>作業中の{{ $label }}</h2>
                @foreach ($active as $batch)
                    <a class="panel active-batch" href="{{ route('inventory.show', $batch) }}">
                        <span class="history-item">
                            @include('inventory.batch-heading')
                            <small>{{ $batch->created_at->format('Y/m/d H:i') }} · {{ $batch->recognitionLabel() }}</small>
                        </span>
                        @if ($type === 'stocktake')
                            <span>確認済み <strong>{{ $batch->matched_count }} / {{ $batch->targets_count }}台</strong></span>
                            <progress value="{{ $batch->matched_count }}" max="{{ max(1, $batch->targets_count) }}" aria-label="確認済みの割合"></progress>
                        @else
                            @if ($type === 'inbound')
                                <span>入荷済み {{ $batch->received_photos_count }} / {{ $batch->photos_count }}台</span>
                            @else
                                <span>出庫候補 {{ $batch->registered_count }}台</span>
                            @endif
                        @endif
                        <span class="button primary">作業を再開</span>
                    </a>
                @endforeach
            </section>
        @endif

        @php($blockedProductIds = $type === 'inbound' ? collect() : $stocktakeProductIds)
        @if ($products->isEmpty() || $products->count() > $blockedProductIds->count())
            <section class="panel work-panel new-batch">
                <h2>新しい{{ $label }}</h2>
                @if ($products->isEmpty())
                    <a href="{{ route('inventory.products') }}">製品マスタで製品を登録してください。</a>
                @elseif ($type === 'stocktake')
                    <p class="muted">選択した製品の在庫を照合します。棚卸し開始後に入荷した製品は次回の対象になります。</p>
                @elseif ($type === 'inbound' && $stocktakeProductIds->isNotEmpty())
                    <p class="muted">棚卸し中に入荷した製品は次回の棚卸し対象です。</p>
                @endif
                @if ($products->isNotEmpty())
                <form method="post" action="{{ route('inventory.create') }}" class="new-batch-form {{ $type === 'inbound' ? 'inbound-form' : '' }}">
                    @csrf
                    <input type="hidden" name="type" value="{{ $type }}">
                    @include('inventory.product-select', ['searchProducts' => false])
                    @if ($type === 'stocktake')
                        <label>棚卸し名
                            <input name="stocktake_name" required maxlength="100" value="{{ old('stocktake_name', now()->format('Y年n月j日').' 棚卸し') }}">
                        </label>
                    @elseif ($type === 'outbound')
                        <label>出庫先（任意）
                            <input name="destination" maxlength="100" value="{{ old('destination') }}" placeholder="取引先名など">
                        </label>
                    @endif
                    <label>読取方式
                        <select name="recognition_method">
                            @foreach (\App\Models\InventoryBatch::RECOGNITION_METHODS as $method => $text)
                                <option value="{{ $method }}" @selected(old('recognition_method', 'tesseract') === $method)>{{ $text }}</option>
                            @endforeach
                        </select>
                    </label>
                    <button class="primary" type="submit">{{ $label }}を開始</button>
                </form>
                @endif
            </section>
        @else
            <p class="panel">すべての製品が<a href="{{ route('inventory.index') }}">棚卸し中</a>です。棚卸しを完了した製品から{{ $label }}を開始できます。</p>
        @endif

        <section class="history">
            <h2>完了した{{ $label }}</h2>
            <form class="new-batch-form product-form" method="get" action="{{ route($type === 'stocktake' ? 'inventory.index' : 'inventory.'.$type) }}">
                @include('inventory.product-select', ['searchProducts' => true])
                <button type="submit">絞り込む</button>
            </form>
            <ul class="history-list">
                @forelse ($history as $batch)
                    <li>
                        <a class="history-row" href="{{ route('inventory.show', $batch) }}">
                            <span class="history-item">
                                @include('inventory.batch-heading')
                                <small>{{ $batch->completed_at->format('Y/m/d H:i') }}</small>
                            </span>
                            <span class="count">
                                @if ($type === 'stocktake')
                                    確認 {{ $batch->matched_count }}/{{ $batch->targets_count }}台 · 差異 {{ $batch->targets_count + $batch->registered_count - 2 * $batch->matched_count }}台
                                @else
                                    {{ $label }} {{ $batch->registered_count }}台
                                @endif
                            </span>
                            <span class="chevron" aria-hidden="true"></span>
                        </a>
                    </li>
                @empty
                    <li class="history-empty muted">完了した{{ $label }}はありません。</li>
                @endforelse
            </ul>
            @include('inventory.pagination', ['pages' => $history])
        </section>
    </div>
@endsection
