<?php

namespace App\Http\Controllers\Admin;

use App\Services\MonthlyRecordLimit;
use Illuminate\Contracts\View\View;

final class PlanUsageController
{
    public function __invoke(MonthlyRecordLimit $monthlyRecordLimit): View
    {
        return view('admin.system.usage', [
            'usage' => $monthlyRecordLimit->monthlyUsage(),
        ]);
    }
}
