<?php

namespace App\Services;

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class RequestPerformanceTrace
{
    private const MAX_QUERY_FAMILIES = 10;

    private bool $active = false;

    private bool $livewireRequest = false;

    private float $sampleRate = 0.0;

    private ?int $startedAt = null;

    private int $databaseQueryCount = 0;

    private float $databaseTimeMs = 0;

    private array $databaseQueryFamilies = [];

    private int $slowDatabaseQueryCount = 0;

    private int $licenseStateQueryCount = 0;

    private int $deploymentProfileQueryCount = 0;

    private array $middlewareTimeMs = [];

    private int $moduleDecisionCount = 0;

    private int $moduleDecisionEvaluationCount = 0;

    private int $moduleDecisionCacheHitCount = 0;

    private array $modulesDecided = [];

    private int $limitDecisionCount = 0;

    private array $limitsDecided = [];

    private int $verificationHttpAttemptCount = 0;

    private int $verificationHttpFailureCount = 0;

    private float $verificationHttpTimeMs = 0;

    private array $verificationHttpStatuses = [];

    private array $pendingVerificationRequests = [];

    private int $livewireComponentHydrationCount = 0;

    public function start(?Request $request = null): void
    {
        $this->active = false;
        $this->startedAt = null;

        try {
            $sampleRate = round(min(1, max(0, (float) config('performance.trace_sample_rate', 0.10))), 4);
            $this->livewireRequest = $request !== null
                && app(PerformanceRouteClassifier::class)->isLivewire($request);

            if (! config('performance.request_trace_enabled', false)
                || ! config('performance.trace_exclude_sensitive', true)
                || ($this->livewireRequest && ! config('performance.trace_include_livewire', true))
                || $sampleRate <= 0
                || random_int(1, 1_000_000) > (int) round($sampleRate * 1_000_000)) {
                return;
            }

            $this->reset();
            $this->active = true;
            $this->livewireRequest = $request !== null
                && app(PerformanceRouteClassifier::class)->isLivewire($request);
            $this->sampleRate = $sampleRate;
            $this->startedAt = hrtime(true);
        } catch (Throwable $exception) {
            $this->active = false;
            $this->reportMonitoringFailure('medisphere.performance.start_failed', $exception);
        }
    }

    public function recordDatabaseQuery(string $sql, float $durationMs): void
    {
        if (! $this->active || ! config('performance.trace_include_database', true)) {
            return;
        }

        $this->databaseQueryCount++;
        $this->databaseTimeMs += $durationMs;
        $slowQueryThreshold = (int) config('performance.database_query_threshold_ms', 1000);
        if ($slowQueryThreshold > 0 && $durationMs >= $slowQueryThreshold) {
            $this->slowDatabaseQueryCount++;
        }

        $sql = strtolower($sql);
        if (str_contains($sql, 'kernelbridge_license_states')) {
            $this->licenseStateQueryCount++;
        }
        if (str_contains($sql, 'kernelbridge_deployment_profiles')) {
            $this->deploymentProfileQueryCount++;
        }

        $family = $this->databaseQueryFamily($sql);
        $key = $family['operation'].'|'.implode(',', $family['tables']).'|'.$family['fingerprint'];
        if (! isset($this->databaseQueryFamilies[$key])) {
            $this->databaseQueryFamilies[$key] = $family + [
                'count' => 0,
                'total_time_ms' => 0.0,
                'max_time_ms' => 0.0,
            ];
        }
        $this->databaseQueryFamilies[$key]['count']++;
        $this->databaseQueryFamilies[$key]['total_time_ms'] += $durationMs;
        $this->databaseQueryFamilies[$key]['max_time_ms'] = max(
            $this->databaseQueryFamilies[$key]['max_time_ms'],
            $durationMs,
        );
    }

    public function recordMiddlewareDuration(string $middleware, int $durationNanoseconds): void
    {
        if ($this->active) {
            $this->middlewareTimeMs[$middleware] = round(
                ($this->middlewareTimeMs[$middleware] ?? 0) + $durationNanoseconds / 1_000_000,
                2,
            );
        }
    }

    public function recordModuleDecision(string $module, bool $cacheHit = false): void
    {
        if (! $this->active) {
            return;
        }

        $this->moduleDecisionCount++;
        $this->modulesDecided[$module] = true;
        if ($cacheHit) {
            $this->moduleDecisionCacheHitCount++;
        } else {
            $this->moduleDecisionEvaluationCount++;
        }
    }

    public function recordLimitDecision(string $grantKey): void
    {
        if (! $this->active) {
            return;
        }

        $this->limitDecisionCount++;
        $this->limitsDecided[$grantKey] = true;
    }

    public function recordLivewireHydration(): void
    {
        if ($this->active && $this->livewireRequest && config('performance.trace_include_livewire', true)) {
            $this->livewireComponentHydrationCount++;
        }
    }

    public function verificationRequestStarted(string $method, string $url): void
    {
        if (! $this->active) {
            return;
        }

        $key = $this->verificationRequestKey($method, $url);
        if ($key === null) {
            return;
        }

        $this->verificationHttpAttemptCount++;
        $this->pendingVerificationRequests[$key][] = hrtime(true);
    }

    public function verificationRequestFinished(
        string $method,
        string $url,
        ?int $statusCode = null,
        bool $connectionFailed = false,
    ): void
    {
        if (! $this->active) {
            return;
        }

        $key = $this->verificationRequestKey($method, $url);
        if ($key === null || empty($this->pendingVerificationRequests[$key])) {
            return;
        }

        $startedAt = array_pop($this->pendingVerificationRequests[$key]);
        if ($this->pendingVerificationRequests[$key] === []) {
            unset($this->pendingVerificationRequests[$key]);
        }

        $this->verificationHttpTimeMs += (hrtime(true) - $startedAt) / 1_000_000;
        if ($connectionFailed || ($statusCode !== null && ($statusCode < 200 || $statusCode >= 300))) {
            $this->verificationHttpFailureCount++;
        }
        if ($statusCode !== null) {
            $this->verificationHttpStatuses[$statusCode] = ($this->verificationHttpStatuses[$statusCode] ?? 0) + 1;
        }
    }

    public function trackVerificationRequest(ClientRequest $request): void
    {
        $this->verificationRequestStarted($request->method(), $request->url());
    }

    public function finish(Request $request, Response $response): void
    {
        if (! $this->active || $this->startedAt === null) {
            return;
        }

        $this->livewireRequest = app(PerformanceRouteClassifier::class)->isLivewire($request);
        if ($this->livewireRequest && ! config('performance.trace_include_livewire', true)) {
            $this->active = false;

            return;
        }

        $routeName = $request->route()?->getName() ?? 'unnamed';
        $includeDatabase = (bool) config('performance.trace_include_database', true);
        $recordedAt = now();
        $context = [
            'route_name' => $routeName,
            'method' => $request->method(),
            'status_code' => $response->getStatusCode(),
            'timestamp' => $recordedAt->toIso8601String(),
            'module_group' => app(PerformanceRouteClassifier::class)->group($routeName, $this->livewireRequest),
            'is_livewire' => $this->livewireRequest,
            'sample_rate' => $this->sampleRate,
            'application_pipeline_duration_ms' => round((hrtime(true) - $this->startedAt) / 1_000_000, 2),
            'database_query_count' => $includeDatabase ? $this->databaseQueryCount : null,
            'database_time_ms' => $includeDatabase ? round($this->databaseTimeMs, 2) : null,
            'database_slow_query_count' => $this->slowDatabaseQueryCount,
            'database_query_family_count' => $includeDatabase ? count($this->databaseQueryFamilies) : null,
            'database_top_query_families' => $includeDatabase ? $this->topDatabaseQueryFamilies() : [],
            'license_state_query_count' => $this->licenseStateQueryCount,
            'deployment_profile_query_count' => $this->deploymentProfileQueryCount,
            'middleware_time_ms' => $this->middlewareTimeMs,
            'livewire_component_hydration_count' => $this->livewireComponentHydrationCount,
            'module_decision_count' => $this->moduleDecisionCount,
            'module_decision_evaluation_count' => $this->moduleDecisionEvaluationCount,
            'module_decision_cache_hit_count' => $this->moduleDecisionCacheHitCount,
            'unique_module_decision_count' => count($this->modulesDecided),
            'limit_decision_count' => $this->limitDecisionCount,
            'unique_limit_decision_count' => count($this->limitsDecided),
            'verification_http_attempt_count' => $this->verificationHttpAttemptCount,
            'verification_http_failure_count' => $this->verificationHttpFailureCount,
            'verification_http_status_counts' => $this->verificationHttpStatuses,
            'verification_http_time_ms' => round($this->verificationHttpTimeMs, 2),
        ];

        $this->active = false;
        $this->pendingVerificationRequests = [];

        try {
            DB::table('performance_request_samples')->insert([
                'route_name' => $routeName,
                'method' => $context['method'],
                'module_group' => $context['module_group'],
                'status_code' => $context['status_code'],
                'duration_ms' => $context['application_pipeline_duration_ms'],
                'database_query_count' => $context['database_query_count'],
                'database_time_ms' => $context['database_time_ms'],
                'livewire_component_hydration_count' => $this->livewireComponentHydrationCount,
                'is_livewire' => $this->livewireRequest,
                'sample_rate' => $this->sampleRate,
                'query_families' => $includeDatabase ? json_encode($context['database_top_query_families'], JSON_THROW_ON_ERROR) : null,
                'middleware_time_ms' => json_encode($this->middlewareTimeMs, JSON_THROW_ON_ERROR),
                'recorded_at' => $recordedAt->toDateTimeString(),
            ]);
        } catch (Throwable $exception) {
            $this->reportMonitoringFailure('medisphere.performance.persistence_failed', $exception);
        }

        Log::info('medisphere.performance.request', $context);
    }

    private function verificationRequestKey(string $method, string $url): ?string
    {
        $configuredHost = parse_url((string) config('kernelbridge-licensing.api_url'), PHP_URL_HOST);
        $requestParts = parse_url($url);
        $requestHost = is_array($requestParts) ? ($requestParts['host'] ?? null) : null;
        $path = is_array($requestParts) ? ($requestParts['path'] ?? '') : '';

        if (! is_string($configuredHost)
            || ! is_string($requestHost)
            || strcasecmp($configuredHost, $requestHost) !== 0
            || ! preg_match('~/(?:installations|licenses)/verify$~i', $path)) {
            return null;
        }

        return hash('sha256', strtoupper($method).'|'.strtolower($requestHost).'|'.$path);
    }

    /**
     * @return array{operation: string, tables: list<string>, fingerprint: string}
     */
    private function databaseQueryFamily(string $sql): array
    {
        $normalized = preg_replace("/'(?:''|\\\\.|[^'])*'/s", '?', $sql) ?? $sql;
        $normalized = preg_replace('/--[^\r\n]*|#[^\r\n]*|\/\*.*?\*\//s', ' ', $normalized) ?? $normalized;
        $normalized = preg_replace('/(?<![A-Za-z0-9_$])\d+(?:\.\d+)?(?![A-Za-z0-9_$])/', '?', $normalized) ?? $normalized;
        $normalized = preg_replace('/\s+/', ' ', strtolower(trim($normalized))) ?? strtolower(trim($normalized));

        preg_match('/^\s*(select|insert|update|delete|replace|create|alter|drop|truncate|with)\b/i', $normalized, $operationMatch);
        $operation = strtoupper($operationMatch[1] ?? 'OTHER');

        preg_match_all(
            '~\b(?:from|join|update|into|table)\s+(?:`([^`]+)`|"([^"]+)"|([A-Za-z0-9_$]+))(?:\s*\.\s*(?:`([^`]+)`|"([^"]+)"|([A-Za-z0-9_$]+)))?~i',
            $normalized,
            $matches,
            PREG_SET_ORDER,
        );
        $tables = [];
        foreach ($matches as $match) {
            $table = $match[4] ?? $match[5] ?? $match[6] ?? $match[1] ?? $match[2] ?? $match[3] ?? null;
            if (is_string($table) && preg_match('/^[A-Za-z0-9_$]+$/', $table)) {
                $tables[] = strtolower($table);
            }
        }
        $tables = array_values(array_unique($tables));
        sort($tables);

        return [
            'operation' => $operation,
            'tables' => $tables,
            'fingerprint' => substr(hash_hmac('sha256', $normalized, (string) config('app.key')), 0, 16),
        ];
    }

    /**
     * @return list<array{operation: string, tables: list<string>, fingerprint: string, count: int, total_time_ms: float, max_time_ms: float}>
     */
    private function topDatabaseQueryFamilies(): array
    {
        $families = $this->databaseQueryFamilies;
        uasort($families, static fn (array $left, array $right): int => $right['total_time_ms'] <=> $left['total_time_ms']);

        return array_values(array_map(static function (array $family): array {
            $family['total_time_ms'] = round($family['total_time_ms'], 2);
            $family['max_time_ms'] = round($family['max_time_ms'], 2);

            return $family;
        }, array_slice($families, 0, self::MAX_QUERY_FAMILIES)));
    }

    private function reset(): void
    {
        $this->databaseQueryCount = 0;
        $this->databaseTimeMs = 0;
        $this->databaseQueryFamilies = [];
        $this->slowDatabaseQueryCount = 0;
        $this->licenseStateQueryCount = 0;
        $this->deploymentProfileQueryCount = 0;
        $this->middlewareTimeMs = [];
        $this->moduleDecisionCount = 0;
        $this->moduleDecisionEvaluationCount = 0;
        $this->moduleDecisionCacheHitCount = 0;
        $this->modulesDecided = [];
        $this->limitDecisionCount = 0;
        $this->limitsDecided = [];
        $this->verificationHttpAttemptCount = 0;
        $this->verificationHttpFailureCount = 0;
        $this->verificationHttpTimeMs = 0;
        $this->verificationHttpStatuses = [];
        $this->pendingVerificationRequests = [];
        $this->livewireComponentHydrationCount = 0;
        $this->sampleRate = 0.0;
        $this->livewireRequest = false;
    }

    private function reportMonitoringFailure(string $event, Throwable $exception): void
    {
        try {
            Log::warning($event, ['exception' => $exception::class]);
        } catch (Throwable) {
            // Monitoring must not interrupt the request if its logging backend is also unavailable.
        }
    }
}
