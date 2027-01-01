@extends('inventory.layout')

@section('title', $batch->title())

@section('content')
    <div class="page-heading">
        <div>
            <a class="back" href="{{ route($batch->listRoute()) }}"><span class="chevron" aria-hidden="true"></span>{{ $batch->label() }}一覧</a>
            <h1>{{ $batch->title() }}</h1>
            @if ($batch->type !== 'inbound')
                <p>{{ $batch->product->label() }}</p>
            @endif
            <p class="muted">{{ $batch->type === 'outbound' && $batch->destination !== null ? '出庫先' : $batch->label() }} · {{ $batch->recognitionLabel() }}
                @if ($batch->completed_at)
                    · 完了 {{ $batch->completed_at->format('Y/m/d H:i') }} · {{ $batch->operator->name }}
                @else
                    · 作業中
                @endif
            </p>
        </div>
        @if (!$batch->completed_at)
        <div class="actions">
            <a class="button primary" href="{{ route('inventory.capture', $batch) }}"><span class="camera-mark" aria-hidden="true"></span>{{ $batch->type === 'stocktake' ? ($state['saved'] ? '連続撮影を再開' : '連続撮影を開始') : 'シリアル番号を撮影' }}</a>
            <button class="danger" type="button" id="delete-batch" aria-haspopup="dialog" hidden>{{ $batch->label() }}を削除</button>
        </div>
        @endif
    </div>

    @if (!$batch->completed_at)
    <dialog class="panel delete-dialog" id="delete-batch-dialog" aria-labelledby="delete-batch-title" aria-describedby="delete-batch-description">
        <h2 id="delete-batch-title">{{ $batch->label() }}を削除しますか？</h2>
        <p id="delete-batch-description">「{{ $batch->title() }}」の作業記録と写真・シリアル番号を削除します。</p>
        <form method="post" action="{{ route('inventory.destroy', $batch) }}" class="actions">
            @csrf
            @method('DELETE')
            <button type="submit" formmethod="dialog" autofocus>キャンセル</button>
            <button class="danger" type="submit">削除する</button>
        </form>
    </dialog>
    @endif

    <div class="batch-stack" id="batch" data-type="{{ $batch->type }}" data-completed="{{ (int) $state['completed'] }}" data-state="{{ route('inventory.state', ['batch' => $batch, 'ai_details' => $aiDetails ? '1' : null]) }}"
        @if ($batch->type === 'stocktake') data-decision="{{ route('inventory.decision', $batch) }}" data-adjust="{{ route('inventory.adjust', $batch) }}" data-capture="{{ route('inventory.capture', $batch) }}" @endif>
        @if ($batch->type === 'stocktake')
            <section class="panel progress-panel">
                <h2>確認済み <span data-count="matched">{{ $state['matched'] }}</span> / {{ $state['targets'] }}台</h2>
                <progress id="progress" value="{{ $state['matched'] }}" max="{{ max(1, $state['targets']) }}" aria-label="確認済みの割合"></progress>
                <div class="actions">
                    <span>読取中 <strong data-count="pending">{{ $state['pending'] }}</strong>台</span>
                    <span>要対応 <strong data-count="review">{{ $state['review'] }}</strong>件</span>
                    <a href="#differences">棚卸し結果を見る</a>
                </div>
            </section>
        @endif
        @if ($batch->type !== 'stocktake')
            @include('inventory.summary')
        @endif

        @if (!$batch->completed_at && $batch->type !== 'inbound')
            <div class="actions" @if ($batch->type === 'stocktake') id="finish-actions" @endif>
                @if ($batch->type === 'outbound')
                    <button type="button" data-filter="review" id="review-results" @if (!$state['review']) hidden @endif>要確認を処理</button>
                @endif
                <button type="button" id="complete" class="primary" disabled>{{ $batch->type === 'outbound' ? '出庫を確定' : '棚卸しを完了' }}</button>
                <p id="complete-note" class="muted"></p>
            </div>
            <dialog class="panel delete-dialog" id="complete-dialog" aria-labelledby="complete-title">
                <h2 id="complete-title">{{ $batch->label() }}の確認</h2>
                <p>{{ $batch->product->label() }}</p>
                @if ($batch->type === 'stocktake')
                    <p>確認済み <span data-count="matched"></span>台 · 未確認 <span data-count="missing"></span>台 · 台帳にない現物 <span data-count="extra"></span>台</p>
                    <p id="decision-summary"></p>
                    <p>保留分は完了後もこの画面で対応できます。完了後は写真や番号を変更できません。</p>
                @else
                    @if ($batch->destination !== null)
                        <p>出庫先 {{ $batch->destination }}</p>
                    @endif
                    <ol id="confirm-serials"></ol>
                @endif
                <form class="actions" method="post" action="{{ route('inventory.complete', $batch) }}">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $state['revision'] }}">
                    <button type="submit" formmethod="dialog" autofocus>キャンセル</button>
                    <button type="submit" class="primary" id="confirm-complete"></button>
                </form>
            </dialog>
        @endif
        @if ($batch->type !== 'stocktake')
        <section class="panel results-panel">
            <h2>認識結果</h2>
            @if (!$batch->completed_at)
                @if ($batch->type === 'inbound')
                    <p class="muted" id="mode-note">写真と番号を照合してください。修正した番号は入力欄を離れると自動で保存されます。</p>
                @else
                    <p class="muted" id="mode-note">{{ $state['auto_register'] ? '明確に読めた番号は自動登録します。要確認分を確認してください。' : '写真とシリアル番号を確認して登録してください。' }}</p>
                @endif
            @endif
            <div class="results-toolbar" id="results-toolbar" hidden>
                <label>ステータス
                    <select id="result-filter">
                        <option value="all">すべて</option>
                        @if (!$batch->completed_at)<option value="review" @selected($batch->type !== 'inbound')>要確認</option>@endif
                        @if ($batch->type === 'inbound')
                            <option value="received">入荷済み</option>
                        @else
                            <option value="registered">出庫候補</option>
                        @endif
                    </select>
                </label>
                @if ($batch->type !== 'inbound')
                    <button class="primary" type="button" id="bulk-register" hidden disabled>まとめて登録</button>
                @endif
            </div>
            @if ($batch->type !== 'inbound')<p id="bulk-status" role="status"></p>@endif
            <p class="error" id="result-error" role="alert" hidden></p>
            <p class="muted" id="empty">認識が終わった写真がここに表示されます。</p>
            <ul class="results" id="results" role="list"></ul>
            <button type="button" id="more" hidden>さらに表示</button>
        </section>
        @else
            <section class="panel" id="differences">
                <h2>棚卸し結果</h2>
                @if (!$batch->completed_at)
                    <p class="muted">読み取った番号は自動で台帳と照合します。番号が違う場合は書き直して「保存」を押してください。</p>
                @endif
                <p class="muted" id="decision-note">{{ $batch->completed_at ? '保留分はここで台帳を修正できます。' : '追加・除外は棚卸し完了時に反映します。判断を保留する場合はそのままお進みください。' }}</p>
                <p class="error" id="result-error" role="alert" hidden></p>
                <p id="decision-error" class="error" role="alert" hidden></p>
                <div id="review-items" @if (!$state['review']) hidden @endif>
                    <h3>読取失敗・重複 <span data-count="review">{{ $state['review'] }}</span>件</h3>
                    <ul id="results" class="results"></ul>
                </div>
                <h3>台帳にない現物 <span data-count="extra">{{ $state['extra'] }}</span>台</h3>
                <p class="muted">{{ $batch->completed_at ? '棚卸し時に台帳になかった現物です。' : '写真と番号を確認し、在庫に加える場合は「台帳に追加」を選びます。' }}</p>
                <ul id="extra-items" class="results"></ul>
                <h3>まだ見つかっていない <span data-count="missing">{{ $state['missing'] }}</span>台</h3>
                <p class="muted">{{ $batch->completed_at ? '棚卸し時に確認できなかった台帳の在庫です。' : '見つけたら撮影してください。探しても見つからない場合は「見つからない」を選びます。' }}</p>
                <ul id="missing-items" class="results"></ul>
                <h3>確認済み <span data-count="matched">{{ $state['matched'] }}</span>台</h3>
                <ul id="matched-items" class="results"></ul>
            </section>
        @endif
        @if (!$batch->completed_at && $batch->type === 'inbound')
            <form class="actions" method="post" action="{{ route('inventory.complete', $batch) }}">
                @csrf
                <input type="hidden" name="revision" value="{{ $state['revision'] }}">
                <button type="submit" id="complete" class="primary" disabled>入荷する</button>
                <p id="complete-note" class="muted"></p>
            </form>
        @endif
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
                    @if ($batch->type === 'inbound')
                        <button class="primary" type="button" data-action="receive" hidden>この1台を入荷</button>
                    @else
                        <button class="primary" type="submit">{{ $batch->type === 'stocktake' ? '保存' : '登録' }}</button>
                    @endif
                </div>
                <p class="error row-error" role="alert" hidden></p>
                @if ($batch->type === 'stocktake')
                    <div class="actions decision" hidden></div>
                @endif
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
