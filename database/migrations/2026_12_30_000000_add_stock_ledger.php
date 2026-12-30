<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_batches', function (Blueprint $table) {
            $table->string('type', 16)->default('inbound');
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->index(['company_id', 'type', 'completed_at']);
        });

        Schema::create('inventory_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('serial', 80);
            $table->string('serial_key', 64);
            // 出庫後はNULLにして同じ番号の再入荷を許可する。
            $table->string('active_key', 64)->nullable();
            $table->foreignId('inbound_photo_id')->unique()->constrained('inventory_photos')->restrictOnDelete();
            $table->foreignId('outbound_photo_id')->nullable()->unique()->constrained('inventory_photos')->restrictOnDelete();
            $table->foreignId('removed_by_stocktake_id')->nullable()->constrained('inventory_batches')->restrictOnDelete();
            $table->foreignId('received_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('shipped_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('received_at');
            $table->timestamp('shipped_at')->nullable();
            $table->unique(['company_id', 'active_key']);
            $table->index(['company_id', 'serial_key']);
        });

        Schema::create('stocktake_targets', function (Blueprint $table) {
            $table->foreignId('inventory_batch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('inventory_unit_id')->constrained()->restrictOnDelete();
            $table->primary(['inventory_batch_id', 'inventory_unit_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stocktake_targets');
        Schema::dropIfExists('inventory_units');
        Schema::table('inventory_batches', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'type', 'completed_at']);
            $table->dropConstrainedForeignId('completed_by');
            $table->dropColumn(['type', 'completed_at']);
        });
    }
};
