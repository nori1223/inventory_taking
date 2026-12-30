@extends('inventory.layout')

@section('content')
    <h1 class="list-heading">入荷一覧</h1>
    <div class="home-stack">
        @if ($deleteNotice)
            <p class="status-success" role="status">入荷情報を削除しました。</p>
            @if ($deleteNotice['cleanup_failed'])
                <p class="error" role="alert">一部の写真ファイルを削除できませんでした。</p>
            @endif
        @endif
        <section class="panel work-panel new-batch">
            <h2>新しい入荷</h2>
            <form method="post" action="{{ route('inventory.create') }}" class="new-batch-form">
                @csrf
                <label>入荷名<input name="name" required maxlength="100" value="{{ old('name') }}" placeholder="製品名など" @error('name') aria-invalid="true" aria-describedby="name-error" @enderror></label>
                <label>読取方式
                    <select name="recognition_method" @error('recognition_method') aria-invalid="true" aria-describedby="method-error" @enderror>
                        @foreach (\App\Models\InventoryBatch::RECOGNITION_METHODS as $method => $label)
                            <option value="{{ $method }}" @selected(old('recognition_method', 'tesseract') === $method)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <button class="primary" type="submit"><span class="add-mark" aria-hidden="true">+</span>入荷を開始</button>
                @error('name')<p id="name-error" class="error" role="alert">入荷名を100文字以内で入力してください。</p>@enderror
                @error('recognition_method')<p id="method-error" class="error" role="alert">読取方式を選択してください。</p>@enderror
            </form>
        </section>
        <section class="history">
            <h2>これまでの入荷</h2>
            @if($batches->isEmpty())
                <p class="history-empty muted">入荷データはまだありません。</p>
            @else
                <ul class="history-list">
                    @foreach($batches as $batch)
                        <li>
                            <a class="history-row" href="{{ route('inventory.show', $batch) }}">
                                <span class="history-item">
                                    <strong>{{ $batch->name }}</strong>
                                    <small>{{ $batch->created_at->timezone('Asia/Tokyo')->format('Y/m/d H:i') }} · {{ $batch->recognitionLabel() }}</small>
                                </span>
                                <span class="count">登録済み <strong>{{ $batch->registered_count }}</strong> 件</span>
                                <span class="chevron" aria-hidden="true"></span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif
            @if($batches->hasPages())
                <nav class="pagination" aria-label="入荷一覧のページ">
                    @if($batches->previousPageUrl())<a href="{{ $batches->previousPageUrl() }}">前へ</a>@endif
                    @if($batches->nextPageUrl())<a href="{{ $batches->nextPageUrl() }}">次へ</a>@endif
                </nav>
            @endif
        </section>
    </div>
@endsection
