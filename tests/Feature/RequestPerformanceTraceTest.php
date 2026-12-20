<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureCentralLicense;
use App\Http\Middleware\EnsureInstallationModules;
use App\Services\RequestPerformanceTrace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class RequestPerformanceTraceTest extends TestCase
{
    public function test_it_logs_aggregated_request_metrics_without_request_paths_or_sql(): void
    {
        config([
            'performance.request_trace_enabled' => true,
            'performance.trace_sample_rate' => 1,
            'performance.database_query_threshold_ms' => 10,
            'kernelbridge-licensing.api_url' => 'https://licensing.test/api/v1',
        ]);
        Log::spy();

        $trace = app(RequestPerformanceTrace::class);
        $trace->start();
        $trace->recordDatabaseQuery('select * from `kernelbridge_license_states` where id = ?', 15.5);
        $trace->recordDatabaseQuery('select * from users where email = ?', 4);
        $trace->recordDatabaseQuery("select * from users where email = 'sensitive@example.test'", 2);
        $trace->recordMiddlewareDuration('central_license', 2_500_000);
        $trace->recordModuleDecision('pharmacy');
        $trace->recordModuleDecision('pharmacy', cacheHit: true);
        $trace->recordLimitDecision('medisphere.limit.max_users');
        $trace->verificationRequestStarted('POST', 'https://licensing.test/api/v1/installations/verify');
        usleep(1000);
        $trace->verificationRequestFinished('POST', 'https://licensing.test/api/v1/installations/verify', statusCode: 200);
        $trace->verificationRequestStarted('POST', 'https://licensing.test/api/v1/licenses/verify');
        $trace->verificationRequestFinished('POST', 'https://licensing.test/api/v1/licenses/verify', statusCode: 503);

        $trace->finish(
            Request::create('/patients/private-id?search=private-value'),
            new Response('', 200),
        );

        Log::shouldHaveReceived('info')
            ->once()
            ->with('medisphere.performance.request', \Mockery::on(function (array $context): bool {
                $encodedContext = json_encode($context);

                return $context['route_name'] === 'unnamed'
                    && $context['method'] === 'GET'
                    && $context['status_code'] === 200
                    && $context['database_query_count'] === 3
                    && $context['database_slow_query_count'] === 1
                    && $context['license_state_query_count'] === 1
                    && $context['database_query_family_count'] === 2
                    && count($context['database_top_query_families']) === 2
                    && $context['database_top_query_families'][0]['operation'] === 'SELECT'
                    && $context['database_top_query_families'][0]['tables'] === ['kernelbridge_license_states']
                    && $context['database_top_query_families'][0]['count'] === 1
                    && $context['module_decision_count'] === 2
                    && $context['module_decision_evaluation_count'] === 1
                    && $context['module_decision_cache_hit_count'] === 1
                    && $context['unique_module_decision_count'] === 1
                    && $context['limit_decision_count'] === 1
                    && $context['verification_http_attempt_count'] === 2
                    && $context['verification_http_failure_count'] === 1
                    && $context['verification_http_status_counts'] === [200 => 1, 503 => 1]
                    && ! str_contains($encodedContext, 'private-id')
                    && ! str_contains($encodedContext, 'private-value')
                    && ! str_contains($encodedContext, 'sensitive@example.test')
                    && ! str_contains($encodedContext, 'select *')
                    && ! str_contains($encodedContext, 'email')
                    && ! array_key_exists('path', $context);
            }));
    }

    public function test_it_does_not_log_when_request_tracing_is_disabled(): void
    {
        config(['performance.request_trace_enabled' => false]);
        Log::spy();

        $trace = app(RequestPerformanceTrace::class);
        $trace->start();
        $trace->finish(Request::create('/up'), new Response('', 200));

        Log::shouldNotHaveReceived('info');
    }

    public function test_middleware_timings_exclude_time_spent_in_downstream_response(): void
    {
        config([
            'performance.request_trace_enabled' => true,
            'performance.trace_sample_rate' => 1,
            'central_licensing.enabled' => true,
        ]);
        Log::spy();

        $trace = app(RequestPerformanceTrace::class);
        $trace->start();
        $request = Request::create('/login');
        $next = static function () {
            usleep(100_000);

            return new Response('', 200);
        };

        (new EnsureCentralLicense)->handle($request, $next);
        (new EnsureInstallationModules)->handle($request, $next);
        $trace->finish($request, new Response('', 200));

        Log::shouldHaveReceived('info')
            ->once()
            ->with('medisphere.performance.request', \Mockery::on(function (array $context): bool {
                return $context['middleware_time_ms']['central_license'] < 50
                    && $context['middleware_time_ms']['installation_modules'] < 50
                    && $context['application_pipeline_duration_ms'] >= 200;
            }));
    }
}
