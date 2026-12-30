<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class PasswordController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed'],
        ], [
            'current_password.*' => '現在のパスワードを正しく入力してください。',
            'password.confirmed' => '新しいパスワードと確認入力が一致していません。',
            'password.*' => '新しいパスワードを入力してください。',
        ]);

        $user = DB::transaction(function () use ($request, $input): User {
            $user = User::lockForUpdate()->findOrFail($request->user()->getKey());
            if (! Hash::check($input['current_password'], $user->password)) {
                throw ValidationException::withMessages(['current_password' => '現在のパスワードが正しくありません。']);
            }

            $user->update(['password' => Hash::make($input['password'])]);

            if (config('session.driver') === 'database') {
                DB::connection(config('session.connection'))->table(config('session.table'))
                    ->where('user_id', $user->getKey())->delete();
            }

            return $user;
        });

        Auth::guard()->setUser($user);
        $request->session()->regenerate(true);

        return redirect()->route('password.edit')->with('status', 'パスワードを変更しました。');
    }
}
