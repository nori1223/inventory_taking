<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('login_id', 50)->nullable();
        });

        DB::table('users')->select('id')->chunkById(1000, function ($users) {
            foreach ($users as $user) {
                DB::table('users')->where('id', $user->id)->update(['login_id' => 'user-'.$user->id]);
            }
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('login_id', 50)->change();
            $table->unique('login_id');
            $table->string('email')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('users')->whereNull('email')->exists()) {
            throw new RuntimeException('旧ログイン方式に戻すには、全ユーザーにメールアドレスを設定してください。');
        }

        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->change();
            $table->dropUnique(['login_id']);
            $table->dropColumn('login_id');
        });
    }
};
