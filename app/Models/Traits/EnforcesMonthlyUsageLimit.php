<?php

namespace App\Models\Traits;

use App\Services\MonthlyRecordLimit;
use Illuminate\Database\Eloquent\Builder;

trait EnforcesMonthlyUsageLimit
{
    protected function performInsert(Builder $query)
    {
        $this->prepareMonthlyQuotaInsert();

        $grantKey = $this->monthlyQuotaGrantKey();
        if ($grantKey === null) {
            return parent::performInsert($query);
        }

        return app(MonthlyRecordLimit::class)->withRecordAddition(
            $grantKey,
            $this,
            fn () => parent::performInsert($query),
        );
    }

    protected function performUpdate(Builder $query)
    {
        if (! $this->shouldCheckMonthlyQuotaOnUpdate()) {
            return parent::performUpdate($query);
        }

        $this->prepareMonthlyQuotaUpdate();
        $grantKey = $this->monthlyQuotaGrantKey();

        return app(MonthlyRecordLimit::class)->withRecordAddition(
            $grantKey,
            $this,
            fn () => parent::performUpdate($query),
        );
    }

    protected function monthlyQuotaGrantKey(): ?string
    {
        return null;
    }

    protected function prepareMonthlyQuotaInsert(): void
    {
    }

    protected function shouldCheckMonthlyQuotaOnUpdate(): bool
    {
        return false;
    }

    protected function prepareMonthlyQuotaUpdate(): void
    {
    }
}
