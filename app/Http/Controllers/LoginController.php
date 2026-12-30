<?php

namespace App\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'login_id' => ['required', 'string', 'max:50', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9_-]*\z/'],
            'password' => ['required', 'string'],
        ], [
            'login_id.*' => 'ログインIDを正しく入力してください。',
            'password.*' => 'パスワードを正しく入力してください。',
        ]);

        if (! Auth::attempt([
            'login_id' => Str::lower($input['login_id']),
            'password' => $input['password'],
            fn (Builder $query) => $query->whereNotNull('company_id'),
        ])) {
            throw ValidationException::withMessages([
                'login_id' => 'ログインIDまたはパスワードが正しくありません。',
            ]);
        }

        $request->session()->regenerate();

        return redirect()->intended(route('inventory.index'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
