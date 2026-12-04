<?php

namespace Database\Seeders;

use App\Models\Module;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PlanUsageSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $module = Module::updateOrCreate(
                ['name' => 'plan_usage'],
                [
                    'label' => 'Plan Usage',
                    'route' => 'admin.system.usage',
                    'icon' => 'bi-graph-up',
                    'group' => 'system',
                    'license_module' => 'core',
                    'sidebar_group' => 'system',
                    'sidebar_patterns' => ['admin.system.usage*'],
                    'sort_order' => 229,
                    'is_active' => true,
                    'is_sidebar_visible' => true,
                ],
            );
            $permission = Permission::updateOrCreate(
                ['name' => 'system.usage'],
                [
                    'display_name' => 'Plan Usage',
                    'description' => 'Allows viewing monthly plan usage',
                    'module' => 'Core',
                    'module_id' => $module->id,
                    'action' => 'usage',
                ],
            );

            $administrator = Role::query()->where('name', 'administrator')->first();
            if ($administrator) {
                $administrator->permissions()->syncWithoutDetaching([$permission->id]);
                $administrator->modules()->syncWithoutDetaching([$module->id]);
            }
        });
    }
}
