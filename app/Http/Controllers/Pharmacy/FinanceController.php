<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use App\Models\Payment;
use App\Models\PharmacyRefund;
use App\Models\StockTransaction;

class FinanceController extends Controller
{
    public function bills()
    {
        $transactions = StockTransaction::with(['bill', 'payment.paymentMethod', 'stockTransactionItems.medicineBatch.medicine', 'stockTransactionItems.refundItems', 'serviceItems', 'createdBy'])
            ->whereNotNull('bill_id')
            ->latest()
            ->paginate(25);

        return view('pharmacy.finance.bills', compact('transactions'));
    }

    public function payments()
    {
        $transactions = StockTransaction::with(['bill', 'payment.paymentMethod', 'stockTransactionItems.medicineBatch.medicine', 'stockTransactionItems.refundItems', 'serviceItems', 'createdBy'])
            ->whereNotNull('payment_id')
            ->latest()
            ->paginate(25);

        return view('pharmacy.finance.payments', compact('transactions'));
    }

    public function receipt(Payment $payment)
    {
        $transaction = StockTransaction::with(['stockTransactionItems.medicineBatch.medicine', 'stockTransactionItems.refundItems', 'serviceItems', 'bill', 'payment.paymentMethod', 'createdBy'])
            ->where('payment_id', $payment->id)
            ->firstOrFail();

        $payment->load(['paymentMethod', 'recordedBy']);

        return view('pharmacy.finance.receipt', compact('payment', 'transaction'));
    }

    public function report(Request $request)
    {
        $data = $this->reportData($request);

        return view('pharmacy.finance.report', $data);
    }

    public function downloadReport(Request $request)
    {
        $data = $this->reportData($request);
        $data['hospital'] = [
            'name' => strtoupper(config('app.title', config('app.name', 'FAYHOS'))),
            'address' => strtoupper(config('app.address', '')),
            'logo' => public_path('images/logo.png'),
        ];
        $data['generatedBy'] = $request->user();

        $pdf = Pdf::loadView('pharmacy.finance.report-pdf', $data)
            ->setPaper('a4', 'landscape');

        return $pdf->download('pharmacy-financial-report-' . now()->format('Y-m-d') . '.pdf');
    }

    private function reportData(Request $request): array
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $from = $validated['from'] ?? today()->startOfMonth()->toDateString();
        $to = $validated['to'] ?? today()->toDateString();

        $transactions = StockTransaction::with(['bill', 'payment.paymentMethod', 'stockTransactionItems.medicineBatch.medicine', 'serviceItems', 'createdBy'])
            ->whereNotNull('bill_id')
            ->whereNotNull('payment_id')
            ->whereDate('created_at', '>=', $from)
            ->whereDate('created_at', '<=', $to)
            ->latest()
            ->get();

        $refunds = PharmacyRefund::with([
            'bill',
            'refundedBy',
            'items.stockTransactionItem.medicineBatch.medicine',
        ])
            ->whereDate('refunded_at', '>=', $from)
            ->whereDate('refunded_at', '<=', $to)
            ->latest('refunded_at')
            ->get();

        $transactionRows = $transactions->map(function (StockTransaction $transaction) {
            $revenue = (float) ($transaction->payment?->amount ?? $transaction->total_amount);
            $cost = (float) $transaction->stockTransactionItems->sum(
                fn ($item) => (int) $item->quantity * (float) ($item->medicineBatch?->purchase_price ?? 0)
            );

            return [
                'transaction' => $transaction,
                'revenue' => $revenue,
                'cost' => $cost,
                'profit' => $revenue - $cost,
            ];
        });

        $refundRows = $refunds->map(function (PharmacyRefund $refund) {
            $costRecovery = (float) $refund->items->sum(
                fn ($item) => (int) $item->quantity * (float) ($item->stockTransactionItem?->medicineBatch?->purchase_price ?? 0)
            );

            return [
                'refund' => $refund,
                'cost_recovery' => $costRecovery,
                'profit_impact' => $costRecovery - (float) $refund->amount,
            ];
        });

