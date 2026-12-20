<?php

namespace Tests\Feature;

use App\Services\PerformanceReportService;
use App\Services\PerformanceRouteClassifier;
use App\Services\RequestPerformanceTrace;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Livewire\Component;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class PerformanceIntelligenceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'performance.request_trace_enabled' => true,
            'performance.trace_sample_rate' => 1,
            'performance.trace_include_database' => true,
            'performance.trace_include_livewire' => true,
            'performance.trace_exclude_sensitive' => true,
            'performance.trace_minimum_samples' => 5,
        ]);
        $this->createSamplesTable();
    }

    public function test_sampled_trace_persists_safe_route_database_and_livewire_metadata(): void
    {
        Log::spy();
        $request = $this->namedRequest('/patients/private-patient-id?search=private-search');
        $trace = app(RequestPerformanceTrace::class);
        $trace->start($request);
        $trace->recordDatabaseQuery("select * from patients where id = 'private-patient-id'", 22.5);
        $trace->recordLivewireHydration();
        $trace->finish($request, new Response('private response body', 200));

        $sample = DB::table('performance_request_samples')->first();
        $this->assertNotNull($sample);
        $this->assertSame('patients.show', $sample->route_name);
        $this->assertSame('patients', $sample->module_group);
        $this->assertSame('GET', $sample->method);
        $this->assertSame(200, (int) $sample->status_code);
        $this->assertSame(1, (int) $sample->database_query_count);
        $this->assertSame(1.0, (float) $sample->sample_rate);
        $this->assertFalse((bool) $sample->is_livewire);
        $serialized = json_encode($sample);
        $this->assertStringNotContainsString('private-patient-id', $serialized);
        $this->assertStringNotContainsString('private-search', $serialized);
        $this->assertStringNotContainsString('private response body', $serialized);
        $this->assertStringNotContainsString('select *', strtolower($serialized));

        Log::shouldHaveReceived('info')
            ->once()
            ->with('medisphere.performance.request', \Mockery::on(fn (array $context): bool => $context['route_name'] === 'patients.show'
                && $context['module_group'] === 'patients'
                && $context['database_query_count'] === 1
                && $context['is_livewire'] === false
                && isset($context['timestamp'], $context['sample_rate'])
                && ! isset($context['path'], $context['url'], $context['body'])
            ));
    }

    public function test_sampling_and_livewire_collection_can_be_disabled(): void
    {
        config(['performance.trace_sample_rate' => 0]);
        Log::spy();
        $request = $this->namedRequest('/dashboard', 'dashboard');
        $trace = app(RequestPerformanceTrace::class);
        $trace->start($request);
        $trace->finish($request, new Response('', 200));
        $this->assertSame(0, DB::table('performance_request_samples')->count());
        Log::shouldNotHaveReceived('info');

        config([
            'performance.trace_sample_rate' => 1,
            'performance.trace_include_livewire' => false,
        ]);
        $livewireRequest = $this->namedRequest('/livewire/update', 'livewire.update', ['HTTP_X_LIVEWIRE' => 'true']);
        $trace->start($livewireRequest);
        $trace->finish($livewireRequest, new Response('', 200));
        $this->assertSame(0, DB::table('performance_request_samples')->count());

        config([
            'performance.trace_include_livewire' => true,
            'performance.trace_exclude_sensitive' => false,
        ]);
        $trace->start($request);
        $trace->finish($request, new Response('', 200));
        $this->assertSame(0, DB::table('performance_request_samples')->count());
    }

    public function test_database_collection_can_be_disabled_without_storing_placeholder_metrics(): void
    {
        config(['performance.trace_include_database' => false]);
        $request = $this->namedRequest('/dashboard', 'dashboard');
        $trace = app(RequestPerformanceTrace::class);
        $trace->start($request);
        $trace->recordDatabaseQuery('select * from users', 8);
        $trace->finish($request, new Response('', 200));

        $sample = DB::table('performance_request_samples')->first();
        $this->assertNull($sample->database_query_count);
        $this->assertNull($sample->database_time_ms);
        $this->assertNull($sample->query_families);
        $report = app(PerformanceReportService::class)->analyze(now()->subDay(), null, 10, 'db-time');
        $this->assertFalse($report['database_metrics_collected']);
        $this->assertSame([], $report['rankings']['db-time']);
        $this->assertSame([], $report['rankings']['queries']);
    }

    public function test_livewire_sample_records_operation_identity_and_hydration_count_only(): void
    {
        $request = $this->namedRequest('/livewire/update', 'default-livewire.update', [
            'HTTP_X_LIVEWIRE' => 'true',
        ]);
        $request->setMethod('POST');
        $trace = app(RequestPerformanceTrace::class);
        $trace->start($request);
        $trace->recordLivewireHydration();
        $trace->recordLivewireHydration();
        $trace->finish($request, new Response('', 200));

        $sample = DB::table('performance_request_samples')->first();
        $this->assertSame('livewire', $sample->module_group);
        $this->assertTrue((bool) $sample->is_livewire);
        $this->assertSame(2, (int) $sample->livewire_component_hydration_count);
        $this->assertSame('POST', $sample->method);
    }

    public function test_route_classifier_groups_routes_and_livewire_operations(): void
    {
        $classifier = app(PerformanceRouteClassifier::class);

        $this->assertSame('pharmacy', $classifier->group('pharmacy.stock.index'));
        $this->assertSame('laboratory', $classifier->group('lab.requests.index'));
        $this->assertSame('patients', $classifier->group('doctor.patient.index'));
        $this->assertSame('clinic', $classifier->group('doctor.clinicals.vital-signs'));
        $this->assertSame('billing', $classifier->group('admin.bills.index'));
        $this->assertSame('patients', $classifier->group('admin.patient-register.index'));
        $this->assertSame('administration', $classifier->group('admin.users.index'));
        $this->assertSame('laboratory', $classifier->group('admin.investigations.index'));
        $this->assertSame('core-dashboard', $classifier->group('admin.index'));
        $this->assertSame('patients', $classifier->group('medical-director.patient-history'));
        $this->assertSame('patients', $classifier->group('record.patient-register'));
        $this->assertSame('livewire', $classifier->group('livewire.update', true));
        $this->assertSame('pharmacy', $classifier->normalizeGroup('Pharmacy'));
        $this->assertSame('core-dashboard', $classifier->normalizeGroup('Core and Dashboard'));
        $this->assertNull($classifier->normalizeGroup('unknown'));

        config(['performance.trace_groups' => []]);
        $this->assertSame('pharmacy', $classifier->normalizeGroup('pharmacy'));
        $this->assertSame('Pharmacy', $classifier->label('pharmacy'));

        $request = Request::create('/dashboard');
        $livewireRoute = new RoutingRoute('GET', '/dashboard', PerformanceTestLivewireComponent::class);
        $livewireRoute->name('dashboard');
        $request->setRouteResolver(static fn () => $livewireRoute);
        $this->assertTrue($classifier->isLivewire($request));

        $trace = app(RequestPerformanceTrace::class);
        $trace->start($request);
        $trace->finish($request, new Response('', 200));
        $sample = DB::table('performance_request_samples')->first();
        $this->assertTrue((bool) $sample->is_livewire);
        $this->assertSame('livewire', $sample->module_group);
    }

    public function test_report_uses_sampling_weights_for_percentiles_and_totals(): void
    {
        $this->insertSample('pharmacy.stock.index', 'pharmacy', 100, 10, 1, 0.1);
        $this->insertSample('pharmacy.stock.index', 'pharmacy', 200, 20, 2, 0.1);
        $this->insertSample('pharmacy.stock.index', 'pharmacy', 400, 40, 4, 0.5);
        $this->insertSample('patients.show', 'patients', 800, 100, 12, 0.1);

        $result = app(PerformanceReportService::class)->analyze(now()->subDay(), 'pharmacy', 10, 'p95');
        $route = $result['routes'][0];

        $this->assertSame(3, $route['sample_count']);
        $this->assertSame(22.0, $route['estimated_request_count']);
        $this->assertSame(172.73, $route['average_latency_ms']);
        $this->assertSame(200.0, $route['p50_latency_ms']);
        $this->assertSame(400.0, $route['p95_latency_ms']);
        $this->assertSame(3800.0, $route['estimated_total_time_ms']);
        $this->assertSame(380.0, $route['estimated_database_time_ms']);
        $this->assertSame(38.0, $route['estimated_database_query_count']);
        $this->assertTrue($route['insufficient_samples']);
        $this->assertCount(1, $result['insufficient_sample_routes']);
        $this->assertSame(22.0, $result['groups'][0]['estimated_request_count']);
        $this->assertSame(400.0, $result['groups'][0]['p95_latency_ms']);
        $this->assertContains(
            'Possible N+1/repeated SELECT family on modules (about 12 per request).',
            $route['recommendations'],
        );
        $this->assertContains(
            'Review licensing integration overhead; it is a measurable contributor on this route.',
            $route['recommendations'],
        );
    }

    public function test_report_handles_empty_samples_and_returns_separate_rankings(): void
    {
        $report = app(PerformanceReportService::class);
        $empty = $report->analyze(now()->subDay(), null, 10, 'p95');
        $this->assertSame(0, $empty['sample_count']);
        $this->assertSame([], $empty['routes']);
        $this->assertSame([], $empty['rankings']['livewire']);

        $this->insertSample('pharmacy.stock.index', 'pharmacy', 100, 15, 3, 0.1);
        $this->insertSample('pharmacy.stock.index', 'pharmacy', 200, 20, 5, 0.1);
        $this->insertSample('livewire.update', 'livewire', 600, 30, 12, 0.1, true, 6);
        $this->insertSample('admin.users.index', 'administration', 900, 50, 2, 0.1);

        $result = $report->analyze(now()->subDay(), null, 10, 'total-time');
        $this->assertSame('total-time', $result['primary_sort']);
        $this->assertSame('admin.users.index', $result['primary_ranking'][0]['route_name']);
        $this->assertCount(1, $result['rankings']['livewire']);
        $this->assertNotEmpty($result['groups']);
        $this->assertNotEmpty($result['routes'][0]['recommendations']);
        $livewireRoute = collect($result['routes'])->firstWhere('is_livewire', true);
        $this->assertContains(
            'High Livewire update cost with multiple component hydrations; review component nesting and request frequency.',
            $livewireRoute['recommendations'],
        );
    }

    public function test_artisan_report_accepts_period_group_sort_and_outlier_options(): void
    {
        $this->insertSample('pharmacy.stock.index', 'pharmacy', 150, 15, 3, 0.1);

        $exitCode = Artisan::call('performance:report', [
            '--period' => '24h',
            '--group' => 'pharmacy',
            '--sort' => 'total-time',
            '--outliers' => '2',
        ]);

        $this->assertSame(0, $exitCode);
        $output = Artisan::output();
        $this->assertStringContainsString('group: Pharmacy', $output);
        $this->assertStringContainsString('Highest estimated total processing time', $output);
    }

    public function test_artisan_report_rejects_invalid_period_group_and_sort_values(): void
    {
        foreach ([
            ['--period' => 'tomorrow'],
            ['--group' => 'unknown'],
            ['--sort' => 'random'],
        ] as $options) {
            $exitCode = Artisan::call('performance:report', $options);
            $this->assertSame(2, $exitCode);
            $this->assertNotSame('', Artisan::output());
        }
    }

    public function test_retention_pruning_preserves_recent_samples(): void
    {
        config(['performance.trace_retention_days' => 7]);
        $this->insertSample('patients.show', 'patients', 100, 10, 1, 0.1);
        DB::table('performance_request_samples')->update([
            'recorded_at' => now()->subDays(10)->toDateTimeString(),
        ]);
        $this->insertSample('pharmacy.stock.index', 'pharmacy', 100, 10, 1, 0.1);

        $deleted = app(PerformanceReportService::class)->pruneExpired();

        $this->assertSame(1, $deleted);
        $this->assertSame('pharmacy.stock.index', DB::table('performance_request_samples')->value('route_name'));
    }

    public function test_monitoring_persistence_failure_does_not_interrupt_request_completion(): void
    {
        Schema::drop('performance_request_samples');
        Log::spy();
        $request = $this->namedRequest('/dashboard', 'dashboard');
        $trace = app(RequestPerformanceTrace::class);
        $trace->start($request);

        $this->assertNull($trace->finish($request, new Response('', 200)));
        Log::shouldHaveReceived('warning')
            ->once()
            ->with('medisphere.performance.persistence_failed', \Mockery::type('array'));
        Log::shouldHaveReceived('info')
            ->once()
            ->with('medisphere.performance.request', \Mockery::type('array'));
    }

    private function namedRequest(string $path, string $routeName = 'patients.show', array $headers = []): Request
    {
        $request = Request::create($path, 'GET', [], [], [], $headers);
        $route = new RoutingRoute('GET', $path, static fn () => null);
        $route->name($routeName);
        $request->setRouteResolver(static fn () => $route);

        return $request;
    }

    private function createSamplesTable(): void
    {
        (require database_path('migrations/2026_12_20_000001_create_performance_request_samples_table.php'))->up();
    }

    private function insertSample(
        string $route,
        string $group,
        float $durationMs,
        float $databaseTimeMs,
        int $queryCount,
        float $sampleRate,
        bool $livewire = false,
        int $hydrations = 0,
    ): void {
        DB::table('performance_request_samples')->insert([
            'route_name' => $route,
            'method' => $livewire ? 'POST' : 'GET',
            'module_group' => $group,
            'status_code' => 200,
            'duration_ms' => $durationMs,
            'database_query_count' => $queryCount,
            'database_time_ms' => $databaseTimeMs,
            'livewire_component_hydration_count' => $hydrations,
            'is_livewire' => $livewire,
            'sample_rate' => $sampleRate,
            'query_families' => json_encode([[
                'operation' => 'SELECT',
                'tables' => ['modules'],
                'fingerprint' => 'opaque-family',
                'count' => 12,
                'total_time_ms' => 120,
                'max_time_ms' => 20,
            ]], JSON_THROW_ON_ERROR),
            'middleware_time_ms' => json_encode([
                'central_license' => 60,
                'installation_modules' => 5,
            ], JSON_THROW_ON_ERROR),
            'recorded_at' => now()->toDateTimeString(),
        ]);
    }
}

class PerformanceTestLivewireComponent extends Component {}
