<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name', 100);
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('company_id')->nullable()->constrained()->restrictOnDelete();
        });

        Schema::table('inventory_batches', function (Blueprint $table) {
            $table->foreignId('company_id')->nullable();
        });

        if (DB::table('inventory_batches')->exists()) {
            $companyId = DB::table('companies')->insertGetId([
                'code' => 'legacy',
                'name' => '既存データ',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('inventory_batches')->whereNull('company_id')->update(['company_id' => $companyId]);
        }

        Schema::table('inventory_batches', function (Blueprint $table) {
            $table->foreignId('company_id')->change();
            $table->index(['company_id', 'id']);
            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('inventory_batches', function (Blueprint $table) {
            $table->dropForeign(['company_id']);
            $table->dropIndex(['company_id', 'id']);
        });

        Schema::table('inventory_batches', function (Blueprint $table) {
            $table->dropColumn('company_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('company_id');
        });

        Schema::dropIfExists('companies');
    }
};
