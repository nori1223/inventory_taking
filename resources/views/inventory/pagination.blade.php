@if ($pages->hasPages())
    <nav class="pagination" aria-label="ページ切り替え">
        @if ($pages->previousPageUrl())<a href="{{ $pages->previousPageUrl() }}">前へ</a>@endif
        <span>{{ $pages->currentPage() }} / {{ $pages->lastPage() }}</span>
        @if ($pages->nextPageUrl())<a href="{{ $pages->nextPageUrl() }}">次へ</a>@endif
    </nav>
@endif
