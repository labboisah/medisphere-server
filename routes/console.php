<?php

use App\Models\Bill;
use App\Models\BillInvestigation;
use App\Models\InvestigationRequest;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schedule;

Schedule::command('visits:close-expired')->hourly();
Schedule::command('performance:prune')->daily()->withoutOverlapping();



Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('investigation:create-missing-requests {--dry-run}', function () {
    $this->info('Scanning bill investigations for missing investigation requests...');

    $processed = 0;
    $created = 0;
    $skipped = 0;
    $missingBill = 0;

    BillInvestigation::with('bill')
        ->chunkById(200, function ($investigations) use (&$processed, &$created, &$skipped, &$missingBill) {
            foreach ($investigations as $billInvestigation) {
                $processed++;

                $bill = $billInvestigation->bill;
                if (!$bill) {
                    $missingBill++;
                    $this->warn("Skipping BillInvestigation {$billInvestigation->id}: linked bill missing.");
                    continue;
                }

                $exists = InvestigationRequest::where('bill_id', $bill->id)
                    ->where('investigation_id', $billInvestigation->investigation_id)
                    ->exists();

                if ($exists) {
                    $skipped++;
                    continue;
                }

                if ($this->option('dry-run')) {
                    $created++;
                    continue;
                }

                $investigationRequest = InvestigationRequest::create([
                    'investigation_id' => $billInvestigation->investigation_id,
                    'patient_visit_id' => $bill->patient_visit_id,
                    'walkin_id' => $bill->walkin_id,
                    'bill_id' => $bill->id,
                    'requested_by' => $bill->issued_by,
                    'requested_at' => Carbon::now(),
                    'status' => 'pending',
                    'payment_status' => $bill->status,
                    'clinical_diagnoses' => 'Auto-created from bill investigation',
                ]);

                $bill->refreshRequestPaymentStatuses();

                if (!$bill->investigation_request_id) {
                    $bill->investigation_request_id = $investigationRequest->id;
                    $bill->save();
                }

                $created++;
            }
        });

    $this->info('Scan complete.');
    $this->line("Processed: {$processed}");
    $this->line("Created: {$created}");
    $this->line("Skipped existing: {$skipped}");
    $this->line("Missing bill references: {$missingBill}");
    if ($this->option('dry-run')) {
        $this->info('Dry-run mode: no requests were persisted.');
    }
})->purpose('Create missing investigation requests from existing bill investigations');

Artisan::command('bill:copy-amount-to-due-amount {--dry-run}', function () {
    $this->info('Copying bill amount to due_amount...');

    $processed = 0;
    $updated = 0;
    $skipped = 0;

    Bill::chunkById(200, function ($bills) use (&$processed, &$updated, &$skipped) {
        foreach ($bills as $bill) {
            $processed++;
            if ($bill->due_amount == $bill->amount) {
                $skipped++;
                continue;
            }

            if (!$this->option('dry-run')) {
                $bill->due_amount = $bill->amount;
                $bill->save();
            }
            $updated++;
        }
    });

    $this->info('Copy complete.');
    $this->line("Processed: {$processed}");
    $this->line("Updated: {$updated}");
    $this->line("Skipped (already equal): {$skipped}");
    if ($this->option('dry-run')) {
        $this->info('Dry-run mode: no records were modified.');
    }
})->purpose('Copy each bill amount into due_amount for existing bills');

Artisan::command('installation:admin {email} {--revoke}', function () {
    $user = \App\Models\User::where('email', $this->argument('email'))->first();
    if (! $user) {
        $this->error('Account not found. Create the user before granting installation access.');
        return 1;
    }
    $user->is_installation_admin = ! $this->option('revoke');
    $user->saveQuietly();
    \App\Models\AuditLog::create([
        'actor_id' => $user->id, 'action' => 'installation.admin_changed',
        'model_type' => \App\Models\User::class, 'model_id' => $user->id,
        'after' => ['is_installation_admin' => $user->is_installation_admin],
        'meta' => ['source' => 'console'],
    ]);
    $this->info($user->is_installation_admin ? 'Installation access granted.' : 'Installation access revoked.');
})->purpose('Grant or revoke installation configuration access for an existing account');

