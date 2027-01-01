@extends('inventory.layout')

@section('title', $batch->stocktake_name)

@section('content')
    @php($missing = $difference === 'missing')
    <div class="page-heading">
        <div>
            <a class="back" href="{{ route('inventory.show', $batch) }}">{{ $batch->stocktake_name }}に戻る</a>
            <h1>{{ $missing ? '台帳にある未確認品' : '台帳にない現物' }} {{ $records->total() }}台</h1>
            <p>{{ $batch->product->label() }}</p>
        </div>
    </div>
    <section class="panel timeline">
        @if ($adjustBlocked && $records->isNotEmpty())
            <p class="muted">この製品の棚卸しを完了してから台帳を修正してください。</p>
        @elseif ($batch->completed_at && $records->isNotEmpty())
            <p class="muted">差異を確認した製品だけ、個別に在庫台帳を修正できます。棚卸し結果は履歴に残ります。</p>
        @endif
        @forelse ($records as $record)
            <div>
                <strong>{{ $record->serial }}</strong>
                @if ($missing)
                    <a href="{{ route('inventory.unit', $record) }}">台帳の履歴</a>
                @else
                    <a href="{{ route('inventory.image', [$batch, $record]) }}" target="_blank" rel="noopener">撮影した写真</a>
                @endif
                @if ($batch->completed_at)
                    @if ($missing ? $record->shipped_at : $record->receivedUnit)
                        <span class="muted">{{ $missing ? '在庫から除外済み' : '台帳に追加済み' }}</span>
                    @elseif (!$adjustBlocked)
                        <form method="post" action="{{ route('inventory.adjust', $batch) }}" onsubmit="return confirm('この製品を{{ $missing ? '在庫から除外' : '在庫に追加' }}しますか？')">
                            @csrf
                            <input type="hidden" name="difference" value="{{ $difference }}">
                            <input type="hidden" name="id" value="{{ $record->id }}">
                            <button type="submit">{{ $missing ? '在庫から除外' : '在庫に追加' }}</button>
                        </form>
                    @endif
                @endif
            </div>
        @empty
            <p class="muted">該当する製品はありません。</p>
        @endforelse
        @include('inventory.pagination', ['pages' => $records])
    </section>
@endsection
