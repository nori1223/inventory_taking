<dl class="summary" aria-label="認識状況">
    <div><dt>保存済み</dt><dd data-count="saved">{{ $state['saved'] }}</dd></div>
    <div><dt>認識待ち・処理中</dt><dd data-count="pending">{{ $state['pending'] }}</dd></div>
    <div class="attention"><dt>{{ $batch->type === 'stocktake' ? '番号の確認待ち' : '要確認' }}</dt><dd data-count="review">{{ $state['review'] }}</dd></div>
    @if ($batch->type === 'inbound')
        <div class="success"><dt>入荷済み</dt><dd data-count="received">{{ $state['received'] }}</dd></div>
    @else
        <div class="success"><dt>{{ $batch->type === 'outbound' ? '出庫候補' : '照合済み' }}</dt><dd data-count="registered">{{ $state['registered'] }}</dd></div>
    @endif
</dl>
