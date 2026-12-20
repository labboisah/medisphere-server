<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('performance_request_samples', function (Blueprint $table): void {
            $table->id();
            $table->string('route_name', 255);
            $table->string('method', 10);
            $table->string('module_group', 32);
            $table->unsignedSmallInteger('status_code');
            $table->decimal('duration_ms', 12, 2);
            $table->unsignedInteger('database_query_count')->nullable();
            $table->decimal('database_time_ms', 12, 2)->nullable();
            $table->unsignedSmallInteger('livewire_component_hydration_count')->default(0);
            $table->boolean('is_livewire')->default(false);
            $table->decimal('sample_rate', 5, 4);
            $table->json('query_families')->nullable();
            $table->json('middleware_time_ms')->nullable();
            $table->timestamp('recorded_at');
            $table->index(['recorded_at', 'module_group'], 'perf_samples_recorded_group_idx');
            $table->index(['recorded_at', 'is_livewire'], 'perf_samples_recorded_livewire_idx');
            $table->index(['recorded_at', 'route_name'], 'perf_samples_recorded_route_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('performance_request_samples');
    }
};
