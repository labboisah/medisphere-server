<?php

namespace App\Providers;

use App\Contracts\EntitlementLimitProvider;
use App\Contracts\ModuleEntitlementProvider;
use App\Services\ProductEntitlementService;
use Illuminate\Support\ServiceProvider;
use Illuminate\Routing\Route;
use App\Observers\AuditModelObserver;
use App\Models\User;
use App\Models\Role;
use App\Models\Permission;
use App\Models\TemporaryPermission;
use App\Services\RequestPerformanceTrace;
use KernelBridge\LicensingClient\Models\DeploymentProfile as KernelBridgeDeploymentProfile;
use KernelBridge\LicensingClient\Models\LicenseState;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(EntitlementLimitProvider::class, ProductEntitlementService::class);
        $this->app->bind(ModuleEntitlementProvider::class, ProductEntitlementService::class);
        $this->app->scoped(ProductEntitlementService::class);
        $this->app->scoped(RequestPerformanceTrace::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $slowQueryThreshold = (int) config('performance.database_query_threshold_ms', 0);
        $requestTraceEnabled = (bool) config('performance.request_trace_enabled', false);
        $databaseTraceEnabled = $requestTraceEnabled && (bool) config('performance.trace_include_database', true);
        $safeMonitor = static function (callable $callback, string $event): void {
            try {
                $callback();
            } catch (Throwable $exception) {
                try {
                    Log::warning($event, ['exception' => $exception::class]);
                } catch (Throwable) {
                    // Monitoring must not interrupt application work if its logging backend is unavailable.
                }
            }
        };

        if ($slowQueryThreshold > 0 || $requestTraceEnabled) {
            DB::listen(static function (QueryExecuted $query) use ($slowQueryThreshold, $databaseTraceEnabled, $safeMonitor): void {
                if ($databaseTraceEnabled) {
                    $safeMonitor(
                        static fn () => app(RequestPerformanceTrace::class)->recordDatabaseQuery($query->sql, $query->time),
                        'medisphere.performance.query_trace_failed',
                    );
                }

                if ($slowQueryThreshold > 0 && $query->time >= $slowQueryThreshold) {
                    $safeMonitor(static fn () => Log::warning('Database query exceeded the configured duration threshold.', [
                            'connection' => $query->connectionName,
                            'duration_ms' => $query->time,
                        ]),
                        'medisphere.performance.slow_query_log_failed',
                    );
                }
            });
        }

        if ($requestTraceEnabled) {
            Event::listen(RequestHandled::class, static function (RequestHandled $event) use ($safeMonitor): void {
                $safeMonitor(
                    static fn () => app(RequestPerformanceTrace::class)->finish($event->request, $event->response),
                    'medisphere.performance.finish_failed',
                );
            });
            Event::listen(RequestSending::class, static function (RequestSending $event) use ($safeMonitor): void {
                $safeMonitor(
                    static fn () => app(RequestPerformanceTrace::class)->trackVerificationRequest($event->request),
                    'medisphere.performance.http_trace_failed',
                );
            });
            Event::listen(ResponseReceived::class, static function (ResponseReceived $event) use ($safeMonitor): void {
                $safeMonitor(static fn () => app(RequestPerformanceTrace::class)->verificationRequestFinished(
                        $event->request->method(),
                        $event->request->url(),
                        statusCode: $event->response->status(),
                    ),
                    'medisphere.performance.http_trace_failed',
                );
            });
            Event::listen(ConnectionFailed::class, static function (ConnectionFailed $event) use ($safeMonitor): void {
                $safeMonitor(static fn () => app(RequestPerformanceTrace::class)->verificationRequestFinished(
                        $event->request->method(),
                        $event->request->url(),
                        connectionFailed: true,
                    ),
                    'medisphere.performance.http_trace_failed',
                );
            });
        }

        if ($requestTraceEnabled && config('performance.trace_include_livewire', true)) {
            \Livewire\Livewire::listen('hydrate', static function () use ($safeMonitor): void {
                $safeMonitor(
                    static fn () => app(RequestPerformanceTrace::class)->recordLivewireHydration(),
                    'medisphere.performance.livewire_trace_failed',
                );
            });
        }

        $forgetModuleDecisions = static function (): void {
            if (app()->resolved(ProductEntitlementService::class)) {
                app(ProductEntitlementService::class)->forgetModuleDecisions();
            }
        };
        LicenseState::saved($forgetModuleDecisions);
        LicenseState::deleted($forgetModuleDecisions);
        KernelBridgeDeploymentProfile::saved($forgetModuleDecisions);
        KernelBridgeDeploymentProfile::deleted($forgetModuleDecisions);

        \Livewire\Livewire::addPersistentMiddleware([
            \App\Http\Middleware\CheckRole::class,
            \App\Http\Middleware\EnsurePharmacyManager::class,
            \App\Http\Middleware\EnsureInstallationModules::class,
            \App\Http\Middleware\ProtectSpecialistRecords::class,
            \App\Http\Middleware\IsolatePartnerPortal::class,
            \App\Http\Middleware\EnsureInstallationAdmin::class,
        ]);

        // Register audit observer for core models that use the Auditable trait
        User::observe(AuditModelObserver::class);
        Role::observe(AuditModelObserver::class);
        Permission::observe(AuditModelObserver::class);
        TemporaryPermission::observe(AuditModelObserver::class);
    }
}
