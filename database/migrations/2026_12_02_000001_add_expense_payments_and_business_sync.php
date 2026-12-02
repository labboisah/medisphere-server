<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table): void {
            if (! Schema::hasColumn('expenses', 'deleted_at')) {
                $table->softDeletes();
            }
        });

        Schema::create('expense_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('expense_id')->constrained('expenses')->restrictOnDelete();
            $table->decimal('amount', 14, 2);
            $table->dateTime('payment_date');
            $table->string('status', 20)->default('completed');
            $table->string('payment_method', 80)->nullable();
            $table->string('reference', 120)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['expense_id', 'status', 'payment_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_payments');
        Schema::table('expenses', function (Blueprint $table): void {
            if (Schema::hasColumn('expenses', 'deleted_at')) {
                $table->dropSoftDeletes();
            }
        });
    }
};
