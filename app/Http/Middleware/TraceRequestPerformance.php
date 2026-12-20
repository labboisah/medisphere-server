<?php

namespace App\Http\Middleware;

use App\Services\RequestPerformanceTrace;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class TraceRequestPerformance
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('performance.request_trace_enabled', false)) {
            try {
                app(RequestPerformanceTrace::class)->start($request);
            } catch (Throwable $exception) {
                try {
                    Log::warning('medisphere.performance.start_failed', ['exception' => $exception::class]);
                } catch (Throwable) {
                    // Telemetry startup must never prevent the application request from continuing.
                }
            }
        }

        return $next($request);
    }
}
