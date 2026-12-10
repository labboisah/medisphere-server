@extends('layouts.modern')

@section('title', 'Admin Dashboard')
@section('page-title', 'Administration')
@section('page-subtitle', 'Manage user accounts, access, and system configuration.')

@section('content')
    <x-ui.page title="Admin Panel" subtitle="Manage staff accounts and administrative access.">
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            @foreach([
                ['label' => 'Roles', 'count' => $rolesCount, 'icon' => 'bi-person-lock', 'tone' => 'text-med-primary'],
                ['label' => 'Permissions', 'count' => $permissionsCount, 'icon' => 'bi-key', 'tone' => 'text-med-info'],
                ['label' => 'User Accounts', 'count' => $usersCount, 'icon' => 'bi-people', 'tone' => 'text-med-accent'],
                ['label' => 'Active Temporary Permissions', 'count' => $activeTempPermissionsCount, 'icon' => 'bi-clock-history', 'tone' => 'text-med-info'],
            ] as $metric)
                <div class="flex items-center justify-between rounded-xl border border-med-line bg-white p-5 shadow-sm">
                    <div>
                        <p class="text-sm font-semibold text-med-muted">{{ $metric['label'] }}</p>
                        <p class="mt-2 text-3xl font-bold text-med-ink">{{ $metric['count'] }}</p>
                    </div>
                    <span class="mf-icon-box h-12 w-12 text-xl {{ $metric['tone'] }}">
                        <i class="bi {{ $metric['icon'] }}"></i>
                    </span>
                </div>
            @endforeach
        </div>

        <div class="grid gap-5 md:grid-cols-2 xl:grid-cols-3">
            @foreach([
                ['title' => 'User Accounts', 'description' => 'Create, update, deactivate, and restore staff accounts.', 'route' => 'admin.users.index', 'label' => 'Manage accounts', 'icon' => 'bi-people'],
                ['title' => 'Roles', 'description' => 'Define staff roles and assign permissions.', 'route' => 'admin.roles.index', 'label' => 'Manage roles', 'icon' => 'bi-person-lock'],
                ['title' => 'Permissions', 'description' => 'Review and manage system permissions.', 'route' => 'admin.permissions.index', 'label' => 'Manage permissions', 'icon' => 'bi-key'],
                ['title' => 'Temporary Permissions', 'description' => 'Grant time-limited access that expires automatically.', 'route' => 'admin.temporary-permissions.index', 'label' => 'Manage temporary access', 'icon' => 'bi-clock-history'],
            ] as $section)
                <x-ui.card :title="$section['title']" :subtitle="$section['description']">
                    <div class="flex items-center justify-between gap-4">
                        <span class="mf-icon-box h-11 w-11">
                            <i class="bi {{ $section['icon'] }} text-lg"></i>
                        </span>
                        <a href="{{ route($section['route']) }}">
                            <x-ui.button type="button" variant="secondary">
                                {{ $section['label'] }}
                                <i class="bi bi-arrow-right"></i>
                            </x-ui.button>
                        </a>
                    </div>
                </x-ui.card>
            @endforeach
        </div>
    </x-ui.page>
@endsection

