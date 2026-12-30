@extends('inventory.layout')

@section('title', $batch->name)

@section('content')
    <div class="page-heading">
        <div>
            <a class="back" href="{{ route('inventory.index') }}"><span class="chevron" aria-hidden="true"></span>入荷一覧</a>
            <h1>{{ $batch->name }}</h1>
            <p class="muted">読取方式 {{ $batch->recognitionLabel() }}</p>
        </div>
        <div class="actions">
            <a class="button primary" href="{{ route('inventory.capture', $batch) }}"><span class="camera-mark" aria-hidden="true"></span>シリアル番号を撮影</a>
            <div class="actions" data-export @if(! $state['can_export']) hidden @endif>
                <a class="button" href="{{ route('inventory.csv', $batch) }}">CSVを出力</a>
                <a class="button" href="{{ route('inventory.excel', $batch) }}">Excelを出力</a>
            </div>
            <button class="danger" type="button" id="delete-batch" aria-haspopup="dialog" hidden>入荷を削除</button>
        </div>
    </div>

    <dialog class="panel delete-dialog" id="delete-batch-dialog" aria-labelledby="delete-batch-title" aria-describedby="delete-batch-description">
        <h2 id="delete-batch-title">入荷を削除しますか？</h2>
        <p id="delete-batch-description">「{{ $batch->name }}」の入荷情報と、この入荷に紐づく写真・シリアル番号を削除します。</p>
        <form method="post" action="{{ route('inventory.destroy', $batch) }}" class="actions">
            @csrf
            @method('DELETE')
            <button type="submit" formmethod="dialog" autofocus>キャンセル</button>
            <button class="danger" type="submit">削除する</button>
        </form>
    </dialog>

    <div class="batch-stack" id="batch" data-state="{{ route('inventory.state', ['batch' => $batch, 'ai_details' => $aiDetails ? '1' : null]) }}">
        @include('inventory.summary')

        <section class="panel results-panel">
            <h2>認識結果</h2>
            <p class="muted" id="mode-note">{{ $state['auto_register'] ? '明確に読めた番号は自動登録します。要確認分を確認してください。' : '写真とシリアル番号を確認して登録してください。' }}</p>
            <div class="results-toolbar" id="results-toolbar" hidden>
                <label>ステータス
                    <select id="result-filter">
                        <option value="all">すべて</option>
                        <option value="review" selected>要確認</option>
                        <option value="registered">登録済み</option>
                    </select>
                </label>
                <button class="primary" type="button" id="bulk-register" hidden disabled>まとめて登録</button>
            </div>
            <p id="bulk-status" role="status"></p>
            <p class="error" id="result-error" role="alert" hidden></p>
            <p class="muted" id="empty">認識が終わった写真がここに表示されます。</p>
            <ul class="results" id="results" role="list"></ul>
            <button type="button" id="more" hidden>さらに表示</button>
        </section>
    </div>
    <template id="result-template">
        <li class="result">
            <a class="photo-link" target="_blank" rel="noopener">
                <img loading="lazy" alt="撮影した製品ラベル">
                <span>写真を拡大</span>
            </a>
            <form class="result-form">
                <div class="result-top">
                    <div class="result-meta">
                        <span class="tag"></span>
                        <small></small>
                        @if ($aiDetails)
                            <small class="recognition-cost"></small>
                        @endif
                    </div>
                    <div class="actions result-actions">
                        <button type="button" data-action="retry">再認識</button>
                        <button type="button" data-action="remove">削除</button>
                    </div>
                </div>
                <p class="muted reason"></p>
                <div class="result-controls">
                    <label class="serial-field">シリアル番号<input name="serial" type="text" required maxlength="80" autocomplete="off" spellcheck="false" autocapitalize="off"></label>
                    <button class="primary" type="submit">登録</button>
                </div>
                <p class="error row-error" role="alert" hidden></p>
            </form>
        </li>
    </template>
    <dialog class="photo-preview" id="photo-preview" aria-label="撮影した製品ラベル">
        <form method="dialog" class="actions">
            <a class="button" target="_blank" rel="noopener">元の画像を開く</a>
            <button type="submit" autofocus>閉じる</button>
        </form>
        <img alt="撮影した製品ラベル">
    </dialog>
    <noscript><p class="error">認識結果の確認にはJavaScriptが必要です。</p></noscript>
    <script src="{{ asset('inventory.js') }}?v={{ filemtime(public_path('inventory.js')) }}" defer></script>
@endsection
