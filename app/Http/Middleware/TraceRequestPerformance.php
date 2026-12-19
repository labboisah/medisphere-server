<?php

namespace App\Http\Middleware;

use App\Services\RequestPerformanceTrace;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TraceRequestPerformance
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('performance.request_trace_enabled', false)) {
            app(RequestPerformanceTrace::class)->start();
        }

        return $next($request);
    }
}
