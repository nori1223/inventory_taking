@if ($batch->type === 'inbound')
    <strong>{{ $batch->product?->label() }}</strong>
@else
    <strong>{{ $batch->title() }}</strong>
    <small>{{ $batch->product?->label() }}</small>
@endif
