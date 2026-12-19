<?php

return [
    'database_query_threshold_ms' => (int) env('DB_QUERY_TIME_THRESHOLD_MS', 1000),
    'request_trace_enabled' => (bool) env('PERFORMANCE_REQUEST_TRACE_ENABLED', false),
];
