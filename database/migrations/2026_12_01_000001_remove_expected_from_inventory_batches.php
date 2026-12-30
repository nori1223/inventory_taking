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
            $table->dropColumn('expected');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_batches', function (Blueprint $table) {
            $table->unsignedInteger('expected')->default(1);
        });

        DB::table('inventory_batches')->update([
            'expected' => DB::raw('COALESCE(NULLIF((
                SELECT COUNT(*) FROM inventory_photos
                WHERE inventory_photos.inventory_batch_id = inventory_batches.id
            ), 0), 1)'),
        ]);
    }
};
