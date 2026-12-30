@extends('inventory.layout')
@section('title', 'ログイン')

@section('content')
    <section class="panel auth-panel" aria-labelledby="login-title">
        <h1 id="login-title">ログイン</h1>
        <form method="post" action="{{ route('login') }}" class="auth-form">
            @csrf
            <label>
                ログインID
                <input type="text" name="login_id" value="{{ old('login_id') }}" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="50" required @error('login_id') aria-invalid="true" @enderror>
            </label>
            <label>
                パスワード
                <input type="password" name="password" autocomplete="current-password" required @error('password') aria-invalid="true" @enderror>
            </label>
            @if ($errors->any())
                <p class="error" role="alert">{{ $errors->first() }}</p>
            @endif
            <button type="submit" class="primary">ログイン</button>
        </form>
    </section>
@endsection
