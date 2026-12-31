<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_batches', function (Blueprint $table) {
            $table->string('stocktake_name', 100)->nullable();
            $table->string('destination', 100)->nullable();
        });

        DB::table('inventory_batches')->where('type', 'stocktake')->update(['stocktake_name' => DB::raw('name')]);
        DB::table('inventory_batches')->where('type', 'outbound')->update(['destination' => DB::raw('name')]);

        Schema::table('inventory_batches', function (Blueprint $table) {
            $table->dropColumn('name');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_batches', function (Blueprint $table) {
            $table->string('name', 100)->default('入荷');
        });

        DB::table('inventory_batches')->where('type', 'stocktake')->update(['name' => DB::raw('stocktake_name')]);
        DB::table('inventory_batches')->where('type', 'outbound')->update(['name' => DB::raw('destination')]);

        Schema::table('inventory_batches', function (Blueprint $table) {
            $table->dropColumn(['stocktake_name', 'destination']);
        });
    }
};
