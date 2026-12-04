<?php

namespace Database\Seeders;

use App\Models\Module;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SystemUpdateSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $module = Module::updateOrCreate(
                ['name' => 'system_update'],
                [
                    'label' => 'System Update',
                    'route' => 'admin.system.update',
                    'icon' => 'bi-arrow-repeat',
                    'group' => 'system',
                    'license_module' => 'core',
                    'sidebar_group' => 'system',
                    'sidebar_patterns' => ['admin.system.*'],
                    'sort_order' => 231,
                    'is_active' => true,
                    'is_sidebar_visible' => true,
                ],
            );
            $permission = Permission::updateOrCreate(
                ['name' => 'system.update'],
                [
                    'display_name' => 'System Update',
                    'description' => 'Allows system update',
                    'module' => 'Core',
                    'module_id' => $module->id,
                    'action' => 'update',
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
