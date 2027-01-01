<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stocktake_targets', function (Blueprint $table) {
            $table->boolean('remove_on_completion')->default(false);
        });
        Schema::table('inventory_photos', function (Blueprint $table) {
            $table->boolean('add_on_completion')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('stocktake_targets', fn (Blueprint $table) => $table->dropColumn('remove_on_completion'));
        Schema::table('inventory_photos', fn (Blueprint $table) => $table->dropColumn('add_on_completion'));
    }
};
