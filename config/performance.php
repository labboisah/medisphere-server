<?php

return [
    'database_query_threshold_ms' => (int) env('DB_QUERY_TIME_THRESHOLD_MS', 1000),
    'request_trace_enabled' => (bool) env('PERFORMANCE_REQUEST_TRACE_ENABLED', false),
    'trace_sample_rate' => (float) env('PERFORMANCE_TRACE_SAMPLE_RATE', 0.10),
    'trace_retention_days' => max(1, (int) env('PERFORMANCE_TRACE_RETENTION_DAYS', 7)),
    'trace_include_database' => (bool) env('PERFORMANCE_TRACE_INCLUDE_DATABASE', true),
    'trace_include_livewire' => (bool) env('PERFORMANCE_TRACE_INCLUDE_LIVEWIRE', true),
    'trace_exclude_sensitive' => (bool) env('PERFORMANCE_TRACE_EXCLUDE_SENSITIVE', true),
    'trace_minimum_samples' => 5,
    'trace_slow_middleware_ms' => 50,
    'trace_expensive_query_family_ms' => 100,
    'trace_high_frequency_minimum_requests' => 100,
    'trace_high_frequency_minimum_latency_ms' => 500,
    'trace_groups' => [
        'core-dashboard' => 'Core and Dashboard',
        'patients' => 'Patients',
        'pharmacy' => 'Pharmacy',
        'clinic' => 'Clinic',
        'laboratory' => 'Laboratory',
        'billing' => 'Billing',
        'administration' => 'Administration',
        'livewire' => 'Livewire',
    ],
];
