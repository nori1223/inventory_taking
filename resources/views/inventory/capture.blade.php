@extends('inventory.layout')

@section('title', 'シリアル番号の撮影 | '.$batch->title())

@section('content')
    <div class="page-heading">
        <div>
            <a class="back" id="back-to-results" href="{{ route('inventory.show', $batch) }}"><span class="chevron" aria-hidden="true"></span>{{ $batch->type === 'stocktake' ? '棚卸しに戻る' : '認識結果に戻る' }}</a>
            <h1>シリアル番号の撮影</h1>
            @if ($batch->type !== 'inbound')
                <p>{{ $batch->product->label() }}</p>
            @endif
            <p>{{ $batch->title() }}</p>
            <p class="muted">{{ $batch->label() }} · {{ $batch->recognitionLabel() }}</p>
        </div>
    </div>

    <div class="batch-stack" id="capture" data-type="{{ $batch->type }}" data-upload="{{ route('inventory.upload', $batch) }}" data-summary="{{ route('inventory.summary', $batch) }}">
        @include('inventory.summary')
        <p class="muted" id="latest-result" aria-live="polite"></p>

        <section class="panel work-panel">
            <div class="viewfinder" id="viewfinder" hidden>
                <video id="camera" autoplay playsinline muted aria-label="カメラ映像"></video>
                <div class="guide" aria-hidden="true"></div>
                <div class="capture-feedback" id="capture-feedback" role="status"></div>
            </div>
            <div class="actions capture-actions">
                <button class="primary" type="button" id="camera-start" disabled><span class="camera-mark" aria-hidden="true"></span>連続撮影を開始</button>
                <button class="primary" type="button" id="native-control" hidden disabled><span class="camera-mark" aria-hidden="true"></span>写真を撮る</button>
                <input type="file" id="native-camera" accept="image/*" capture="environment" hidden>
                <button class="primary" type="button" id="shutter" hidden disabled><span class="camera-mark" aria-hidden="true"></span>撮影する</button>
                <button type="button" id="camera-stop" hidden>撮影を終了</button>
                <button type="button" id="select-files" disabled>画像を選ぶ</button>
                <input type="file" id="files" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" multiple hidden>
            </div>
            <p class="muted" id="camera-note" hidden>連続撮影には信頼済みのHTTPS接続が必要です。この接続では「写真を撮る」から１枚ずつ撮影できます。</p>
            <p class="notice" id="capture-status" role="status" hidden></p>
            <p class="error" id="capture-error" role="alert" hidden></p>
            <ul class="upload-list" id="uploads" hidden></ul>
            <noscript><p class="error">撮影と写真の送信にはJavaScriptが必要です。</p></noscript>
        </section>
    </div>
    <script src="{{ asset('inventory.js') }}?v={{ filemtime(public_path('inventory.js')) }}" defer></script>
@endsection
