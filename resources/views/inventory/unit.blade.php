@extends('inventory.layout')

@section('title', $unit->serial)

@section('content')
    <div class="page-heading">
        <div>
            <a class="back" href="{{ route('inventory.ledger') }}">在庫台帳に戻る</a>
            <h1>{{ $unit->serial }}</h1>
            <p class="muted">{{ $unit->product?->label() ?? '製品未設定' }}</p>
        </div>
        <span class="tag {{ $history->first()->shipped_at ? '' : 'registered' }}">{{ $history->first()->removal ? '在庫除外' : ($history->first()->shipped_at ? '出庫済み' : '在庫中') }}</span>
    </div>
    <div class="home-stack">
        @if ($products !== null)
            @include('inventory.assign-product', ['action' => route('inventory.unit.product', $unit)])
        @endif
        @foreach ($history as $item)
            <section class="panel timeline">
                @if ($item->shipped_at)
                    @php($source = $item->removal ?? $item->outboundPhoto->batch)
                    <div>
                        <strong>{{ $item->removal ? '棚卸しで在庫から除外' : '出庫' }}</strong>
                        <a href="{{ route('inventory.show', $source) }}">{{ $source->title() }}</a>
                        <small>{{ $item->shipped_at->format('Y/m/d H:i') }} · {{ $item->shipper->name }}</small>
                        @if ($item->outboundPhoto)
                            <a href="{{ route('inventory.image', [$source, $item->outboundPhoto]) }}" target="_blank" rel="noopener">出庫時の写真</a>
                        @endif
                    </div>
                @endif
                @foreach ($item->stocktakes as $check)
                    <div>
                        <strong>棚卸し · {{ $check->match ? '確認済み' : ($check->completed_at ? '未確認' : '作業中') }}</strong>
                        <a href="{{ route('inventory.show', $check) }}">{{ $check->stocktake_name }}</a>
                        <small>{{ ($check->completed_at ?? $check->created_at)->format('Y/m/d H:i') }} {{ $check->operator?->name }}</small>
                        @if ($check->match)
                            <a href="{{ route('inventory.image', [$check, $check->match]) }}" target="_blank" rel="noopener">棚卸し時の写真</a>
                        @endif
                    </div>
                @endforeach
                @php($source = $item->inboundPhoto->batch)
                <div>
                    <strong>{{ $source->type === 'inbound' ? '入荷' : '棚卸しで在庫に追加' }}</strong>
                    <a href="{{ route('inventory.show', $source) }}">{{ $source->title() }}</a>
                    <small>{{ $item->received_at->format('Y/m/d H:i') }} · {{ $item->receiver->name }}</small>
                    <a href="{{ route('inventory.image', [$source, $item->inboundPhoto]) }}" target="_blank" rel="noopener">登録時の写真</a>
                </div>
            </section>
        @endforeach
    </div>
@endsection
