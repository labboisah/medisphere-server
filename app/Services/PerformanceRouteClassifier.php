<?php

namespace App\Services;

use Illuminate\Http\Request;

final class PerformanceRouteClassifier
{
    public function isLivewire(Request $request): bool
    {
        if ($request->hasHeader('X-Livewire')
            || str_ends_with((string) $request->route()?->getName(), 'livewire.update')) {
            return true;
        }

        $action = $request->route()?->getAction('uses');

        return is_string($action)
            && class_exists($action)
            && is_subclass_of($action, \Livewire\Component::class);
    }

    public function group(?string $routeName, bool $isLivewire = false): string
    {
        if ($isLivewire) {
            return 'livewire';
        }

        $route = strtolower($routeName ?? '');
        if (in_array($route, ['admin.index', 'medical-director.index'], true)
            || $this->matches($route, ['dashboard'])) {
            return 'core-dashboard';
        }

        return match (true) {
            $this->matches($route, ['pharmacy', 'pharmacist', 'medication', 'medications', 'medicationrequest', 'medicationdispense']) => 'pharmacy',
            $this->matches($route, ['laboratory', 'laboratories', 'lab', 'diagnostic', 'diagnostics', 'diagnosticreport', 'radiology', 'investigation', 'investigations']) => 'laboratory',
            $this->matches($route, ['patient', 'patients', 'patient-register', 'record', 'records', 'record-officer']) => 'patients',
            $this->matches($route, ['clinic', 'clinical', 'clinical-history', 'doctor', 'medical-director', 'nurse', 'midwife', 'specialist', 'visit', 'visits', 'appointment', 'appointments', 'ward', 'wards', 'admission', 'admissions', 'encounter', 'observation', 'servicerequest', 'vital_signs']) => 'clinic',
            $this->matches($route, ['billing', 'bill', 'bills', 'payment', 'payments', 'finance', 'accountant', 'revenue', 'revenues', 'expense', 'expenses']) => 'billing',
            $this->matches($route, ['admin', 'installation', 'kernelbridge', 'network', 'role', 'roles', 'permission', 'permissions', 'user', 'users', 'department', 'departments']) => 'administration',
            default => 'core-dashboard',
        };
    }

    public function normalizeGroup(?string $group): ?string
    {
        if ($group === null || trim($group) === '') {
            return null;
        }

        $normalized = strtolower(trim($group));
        $normalized = preg_replace('/[\s_]+/', '-', $normalized) ?? $normalized;

        foreach ((array) config('performance.trace_groups', []) as $key => $label) {
            $normalizedLabel = preg_replace('/[\s_]+/', '-', strtolower($label)) ?? strtolower($label);
            if ($normalized === $key || $normalized === $normalizedLabel) {
                return $key;
            }
        }

        return null;
    }

    public function label(string $group): string
    {
        return (string) (config("performance.trace_groups.$group") ?? 'Core and Dashboard');
    }

    private function matches(string $route, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (preg_match('/(?:^|[.-])'.preg_quote($prefix, '/').'(?=[.-]|$)/', $route) === 1) {
                return true;
            }
        }

        return false;
    }
}
