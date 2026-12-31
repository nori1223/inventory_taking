<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->string('model_number', 80)->default('');
            $table->timestamps();
            $table->unique(['company_id', 'name', 'model_number']);
        });

        Schema::table('inventory_batches', function (Blueprint $table) {
            $table->foreignId('product_id')->nullable()->constrained()->restrictOnDelete();
        });

        Schema::table('inventory_units', function (Blueprint $table) {
            $table->foreignId('product_id')->nullable()->constrained()->restrictOnDelete();
            $table->unique(['company_id', 'product_id', 'active_key']);
            $table->index(['company_id', 'product_id', 'serial_key']);
        });
        Schema::table('inventory_units', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'active_key']);
            $table->dropIndex(['company_id', 'serial_key']);
        });
    }

    public function down(): void
    {
        Schema::table('inventory_units', function (Blueprint $table) {
            $table->unique(['company_id', 'active_key']);
            $table->index(['company_id', 'serial_key']);
        });
        Schema::table('inventory_units', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'product_id', 'active_key']);
            $table->dropIndex(['company_id', 'product_id', 'serial_key']);
            $table->dropConstrainedForeignId('product_id');
        });
        Schema::table('inventory_batches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('product_id');
        });
        Schema::dropIfExists('products');
    }
};
