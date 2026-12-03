<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use KernelBridge\LicensingClient\Services\LicenseCacheService;

final class UserAccountLimit
{
    private const GRANT_KEY = 'medisphere.limit.max_users';

    public function __construct(
        private readonly ProductEntitlementService $entitlements,
        private readonly LicenseCacheService $cache,
    ) {}

    public function withActiveUserAddition(callable $operation): mixed
    {
        return $this->withSeatLock(function () use ($operation): mixed {
            return DB::transaction(function () use ($operation): mixed {
                $this->assertCanAddActiveUser();

                return $operation();
            }, 3);
        });
    }

    public function withSeatLock(callable $operation): mixed
    {
        try {
            return Cache::lock('medisphere:active-user-limit', 30)->block(10, $operation);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages([
                'user_limit' => 'Another user account change is in progress. Please retry.',
            ]);
        }
    }

    public function assertCanAddActiveUser(): void
    {
        if (! config('central_licensing.enabled') || ! $this->cache->hasUsableLicense()) {
            return;
        }

        $grant = $this->entitlements->limit(self::GRANT_KEY);
        $status = $grant['status'] ?? 'malformed';

        if (in_array($status, ['absent', 'unlimited', 'license_unavailable'], true)) {
            return;
        }

        if ($status === 'disabled') {
            $limit = 0;
        } elseif ($status === 'finite') {
            $value = $grant['value'] ?? null;
            if (! is_numeric($value) || (float) $value < 0 || floor((float) $value) !== (float) $value) {
                throw ValidationException::withMessages([
                    'user_limit' => 'The published active-user limit is invalid. Ask the KernelBridge administrator to correct the plan mapping.',
                ]);
            }
            $limit = (int) $value;
        } else {
            throw ValidationException::withMessages([
                'user_limit' => 'The active-user limit could not be verified. Refresh the license or contact the KernelBridge administrator.',
            ]);
        }

        $activeUsers = User::query()->where('active', true)->count();
        if ($activeUsers >= $limit) {
            throw ValidationException::withMessages([
                'user_limit' => "The plan's limit of {$limit} active users has been reached. Deactivate or remove an account, or change the plan.",
            ]);
        }
    }
}
