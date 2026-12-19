<?php

namespace App\Livewire\Pharmacy;

use App\Models\Bill;
use App\Models\MedicineBatch;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\PharmacyDispense;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\StockTransaction;
use App\Models\StockTransactionItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.modern')]
class PrescriptionDispenseWorkspace extends Component
{
    public Prescription $prescription;
    public array $selected = [];
    public array $quantities = [];
    public string $extraSearch = '';
    public string $extraBatchId = '';
    public int|string $extraQuantity = 1;
    public array $extraItems = [];
    public string $paymentMethodId = '';
    public string $referenceNumber = '';
    public ?int $receiptTransactionId = null;

    public function mount(Prescription $prescription): void
    {
        $this->prescription = $prescription->load([
            'patientVisit.patient.demographic',
            'prescribedBy.department',
            'prescriptionItems.medicine.batches',
            'prescriptionItems.route',
        ]);

        $this->paymentMethodId = (string) (PaymentMethod::where('is_active', true)->orderBy('name')->value('id') ?? '');

        foreach ($this->prescription->prescriptionItems as $item) {
            $suggested = $this->suggestedQuantity($item);
            $available = $item->medicine?->availableQuantity() ?? 0;
            $canDispense = ! $this->isPaid() && $available > 0 && $item->isStarted();

            $this->selected[$item->id] = $canDispense;
            $this->quantities[$item->id] = $canDispense ? max(1, min($suggested, $available)) : 0;
        }
    }

    public function render()
    {
        return view('components.pharmacy.prescription-dispense-workspace', [
            'rows' => $this->rows(),
            'extraBatches' => $this->extraBatches(),
            'extraRows' => $this->extraRows(),
            'paymentMethods' => PaymentMethod::where('is_active', true)->orderBy('name')->get(),
            'selectedTotal' => $this->selectedTotal(),
            'unavailableRows' => $this->unavailableRows(),
            'receiptTransaction' => $this->receiptTransaction(),
            'isPaid' => $this->isPaid(),
        ]);
    }

    public function dispense(): void
    {
        $this->prescription->refresh();

        if ($this->isPaid()) {
            $this->feedback('This prescription has already been paid. Additional payment is blocked.', 'warning');
            return;
        }

        $validated = $this->validate([
            'paymentMethodId' => ['required', 'integer', 'exists:payment_methods,id'],
            'referenceNumber' => ['nullable', 'string', 'max:255'],
            'extraItems' => ['array'],
            'extraItems.*.batch_id' => ['required', 'integer', 'exists:medicine_batches,id'],
            'extraItems.*.quantity' => ['required', 'integer', 'min:1'],
        ]);

        $items = collect($this->rows())
            ->filter(fn ($row) => $row['selected'] && (int) $row['quantity'] > 0);

        if ($items->isEmpty() && empty($validated['extraItems'])) {
            $this->feedback('Select a prescribed medicine or add an additional medicine to dispense.', 'warning');
            return;
        }

        $transaction = DB::transaction(function () use ($items, $validated) {
            $prescription = Prescription::whereKey($this->prescription->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array((string) $prescription->status, ['paid', 'dispensed'], true)) {
                throw ValidationException::withMessages([
                    'selected' => 'This prescription has already been paid. Additional payment is blocked.',
                ]);
            }

            $transaction = StockTransaction::create([
                'total_amount' => 0,
                'type' => 'dispense',
                'created_by' => auth()->id(),
            ]);

            $totalAmount = 0;
            $medicineNames = [];

            foreach ($items as $row) {
                $remainingQuantity = (int) $row['quantity'];
                $item = PrescriptionItem::with('medicine')
                    ->where('prescription_id', $prescription->id)
                    ->lockForUpdate()
                    ->findOrFail($row['item_id']);

                if (! $item->isStarted()) {
                    throw ValidationException::withMessages([
                        'selected' => "The prescription for {$item->medicine?->name} is stopped.",
                    ]);
                }

                $batches = MedicineBatch::with('medicine')
                    ->where('medicine_id', $item->medicine_id)
                    ->where('quantity_remaining', '>', 0)
                    ->whereDate('expiry_date', '>=', today())
                    ->orderBy('expiry_date')
                    ->lockForUpdate()
                    ->get();

                if ($batches->sum('quantity_remaining') < $remainingQuantity) {
                    throw ValidationException::withMessages([
                        'selected' => "Insufficient stock for {$item->medicine?->name}.",
                    ]);
                }

                foreach ($batches as $batch) {
                    if ($remainingQuantity <= 0) {
                        break;
                    }

                    $dispenseQuantity = min($remainingQuantity, (int) $batch->quantity_remaining);
                    $this->recordDispenseLine($transaction, $batch, $dispenseQuantity, $item->id, $totalAmount, $medicineNames);
                    $remainingQuantity -= $dispenseQuantity;
                }
            }

            foreach ($validated['extraItems'] ?? [] as $extraItem) {
                $batch = MedicineBatch::with('medicine')
                    ->whereKey($extraItem['batch_id'])
                    ->lockForUpdate()
                    ->firstOrFail();
                $quantity = (int) $extraItem['quantity'];

                if ($batch->expiry_date < today()->toDateString() || $batch->quantity_remaining < $quantity) {
                    throw ValidationException::withMessages([
                        'extraItems' => "Insufficient or expired stock for {$batch->medicine?->name}.",
                    ]);
                }

                $this->recordDispenseLine($transaction, $batch, $quantity, null, $totalAmount, $medicineNames);
            }

            $bill = Bill::create([
                'patient_visit_id' => $this->prescription->patient_visit_id,
                'department_id' => auth()->user()?->department_id,
                'bill_number' => Bill::generateBillNumber(),
                'service_description' => 'Prescription dispense: ' . implode(', ', $medicineNames),
                'amount' => $totalAmount,
                'due_amount' => $totalAmount,
                'status' => 'pending',
                'issued_by' => auth()->id(),
                'issued_date' => now(),
                'due_date' => now(),
                'notes' => 'Generated from prescription #' . $this->prescription->id,
            ]);

            $payment = Payment::create([
                'payment_id' => Payment::generatePaymentID(),
                'amount' => $totalAmount,
                'payment_method_id' => (int) $validated['paymentMethodId'],
                'reference_number' => $validated['referenceNumber'] ?: null,
                'status' => 'completed',
                'notes' => 'Payment collected for prescription #' . $this->prescription->id,
                'bill_id' => $bill->id,
                'paid_by' => auth()->id(),
                'payment_date' => now(),
            ]);

            $bill->update(['status' => 'paid']);

            $transaction->update([
                'total_amount' => $totalAmount,
                'reference' => $bill->bill_number,
                'bill_id' => $bill->id,
                'payment_id' => $payment->id,
            ]);

            $prescription->update(['status' => 'paid']);

            return $transaction;
        });

        $this->receiptTransactionId = $transaction->id;
        $this->extraItems = [];
        $this->prescription->refresh()->load('prescriptionItems.medicine.batches', 'prescriptionItems.route');
        $this->feedback('Prescription and additional medicines dispensed; payment recorded.');
        $this->dispatch('print-prescription-dispense-receipt');
    }

