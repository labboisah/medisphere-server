<?php

namespace Tests\Feature;

use App\Livewire\Pharmacy\{ServiceManager, TransactionWorkspace};
use App\Http\Controllers\Pharmacy\FinanceController;
use App\Models\{Bill, Department, Medicine, MedicineBatch, Payment, PaymentMethod, PharmacyService, Role, Service, StockTransaction, User};
use App\Services\PharmacyCheckout;
use Illuminate\Http\Request;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class PharmacyServicesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'sync.behavior.auto_sync_enabled' => false]);
        Schema::create('departments', function (Blueprint $t) { $t->id(); $t->string('name'); $t->timestamps(); });
        Schema::create('users', function (Blueprint $t) { $t->id(); $t->string('name'); $t->string('email'); $t->string('password'); $t->unsignedBigInteger('department_id')->nullable(); $t->boolean('is_installation_admin')->default(false); $t->timestamp('email_verified_at')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('roles', function (Blueprint $t) { $t->id(); $t->string('name'); $t->timestamps(); });
        Schema::create('role_user', function (Blueprint $t) { $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('role_id'); });
        Schema::create('medicines', function (Blueprint $t) { $t->id(); $t->string('name'); $t->timestamps(); });
        Schema::create('medicine_batches', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('medicine_id'); $t->string('batch_number'); $t->date('expiry_date'); $t->integer('quantity_remaining'); $t->decimal('selling_price', 12, 2); $t->decimal('purchase_price', 12, 2)->nullable(); $t->timestamps(); });
        Schema::create('services', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('department_id')->nullable(); $t->string('code')->unique(); $t->string('name'); $t->text('description')->nullable(); $t->decimal('price', 10, 2); $t->string('category')->nullable(); $t->boolean('is_active')->default(true); $t->softDeletes(); $t->timestamps(); });
        Schema::create('payment_methods', function (Blueprint $t) { $t->id(); $t->string('name'); $t->boolean('is_active'); $t->timestamps(); });
        Schema::create('stock_transactions', function (Blueprint $t) { $t->id(); $t->decimal('total_amount', 15, 2); $t->string('type'); $t->unsignedBigInteger('created_by'); $t->string('reference')->nullable(); $t->unsignedBigInteger('bill_id')->nullable(); $t->unsignedBigInteger('payment_id')->nullable(); $t->timestamps(); });
        Schema::create('stock_transaction_items', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('transaction_id'); $t->unsignedBigInteger('medicine_batch_id'); $t->unsignedBigInteger('prescription_item_id')->nullable(); $t->integer('quantity'); $t->decimal('price', 12, 2); $t->decimal('subtotal', 15, 2); $t->timestamps(); });
        Schema::create('pharmacy_dispenses', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('medicine_batch_id'); $t->unsignedBigInteger('prescription_item_id')->nullable(); $t->string('type'); $t->integer('quantity'); $t->string('reference'); $t->unsignedBigInteger('created_by'); $t->timestamps(); });
        Schema::create('bills', function (Blueprint $t) {
            $t->id(); foreach (['walkin_id', 'patient_visit_id', 'department_id', 'issued_by'] as $c) $t->unsignedBigInteger($c)->nullable();
            $t->string('bill_number')->unique(); $t->text('service_description'); $t->decimal('amount', 12, 2); $t->decimal('due_amount', 12, 2); $t->string('status'); $t->dateTime('issued_date'); $t->dateTime('due_date'); $t->text('notes')->nullable(); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('payments', function (Blueprint $t) {
            $t->id(); $t->string('payment_id')->unique(); $t->decimal('amount', 12, 2); foreach (['bill_id', 'paid_by', 'payment_method_id'] as $c) $t->unsignedBigInteger($c);
            $t->string('reference_number')->nullable(); $t->string('status'); $t->text('notes'); $t->dateTime('payment_date'); $t->dateTime('completed_at')->nullable(); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('prescriptions', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('patient_visit_id')->nullable(); $t->unsignedBigInteger('prescribe_by')->nullable(); $t->string('status')->default('submitted'); $t->timestamps(); });
        Schema::create('prescription_items', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('prescription_id'); $t->unsignedBigInteger('medicine_id'); $t->unsignedBigInteger('route_id')->nullable(); $t->string('dosage'); $t->string('period'); $t->string('duration'); $t->string('medication_status')->nullable(); $t->timestamps(); });
        (require database_path('migrations/2026_12_15_000001_create_pharmacy_refund_tables.php'))->up();
        (require database_path('migrations/2026_03_09_184420_create_walkin_patients_table.php'))->up();
        (require database_path('migrations/2026_09_28_000001_add_pharmacy_services.php'))->up();
        (require database_path('migrations/2026_10_09_000001_add_general_services_to_pharmacy_service_items.php'))->up();
        Department::create(['name' => 'Pharmacy']);
        Department::create(['name' => 'Laboratory']);
        foreach (['pharmacist', 'pharmacy_technician', 'head_of_pharmacy', 'head_of_department', 'administrator'] as $name) Role::withoutEvents(fn () => Role::create(['name' => $name]));
        PaymentMethod::create(['name' => 'Cash', 'is_active' => true]);
        Medicine::create(['name' => 'Test medicine']);
        MedicineBatch::create(['medicine_id' => 1, 'batch_number' => 'B1', 'expiry_date' => today()->addYear(), 'quantity_remaining' => 10, 'selling_price' => 120]);
        PharmacyService::create(['name' => 'Wound dressing', 'price' => 500, 'is_active' => true]);
        $this->actingAs($this->user('pharmacy_technician'));
    }

    private function user(string $role, int $department = 1): User
    {
        return User::withoutEvents(function () use ($role, $department) {
            $user = User::create(['name' => 'Staff', 'email' => uniqid().'@example.test', 'password' => 'password', 'department_id' => $department]);
            $user->assignRole($role);
            return $user;
        });
    }

    private function serviceItem(): array { return ['service_id' => 1, 'quantity' => 1, 'price' => 500, 'subtotal' => 1]; }
    private function medicineItem(): array { return ['batch_id' => 1, 'quantity' => 2, 'price' => 1, 'subtotal' => 1]; }
    private function checkout(array $items, string $name = 'Test Patient'): StockTransaction
    {
        return app(PharmacyCheckout::class)->complete($items, ['paymentMethodId' => 1, 'referenceNumber' => ''], $name);
    }

    public function test_mixed_checkout_creates_one_bill_payment_and_receipt_using_authoritative_prices(): void
    {
        $tx = $this->checkout([$this->medicineItem(), $this->serviceItem()]);
        $this->assertSame(740.0, (float) $tx->total_amount);
        $this->assertSame(8, MedicineBatch::find(1)->quantity_remaining);
        $this->assertDatabaseCount('bills', 1); $this->assertDatabaseCount('payments', 1);
        $this->assertSame('paid', $tx->bill->status);
        $this->assertSame('Test Patient', $tx->bill->patientName());
        $this->assertSame(0.0, (float) $tx->bill->balance);
        $this->assertTrue($tx->bill->isAmountConsistent());
        PharmacyService::find(1)->update(['name' => 'Changed name', 'price' => 900]);
        $html = view('pharmacy.partials.combined-receipt', ['transaction' => $tx->fresh(), 'payment' => $tx->payment])->render();
        foreach (['Test medicine', 'Wound dressing', 'Test Patient', '740.00', '500.00', 'Thank you.'] as $text) $this->assertStringContainsString($text, $html);
        $this->assertStringNotContainsString('Changed name', $html);
    }

    public function test_service_only_checkout_does_not_move_stock(): void
    {
        $tx = $this->checkout([$this->serviceItem()]);
        $this->assertSame(500.0, (float) $tx->payment->amount);
        $this->assertDatabaseCount('stock_transaction_items', 0);
        $this->assertDatabaseCount('pharmacy_dispenses', 0);
        $this->assertSame(10, MedicineBatch::find(1)->quantity_remaining);
    }

    public function test_inactive_service_rolls_back_previous_stock_deduction(): void
    {
        PharmacyService::find(1)->update(['is_active' => false]);
        try { $this->checkout([$this->medicineItem(), $this->serviceItem()]); $this->fail('Expected validation failure'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('cart', $e->errors()); }
        foreach (['stock_transactions', 'stock_transaction_items', 'pharmacy_dispenses', 'pharmacy_service_items', 'bills', 'payments'] as $table) $this->assertDatabaseCount($table, 0);
        $this->assertSame(10, MedicineBatch::find(1)->quantity_remaining);
    }

    public function test_changed_price_requires_review_before_payment(): void
    {
        PharmacyService::find(1)->update(['price' => 600]);
        $this->expectException(ValidationException::class);
        $this->checkout([$this->serviceItem()]);
    }

    public function test_patient_name_required_for_services(): void
    {
        $this->expectException(ValidationException::class);
        $this->checkout([$this->serviceItem()], '  ');
    }

    public function test_fractional_quantity_cannot_be_silently_truncated(): void
    {
        $this->expectException(ValidationException::class);
        $this->checkout([array_replace($this->serviceItem(), ['quantity' => 1.5])]);
    }

    public function test_expired_stock_rolls_back_service_charge(): void
    {
        MedicineBatch::find(1)->update(['expiry_date' => today()->subDay()]);
        try { $this->checkout([$this->serviceItem(), $this->medicineItem()]); $this->fail('Expected validation failure'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('cart', $e->errors()); }
        $this->assertDatabaseCount('pharmacy_service_items', 0); $this->assertDatabaseCount('payments', 0);
    }

    public function test_expiry_badge_variants_follow_remaining_time_bands(): void
    {
        $cases = [
            [today()->subDay(), 'danger'],
            [today()->addMonths(4), 'danger'],
            [today()->addMonths(5), 'warning'],
            [today()->addMonths(11), 'warning'],
            [today()->addYear(), 'success'],
            [today()->addYears(2), 'success'],
            [today()->addYears(2)->addDay(), 'primary'],
        ];

        foreach ($cases as [$expiryDate, $variant]) {
            $batch = new MedicineBatch(['expiry_date' => $expiryDate->toDateString()]);
            $this->assertSame($variant, $batch->expiryBadgeVariant());
        }
    }

    public function test_disabled_payment_method_is_rejected(): void
    {
        PaymentMethod::find(1)->update(['is_active' => false]);
        $this->expectException(ValidationException::class);
        $this->checkout([$this->serviceItem()]);
    }

    public function test_only_pharmacy_head_can_set_and_deactivate_charges(): void
    {
        foreach ([$this->user('pharmacist'), $this->user('pharmacy_technician'), $this->user('head_of_department', 2), $this->user('head_of_pharmacy', 2)] as $user) {
            Livewire::actingAs($user)->test(ServiceManager::class)->assertForbidden();
        }
        Livewire::actingAs($this->user('head_of_pharmacy'))->test(ServiceManager::class)
            ->set('name', 'Consultation')->set('price', '250.50')->call('save')->assertHasNoErrors()
            ->call('edit', 1)->set('isActive', false)->call('save')->assertHasNoErrors();
        $this->assertDatabaseHas('pharmacy_services', ['name' => 'Consultation', 'price' => 250.50]);
        $this->assertFalse(PharmacyService::find(1)->is_active);
    }

    public function test_pharmacy_head_can_record_partial_refund_and_original_payment_is_preserved(): void
    {
        $transaction = $this->checkout([$this->medicineItem()]);
        $item = $transaction->stockTransactionItems->first();
        $head = $this->user('head_of_pharmacy');
        $head->email_verified_at = now();
        $this->mock(\App\Services\SidebarService::class, function ($mock) {
            $mock->shouldReceive('groupsFor')->andReturn([]);
            $mock->shouldReceive('canShowActivities')->andReturn(false);
        });

        $this->actingAs($head)
            ->post(route('pharmacy.refunds.store'), [
                'bill_id' => $transaction->bill_id,
                'items' => [$item->id => 1],
                'reason' => 'Returned unopened medicine',
            ])
            ->assertRedirect(route('pharmacy.refunds.index', ['bill_number' => $transaction->bill->bill_number]));

        $refund = \App\Models\PharmacyRefund::firstOrFail();
        $this->assertSame(120.0, (float) $refund->amount);
        $this->assertSame(240.0, (float) $transaction->payment->fresh()->amount);
        $this->assertSame(9, MedicineBatch::find(1)->quantity_remaining);
        $this->assertDatabaseHas('pharmacy_refund_items', [
            'pharmacy_refund_id' => $refund->id,
            'stock_transaction_item_id' => $item->id,
            'quantity' => 1,
            'subtotal' => 120,
        ]);
        $this->assertDatabaseHas('pharmacy_dispenses', [
            'type' => 'return',
            'quantity' => 1,
            'reference' => $refund->refund_number,
        ]);

        $this->actingAs($head)
            ->get(route('pharmacy.refunds.index', ['bill_number' => $transaction->bill->bill_number]))
            ->assertOk()
            ->assertSee($refund->refund_number)
            ->assertSee('net collected')
            ->assertSee('120.00');
    }

    public function test_only_pharmacy_head_can_access_refunds_and_item_quantity_cannot_be_over_refunded(): void
    {
        $transaction = $this->checkout([$this->medicineItem()]);
        $item = $transaction->stockTransactionItems->first();
        $technician = $this->user('pharmacy_technician');
        $technician->email_verified_at = now();
        $this->actingAs($technician)->get(route('pharmacy.refunds.index'))->assertForbidden();

        $otherDepartmentHead = $this->user('head_of_department', 2);
        $otherDepartmentHead->email_verified_at = now();
        $this->actingAs($otherDepartmentHead)->get(route('pharmacy.refunds.index'))->assertForbidden();

        $head = $this->user('head_of_pharmacy');
        $head->email_verified_at = now();
        $this->actingAs($head)->from(route('pharmacy.refunds.index', ['bill_number' => $transaction->bill->bill_number]))
            ->post(route('pharmacy.refunds.store'), [
                'bill_id' => $transaction->bill_id,
                'items' => [$item->id => 3],
                'reason' => 'Return exceeds original quantity',
            ])
            ->assertSessionHasErrors("items.{$item->id}");

        $this->assertDatabaseCount('pharmacy_refunds', 0);
        $this->assertSame(8, MedicineBatch::find(1)->quantity_remaining);
    }

    public function test_pharmacy_financial_report_nets_refunds_and_recovers_returned_stock_cost(): void
    {
        $transaction = $this->checkout([$this->medicineItem()]);
        DB::table('medicine_batches')->where('id', 1)->update(['purchase_price' => 50]);
        $item = $transaction->stockTransactionItems->first();
        $head = $this->user('head_of_pharmacy');
        $head->email_verified_at = now();

        $this->actingAs($head)->post(route('pharmacy.refunds.store'), [
            'bill_id' => $transaction->bill_id,
            'items' => [$item->id => 1],
            'reason' => 'Returned unopened medicine',
        ])->assertRedirect();

        $data = app(FinanceController::class)->report(Request::create('/pharmacy/finance/report', 'GET', [
            'from' => today()->toDateString(),
            'to' => today()->toDateString(),
        ]))->getData();

        $this->assertSame(240.0, $data['summary']['payments']);
        $this->assertSame(120.0, $data['summary']['refunds']);
        $this->assertSame(120.0, $data['summary']['net_payments']);
        $this->assertSame(50.0, $data['summary']['cost']);
        $this->assertSame(70.0, $data['summary']['profit']);
        $this->assertSame(70.0, $data['dailyProfit']->first()['value']);
        $this->assertSame(1, $data['topMedicines']->first()['quantity']);
    }

    public function test_medicine_only_checkout_still_allows_anonymous_walk_in(): void
    {
        $tx = $this->checkout([$this->medicineItem()], '');
        $this->assertSame(240.0, (float) $tx->payment->amount);
        $this->assertNull($tx->patient_name);
        $this->assertDatabaseCount('pharmacy_service_items', 0);
    }

    public function test_disabled_installation_blocks_checkout(): void
    {
        $this->mock(\App\Services\LicenseService::class, fn ($mock) => $mock->shouldReceive('moduleEnabled')->andReturn(false));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->checkout([$this->serviceItem()]);
    }

    public function test_technician_receipt_route_and_service_setup_are_protected(): void
    {
        $this->mock(\App\Services\SidebarService::class, function ($mock) {
            $mock->shouldReceive('groupsFor')->andReturn([]);
            $mock->shouldReceive('canShowActivities')->andReturn(false);
        });
        $tx = $this->checkout([$this->serviceItem()]);
        $this->get(route('pharmacy.receipts.show', $tx->payment))
            ->assertOk()
            ->assertSee('Wound dressing')
            ->assertSee('function printThermalReceipt')
            ->assertSee('font-size: 16px');
        $this->get(route('pharmacy.services.index'))->assertForbidden();
        $this->actingAs($this->user('administrator'));
        $this->get(route('pharmacy.receipts.show', $tx->payment))->assertForbidden();
    }

    public function test_technician_can_complete_combined_cart_from_transaction_screen(): void
    {
        Livewire::test(TransactionWorkspace::class)->call('addBatchToCart', 1)->call('addServiceToCart', 1)
            ->set('patientName', 'Walk-in Patient')->call('completeTransaction')->assertHasNoErrors()
            ->assertSet('cart', [])->assertDispatched('print-pharmacy-thermal');
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame(620.0, (float) Payment::first()->amount);
    }

    public function test_prescription_checkout_includes_additional_medicine_in_the_same_bill_and_payment(): void
    {
        Medicine::create(['name' => 'Additional medicine']);
        MedicineBatch::create([
            'medicine_id' => 2,
            'batch_number' => 'OTC-1',
            'expiry_date' => today()->addYear(),
            'quantity_remaining' => 4,
            'selling_price' => 50,
        ]);
        DB::table('prescriptions')->insert([
            'id' => 1,
            'status' => 'submitted',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('prescription_items')->insert([
            'id' => 1,
            'prescription_id' => 1,
            'medicine_id' => 1,
            'dosage' => '1 tablet',
            'period' => 'daily',
            'duration' => '1 day',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Livewire::test(\App\Livewire\Pharmacy\PrescriptionDispenseWorkspace::class, [
            'prescription' => \App\Models\Prescription::findOrFail(1),
        ])
            ->set('extraBatchId', '2')
            ->set('extraQuantity', 2)
            ->call('addExtraMedicine')
            ->call('dispense')
            ->assertHasNoErrors()
            ->assertDispatched('print-prescription-dispense-receipt');

        $this->assertDatabaseCount('bills', 1);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('stock_transactions', 1);
        $this->assertDatabaseHas('bills', ['amount' => 220, 'status' => 'paid']);
        $this->assertDatabaseHas('payments', ['bill_id' => 1, 'amount' => 220, 'status' => 'completed']);
        $this->assertDatabaseHas('stock_transaction_items', [
            'medicine_batch_id' => 1,
            'prescription_item_id' => 1,
            'quantity' => 1,
        ]);
        $this->assertDatabaseHas('stock_transaction_items', [
            'medicine_batch_id' => 2,
            'prescription_item_id' => null,
            'quantity' => 2,
        ]);
        $this->assertDatabaseHas('medicine_batches', ['id' => 1, 'quantity_remaining' => 9]);
        $this->assertDatabaseHas('medicine_batches', ['id' => 2, 'quantity_remaining' => 2]);
        $this->assertDatabaseHas('prescriptions', ['id' => 1, 'status' => 'paid']);
    }

    public function test_general_catalog_services_appear_and_can_be_charged_in_pharmacy_transactions(): void
    {
        $service = Service::create(['code' => 'GEN-PHARM-1', 'name' => 'General pharmacy service', 'price' => 350, 'category' => 'General', 'is_active' => true]);

        Livewire::test(TransactionWorkspace::class)
            ->assertSee('General pharmacy service')
            ->call('addCatalogServiceToCart', $service->id)
            ->assertSet('cart.0.catalog_service_id', $service->id)
            ->set('patientName', 'Walk-in Customer')
            ->call('completeTransaction')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('pharmacy_service_items', [
            'service_id' => $service->id,
            'pharmacy_service_id' => null,
            'name' => $service->name,
            'price' => 350,
        ]);
        $this->assertSame(350.0, (float) Payment::first()->amount);
    }

    public function test_medicines_and_pharmacy_services_provide_cart_feedback(): void
    {
        Livewire::test(TransactionWorkspace::class)
            ->call('addBatchToCart', 1)
            ->assertSet('cart.0.batch_id', 1)
            ->assertDispatched('toast', message: 'Medicine added to cart.')
            ->call('addServiceToCart', 1)
            ->assertSet('cart.1.service_id', 1)
            ->assertDispatched('toast', message: 'Service added to cart.');
    }
}
