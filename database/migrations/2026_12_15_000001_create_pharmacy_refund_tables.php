<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pharmacy_refunds', function (Blueprint $table) {
            $table->id();
            $table->string('refund_number')->nullable()->unique();
            $table->foreignId('bill_id')->constrained()->restrictOnDelete();
            $table->foreignId('refunded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('amount', 12, 2);
            $table->text('reason');
            $table->timestamp('refunded_at');
            $table->timestamps();

            $table->index(['bill_id', 'refunded_at']);
        });

        Schema::create('pharmacy_refund_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pharmacy_refund_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_transaction_item_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->decimal('unit_price', 12, 2);
            $table->decimal('subtotal', 12, 2);
            $table->timestamps();

            $table->unique(['pharmacy_refund_id', 'stock_transaction_item_id'], 'pharmacy_refund_item_unique');
            $table->index('stock_transaction_item_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pharmacy_refund_items');
        Schema::dropIfExists('pharmacy_refunds');
    }
};
