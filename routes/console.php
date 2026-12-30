<?php

use App\Models\Company;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\Console\Question\Question;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('inventory:company-add {code} {name}', function (): int {
    $validator = Validator::make([
        'code' => Str::lower(trim($this->argument('code'))),
        'name' => trim($this->argument('name')),
    ], [
        'code' => ['required', 'max:50', 'regex:/\A[a-z0-9][a-z0-9_-]*\z/', 'unique:companies,code'],
        'name' => ['required', 'max:100'],
    ], [
        'code.unique' => 'この会社コードは登録済みです。',
        'code.*' => '会社コードには半角英数字、ハイフン、アンダースコアを使ってください（先頭は英数字、50文字以内）。',
        'name.*' => '会社名を100文字以内で入力してください。',
    ]);

    if ($validator->fails()) {
        $this->error($validator->errors()->first());

        return 1;
    }

    Company::create($validator->validated());
    $this->info('会社を登録しました。');

    return 0;
})->purpose('在庫管理の会社を登録します');

Artisan::command('inventory:user-add {company} {login_id} {name}', function (): int {
    $company = Company::where('code', Str::lower(trim($this->argument('company'))))->first();
    if (! $company) {
        $this->error('指定された会社コードが見つかりません。');

        return 1;
    }

    $validator = Validator::make([
        'login_id' => Str::lower(trim($this->argument('login_id'))),
        'name' => trim($this->argument('name')),
    ], [
        'login_id' => ['required', 'max:50', 'regex:/\A[a-z0-9][a-z0-9_-]*\z/', 'unique:users,login_id'],
        'name' => ['required', 'max:255'],
    ], [
        'login_id.unique' => 'このログインIDは登録済みです。',
        'login_id.*' => 'ログインIDには半角英数字、ハイフン、アンダースコアを使ってください（先頭は英数字、50文字以内）。',
        'name.*' => 'ユーザー名を255文字以内で入力してください。',
    ]);

    if ($validator->fails()) {
        $this->error($validator->errors()->first());

        return 1;
    }

    $askPassword = fn (string $label) => $this->output->askQuestion(
        (new Question($label))->setHidden(true)->setHiddenFallback(false)->setTrimmable(false),
    );
    $password = $askPassword('パスワード');
    if (! is_string($password) || trim($password) === '') {
        $this->error('パスワードを入力してください。');

        return 1;
    }

    if ($askPassword('パスワード（確認）') !== $password) {
        $this->error('入力されたパスワードが一致しません。');

        return 1;
    }

    $company->users()->create([...$validator->validated(), 'password' => Hash::make($password)]);
    $this->info('ユーザーを登録しました。');

    return 0;
})->purpose('指定した会社に在庫管理ユーザーを登録します');

Schedule::command('queue:work', ['database', '--stop-when-empty', '--timeout' => 145])
    ->everyMinute()
    ->withoutOverlapping();
