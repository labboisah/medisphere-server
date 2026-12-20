<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class PerformanceReportService
{
    public function __construct(private readonly PerformanceRouteClassifier $classifier)
    {
    }

    /**
     * @return array{routes: list<array<string, mixed>>, rankings: array<string, list<array<string, mixed>>>, insufficient_sample_routes: list<array<string, mixed>>, sample_count: int}
     */
    public function analyze(Carbon $since, ?string $group, int $limit, string $sort): array
    {
        $routes = [];
        $groups = [];
        $sampleCount = 0;
        $databaseMetricSampleCount = 0;

        DB::table('performance_request_samples')
            ->select([
                'id',
                'route_name',
                'module_group',
                'is_livewire',
                'sample_rate',
                'duration_ms',
                'database_query_count',
                'database_time_ms',
                'livewire_component_hydration_count',
                'query_families',
                'middleware_time_ms',
            ])
            ->where('recorded_at', '>=', $since->toDateTimeString())
            ->when($group !== null, fn ($query) => $query->where('module_group', $group))
            ->orderBy('id')
            ->chunkById(1000, function ($samples) use (&$routes, &$groups, &$sampleCount, &$databaseMetricSampleCount): void {
                foreach ($samples as $sample) {
                    $sampleCount++;
                    $routeName = (string) $sample->route_name;
                    $moduleGroup = (string) $sample->module_group;
                    $isLivewire = (bool) $sample->is_livewire;
                    $routeKey = $moduleGroup.'|'.$routeName.'|'.(int) $isLivewire;
                    $weight = 1 / max(0.0001, (float) $sample->sample_rate);

                    if (! isset($routes[$routeKey])) {
                        $routes[$routeKey] = $this->newRouteAccumulator(
                            $routeName,
                            $moduleGroup,
                            $isLivewire,
                        );
                    }

                    $route = &$routes[$routeKey];
                    $duration = (float) $sample->duration_ms;
                    if (! isset($groups[$moduleGroup])) {
                        $groups[$moduleGroup] = [
                            'module_group' => $moduleGroup,
                            'module_label' => $this->classifier->label($moduleGroup),
                            'sample_count' => 0,
                            'estimated_requests' => 0.0,
                            'latencies' => [],
                            'weighted_latency_total' => 0.0,
                            'estimated_total_time_ms' => 0.0,
                            'database_metrics_samples' => 0.0,
                            'weighted_database_query_total' => 0.0,
                            'estimated_database_query_count' => 0.0,
                            'weighted_database_time_total' => 0.0,
                            'estimated_database_time_ms' => 0.0,
                        ];
                    }
                    $groups[$moduleGroup]['sample_count']++;
                    $groups[$moduleGroup]['estimated_requests'] += $weight;
                    $groups[$moduleGroup]['latencies'][] = ['value' => $duration, 'weight' => $weight];
                    $groups[$moduleGroup]['weighted_latency_total'] += $duration * $weight;
                    $groups[$moduleGroup]['estimated_total_time_ms'] += $duration * $weight;
                    $route['samples']++;
                    $route['estimated_requests'] += $weight;
                    $route['latencies'][] = ['value' => $duration, 'weight' => $weight];
                    $route['estimated_total_time_ms'] += $duration * $weight;
                    $route['weighted_latency_total'] += $duration * $weight;

                    if ($sample->database_query_count !== null && $sample->database_time_ms !== null) {
                        $databaseMetricSampleCount++;
                        $queryCount = (int) $sample->database_query_count;
                        $databaseTime = (float) $sample->database_time_ms;
                        $route['database_metrics_samples'] += $weight;
                        $route['estimated_database_query_count'] += $queryCount * $weight;
                        $route['estimated_database_time_ms'] += $databaseTime * $weight;
                        $route['weighted_database_query_total'] += $queryCount * $weight;
                        $route['weighted_database_time_total'] += $databaseTime * $weight;
                        $groups[$moduleGroup]['database_metrics_samples'] += $weight;
                        $groups[$moduleGroup]['estimated_database_query_count'] += $queryCount * $weight;
                        $groups[$moduleGroup]['estimated_database_time_ms'] += $databaseTime * $weight;
                        $groups[$moduleGroup]['weighted_database_query_total'] += $queryCount * $weight;
                        $groups[$moduleGroup]['weighted_database_time_total'] += $databaseTime * $weight;
                    }

                    $route['weighted_hydration_count'] += (int) $sample->livewire_component_hydration_count * $weight;

                    foreach ($this->decodeJson($sample->middleware_time_ms) as $middleware => $durationMs) {
                        if (! is_string($middleware) || ! is_numeric($durationMs)) {
                            continue;
                        }
                        $route['middleware_time_ms'][$middleware] =
                            ($route['middleware_time_ms'][$middleware] ?? 0.0) + (float) $durationMs * $weight;
                    }

                    foreach ($this->decodeJson($sample->query_families) as $family) {
                        if (! is_array($family)) {
                            continue;
                        }
                        $familyKey = implode('|', [
                            (string) ($family['operation'] ?? 'OTHER'),
                            implode(',', (array) ($family['tables'] ?? [])),
                            (string) ($family['fingerprint'] ?? ''),
                        ]);
                        if (! isset($route['query_families'][$familyKey])) {
                            $route['query_families'][$familyKey] = [
                                'operation' => (string) ($family['operation'] ?? 'OTHER'),
                                'tables' => array_values((array) ($family['tables'] ?? [])),
                                'count' => 0.0,
                                'total_time_ms' => 0.0,
                                'max_time_ms' => 0.0,
                            ];
                        }
                        $route['query_families'][$familyKey]['count'] += (float) ($family['count'] ?? 0) * $weight;
                        $route['query_families'][$familyKey]['total_time_ms'] += (float) ($family['total_time_ms'] ?? 0) * $weight;
                        $route['query_families'][$familyKey]['max_time_ms'] = max(
                            $route['query_families'][$familyKey]['max_time_ms'],
                            (float) ($family['max_time_ms'] ?? 0),
                        );
                    }
                    unset($route);
                }
            });

        $routeRows = array_map(fn (array $route): array => $this->finalizeRoute($route), array_values($routes));
        $rankings = [
            'p95' => $this->rank($routeRows, 'p95_latency_ms', $limit),
            'total-time' => $this->rank($routeRows, 'estimated_total_time_ms', $limit),
            'db-time' => $databaseMetricSampleCount > 0
                ? $this->rank($routeRows, 'estimated_database_time_ms', $limit)
                : [],
            'queries' => $databaseMetricSampleCount > 0
                ? $this->rank($routeRows, 'estimated_database_query_count', $limit)
                : [],
            'livewire' => $this->rank(
                array_values(array_filter($routeRows, static fn (array $route): bool => $route['is_livewire'])),
                'p95_latency_ms',
                $limit,
            ),
        ];
        $insufficientSampleRoutes = array_values(array_filter(
            $routeRows,
            fn (array $route): bool => $route['sample_count'] < (int) config('performance.trace_minimum_samples', 5),
        ));
        $groupSummaries = array_map(fn (array $groupSummary): array => $this->finalizeGroup($groupSummary), array_values($groups));

        return [
            'routes' => $routeRows,
            'groups' => array_values($groupSummaries),
            'rankings' => $rankings,
            'insufficient_sample_routes' => $insufficientSampleRoutes,
            'sample_count' => $sampleCount,
            'primary_sort' => $sort,
            'primary_ranking' => $rankings[$sort],
            'database_metrics_collected' => $databaseMetricSampleCount > 0,
        ];
    }

    public function pruneExpired(): int
    {
        $retentionDays = max(1, (int) config('performance.trace_retention_days', 7));
        $cutoff = now()->subDays($retentionDays)->toDateTimeString();
        $deleted = 0;

        do {
            $ids = DB::table('performance_request_samples')
                ->where('recorded_at', '<', $cutoff)
                ->orderBy('id')
                ->limit(1000)
                ->pluck('id');
            if ($ids->isEmpty()) {
                break;
            }
            $deleted += DB::table('performance_request_samples')->whereIn('id', $ids)->delete();
        } while ($ids->count() === 1000);

        return $deleted;
    }

    private function newRouteAccumulator(string $routeName, string $group, bool $isLivewire): array
    {
        return [
            'route_name' => $routeName,
            'module_group' => $group,
            'module_label' => $this->classifier->label($group),
            'is_livewire' => $isLivewire,
            'samples' => 0,
            'estimated_requests' => 0.0,
            'latencies' => [],
            'weighted_latency_total' => 0.0,
            'estimated_total_time_ms' => 0.0,
            'database_metrics_samples' => 0.0,
            'weighted_database_query_total' => 0.0,
            'estimated_database_query_count' => 0.0,
            'weighted_database_time_total' => 0.0,
            'estimated_database_time_ms' => 0.0,
            'weighted_hydration_count' => 0.0,
            'middleware_time_ms' => [],
            'query_families' => [],
        ];
    }

    private function finalizeRoute(array $route): array
    {
        $estimatedRequests = $route['estimated_requests'];
        $databaseRequests = $route['database_metrics_samples'];
        $weightedLatencies = $route['latencies'];
        usort($weightedLatencies, static fn (array $left, array $right): int => $left['value'] <=> $right['value']);

        $middleware = [];
        foreach ($route['middleware_time_ms'] as $name => $timeMs) {
            $middleware[$name] = round($timeMs / max(0.0001, $estimatedRequests), 2);
        }

        $recommendations = $this->recommendations($route, $estimatedRequests, $databaseRequests);
        $minimumSamples = (int) config('performance.trace_minimum_samples', 5);

        return [
            'route_name' => $route['route_name'],
            'module_group' => $route['module_group'],
            'module_label' => $route['module_label'],
            'is_livewire' => $route['is_livewire'],
            'sample_count' => $route['samples'],
            'estimated_request_count' => round($estimatedRequests, 1),
            'insufficient_samples' => $route['samples'] < $minimumSamples,
            'average_latency_ms' => round($route['weighted_latency_total'] / max(0.0001, $estimatedRequests), 2),
            'p50_latency_ms' => $this->weightedPercentile($weightedLatencies, $estimatedRequests, 0.50),
            'p95_latency_ms' => $this->weightedPercentile($weightedLatencies, $estimatedRequests, 0.95),
            'estimated_total_time_ms' => round($route['estimated_total_time_ms'], 2),
            'average_database_time_ms' => $databaseRequests > 0
                ? round($route['weighted_database_time_total'] / $databaseRequests, 2)
                : null,
            'estimated_database_time_ms' => round($route['estimated_database_time_ms'], 2),
            'average_database_query_count' => $databaseRequests > 0
                ? round($route['weighted_database_query_total'] / $databaseRequests, 2)
                : null,
            'database_metrics_coverage_percent' => round(100 * $databaseRequests / max(0.0001, $estimatedRequests), 1),
            'estimated_database_query_count' => round($route['estimated_database_query_count'], 1),
            'average_livewire_hydrations' => $route['is_livewire']
                ? round($route['weighted_hydration_count'] / max(0.0001, $estimatedRequests), 2)
                : null,
            'average_middleware_time_ms' => $middleware,
            'recommendations' => $recommendations,
        ];
    }

    private function finalizeGroup(array $group): array
    {
        usort($group['latencies'], static fn (array $left, array $right): int => $left['value'] <=> $right['value']);
        $requestCount = $group['estimated_requests'];
        $databaseRequests = $group['database_metrics_samples'];

        return [
            'module_group' => $group['module_group'],
            'module_label' => $group['module_label'],
            'sample_count' => $group['sample_count'],
            'estimated_request_count' => round($requestCount, 1),
            'average_latency_ms' => round($group['weighted_latency_total'] / max(0.0001, $requestCount), 2),
            'p50_latency_ms' => $this->weightedPercentile($group['latencies'], $requestCount, 0.50),
            'p95_latency_ms' => $this->weightedPercentile($group['latencies'], $requestCount, 0.95),
            'estimated_total_time_ms' => round($group['estimated_total_time_ms'], 2),
            'average_database_time_ms' => $databaseRequests > 0
                ? round($group['weighted_database_time_total'] / $databaseRequests, 2)
                : null,
            'estimated_database_time_ms' => round($group['estimated_database_time_ms'], 2),
            'average_database_query_count' => $databaseRequests > 0
                ? round($group['weighted_database_query_total'] / $databaseRequests, 2)
                : null,
            'database_metrics_coverage_percent' => round(100 * $databaseRequests / max(0.0001, $requestCount), 1),
            'estimated_database_query_count' => round($group['estimated_database_query_count'], 1),
        ];
    }

    private function recommendations(array $route, float $estimatedRequests, float $databaseRequests): array
    {
        $recommendations = [];
        $estimatedSampleWeight = max(0.0001, $route['estimated_requests']);
        $repeatedQueryCount = (float) config('performance.trace_repeated_query_count', 3);
        $nPlusOneCount = (float) config('performance.trace_n_plus_one_query_count', 10);
        $expensiveQueryFamilyMs = (float) config('performance.trace_expensive_query_family_ms', 100);
        $slowMiddlewareMs = (float) config('performance.trace_slow_middleware_ms', 50);

        foreach ($route['query_families'] as $family) {
            $averageCount = $family['count'] / $estimatedSampleWeight;
            $averageTime = $family['total_time_ms'] / $estimatedSampleWeight;
            $tables = implode(', ', $family['tables']);
            if ($family['operation'] === 'SELECT' && $averageCount >= $nPlusOneCount) {
                $recommendations[] = "Possible N+1/repeated SELECT family on {$tables} (about ".round($averageCount, 1).' per request).';
            } elseif ($averageCount >= $repeatedQueryCount) {
                $recommendations[] = "Repeated {$family['operation']} family on {$tables} (about ".round($averageCount, 1).' per request).';
            }
            if ($averageTime >= $expensiveQueryFamilyMs
                || $family['max_time_ms'] >= (float) config('performance.database_query_threshold_ms', 1000)) {
                $recommendations[] = "Expensive query family on {$tables} (about ".round($averageTime, 1).' ms total per request).';
            }
        }

        foreach ($route['middleware_time_ms'] as $middleware => $weightedTime) {
            $averageTime = $weightedTime / $estimatedSampleWeight;
            if ($averageTime < $slowMiddlewareMs) {
                continue;
            }
            $recommendations[] = "Middleware overhead: {$middleware} averages ".round($averageTime, 1).' ms.';
            if (str_contains($middleware, 'license')) {
                $recommendations[] = 'Review licensing integration overhead; it is a measurable contributor on this route.';
            }
        }

        if ($route['is_livewire']
            && $route['weighted_hydration_count'] / $estimatedSampleWeight >= 5
            && $route['weighted_latency_total'] / $estimatedSampleWeight >= (float) config('performance.trace_high_frequency_minimum_latency_ms', 500)) {
            $recommendations[] = 'High Livewire update cost with multiple component hydrations; review component nesting and request frequency.';
        }

        $averageLatency = $route['weighted_latency_total'] / $estimatedSampleWeight;
        if ($estimatedRequests >= (float) config('performance.trace_high_frequency_minimum_requests', 100)
            && $averageLatency >= (float) config('performance.trace_high_frequency_minimum_latency_ms', 500)) {
            $recommendations[] = 'High-frequency, expensive route; this route contributes materially to total processing time.';
        }

        if ($databaseRequests <= 0) {
            $recommendations[] = 'Database metrics were not collected for this route.';
        }

        return array_values(array_unique($recommendations));
    }

    private function weightedPercentile(array $values, float $totalWeight, float $percentile): float
    {
        if ($values === [] || $totalWeight <= 0) {
            return 0.0;
        }

        $target = $totalWeight * $percentile;
        $cumulative = 0.0;
        foreach ($values as $entry) {
            $cumulative += $entry['weight'];
            if ($cumulative >= $target) {
                return round((float) $entry['value'], 2);
            }
        }

        return round((float) end($values)['value'], 2);
    }

    private function rank(array $routes, string $metric, int $limit): array
    {
        usort($routes, static fn (array $left, array $right): int => $right[$metric] <=> $left[$metric]);

        return array_slice($routes, 0, $limit);
    }

    private function decodeJson(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value) || $value === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }
}