        $refundTotal = (float) $refundRows->sum(fn ($row) => (float) $row['refund']->amount);
        $refundCostRecovery = (float) $refundRows->sum('cost_recovery');
        $grossCost = (float) $transactionRows->sum('cost');

        $summary = [
            'transactions' => $transactions->count(),
            'bills' => (float) $transactions->sum(fn ($transaction) => $transaction->bill?->due_amount ?? 0),
            'payments' => (float) $transactionRows->sum('revenue'),
            'refunds' => $refundTotal,
            'net_payments' => (float) $transactionRows->sum('revenue') - $refundTotal,
            'cost' => $grossCost - $refundCostRecovery,
            'profit' => (float) $transactionRows->sum('revenue') - $refundTotal - $grossCost + $refundCostRecovery,
            'items' => (int) $transactions->flatMap->stockTransactionItems->sum('quantity'),
        ];

        $chartTotals = [
            ['label' => 'Net Revenue', 'value' => $summary['net_payments'], 'color' => '#198754'],
            ['label' => 'Cost', 'value' => $summary['cost'], 'color' => '#dc3545'],
            ['label' => 'Profit', 'value' => $summary['profit'], 'color' => '#0d6efd'],
        ];

        $dailyProfitValues = [];
        foreach ($transactionRows as $row) {
            $date = $row['transaction']->created_at?->format('Y-m-d') ?? 'Unknown';
            $dailyProfitValues[$date] = ($dailyProfitValues[$date] ?? 0) + $row['profit'];
        }
        foreach ($refundRows as $row) {
            $date = $row['refund']->refunded_at?->format('Y-m-d') ?? 'Unknown';
            $dailyProfitValues[$date] = ($dailyProfitValues[$date] ?? 0) + $row['profit_impact'];
        }

        ksort($dailyProfitValues);
        $dailyProfit = collect($dailyProfitValues)
            ->map(fn ($value, $date) => [
                'label' => $date === 'Unknown' ? $date : Carbon::parse($date)->format('M d'),
                'value' => (float) $value,
            ])
            ->values();

        $medicineTotals = [];
        foreach ($transactions as $transaction) {
            foreach ($transaction->stockTransactionItems as $item) {
                $name = $item->medicineBatch?->medicine?->name ?? 'N/A';
                $medicineTotals[$name] ??= ['quantity' => 0, 'revenue' => 0.0, 'cost' => 0.0];
                $medicineTotals[$name]['quantity'] += (int) $item->quantity;
                $medicineTotals[$name]['revenue'] += (float) $item->subtotal;
                $medicineTotals[$name]['cost'] += (int) $item->quantity * (float) ($item->medicineBatch?->purchase_price ?? 0);
            }
        }
        foreach ($refundRows as $row) {
            foreach ($row['refund']->items as $item) {
                $name = $item->stockTransactionItem?->medicineBatch?->medicine?->name ?? 'N/A';
                $medicineTotals[$name] ??= ['quantity' => 0, 'revenue' => 0.0, 'cost' => 0.0];
                $medicineTotals[$name]['quantity'] -= (int) $item->quantity;
                $medicineTotals[$name]['revenue'] -= (float) $item->subtotal;
                $medicineTotals[$name]['cost'] -= (int) $item->quantity * (float) ($item->stockTransactionItem?->medicineBatch?->purchase_price ?? 0);
            }
        }

        $topMedicines = collect($medicineTotals)
            ->map(fn ($totals, $name) => [
                'name' => $name,
                'quantity' => (int) $totals['quantity'],
                'revenue' => (float) $totals['revenue'],
                'cost' => (float) $totals['cost'],
                'profit' => (float) $totals['revenue'] - (float) $totals['cost'],
            ])
            ->sortByDesc('profit')
            ->take(8)
            ->values();

        return compact('transactions', 'transactionRows', 'refunds', 'refundRows', 'summary', 'chartTotals', 'dailyProfit', 'topMedicines', 'from', 'to');
    }
}
