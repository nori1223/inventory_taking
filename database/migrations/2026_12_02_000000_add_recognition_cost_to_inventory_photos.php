<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_photos', function (Blueprint $table) {
            $table->decimal('recognition_cost_jpy', 14, 8)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('inventory_photos', function (Blueprint $table) {
            $table->dropColumn('recognition_cost_jpy');
        });
    }
};
