<?php

namespace App\Contracts;

interface ModuleEntitlementProvider
{
    public function moduleEnabled(string $module): bool;
}
