<?php

namespace App\Console\Commands;

use App\Services\PerformanceReportService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class PerformancePrune extends Command
{
    protected $signature = 'performance:prune';

    protected $description = 'Delete performance samples older than the configured retention period';

    public function handle(PerformanceReportService $report): int
    {
        if (! Schema::hasTable('performance_request_samples')) {
            $this->warn('Performance samples table is missing; nothing to prune.');

            return self::SUCCESS;
        }

        $deleted = $report->pruneExpired();
        $this->info("Deleted {$deleted} expired performance samples.");

        return self::SUCCESS;
    }
}
