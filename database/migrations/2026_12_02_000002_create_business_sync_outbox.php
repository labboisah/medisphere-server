<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_sync_sequences', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('last_sequence')->default(0);
        });

        Schema::create('business_sync_outbox', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('sequence')->unique();
            $table->string('source_type', 40);
            $table->string('source_id', 100);
            $table->longText('payload_json');
            $table->char('payload_sha256', 64);
            $table->timestamp('occurred_at');
            $table->string('status', 20)->index();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->uuid('lease_token')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->string('last_error_code', 40)->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamps();
            $table->index(['source_type', 'source_id']);
        });

        Schema::create('business_sync_source_states', function (Blueprint $table): void {
            $table->string('source_type', 40);
            $table->string('source_id', 100);
            $table->char('payload_sha256', 64);
            $table->timestamps();
            $table->primary(['source_type', 'source_id']);
        });

        Schema::create('business_sync_scan_state', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->timestamp('last_scanned_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_sync_scan_state');
        Schema::dropIfExists('business_sync_source_states');
        Schema::dropIfExists('business_sync_outbox');
        Schema::dropIfExists('business_sync_sequences');
    }
};
