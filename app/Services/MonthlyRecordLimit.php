<?php

namespace App\Services;

use App\Contracts\EntitlementLimitProvider;
use App\Models\Admission;
use App\Models\Bill;
use App\Models\InvestigationRequest;
use App\Models\Patient;
use App\Models\PatientVisit;
use App\Models\Payment;
use App\Models\StockTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use KernelBridge\LicensingClient\Services\LicenseCacheService;

final class MonthlyRecordLimit
{
    private const DEFINITIONS = [
        'medisphere.limit.monthly_patient_registrations' => [
            'model' => Patient::class,
            'label' => 'Patient registrations',
            'unit' => 'registrations',
            'scope' => 'organization',
            'filter' => 'regular_patient',
        ],
        'medisphere.limit.monthly_walk_in_patient_registrations' => [
            'model' => Patient::class,
            'label' => 'Walk-in patient registrations',
            'unit' => 'registrations',
            'scope' => 'organization',
            'filter' => 'walk_in_patient',
        ],
        'medisphere.limit.monthly_dispense_transactions' => [
            'model' => StockTransaction::class,
            'label' => 'Dispense transactions',
            'unit' => 'transactions',
            'scope' => 'organization',
            'filter' => 'dispense_transaction',
        ],
        'medisphere.limit.monthly_bills' => [
            'model' => Bill::class,
            'label' => 'Bills',
            'unit' => 'bills',
            'scope' => 'organization',
            'filter' => 'issued_bill',
        ],
        'medisphere.limit.monthly_completed_payments' => [
            'model' => Payment::class,
            'label' => 'Completed payments',
            'unit' => 'payments',
            'scope' => 'organization',
            'filter' => 'completed_payment',
        ],
        'medisphere.limit.monthly_investigation_requests' => [
            'model' => InvestigationRequest::class,
            'label' => 'Investigation requests',
            'unit' => 'requests',
            'scope' => 'organization',
            'filter' => 'investigation_request',
        ],
        'medisphere.limit.monthly_patient_visits' => [
            'model' => PatientVisit::class,
            'label' => 'Patient visits',
            'unit' => 'visits',
            'scope' => 'organization',
            'filter' => 'patient_visit',
        ],
        'medisphere.limit.monthly_admissions' => [
            'model' => Admission::class,
            'label' => 'Patient admissions',
            'unit' => 'admissions',
            'scope' => 'organization',
            'filter' => 'admission',
        ],
    ];

    public function __construct(
        private readonly EntitlementLimitProvider $entitlements,
        private readonly LicenseCacheService $cache,
    ) {}

    public function withRecordAddition(string $grantKey, Model $record, callable $operation): mixed
    {
        $definition = self::DEFINITIONS[$grantKey] ?? null;
        if ($definition === null || ! $record instanceof $definition['model']) {
            throw new \LogicException("Unknown monthly usage limit '$grantKey'.");
        }

        if (! config('central_licensing.enabled') || ! $this->cache->hasUsableLicense()) {
            return $operation();
        }

        $grant = $this->grant($grantKey, $definition);
        if (in_array($grant['status'], ['absent', 'unlimited', 'license_unavailable'], true)) {
            return $operation();
        }

        $add = function () use ($grantKey, $definition, $operation): mixed {
            $this->lockQuota($grantKey);
            $this->assertCanAdd($grantKey, $definition);

            return $operation();
        };

        if (DB::transactionLevel() > 0) {
            return $add();
        }

        return DB::transaction($add, 3);
    }

    private function assertCanAdd(string $grantKey, array $definition): void
    {
        $grant = $this->grant($grantKey, $definition);
        if (in_array($grant['status'], ['absent', 'unlimited', 'license_unavailable'], true)) {
            return;
        }

        $limit = $grant['status'] === 'disabled' ? 0 : $this->finiteValue($grant, $grantKey);
        if ($this->usage($grantKey, $definition) >= $limit) {
            throw ValidationException::withMessages([
                'monthly_limit' => "The plan's monthly limit of {$limit} {$definition['unit']} has been reached.",
            ]);
        }
    }

    private function grant(string $grantKey, array $definition): array
    {
        $grant = $this->entitlements->limit($grantKey);
        $status = $grant['status'] ?? 'malformed';

        if (in_array($status, ['absent', 'unlimited', 'license_unavailable', 'disabled'], true)) {
            return ['status' => $status];
        }

        $catalogDefinitions = (array) config('entitlement_framework.limit_capabilities', []);
        $catalogDefinition = $catalogDefinitions[$grantKey] ?? [];
        $period = (array) ($catalogDefinition['period'] ?? []);
        if ($status !== 'finite'
            || ($grant['unit'] ?? null) !== ($catalogDefinition['unit'] ?? null)
            || ($grant['scope'] ?? null) !== ($catalogDefinition['scope'] ?? null)
            || ($grant['period']['unit'] ?? null) !== ($period['unit'] ?? null)
            || ($grant['period']['reset'] ?? null) !== ($period['reset'] ?? null)
            || ($grant['period']['time_zone'] ?? null) !== ($period['time_zone'] ?? null)) {
            throw ValidationException::withMessages([
                'monthly_limit' => 'The monthly usage limit could not be verified. Refresh the license or ask the KernelBridge administrator to correct the plan mapping.',
            ]);
        }

        return $grant;
    }