    public function addExtraMedicine(): void
    {
        if ($this->isPaid()) {
            $this->feedback('This prescription has already been paid. Additional payment is blocked.', 'warning');
            return;
        }

        $validated = $this->validate([
            'extraBatchId' => ['required', 'integer', 'exists:medicine_batches,id'],
            'extraQuantity' => ['required', 'integer', 'min:1'],
        ]);

        $batch = MedicineBatch::with('medicine')
            ->where('quantity_remaining', '>', 0)
            ->whereDate('expiry_date', '>=', today())
            ->findOrFail($validated['extraBatchId']);
        $quantity = (int) $validated['extraQuantity'];

        $existingIndex = collect($this->extraItems)->search(
            fn ($item) => (int) $item['batch_id'] === $batch->id
        );
        $newQuantity = $quantity + ($existingIndex === false ? 0 : (int) $this->extraItems[$existingIndex]['quantity']);

        if ($newQuantity > (int) $batch->quantity_remaining) {
            $this->feedback("Only {$batch->quantity_remaining} available for {$batch->medicine?->name}.", 'warning');
            return;
        }

        $cartItem = [
            'batch_id' => $batch->id,
            'medicine' => $batch->medicine?->name ?? 'N/A',
            'batch_number' => $batch->batch_number,
            'available' => (int) $batch->quantity_remaining,
            'price' => (float) $batch->selling_price,
            'quantity' => $newQuantity,
        ];

        if ($existingIndex === false) {
            $this->extraItems[] = $cartItem;
        } else {
            $this->extraItems[$existingIndex] = $cartItem;
        }

        $this->extraBatchId = '';
        $this->extraQuantity = 1;
        $this->feedback('Additional medicine added to this prescription bill.');
    }

    public function removeExtraMedicine(int $index): void
    {
        if (! isset($this->extraItems[$index])) {
            return;
        }

        unset($this->extraItems[$index]);
        $this->extraItems = array_values($this->extraItems);
    }

    private function rows()
    {
        return $this->prescription->prescriptionItems->map(function (PrescriptionItem $item) {
            $isPaid = $this->isPaid();
            $suggested = $this->suggestedQuantity($item);
            $available = $item->medicine?->availableQuantity() ?? 0;
            $quantity = max(0, (int) ($this->quantities[$item->id] ?? 0));
            $pricing = $this->batchPricing((int) $item->medicine_id, $quantity);
            $unitPrice = $pricing['unit_price'];

            return [
                'item_id' => $item->id,
                'medicine' => $item->medicine?->name ?? 'N/A',
                'generic' => $item->medicine?->generic_name,
                'company' => $item->medicine?->manufacturer ?? 'N/A',
                'route' => $item->route?->name ?? 'N/A',
                'dosage' => $item->dosage,
                'period' => $item->period,
                'duration' => $item->duration,
                'status' => $item->isStarted() ? 'Started' : 'Stopped',
                'suggested_quantity' => $suggested,
                'available' => $available,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'amount' => $pricing['amount'],
                'selected' => ! $isPaid && (bool) ($this->selected[$item->id] ?? false),
                'shortage' => max(0, $suggested - $available),
            ];
        });
    }

