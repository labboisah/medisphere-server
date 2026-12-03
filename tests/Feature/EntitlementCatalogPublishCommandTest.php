<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EntitlementCatalogPublishCommandTest extends TestCase
{
    public function test_check_only_validates_active_module_keys_without_publishing(): void
    {
        $this->mockActiveModules(['pharmacy']);

        $this->artisan('kernelbridge:publish-entitlement-catalog', ['--check-only' => true])
            ->expectsOutputToContain('passed validation')
            ->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_catalog_validation_fails_when_an_active_module_has_no_capability(): void
    {
        $this->mockActiveModules(['unknown_active_module']);

        $this->artisan('kernelbridge:publish-entitlement-catalog', ['--check-only' => true])
            ->expectsOutputToContain('unknown_active_module')
            ->assertFailed();
    }

    public function test_publish_sends_the_catalog_without_local_plan_grants(): void
    {
        $this->mockActiveModules([]);
        config([
            'kernelbridge-licensing.api_url' => 'https://kernelbridge.test/api/v1',
            'kernelbridge-licensing.api_token' => 'catalog-write-token',
        ]);
        Http::fake([
            '*platform/entitlement-catalogs' => Http::response(['success' => true, 'data' => [
                'product_code' => 'MEDISPHERE',
                'catalog_revision' => 4,
                'idempotent' => false,
            ]]),
        ]);

        $this->artisan('kernelbridge:publish-entitlement-catalog')->assertSuccessful();

        Http::assertSent(function (ClientRequest $request): bool {
            $payload = $request->data();
            $capabilityKeys = collect($payload['packages'])
                ->flatMap(fn (array $package) => $package['modules'])
                ->flatMap(fn (array $module) => $module['capabilities'])
                ->pluck('key')
                ->all();
            $monthlyCapabilities = collect($payload['packages'])
                ->flatMap(fn (array $package) => $package['modules'])
                ->flatMap(fn (array $module) => $module['capabilities'])
                ->filter(fn (array $capability): bool => str_starts_with($capability['key'], 'medisphere.limit.monthly_'));

            return $request->url() === 'https://kernelbridge.test/api/v1/platform/entitlement-catalogs'
                && $request->hasHeader('Authorization', 'Bearer catalog-write-token')
                && $payload['plans'] === []
                && in_array('medisphere.limit.max_facilities', $capabilityKeys, true)
                && in_array('medisphere.limit.max_users', $capabilityKeys, true)
                && $monthlyCapabilities->count() === 8
                && $monthlyCapabilities->every(fn (array $capability): bool => $capability['scope'] === 'organization'
                    && $capability['period'] === ['unit' => 'month', 'reset' => 'calendar', 'time_zone' => 'Africa/Lagos']);
        });
    }

    /** @param list<string> $modules */
    private function mockActiveModules(array $modules): void
    {
        $query = \Mockery::mock();
        $query->shouldReceive('where')->once()->with('is_active', true)->andReturnSelf();
        $query->shouldReceive('whereNotNull')->once()->with('license_module')->andReturnSelf();
        $query->shouldReceive('distinct')->once()->andReturnSelf();
        $query->shouldReceive('orderBy')->once()->with('license_module')->andReturnSelf();
        $query->shouldReceive('pluck')->once()->with('license_module')->andReturn(collect($modules));
        DB::shouldReceive('table')->once()->with('modules')->andReturn($query);
    }
}