    private function finiteValue(array $grant, string $grantKey): int
    {
        $value = $grant['value'] ?? null;
        if (! is_numeric($value) || (float) $value < 0 || floor((float) $value) !== (float) $value) {
            throw ValidationException::withMessages([
                'monthly_limit' => "The published monthly limit for '$grantKey' is invalid. Ask the KernelBridge administrator to correct the plan mapping.",
            ]);
        }

        return (int) $value;
    }

    public function monthlyUsage(): array
    {
        $catalogDefinitions = (array) config('entitlement_framework.limit_capabilities', []);
        $items = [];
        $periodStart = null;
        $periodEnd = null;
        $periodTimezone = config('app.timezone', 'UTC');

        foreach (self::DEFINITIONS as $grantKey => $definition) {
            $timezone = $catalogDefinitions[$grantKey]['period']['time_zone'] ?? $periodTimezone;
            $now = CarbonImmutable::now($timezone);
            $start = $now->startOfMonth();
            $end = $now->addMonthNoOverflow()->startOfMonth();
            $periodStart ??= $start;
            $periodEnd ??= $end;
            $periodTimezone = $timezone;

            $used = $this->usage($grantKey, $definition, $now);
            $status = 'invalid';
            $limit = null;
            $message = null;

            try {
                $grant = $this->grant($grantKey, $definition);
                $status = $grant['status'];
                if ($status === 'disabled') {
                    $limit = 0;
                } elseif ($status === 'finite') {
                    $limit = $this->finiteValue($grant, $grantKey);
                }
            } catch (ValidationException $exception) {
                $message = collect($exception->errors())->flatten()->implode(' ');
            }

            $items[] = [
                'grant_key' => $grantKey,
                'label' => $definition['label'],
                'unit' => $definition['unit'],
                'used' => $used,
                'limit' => $limit,
                'remaining' => $limit === null ? null : max(0, $limit - $used),
                'percentage' => $limit === null || $limit === 0 ? null : round(($used / $limit) * 100, 1),
                'status' => $status,
                'message' => $message,
            ];
        }

        return [
            'period' => [
                'start' => $periodStart?->toDateString(),
                'end' => $periodEnd?->subDay()->toDateString(),
                'timezone' => $periodTimezone,
            ],
            'items' => $items,
        ];
    }

    private function usage(string $grantKey, array $definition, ?CarbonImmutable $now = null): int
    {
        $catalogDefinitions = (array) config('entitlement_framework.limit_capabilities', []);
        $timezone = $catalogDefinitions[$grantKey]['period']['time_zone'] ?? config('app.timezone', 'UTC');
        $now ??= CarbonImmutable::now($timezone);
        $start = $now->startOfMonth()->setTimezone('UTC')->format('Y-m-d H:i:s');
        $end = $now->addMonthNoOverflow()->startOfMonth()->setTimezone('UTC')->format('Y-m-d H:i:s');

        $query = $definition['model']::query();
        if ($definition['filter'] !== 'completed_payment') {
            $query->where('created_at', '>=', $start)
                ->where('created_at', '<', $end);
        }

        return match ($definition['filter']) {
            'regular_patient' => $query->where('is_walkIn', false)->count(),
            'walk_in_patient' => $query->where('is_walkIn', true)->count(),
            'dispense_transaction' => $query->where('type', 'dispense')->count(),
            'issued_bill' => $query->whereNotIn('status', ['cancelled', 'canceled'])->count(),
            'completed_payment' => $this->completedPaymentUsage($query, $start, $end),
            'investigation_request', 'patient_visit' => $query
                ->whereNotIn('status', ['cancelled', 'canceled', 'Cancelled', 'Canceled'])
                ->count(),
            'admission' => $query->whereNotIn('status', ['cancelled', 'canceled', 'Cancelled', 'Canceled'])->count(),
            default => throw new \LogicException("Unknown monthly usage filter for '$grantKey'."),
        };
    }

    private function lockQuota(string $grantKey): void
    {
        $now = now();
        DB::table('monthly_quota_locks')->insertOrIgnore([
            'grant_key' => $grantKey,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('monthly_quota_locks')
            ->where('grant_key', $grantKey)
            ->update(['updated_at' => $now]);
        DB::table('monthly_quota_locks')
            ->where('grant_key', $grantKey)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function completedPaymentUsage($query, string $start, string $end): int
    {
        return $query->where('status', 'completed')
            ->where(function ($query) use ($start, $end): void {
                $query->where(function ($query) use ($start, $end): void {
                    $query->where('completed_at', '>=', $start)
                        ->where('completed_at', '<', $end);
                })->orWhere(function ($query) use ($start, $end): void {
                    $query->whereNull('completed_at')
                        ->where('created_at', '>=', $start)
                        ->where('created_at', '<', $end);
                });
            })
            ->count();
    }
}
