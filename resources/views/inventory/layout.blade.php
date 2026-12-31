<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', '棚卸し一覧') | 棚卸し</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}?v={{ filemtime(public_path('favicon.ico')) }}" sizes="16x16 32x32 48x48">
    <link rel="stylesheet" href="{{ asset('inventory.css') }}?v={{ filemtime(public_path('inventory.css')) }}">
</head>
<body>
    <header class="site-header">
        <div class="wrap">
            <a class="brand" href="{{ route('inventory.index') }}"><span class="brand-mark" aria-hidden="true"></span>棚卸し</a>
            @auth
                <div class="account">
                    <span class="company-name">{{ auth()->user()->company?->name }}</span>
                    <div class="account-actions">
                        <a class="button" href="{{ route('password.edit') }}">パスワード変更</a>
                        <form method="post" action="{{ route('logout') }}">
                            @csrf
                            <button type="submit">ログアウト</button>
                        </form>
                    </div>
                </div>
            @endauth
        </div>
        @auth
            @php
                $current = isset($batch) ? $batch->listRoute() : request()->route()->getName();
                if ($current === 'inventory.unit') {
                    $current = 'inventory.ledger';
                }
            @endphp
            <nav class="wrap main-nav" aria-label="メインメニュー">
                @foreach (['index' => '棚卸し', 'ledger' => '在庫台帳', 'inbound' => '入荷', 'outbound' => '出庫', 'products' => '製品マスタ'] as $key => $text)
                    <a href="{{ route('inventory.'.$key) }}" @if($current === 'inventory.'.$key) aria-current="page" @endif>{{ $text }}</a>
                @endforeach
            </nav>
        @endauth
    </header>
    <main class="wrap">
        @if (session('success'))<p class="status-success flash" role="status">{{ session('success') }}</p>@endif
        @if ($errors->any())<p class="error flash" role="alert">{{ $errors->first() }}</p>@endif
        @yield('content')
    </main>
</body>
</html>