    private function extraBatches()
    {
        $search = trim($this->extraSearch);

        return MedicineBatch::with('medicine')
            ->where('quantity_remaining', '>', 0)
            ->whereDate('expiry_date', '>=', today())
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($subQuery) use ($search) {
                    $subQuery->where('batch_number', 'like', "%{$search}%")
                        ->orWhereHas('medicine', fn ($medicineQuery) => $medicineQuery
                            ->where('name', 'like', "%{$search}%")
                            ->orWhere('generic_name', 'like', "%{$search}%")
                            ->orWhere('manufacturer', 'like', "%{$search}%"));
                });
            })
            ->orderBy('expiry_date')
            ->limit(30)
            ->get();
    }

    private function extraRows()
    {
        return collect($this->extraItems)->map(function ($item) {
            $quantity = max(0, (int) ($item['quantity'] ?? 0));
            $price = (float) ($item['price'] ?? 0);

            return array_merge($item, [
                'quantity' => $quantity,
                'subtotal' => round($quantity * $price, 2),
            ]);
        });
    }

    private function recordDispenseLine(
        StockTransaction $transaction,
        MedicineBatch $batch,
        int $quantity,
        ?int $prescriptionItemId,
        float &$totalAmount,
        array &$medicineNames
    ): void {
        $price = (float) $batch->selling_price;
        $subtotal = round($quantity * $price, 2);
        $totalAmount += $subtotal;
        $medicineNames[] = "{$batch->medicine?->name} x {$quantity}";

        StockTransactionItem::create([
            'transaction_id' => $transaction->id,
            'medicine_batch_id' => $batch->id,
            'prescription_item_id' => $prescriptionItemId,
            'quantity' => $quantity,
            'price' => $price,
            'subtotal' => $subtotal,
        ]);

        PharmacyDispense::create([
            'medicine_batch_id' => $batch->id,
            'prescription_item_id' => $prescriptionItemId,
            'type' => 'dispense',
            'quantity' => $quantity,
            'reference' => $transaction->id,
            'created_by' => auth()->id(),
        ]);

        $batch->decrement('quantity_remaining', $quantity);
    }

    private function batchPricing(int $medicineId, int $quantity): array
    {
        if ($quantity < 1) {
            return ['unit_price' => 0.0, 'amount' => 0.0];
        }

        $remaining = $quantity;
        $amount = 0.0;
        $firstPrice = 0.0;

        $batches = MedicineBatch::where('medicine_id', $medicineId)
            ->where('quantity_remaining', '>', 0)
            ->whereDate('expiry_date', '>=', today())
            ->orderBy('expiry_date')
            ->get();

        foreach ($batches as $batch) {
            if ($remaining <= 0) {
                break;
            }

            $take = min($remaining, (int) $batch->quantity_remaining);
            $price = (float) $batch->selling_price;
            $firstPrice = $firstPrice ?: $price;
            $amount += $take * $price;
            $remaining -= $take;
        }

        return [
            'unit_price' => $quantity > 0 ? round($amount / $quantity, 2) : $firstPrice,
            'amount' => round($amount, 2),
        ];
    }

    private function unavailableRows()
    {
        return $this->rows()
            ->filter(fn ($row) => $row['available'] <= 0 || $row['shortage'] > 0 || $row['status'] !== 'Started')
            ->values();
    }

    private function selectedTotal(): float
    {
        return $this->rows()
            ->filter(fn ($row) => $row['selected'])
            ->sum(fn ($row) => (float) $row['amount'])
            + $this->extraRows()->sum(fn ($row) => (float) $row['subtotal']);
    }

    private function suggestedQuantity(PrescriptionItem $item): int
    {
        $duration = max(1, (int) preg_replace('/[^0-9]/', '', (string) $item->duration));
        $period = strtolower((string) $item->period);

        if (preg_match('/(\d+)\s*hour/', $period, $match)) {
            $hours = max(1, (int) $match[1]);
            return max(1, (int) ceil((24 / $hours) * $duration));
        }

        if (preg_match('/(\d+)\s*daily/', $period, $match)) {
            return max(1, (int) $match[1] * $duration);
        }

        if (str_contains($period, 'daily')) {
            return $duration;
        }

        if (preg_match('/(\d+)\s*weekly/', $period, $match)) {
            return max(1, (int) ceil(((int) $match[1] * $duration) / 7));
        }

        return $duration;
    }

    private function receiptTransaction(): ?StockTransaction
    {
        return $this->receiptTransactionId
            ? StockTransaction::with(['stockTransactionItems.medicineBatch.medicine', 'stockTransactionItems.prescriptionItem.route', 'bill', 'payment.paymentMethod', 'createdBy'])->find($this->receiptTransactionId)
            : null;
    }

    private function isPaid(): bool
    {
        return in_array((string) $this->prescription->status, ['paid', 'dispensed'], true);
    }

    private function feedback(string $message, string $type = 'success'): void
    {
        $this->dispatch('toast', message: $message, type: $type);
    }
}

