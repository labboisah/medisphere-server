<?php

namespace Tests\Unit;

use App\Services\UpdateService;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

class UpdateServiceTest extends TestCase
{
    public function test_update_page_shows_a_clear_action_or_status_message(): void
    {
        $renderPage = fn (bool $hasUpdate, ?string $reason): string => view('admin.update', [
            'hasUpdate' => $hasUpdate,
            'updateReason' => $reason,
            'errors' => new ViewErrorBag,
        ])->render();

        $updatePage = $renderPage(true, null);
        $this->assertStringContainsString('A system update is available', $updatePage);
        $this->assertStringContainsString('Update server now', $updatePage);
        $this->assertStringNotContainsString('Local main', $updatePage);
        $this->assertStringNotContainsString('Release actions', $updatePage);

        $upToDatePage = $renderPage(false, null);
        $this->assertStringContainsString('Your system is up to date', $upToDatePage);
        $this->assertStringNotContainsString('Update server now', $upToDatePage);

        $blockedPage = $renderPage(false, 'The working tree has local changes.');
        $this->assertStringContainsString('An update cannot be started yet', $blockedPage);
        $this->assertStringContainsString('The working tree has local changes.', $blockedPage);
        $this->assertStringNotContainsString('Update server now', $blockedPage);
    }

    public function test_update_steps_install_composer_before_running_migrations_and_release_actions(): void
    {
        $service = app(UpdateService::class);
        $manifest = $service->manifestFromJson(json_encode([
            'artisan_commands' => [[
                'command' => 'catalogue:publish',
                'arguments' => ['--product=MEDISPHERE'],
            ]],
            'seeders' => ['Database\\Seeders\\ModulePermissionSeeder'],
        ], JSON_THROW_ON_ERROR));
        $steps = $service->stepsForManifest($manifest);

        $this->assertCount(6, $steps);
        $this->assertSame(['merge', '--ff-only', 'refs/remotes/origin/main'], array_slice($steps[0]['command'], 1));
        $this->assertSame(['install', '--no-interaction', '--prefer-dist', '--optimize-autoloader'], array_slice($steps[1]['command'], 1));
        $this->assertSame(['artisan', 'migrate', '--force'], array_slice($steps[2]['command'], 1));
        $this->assertSame(['artisan', 'catalogue:publish', '--product=MEDISPHERE'], array_slice($steps[3]['command'], 1));
        $this->assertSame(['artisan', 'db:seed', '--class=Database\\Seeders\\ModulePermissionSeeder', '--force'], array_slice($steps[4]['command'], 1));
        $this->assertSame(['artisan', 'optimize:clear'], array_slice($steps[5]['command'], 1));
    }

    public function test_update_stops_after_first_failed_step(): void
    {
        $service = app(UpdateService::class);
        $executed = [];

        $result = $service->update(executor: function (array $step) use (&$executed) {
            $executed[] = $step['title'];

            return [
                'output' => ['failed'],
                'return_code' => count($executed) === 2 ? 1 : 0,
            ];
        });

        $this->assertFalse($result['success']);
        $this->assertCount(3, $result['results']);
        $this->assertSame([
            'Enable maintenance mode',
            'Pull latest code from origin/main',
            'Restore server availability',
        ], $executed);
    }

    public function test_update_manifest_rejects_shell_commands_and_non_product_seeders(): void
    {
        $service = app(UpdateService::class);

        try {
            $service->manifestFromJson(json_encode([
                'artisan_commands' => [['command' => 'migrate && whoami']],
                'seeders' => ['Database\\Seeders\\ExampleSeeder'],
            ], JSON_THROW_ON_ERROR));
            $this->fail('A shell command should not be accepted as an Artisan command.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('valid command name', $exception->getMessage());
        }

        try {
            $service->manifestFromJson(json_encode([
                'artisan_commands' => [],
                'seeders' => ['App\\Seeders\\ExampleSeeder'],
            ], JSON_THROW_ON_ERROR));
            $this->fail('Only fully qualified Database\\Seeders classes should be accepted.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Database\\Seeders', $exception->getMessage());
        }
    }

    public function test_release_manifest_seeds_the_admin_update_and_plan_usage_menus(): void
    {
        $service = app(UpdateService::class);
        $manifest = $service->manifestFromJson((string) file_get_contents(base_path('deploy/update-manifest.json')));
        $steps = $service->stepsForManifest($manifest);

        $this->assertSame([
            'Database\\Seeders\\SystemUpdateSeeder',
            'Database\\Seeders\\PlanUsageSeeder',
        ], $manifest['seeders']);
        $this->assertSame('Run database migrations', $steps[2]['title']);
        $this->assertSame('Run seeder: Database\\Seeders\\SystemUpdateSeeder', $steps[3]['title']);
        $this->assertSame('Run seeder: Database\\Seeders\\PlanUsageSeeder', $steps[4]['title']);
    }
}
