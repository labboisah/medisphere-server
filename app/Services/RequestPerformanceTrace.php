<?php

namespace App\Services;

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

final class RequestPerformanceTrace
{
    private bool $active = false;

    private ?int $startedAt = null;

    private int $databaseQueryCount = 0;

    private float $databaseTimeMs = 0;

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

    public function start(): void
    {
        if (! config('performance.request_trace_enabled', false)) {
            return;
        }

        $this->reset();
        $this->active = true;
        $this->startedAt = hrtime(true);
    }

    public function recordDatabaseQuery(string $sql, float $durationMs): void
    {
        if (! $this->active) {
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

        $context = [
            'route_name' => $request->route()?->getName() ?? 'unnamed',
            'method' => $request->method(),
            'status_code' => $response->getStatusCode(),
            'application_pipeline_duration_ms' => round((hrtime(true) - $this->startedAt) / 1_000_000, 2),
            'database_query_count' => $this->databaseQueryCount,
            'database_time_ms' => round($this->databaseTimeMs, 2),
            'database_slow_query_count' => $this->slowDatabaseQueryCount,
            'license_state_query_count' => $this->licenseStateQueryCount,
            'deployment_profile_query_count' => $this->deploymentProfileQueryCount,
            'middleware_time_ms' => $this->middlewareTimeMs,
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

    private function reset(): void
    {
        $this->databaseQueryCount = 0;
        $this->databaseTimeMs = 0;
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
    }
}
