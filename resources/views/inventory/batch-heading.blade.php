@if ($batch->type === 'inbound')
    <strong>{{ $batch->product?->label() ?? '製品未設定' }}</strong>
@else
    <strong>{{ $batch->title() }}</strong>
    <small>{{ $batch->product?->label() ?? '製品未設定' }}</small>
@endif
