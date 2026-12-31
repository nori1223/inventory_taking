@extends('inventory.layout')

@section('title', '在庫台帳')

@section('content')
    <div class="page-heading">
        <h1>在庫台帳</h1>
        <div class="actions">
            <a class="button" href="{{ route('inventory.inbound') }}">入荷</a>
            @if (!$stocktake)<a class="button" href="{{ route('inventory.outbound') }}">出庫</a>@endif
        </div>
    </div>
    <div class="home-stack">
        @if ($stocktake)
            <p class="muted">棚卸し中の入荷は次回の対象です。出庫は棚卸しの完了後に行ってください。</p>
        @endif
        <form id="ledger-filters" class="panel new-batch-form ledger-filters" method="get" action="{{ route('inventory.ledger') }}">
            @include('inventory.product-select', ['searchProducts' => true])
            <label>シリアル番号<input name="serial" value="{{ $search }}" maxlength="80" autocomplete="off" placeholder="番号の一部でも検索できます"></label>
            <label>在庫状況
                <select name="status">
                    @foreach (['active' => '在庫中', 'shipped' => '出庫済み', 'all' => 'すべて'] as $value => $text)
                        <option value="{{ $value }}" @selected($status === $value)>{{ $text }}</option>
                    @endforeach
                </select>
            </label>
        </form>
        @fragment('results')
        <section id="ledger-results" class="panel ledger">
            <h2 aria-live="polite">{{ $units->total() }}件</h2>
            <div class="ledger-row ledger-head"><span>シリアル番号</span><span>状態</span><span>入荷日</span><span>最終棚卸し</span><span>出庫日</span></div>
            @forelse ($units as $unit)
                @php($last = $unit->stocktakes->first())
                <a class="ledger-row" href="{{ route('inventory.unit', $unit) }}">
                    <strong>{{ $unit->serial }}<small class="muted ledger-product">{{ $unit->product?->label() ?? '製品未設定' }}</small></strong>
                    <span class="tag {{ $unit->shipped_at ? '' : 'registered' }}">{{ $unit->removal ? '在庫除外' : ($unit->shipped_at ? '出庫済み' : '在庫中') }}</span>
                    <span data-label="入荷日">{{ $unit->received_at->format('Y/m/d') }}</span>
                    <span data-label="最終棚卸し">{{ $last ? $last->completed_at->format('Y/m/d').' '.($last->match ? '確認済み' : '未確認') : '—' }}</span>
                    <span data-label="出庫日">{{ $unit->outbound_photo_id ? $unit->shipped_at->format('Y/m/d') : '—' }}</span>
                </a>
            @empty
                <p class="muted">該当する製品はありません。</p>
            @endforelse
            @include('inventory.pagination', ['pages' => $units])
        </section>
        @endfragment
    </div>
    <script src="{{ asset('ledger.js') }}?v={{ filemtime(public_path('ledger.js')) }}" defer></script>
@endsection
