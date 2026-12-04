<?php

namespace Tests\Feature;

use App\Contracts\EntitlementLimitProvider;
use App\Models\Admission;
use App\Models\Bill;
use App\Models\InvestigationRequest;
use App\Models\Patient;
use App\Models\PatientVisit;
use App\Models\Payment;
use App\Models\StockTransaction;
use App\Services\MonthlyRecordLimit;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use KernelBridge\LicensingClient\Services\DeviceIdentity;
use KernelBridge\LicensingClient\Services\LicenseCacheService;
use Mockery;
use Tests\TestCase;

class MonthlyRecordLimitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'central_licensing.enabled' => true,
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'sync.behavior.auto_sync_enabled' => false,
            'kernelbridge-licensing.product_code' => 'MEDISPHERE',
            'kernelbridge-licensing.signature_key' => 'monthly-limit-test-secret',
        ]);

        foreach (glob(base_path('vendor/kernelbridge/licensing-client-laravel/database/migrations/*.php')) as $path) {
            (require $path)->up();
        }

        Schema::create('patients', function (Blueprint $table): void {
            $table->id();
            $table->boolean('is_walkIn')->default(false);
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->string('status')->nullable();
            $table->dateTime('payment_date')->nullable();
            $table->dateTime('deleted_at')->nullable();
            $table->timestamps();
        });
        (require database_path('migrations/2026_12_03_000001_add_completed_at_to_payments_table.php'))->up();

        Schema::create('stock_transactions', function (Blueprint $table): void {
            $table->id();
            $table->string('type');
            $table->timestamps();
        });

        Schema::create('bills', function (Blueprint $table): void {
            $table->id();
            $table->string('status');
            $table->dateTime('deleted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('investigation_requests', function (Blueprint $table): void {
            $table->id();
            $table->text('clinical_diagnoses')->nullable();
            $table->dateTime('requested_at')->nullable();
            $table->string('status')->default('Pending');
            $table->dateTime('deleted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('patient_visits', function (Blueprint $table): void {
            $table->id();
            $table->string('status')->default('Active');
            $table->dateTime('deleted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('admissions', function (Blueprint $table): void {
            $table->id();
            $table->string('status')->default('registered');
            $table->timestamps();
        });
        (require database_path('migrations/2026_12_03_000002_create_monthly_quota_locks_table.php'))->up();

        $this->mock(DeviceIdentity::class, function ($mock): void {
            $mock->shouldReceive('fingerprint')->andReturn(str_repeat('a', 64));
            $mock->shouldReceive('information')->andReturn(['hostname' => 'CLINIC-01']);
        });

        app(LicenseCacheService::class)->storeVerified('monthly-limit-test-key', [
            'license_uuid' => 'license-monthly-limit-test',
            'subscription_uuid' => 'subscription-monthly-limit-test',
            'status' => 'active',
            'expires_at' => now()->addYear()->toISOString(),
        ], [
            'status' => 'active',
            'ends_at' => now()->addYear()->toISOString(),
        ], []);

        $entitlements = Mockery::mock(EntitlementLimitProvider::class);
        $units = [
            'medisphere.limit.monthly_patient_registrations' => 'registrations',
            'medisphere.limit.monthly_walk_in_patient_registrations' => 'registrations',
            'medisphere.limit.monthly_dispense_transactions' => 'transactions',
            'medisphere.limit.monthly_bills' => 'bills',
            'medisphere.limit.monthly_completed_payments' => 'payments',
            'medisphere.limit.monthly_investigation_requests' => 'requests',
            'medisphere.limit.monthly_patient_visits' => 'visits',
            'medisphere.limit.monthly_admissions' => 'admissions',
        ];
        $entitlements->shouldReceive('limit')->andReturnUsing(fn (string $key): array => [
            'status' => 'finite',
            'value' => 1,
            'unit' => $units[$key],
            'scope' => 'organization',
            'period' => ['unit' => 'month', 'reset' => 'calendar', 'time_zone' => 'Africa/Lagos'],
        ]);
        $this->app->instance(EntitlementLimitProvider::class, $entitlements);
    }

    public function test_regular_and_walk_in_registrations_have_independent_monthly_quotas(): void
    {
        Patient::create(['is_walkIn' => false]);
        Patient::create(['is_walkIn' => true]);

        $this->assertMonthlyLimitReached(fn () => Patient::create(['is_walkIn' => false]));
        $this->assertMonthlyLimitReached(fn () => Patient::create(['is_walkIn' => true]));
    }

    public function test_soft_deleting_a_patient_frees_its_original_monthly_quota(): void
    {
        $patient = Patient::create(['is_walkIn' => false]);
        $patient->delete();

        $replacement = Patient::create(['is_walkIn' => false]);
        $this->assertDatabaseHas('patients', ['id' => $replacement->id, 'deleted_at' => null]);
    }

    public function test_calendar_month_boundary_uses_the_africa_lagos_timezone(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 14:00:00', 'UTC'));

        try {
            Patient::create([
                'is_walkIn' => false,
                'created_at' => '2026-11-30 22:59:59',
            ]);
            Patient::create([
                'is_walkIn' => false,
                'created_at' => '2026-11-30 23:00:00',
            ]);

            $this->assertMonthlyLimitReached(fn () => Patient::create(['is_walkIn' => false]));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_completed_payment_transition_uses_completion_month_and_reversal_frees_quota(): void
    {
        $payment = Payment::create(['status' => 'pending']);
        $payment->update(['status' => 'completed']);

        $this->assertNotNull($payment->fresh()->completed_at);
        $this->assertMonthlyLimitReached(fn () => Payment::create(['status' => 'completed']));

        $payment->update(['status' => 'reversed']);
        $replacement = Payment::create(['status' => 'completed']);

        $this->assertNotNull($replacement->completed_at);
    }

    public function test_only_dispense_stock_transactions_consume_the_monthly_transaction_quota(): void
    {
        StockTransaction::create(['type' => 'purchase']);
        $dispense = StockTransaction::create(['type' => 'dispense']);
        $this->assertMonthlyLimitReached(fn () => StockTransaction::create(['type' => 'dispense']));

        $dispense->delete();
        StockTransaction::create(['type' => 'dispense']);
        $this->assertDatabaseCount('stock_transactions', 2);
    }

    public function test_cancelling_a_bill_frees_its_monthly_quota(): void
    {
        $bill = Bill::create(['status' => 'pending']);
        $this->assertMonthlyLimitReached(fn () => Bill::create(['status' => 'pending']));

        $bill->update(['status' => 'cancelled']);
        Bill::create(['status' => 'pending']);
        $this->assertDatabaseCount('bills', 2);
    }

    public function test_cancelling_an_investigation_request_frees_its_monthly_quota(): void
    {
        $request = InvestigationRequest::create([
            'clinical_diagnoses' => 'Test',
            'requested_at' => now(),
        ]);
        $this->assertMonthlyLimitReached(fn () => InvestigationRequest::create([
            'clinical_diagnoses' => 'Test',
            'requested_at' => now(),
        ]));

        $request->update(['status' => 'Cancelled']);
        InvestigationRequest::create([
            'clinical_diagnoses' => 'Test',
            'requested_at' => now(),
        ]);
        $this->assertDatabaseCount('investigation_requests', 2);
    }

    public function test_deleting_a_visit_and_cancelling_an_admission_free_their_monthly_quotas(): void
    {
        $visit = PatientVisit::create(['status' => 'Active']);
        $this->assertMonthlyLimitReached(fn () => PatientVisit::create(['status' => 'Active']));
        $visit->delete();
        PatientVisit::create(['status' => 'Active']);

        $admission = Admission::create(['status' => 'registered']);
        $this->assertMonthlyLimitReached(fn () => Admission::create(['status' => 'registered']));
        $admission->update(['status' => 'cancelled']);
        Admission::create(['status' => 'registered']);

        $this->assertDatabaseCount('patient_visits', 2);
        $this->assertDatabaseCount('admissions', 2);
    }

    public function test_monthly_usage_report_shows_independent_patient_quotas_and_counts(): void
    {
        Patient::create(['is_walkIn' => false]);
        Patient::create(['is_walkIn' => true]);

        $report = app(MonthlyRecordLimit::class)->monthlyUsage();
        $items = collect($report['items'])->keyBy('grant_key');

        $this->assertCount(8, $report['items']);
        $this->assertSame('Africa/Lagos', $report['period']['timezone']);
        $this->assertSame(1, $items['medisphere.limit.monthly_patient_registrations']['used']);
        $this->assertSame(1, $items['medisphere.limit.monthly_patient_registrations']['limit']);
        $this->assertSame(1, $items['medisphere.limit.monthly_walk_in_patient_registrations']['used']);
        $this->assertSame(1, $items['medisphere.limit.monthly_walk_in_patient_registrations']['limit']);
    }

    private function assertMonthlyLimitReached(callable $operation): void
    {
        try {
            $operation();
            $this->fail('The record should be blocked at the configured monthly limit.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('monthly_limit', $exception->errors());
        }
    }
}
