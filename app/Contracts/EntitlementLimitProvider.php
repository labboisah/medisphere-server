<?php

namespace App\Contracts;

interface EntitlementLimitProvider
{
    /**
     * @return array<string, mixed>
     */
    public function limit(string $grantKey): array;
}
