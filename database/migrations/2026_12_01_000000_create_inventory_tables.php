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

        Schema::create('inventory_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('type', 16)->default('inbound');
            $table->string('stocktake_name', 100)->nullable();
            $table->string('destination', 100)->nullable();
            $table->string('recognition_method', 16)->default('tesseract');
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['company_id', 'id']);
            $table->index(['company_id', 'type', 'completed_at']);
        });

        Schema::create('inventory_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_batch_id')->constrained()->cascadeOnDelete();
            $table->uuid('capture_id');
            $table->string('path');
            $table->string('status', 16)->default('pending');
            $table->string('serial', 80)->nullable();
            $table->string('serial_key', 64)->nullable();
            $table->string('candidate', 80)->nullable();
            $table->string('reason', 160)->nullable();
            $table->string('model', 120)->nullable();
            $table->unsignedInteger('recognition_ms')->nullable();
            $table->decimal('recognition_cost_jpy', 14, 8)->nullable();
            $table->timestamps();
            $table->unique(['inventory_batch_id', 'capture_id']);
            $table->unique(['inventory_batch_id', 'serial_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_photos');
        Schema::dropIfExists('inventory_batches');
        Schema::dropIfExists('products');
    }
};
