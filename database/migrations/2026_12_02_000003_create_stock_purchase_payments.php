<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_purchase_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('stock_transaction_id')->constrained('stock_transactions')->restrictOnDelete();
            $table->decimal('amount', 14, 2);
            $table->dateTime('payment_date');
            $table->string('status', 20)->default('completed');
            $table->string('payment_method', 80)->nullable();
            $table->string('reference', 120)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['stock_transaction_id', 'status', 'payment_date'], 'stock_purchase_payments_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_purchase_payments');
    }
};
