@extends('inventory.layout')
@section('title', 'パスワード変更')

@section('content')
    <section class="panel auth-panel" aria-labelledby="password-title">
        <h1 id="password-title">パスワード変更</h1>
        <form method="post" action="{{ route('password.update') }}" class="auth-form">
            @csrf
            @method('PATCH')
            @if (session('status'))
                <p class="success" role="status">{{ session('status') }}</p>
            @endif
            <label>
                現在のパスワード
                <input type="password" name="current_password" autocomplete="current-password" required @error('current_password') aria-invalid="true" aria-describedby="current-password-error" @enderror>
                @error('current_password')
                    <span id="current-password-error" class="error" role="alert">{{ $message }}</span>
                @enderror
            </label>
            <label>
                新しいパスワード
                <input type="password" name="password" autocomplete="new-password" required @error('password') aria-invalid="true" aria-describedby="password-error" @enderror>
                @error('password')
                    <span id="password-error" class="error" role="alert">{{ $message }}</span>
                @enderror
            </label>
            <label>
                新しいパスワード（確認）
                <input type="password" name="password_confirmation" autocomplete="new-password" required>
            </label>
            <button type="submit" class="primary">パスワードを変更</button>
        </form>
    </section>
@endsection
