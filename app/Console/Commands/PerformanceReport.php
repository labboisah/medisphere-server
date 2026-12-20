<?php

namespace App\Console\Commands;

use App\Services\PerformanceReportService;
use App\Services\PerformanceRouteClassifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class PerformanceReport extends Command
{
    protected $signature = 'performance:report
        {--period=24h : Analysis period, such as 30m, 24h, or 7d}
        {--group= : Filter by logical route group}
        {--sort=p95 : Primary ranking: p95, total-time, db-time, queries, or livewire}
        {--outliers=10 : Number of routes to show in each ranking}';

    protected $description = 'Analyze sampled request telemetry and rank slow routes';

    public function handle(PerformanceReportService $report, PerformanceRouteClassifier $classifier): int
    {
        if (! Schema::hasTable('performance_request_samples')) {
            $this->error('Performance samples table is missing. Run php artisan migrate first.');

            return self::FAILURE;
        }

        $period = $this->parsePeriod((string) $this->option('period'));
        if ($period === null) {
            $this->error('Invalid period. Use a positive number followed by m, h, or d (for example 30m, 24h, 7d).');

            return self::INVALID;
        }

        $groupOption = $this->option('group');
        $group = $groupOption === null ? null : $classifier->normalizeGroup((string) $groupOption);
        if ($groupOption !== null && $group === null) {
            $this->error('Unknown group. Choose core-dashboard, patients, pharmacy, clinic, laboratory, billing, administration, or livewire.');

            return self::INVALID;
        }

        $sort = (string) $this->option('sort');
        $allowedSorts = ['p95', 'total-time', 'db-time', 'queries', 'livewire'];
        if (! in_array($sort, $allowedSorts, true)) {
            $this->error('Invalid sort. Choose p95, total-time, db-time, queries, or livewire.');

            return self::INVALID;
        }

        $outliers = filter_var($this->option('outliers'), FILTER_VALIDATE_INT);
        if ($outliers === false || $outliers < 1 || $outliers > 100) {
            $this->error('The outliers value must be an integer from 1 to 100.');

            return self::INVALID;
        }

        $since = now()->subSeconds($period['seconds']);
        $result = $report->analyze($since, $group, $outliers, $sort);
        $this->info(sprintf(
            'Performance report since %s | group: %s | observed samples: %d | minimum samples per route: %d',
            $since->toDateTimeString(),
            $group === null ? 'all' : $classifier->label($group),
            $result['sample_count'],
            (int) config('performance.trace_minimum_samples', 5),
        ));

        if ($result['sample_count'] === 0) {
            $this->warn('No performance samples found for this period. Enable tracing, apply migrations, and allow sampled requests to accumulate.');

            return self::SUCCESS;
        }

        if (! $result['database_metrics_collected']) {
            $this->warn('Database metrics were not collected. Enable PERFORMANCE_TRACE_INCLUDE_DATABASE to populate database rankings.');
        }

        $this->line('');
        $this->table(
            ['Logical group', 'Samples', 'Est. requests', 'Avg ms', 'p50 ms', 'p95 ms', 'Est. total ms', 'Est. DB ms', 'Est. DB queries', 'DB coverage %'],
            array_map(static fn (array $groupSummary): array => [
                $groupSummary['module_label'],
                $groupSummary['sample_count'],
                $groupSummary['estimated_request_count'],
                $groupSummary['average_latency_ms'],
                $groupSummary['p50_latency_ms'],
                $groupSummary['p95_latency_ms'],
                $groupSummary['estimated_total_time_ms'],
                $groupSummary['estimated_database_time_ms'],
                $groupSummary['estimated_database_query_count'],
                $groupSummary['database_metrics_coverage_percent'],
            ], $result['groups']),
        );

        $rankingTitles = [
            'p95' => 'Highest p95 latency',
            'total-time' => 'Highest estimated total processing time',
            'db-time' => 'Highest estimated database execution time',
            'queries' => 'Highest estimated database query count',
            'livewire' => 'Slowest Livewire operations',
        ];
        $sortOrder = array_values(array_unique(array_merge([$sort], array_keys($rankingTitles))));
        foreach ($sortOrder as $ranking) {
            $this->line('');
            $this->comment($rankingTitles[$ranking]);
            $rows = $result['rankings'][$ranking];
            if ($rows === []) {
                $this->line('No matching routes.');
                continue;
            }
            $this->table(
                ['Route', 'Group', 'Samples', 'Est. req.', 'Avg ms', 'p50 ms', 'p95 ms', 'Est. total ms', 'Est. DB ms', 'Avg DB queries', 'DB coverage %'],
                array_map(static fn (array $route): array => [
                    $route['route_name'],
                    $route['module_label'],
                    $route['sample_count'].($route['insufficient_samples'] ? ' *' : ''),
                    $route['estimated_request_count'],
                    $route['average_latency_ms'],
                    $route['p50_latency_ms'],
                    $route['p95_latency_ms'],
                    $route['estimated_total_time_ms'],
                    $route['estimated_database_time_ms'],
                    $route['average_database_query_count'] ?? 'not collected',
                    $route['database_metrics_coverage_percent'],
                ], $rows),
            );
        }

        if ($result['insufficient_sample_routes'] !== []) {
            $this->line('');
            $this->warn('Routes with insufficient samples (*): '.$this->formatRouteNames($result['insufficient_sample_routes']));
            $this->line('Treat percentile rankings for these routes as directional; collect more samples before prioritizing.');
        }

        $recommendationRoutes = array_values(array_filter(
            $result['routes'],
            static fn (array $route): bool => $route['recommendations'] !== [],
        ));
        if ($recommendationRoutes !== []) {
            $this->line('');
            $this->comment('Potential optimization signals');
            foreach (array_slice($recommendationRoutes, 0, $outliers) as $route) {
                $this->line($route['route_name'].' ['.$route['module_label'].']: '.implode(' ', $route['recommendations']));
            }
        }

        $this->line('');
        $this->line('Estimates weight each observed request by 1 / its recorded sample probability. They are approximate and reflect only retained telemetry.');

        return self::SUCCESS;
    }

    private function parsePeriod(string $period): ?array
    {
        if (! preg_match('/^([1-9]\d*)(m|h|d)$/i', trim($period), $matches)) {
            return null;
        }

        $multiplier = match (strtolower($matches[2])) {
            'm' => 60,
            'h' => 3600,
            'd' => 86400,
        };
        $amount = (int) $matches[1];
        if ($amount > 365) {
            return null;
        }

        return ['seconds' => $amount * $multiplier];
    }

    private function formatRouteNames(array $routes): string
    {
        return implode(', ', array_map(
            static fn (array $route): string => $route['route_name'].' ('.$route['sample_count'].' samples)',
            array_slice($routes, 0, 20),
        ));
    }
}