\Illuminate\Support\Facades\Schedule::command('partners:deliver')->everyMinute()->withoutOverlapping()
    ->when(fn()=>\Illuminate\Support\Facades\Schema::hasTable('partner_outbox') && app(\App\Services\LicenseService::class)->moduleEnabled('partner_network'));

Artisan::command('operational-sync:heartbeat', function () {
    if (! config('operational_sync.connector_enabled')) {
        $this->error('Operational sync connector is disabled.');

        return 1;
    }
    app(\App\Services\OperationalSyncConnector::class)->heartbeat();
    $this->info('Operational health queued.');
})->purpose('Queue operational health for the enrolled Platform');

Artisan::command('operational-sync:deliver', function () {
    if (! config('operational_sync.connector_enabled')) {
        $this->error('Operational sync connector is disabled.');

        return 1;
    }
    $result = app(\App\Services\OperationalSyncConnector::class)->deliver();
    if (in_array($result, ['failed', 'blocked', 'lease_lost'], true)) {
        $this->error('Operational sync requires administrator attention: '.$result);

        return 1;
    }
    $this->info('Operational sync delivery: '.$result);
})->purpose('Deliver the next operational health event');

Artisan::command('operational-sync:business-publish', function () {
    if (! config('operational_sync.connector_enabled')) {
        $this->error('Operational sync connector is disabled.');

        return 1;
    }
    $count = app(\App\Services\OperationalSyncConnector::class)->publishBusinessData();
    $this->info("Queued {$count} changed Pharmacy business records.");
})->purpose('Queue changed Pharmacy financial and expiry data for the Platform');

Artisan::command('operational-sync:business-deliver', function () {
    if (! config('operational_sync.connector_enabled')) {
        $this->error('Operational sync connector is disabled.');

        return 1;
    }
    $result = app(\App\Services\OperationalSyncConnector::class)->deliverBusiness();
    if (in_array($result, ['failed', 'blocked', 'lease_lost'], true)) {
        $this->error('Business sync requires administrator attention: '.$result);

        return 1;
    }
    $this->info('Business sync delivery: '.$result);
})->purpose('Deliver the next Pharmacy business event');

Schedule::command('operational-sync:heartbeat')->everyFiveMinutes()->withoutOverlapping(2)
    ->when(fn (): bool => (bool) config('operational_sync.connector_enabled'));
Schedule::command('operational-sync:deliver')->everyMinute()->withoutOverlapping(2)
    ->when(fn (): bool => (bool) config('operational_sync.connector_enabled'));
Schedule::command('operational-sync:business-publish')->everyFiveMinutes()->withoutOverlapping(3)
    ->when(fn (): bool => (bool) config('operational_sync.connector_enabled'));
Schedule::command('operational-sync:business-deliver')->everyMinute()->withoutOverlapping(2)
    ->when(fn (): bool => (bool) config('operational_sync.connector_enabled'));
Schedule::call(fn () => \Illuminate\Support\Facades\DB::table('operational_sync_outbox')
    ->where('status', 'acknowledged')->where('acknowledged_at', '<=', now()->subDays(30))->delete())
    ->name('purge-acknowledged-operational-sync-events')->daily()->withoutOverlapping()
    ->when(fn (): bool => (bool) config('operational_sync.connector_enabled'));
Schedule::call(fn () => \Illuminate\Support\Facades\DB::table('business_sync_outbox')
    ->where('status', 'acknowledged')->where('acknowledged_at', '<=', now()->subDays(30))->delete())
    ->name('purge-acknowledged-business-sync-events')->daily()->withoutOverlapping()
    ->when(fn (): bool => (bool) config('operational_sync.connector_enabled'));
