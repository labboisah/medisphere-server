<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\MedicineBatch;
use App\Models\Payment;
use App\Models\SalaryPayment;
use App\Models\StockTransaction;
use App\Models\StockTransactionItem;
use App\Models\StockPurchasePayment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class PharmacyBusinessSyncPublisher
{
    public function __construct(private readonly BusinessSyncOutbox $outbox) {}

    public function publishChanged(): int
    {
        $currency = config('business_sync.currency');
        if (! is_string($currency) || ! preg_match('/\A[A-Z]{3}\z/', $currency)) {
            throw new RuntimeException('Set MEDISPHERE_CURRENCY to a valid ISO 4217 code before publishing business data.');
        }

        DB::table('business_sync_scan_state')->insertOrIgnore(['id' => 1, 'last_scanned_at' => null]);
        $lastScan = DB::table('business_sync_scan_state')->where('id', 1)->value('last_scanned_at');
        $from = $lastScan ? Carbon::parse($lastScan)->subMinutes(10) : null;
        $published = 0;

        $this->changed(Bill::withTrashed(), $from, function (Bill $bill) use ($currency, &$published): void {
            $published += (int) $this->outbox->publish('bill', (string) $bill->id, $this->financialRecord(
                'bill', (string) $bill->id, 'billed_revenue', $bill->issued_date, $bill->amount, $currency,
                $bill->status, null, (string) ($bill->department_id ?? ''), $bill->trashed(), $bill->updated_at,
            ), $this->utc($bill->updated_at));
        });

        $this->changed(Payment::withTrashed(), $from, function (Payment $payment) use ($currency, &$published): void {
            $published += (int) $this->outbox->publish('payment', (string) $payment->id, $this->financialRecord(
                'payment', (string) $payment->id, 'collection', $payment->payment_date, $payment->amount, $currency,
                $payment->status, null, null, $payment->trashed(), $payment->updated_at,
            ), $this->utc($payment->updated_at));
        });

        $this->changed(Expense::withTrashed()->with(['category', 'department']), $from, function (Expense $expense) use ($currency, &$published): void {
            $published += (int) $this->outbox->publish('expense', (string) $expense->id, $this->financialRecord(
                'expense', (string) $expense->id, 'expense_recorded', $expense->expense_date, $expense->amount, $currency,
                $expense->trashed() ? 'voided' : 'recorded', $expense->category?->name, $expense->department?->name,
                $expense->trashed(), $expense->updated_at,
            ), $this->utc($expense->updated_at));
        });

        $this->changed(ExpensePayment::query(), $from, function (ExpensePayment $payment) use ($currency, &$published): void {
            $published += (int) $this->outbox->publish('expense_payment', (string) $payment->id, $this->financialRecord(
                'expense_payment', (string) $payment->id, 'expense_paid', $payment->payment_date, $payment->amount,
                $currency, $payment->status, null, null, false, $payment->updated_at,
            ), $this->utc($payment->updated_at));
        });

        $this->changed(SalaryPayment::query(), $from, function (SalaryPayment $payment) use ($currency, &$published): void {
            $date = Carbon::parse($payment->salary_month)->toDateString();
            $recorded = $this->financialRecord(
                'salary_recorded', (string) $payment->id, 'expense_recorded', $date, $payment->amount,
                $currency, 'recorded', 'Payroll', null, false, $payment->updated_at,
            );
            $paid = $this->financialRecord(
                'salary_paid', (string) $payment->id, 'expense_paid', $date, $payment->amount,
                $currency, 'completed', 'Payroll', null, false, $payment->updated_at,
            );
            $published += (int) $this->outbox->publish('salary_recorded', (string) $payment->id, $recorded, $this->utc($payment->updated_at));
            $published += (int) $this->outbox->publish('salary_paid', (string) $payment->id, $paid, $this->utc($payment->updated_at));
        });

        $this->changed(DB::table('revenues'), $from, function (object $revenue) use ($currency, &$published): void {
            $payload = $this->financialRecord(
                'revenue', (string) $revenue->id, 'other_revenue', $revenue->revenue_date,
                $revenue->amount, $currency, 'recorded', null, null, false, $revenue->updated_at,
            );
            $published += (int) $this->outbox->publish('revenue', (string) $revenue->id, $payload, $this->utc($revenue->updated_at));
        });

        $this->changed(StockTransaction::query(), $from, function (StockTransaction $transaction) use ($currency, &$published): void {
            if ($transaction->type !== 'purchase') {
                return;
            }
            $published += (int) $this->outbox->publish('stock_transaction', (string) $transaction->id, $this->financialRecord(
                'stock_transaction', (string) $transaction->id, 'stock_purchase', $transaction->created_at,
                $transaction->total_amount, $currency, 'recorded', null, null, false, $transaction->updated_at,
            ), $this->utc($transaction->updated_at));
        });

        $this->changed(StockPurchasePayment::query(), $from, function (StockPurchasePayment $payment) use ($currency, &$published): void {
            $published += (int) $this->outbox->publish('stock_purchase_payment', (string) $payment->id, $this->financialRecord(
                'stock_purchase_payment', (string) $payment->id, 'stock_purchase_paid', $payment->payment_date,
                $payment->amount, $currency, $payment->status, null, null, false, $payment->updated_at,
            ), $this->utc($payment->updated_at));
        });

        $stockItems = StockTransactionItem::with(['transaction', 'medicineBatch']);
        if ($from) {
            $stockItems->where(function ($query) use ($from): void {
                $query->where('updated_at', '>=', $from)
                    ->orWhereHas('medicineBatch', fn ($batchQuery) => $batchQuery->where('updated_at', '>=', $from));
            });
        }
        $stockItems->orderBy('id')->chunkById(250, function ($items) use ($currency, &$published): void {
            foreach ($items as $item) {
                if ($item->transaction?->type !== 'dispense' || ! $item->medicineBatch) {
                    continue;
                }
                $cost = $this->multiplyMoney((string) $item->medicineBatch->purchase_price, (int) $item->quantity);
                $sourceUpdatedAt = Carbon::parse($item->updated_at)->greaterThan(Carbon::parse($item->medicineBatch->updated_at))
                    ? $item->updated_at
                    : $item->medicineBatch->updated_at;
                $published += (int) $this->outbox->publish('stock_item', (string) $item->id, $this->financialRecord(
                    'stock_item', (string) $item->id, 'cost_of_goods_sold', $item->created_at, $cost, $currency,
                    'completed', null, null, false, $sourceUpdatedAt,
                ), $this->utc($sourceUpdatedAt));
            }
        });

        $alertCutoff = today()->addDays(90)->toDateString();
        $batches = MedicineBatch::with('medicine')->where(function ($query) use ($alertCutoff): void {
            $query->whereDate('expiry_date', '<=', $alertCutoff)
                ->orWhereIn('id', DB::table('business_sync_source_states')
                    ->select('source_id')->where('source_type', 'medicine_batch'));
        });
        $this->changed($batches, null, function (MedicineBatch $batch) use (&$published): void {
            $expiry = Carbon::parse($batch->expiry_date)->toDateString();
            $active = (int) $batch->quantity_remaining > 0 && $expiry <= today()->addDays(90)->toDateString();
            $payload = [
                'domain' => 'pharmacy',
                'entity' => 'expiry_alert',
                'source_id' => (string) $batch->id,
                'source_updated_at' => $this->utc($batch->updated_at),
                'deleted' => false,
                'medicine_name' => (string) ($batch->medicine?->name ?? 'Unknown medicine'),
                'batch_number' => (string) $batch->batch_number,
                'quantity_remaining' => max(0, (int) $batch->quantity_remaining),
                'expiry_date' => $expiry,
                'active' => $active,
            ];
            $published += (int) $this->outbox->publish('medicine_batch', (string) $batch->id, $payload, $this->utc($batch->updated_at));
        });

        DB::table('business_sync_scan_state')->where('id', 1)->update(['last_scanned_at' => now()]);

        return $published;
    }

    private function changed($query, ?Carbon $from, callable $publish): void
    {
        if ($from) {
            $query->where('updated_at', '>=', $from);
        }
        $query->orderBy('id')->chunkById(250, function ($records) use ($publish): void {
            foreach ($records as $record) {
                $publish($record);
            }
        });
    }

    /** @return array<string, mixed> */
    private function financialRecord(
        string $sourceType,
        string $sourceId,
        string $recordType,
        mixed $businessDate,
        mixed $amount,
        string $currency,
        ?string $status,
        ?string $category,
        ?string $department,
        bool $deleted,
        mixed $sourceUpdatedAt,
    ): array {
        return [
            'domain' => 'pharmacy',
            'entity' => 'financial_record',
            'source_id' => $sourceId,
            'source_updated_at' => $this->utc($sourceUpdatedAt),
            'deleted' => $deleted,
            'source_type' => $sourceType,
            'record_type' => $recordType,
            'business_date' => Carbon::parse($businessDate)->toDateString(),
            'currency' => $currency,
            'amount' => number_format((float) $amount, 2, '.', ''),
            'status' => $status,
            'category' => $category,
            'department' => $department,
        ];
    }

    private function utc(mixed $value): string
    {
        return Carbon::parse($value)->utc()->format('Y-m-d\TH:i:s\Z');
    }

    private function multiplyMoney(string $unitCost, int $quantity): string
    {
        [$whole, $fraction] = array_pad(explode('.', $unitCost, 2), 2, '0');
        $cents = ((int) $whole * 100) + (int) str_pad(substr($fraction, 0, 2), 2, '0');
        $total = $cents * $quantity;

        return intdiv($total, 100).'.'.str_pad((string) ($total % 100), 2, '0', STR_PAD_LEFT);
    }
}
