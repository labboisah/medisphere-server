<?php

namespace App\Console\Commands;

use App\Services\ProductEntitlementService;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class PublishEntitlementCatalog extends Command
{
    protected $signature = 'kernelbridge:publish-entitlement-catalog {--check-only : Validate the catalog without publishing it}';

    protected $description = 'Publish the MediSphere capability catalog to KernelBridge.';

    public function handle(ProductEntitlementService $entitlements): int
    {
        $catalog = $entitlements->catalog();
        $catalogModules = collect($catalog['packages'])
            ->flatMap(fn (array $package) => $package['modules'])
            ->filter(fn (array $module) => collect($module['capabilities'])
                ->contains(fn (array $capability) => ($capability['type'] ?? null) === 'capability'))
            ->pluck('key')
            ->all();
        $activeModules = DB::table('modules')
            ->where('is_active', true)
            ->whereNotNull('license_module')
            ->distinct()
            ->orderBy('license_module')
            ->pluck('license_module')
            ->all();
        $missingCatalogModules = array_values(array_diff($activeModules, $catalogModules));
        if ($missingCatalogModules !== []) {
            $this->error('Active Server module license keys are missing from the capability catalog: '.implode(', ', $missingCatalogModules));

            return self::FAILURE;
        }

        $catalogOnlyModules = array_values(array_diff($catalogModules, $activeModules));
        if ($catalogOnlyModules !== []) {
            $this->warn('Catalog capabilities without an active module in this database: '.implode(', ', $catalogOnlyModules));
        }

        if ($this->option('check-only')) {
            $this->info("Catalog {$catalog['product_code']} revision {$catalog['catalog_revision']} passed validation.");

            return self::SUCCESS;
        }

        $token = trim((string) config('kernelbridge-licensing.api_token'));
        if ($token === '') {
            $this->error('KERNELBRIDGE_API_TOKEN is required to publish the catalog.');

            return self::FAILURE;
        }

        $baseUrl = rtrim(trim((string) config('kernelbridge-licensing.api_url')), '/');
        $parts = parse_url($baseUrl);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $isLoopback = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if ($host === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || (($parts['scheme'] ?? null) !== 'https'
                && ! ($isLoopback && in_array(app()->environment(), ['local', 'testing'], true) && ($parts['scheme'] ?? null) === 'http'))) {
            $this->error('KERNELBRIDGE_API_URL must use HTTPS except for local loopback development.');

            return self::FAILURE;
        }

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->withToken($token)
                ->withoutRedirecting()
                ->connectTimeout(5)
                ->timeout(15)
                ->post($baseUrl.'/platform/entitlement-catalogs', $catalog);
        } catch (ConnectionException) {
            $this->error('KernelBridge could not be reached. Check KERNELBRIDGE_API_URL and try again.');

            return self::FAILURE;
        }

        $data = $response->json('data');
        if (! $response->successful()
            || ! is_array($data)
            || ($data['product_code'] ?? null) !== $catalog['product_code']
            || ($data['catalog_revision'] ?? null) !== $catalog['catalog_revision']) {
            $code = $response->json('error.code');
            $this->error(sprintf(
                'KernelBridge rejected the catalog (HTTP %d%s). Confirm the product and catalog-write API scope.',
                $response->status(),
                is_string($code) ? ', '.$code : '',
            ));

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Published MediSphere capability catalog revision %d%s.',
            $catalog['catalog_revision'],
            ($data['idempotent'] ?? false) ? ' (already current)' : '',
        ));

        return self::SUCCESS;
    }
}
