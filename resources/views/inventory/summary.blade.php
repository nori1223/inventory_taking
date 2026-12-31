<dl class="summary" aria-label="認識状況">
    <div><dt>保存済み</dt><dd data-count="saved">{{ $state['saved'] }}</dd></div>
    <div><dt>認識待ち・処理中</dt><dd data-count="pending">{{ $state['pending'] }}</dd></div>
    <div class="attention"><dt>要確認</dt><dd data-count="review">{{ $state['review'] }}</dd></div>
    <div class="success"><dt>{{ $batch->type === 'outbound' ? '出庫候補' : ($batch->type === 'stocktake' ? '登録済み' : ($batch->completed_at ? '入荷済み' : '入荷予定')) }}</dt><dd data-count="registered">{{ $state['registered'] }}</dd></div>
</dl>
