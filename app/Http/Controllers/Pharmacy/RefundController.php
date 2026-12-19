<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Models\Bill;
use App\Models\MedicineBatch;
use App\Models\PharmacyDispense;
use App\Models\PharmacyRefund;
use App\Models\PharmacyRefundItem;
use App\Models\StockTransactionItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RefundController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'bill_number' => ['nullable', 'string', 'max:100'],
        ]);
        $billNumber = trim($validated['bill_number'] ?? '');
        $bill = null;

        if ($billNumber !== '') {
            $bill = Bill::where('bill_number', $billNumber)
                ->whereHas('stockTransactions', fn ($query) => $query
                    ->where('type', 'dispense')
                    ->whereHas('payment', fn ($paymentQuery) => $paymentQuery->where('status', 'completed')))
                ->first();

            if ($bill) {
                $bill->load([
                    'stockTransactions' => fn ($query) => $query
                        ->where('type', 'dispense')
                        ->with([
                            'payment',
                            'stockTransactionItems.medicineBatch.medicine',
                            'stockTransactionItems.refundItems',
                        ]),
                    'pharmacyRefunds.items.stockTransactionItem.medicineBatch.medicine',
                    'pharmacyRefunds.refundedBy',
                ]);
            }
        }

        $refunds = PharmacyRefund::with([
            'bill',
            'refundedBy',
            'items.stockTransactionItem.medicineBatch.medicine',
        ])->latest('refunded_at')->paginate(15);

        return view('pharmacy.refunds.index', compact('bill', 'billNumber', 'refunds'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'bill_id' => ['required', 'integer', 'exists:bills,id'],
            'items' => ['required', 'array', 'min:1'],
            'items.*' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $quantities = collect($validated['items'])
            ->mapWithKeys(fn ($quantity, $itemId) => [(int) $itemId => (int) $quantity])
            ->filter(fn ($quantity) => $quantity > 0);

        if ($quantities->isEmpty()) {
            throw ValidationException::withMessages([
                'items' => 'Enter a return quantity for at least one medicine.',
            ]);
        }

        $refund = DB::transaction(function () use ($validated, $quantities, $request) {
            $bill = Bill::whereKey($validated['bill_id'])->lockForUpdate()->firstOrFail();
            $items = StockTransactionItem::with(['transaction.payment'])
                ->whereIn('id', $quantities->keys())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($items->count() !== $quantities->count()) {
                throw ValidationException::withMessages([
                    'items' => 'One or more selected medicines are no longer available for refund.',
                ]);
            }

            $refundLines = [];
            $refundAmount = 0;

            foreach ($items as $item) {
                $transaction = $item->transaction;

                if (
                    ! $transaction
                    || (int) $transaction->bill_id !== (int) $bill->id
                    || $transaction->type !== 'dispense'
                    || $transaction->payment?->status !== 'completed'
                ) {
                    throw ValidationException::withMessages([
                        'items' => 'Refunds can only be made against medicines from a paid pharmacy bill.',
                    ]);
                }

                $alreadyRefunded = (int) PharmacyRefundItem::where('stock_transaction_item_id', $item->id)
                    ->sum('quantity');
                $availableQuantity = (int) $item->quantity - $alreadyRefunded;
                $refundQuantity = (int) $quantities->get($item->id);

                if ($refundQuantity > $availableQuantity) {
                    throw ValidationException::withMessages([
                        "items.{$item->id}" => "Only {$availableQuantity} unit(s) remain refundable for this medicine.",
                    ]);
                }

                if (! $item->medicine_batch_id) {
                    throw ValidationException::withMessages([
                        'items' => 'A selected medicine is missing its original stock batch.',
                    ]);
                }

                $unitPrice = (float) $item->price;
                $subtotal = round($unitPrice * $refundQuantity, 2);
                $refundAmount += $subtotal;
                $refundLines[] = [
                    'item' => $item,
                    'quantity' => $refundQuantity,
                    'unit_price' => $unitPrice,
                    'subtotal' => $subtotal,
                ];
            }

            $refund = PharmacyRefund::create([
                'bill_id' => $bill->id,
                'refunded_by' => $request->user()->id,
                'amount' => round($refundAmount, 2),
                'reason' => $validated['reason'],
                'refunded_at' => now(),
            ]);
            $refund->update([
                'refund_number' => 'PR' . now()->format('ymd') . str_pad((string) $refund->id, 6, '0', STR_PAD_LEFT),
            ]);

            foreach ($refundLines as $line) {
                $item = $line['item'];
                $quantity = $line['quantity'];
                $batch = MedicineBatch::whereKey($item->medicine_batch_id)->lockForUpdate()->firstOrFail();

                PharmacyRefundItem::create([
                    'pharmacy_refund_id' => $refund->id,
                    'stock_transaction_item_id' => $item->id,
                    'quantity' => $quantity,
                    'unit_price' => $line['unit_price'],
                    'subtotal' => $line['subtotal'],
                ]);

                $batch->increment('quantity_remaining', $quantity);

                PharmacyDispense::create([
                    'medicine_batch_id' => $batch->id,
                    'type' => 'return',
                    'quantity' => $quantity,
                    'reference' => $refund->refund_number,
                    'created_by' => $request->user()->id,
                ]);
            }

            return $refund;
        });

        return redirect()
            ->route('pharmacy.refunds.index', ['bill_number' => $refund->bill->bill_number])
            ->with('success', "Refund {$refund->refund_number} recorded for " . number_format((float) $refund->amount, 2) . '.');
    }
}
