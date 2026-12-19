@extends('layouts.modern')

@section('title', 'Pharmacy Refunds')

@section('content')
    <x-ui.page title="Pharmacy Refunds" subtitle="Search a paid pharmacy bill and record returned medicine quantities.">
        <x-slot:actions><a href="{{ route('pharmacy.finance.bills') }}" class="mf-focus inline-flex items-center justify-center gap-2 rounded-md border border-med-line bg-white px-3 py-2 text-sm font-semibold text-med-ink shadow-sm transition hover:bg-med-canvas">Pharmacy Bills</a></x-slot:actions>
        @if(session('success'))<div class="rounded-md border border-green-200 bg-green-50 p-3 text-sm text-green-800">{{ session('success') }}</div>@endif
        @if($errors->any())<div class="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ $errors->first() }}</div>@endif

        <form method="GET" action="{{ route('pharmacy.refunds.index') }}">
            <x-ui.card title="Find a Pharmacy Bill">
                <div class="grid gap-3 md:grid-cols-[1fr_auto] md:items-end">
                    <x-ui.input label="Bill number" name="bill_number" value="{{ $billNumber }}" required />
                    <x-ui.button type="submit"><i class="bi bi-search"></i>Find bill</x-ui.button>
                </div>
            </x-ui.card>
        </form>

        @if($billNumber !== '' && ! $bill)
            <div class="rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">No bill was found with number {{ $billNumber }}.</div>
        @endif

        @if($bill)
            @php
                $paidTransactions = $bill->stockTransactions->filter(fn ($transaction) => $transaction->payment?->status === 'completed');
                $totalCollected = (float) $paidTransactions->sum(fn ($transaction) => (float) $transaction->payment->amount);
                $totalRefunded = (float) $bill->pharmacyRefunds->sum('amount');
                $hasRefundableItems = $paidTransactions->contains(fn ($transaction) => $transaction->stockTransactionItems->contains(
                    fn ($item) => (int) $item->quantity > (int) $item->refundItems->sum('quantity')
                ));
            @endphp

            <x-ui.card title="Bill {{ $bill->bill_number }}" subtitle="Original pharmacy bill and payment records are preserved.">
                <div class="mb-5 grid gap-3 md:grid-cols-3">
                    <div><p class="text-sm text-med-muted">Original bill amount</p><p class="font-semibold text-med-ink">&#8358;{{ number_format((float) $bill->due_amount, 2) }}</p></div>
                    <div><p class="text-sm text-med-muted">Originally collected</p><p class="font-semibold text-med-ink">&#8358;{{ number_format($totalCollected, 2) }}</p></div>
                    <div><p class="text-sm text-med-muted">Refunded / net collected</p><p class="font-semibold text-med-ink">&#8358;{{ number_format($totalRefunded, 2) }} / &#8358;{{ number_format($totalCollected - $totalRefunded, 2) }}</p></div>
                </div>

                @if($hasRefundableItems)
                    <form method="POST" action="{{ route('pharmacy.refunds.store', ['bill_number' => $bill->bill_number]) }}">
                        @csrf
                        <input type="hidden" name="bill_id" value="{{ $bill->id }}">
                        <x-ui.table class="mb-5 shadow-none">
                            <thead class="bg-med-canvas text-left text-xs font-semibold uppercase text-med-muted"><tr><th class="px-3 py-2">Medicine</th><th class="px-3 py-2">Batch</th><th class="px-3 py-2 text-right">Sold</th><th class="px-3 py-2 text-right">Refunded</th><th class="px-3 py-2 text-right">Unit price</th><th class="px-3 py-2">Return quantity</th></tr></thead>
                            <tbody class="divide-y divide-med-line bg-white">
                                @foreach($paidTransactions as $transaction)
                                    @foreach($transaction->stockTransactionItems as $item)
                                        @php
                                            $alreadyRefunded = (int) $item->refundItems->sum('quantity');
                                            $remaining = max(0, (int) $item->quantity - $alreadyRefunded);
                                        @endphp
                                        @if($remaining > 0)
                                            <tr>
                                                <td class="px-3 py-3 font-medium text-med-ink">{{ $item->medicineBatch?->medicine?->name ?? 'Unknown medicine' }}</td>
                                                <td class="px-3 py-3 text-med-muted">{{ $item->medicineBatch?->batch_number ?? 'N/A' }}</td>
                                                <td class="px-3 py-3 text-right">{{ $item->quantity }}</td>
                                                <td class="px-3 py-3 text-right">{{ $alreadyRefunded }}</td>
                                                <td class="px-3 py-3 text-right">&#8358;{{ number_format((float) $item->price, 2) }}</td>
                                                <td class="px-3 py-3">
                                                    <x-ui.input class="refund-quantity" type="number" name="items[{{ $item->id }}]" value="{{ old('items.' . $item->id, 0) }}" min="0" max="{{ $remaining }}" step="1" data-price="{{ $item->price }}" />
                                                    @error('items.' . $item->id)<div class="mt-1 text-xs text-med-danger">{{ $message }}</div>@enderror
                                                </td>
                                            </tr>
                                        @endif
                                    @endforeach
                                @endforeach
                            </tbody>
                        </x-ui.table>

                        <div class="grid gap-4 md:grid-cols-[1fr_auto] md:items-end">
                            <x-ui.input label="Refund reason" name="reason" value="{{ old('reason') }}" required maxlength="1000" />
                            <div>
                                <p class="mb-2 text-sm text-med-muted">Estimated refund: <strong class="text-med-ink">&#8358;<span id="refund-estimate">0.00</span></strong></p>
                                <button type="button" class="mf-focus mb-2 inline-flex items-center rounded-md border border-med-line bg-white px-3 py-2 text-sm font-medium text-med-ink hover:bg-med-canvas" id="refund-all">Select all remaining medicines</button>
                                <br>
                                <x-ui.button type="submit" class="bg-red-600 hover:bg-red-700"><i class="bi bi-arrow-return-left"></i>Record refund and restock</x-ui.button>
                            </div>
                        </div>
                    </form>
                @else
                    <x-ui.empty-state title="No Refundable Medicines" :message="$paidTransactions->isEmpty() ? 'This bill has no completed pharmacy payment and cannot be refunded here.' : 'All medicine quantities on this bill have already been refunded.'" />
                @endif
            </x-ui.card>

            @if($bill->pharmacyRefunds->isNotEmpty())
                <x-ui.card title="Refund History for {{ $bill->bill_number }}">
                    <x-ui.table class="shadow-none">
                        <thead class="bg-med-canvas text-left text-xs font-semibold uppercase text-med-muted"><tr><th class="px-3 py-2">Refund</th><th class="px-3 py-2">Date</th><th class="px-3 py-2">Returned items</th><th class="px-3 py-2">Reason</th><th class="px-3 py-2">Processed by</th><th class="px-3 py-2 text-right">Amount</th></tr></thead>
                        <tbody class="divide-y divide-med-line bg-white">
                            @foreach($bill->pharmacyRefunds->sortByDesc('refunded_at') as $refund)
                                <tr>
                                    <td class="px-3 py-3 font-semibold text-med-ink">{{ $refund->refund_number }}</td>
                                    <td class="px-3 py-3 text-med-muted">{{ $refund->refunded_at?->format('M d, Y h:i A') }}</td>
                                    <td class="px-3 py-3">@foreach($refund->items as $refundItem)<div>{{ $refundItem->stockTransactionItem?->medicineBatch?->medicine?->name ?? 'Medicine' }} x {{ $refundItem->quantity }}</div>@endforeach</td>
                                    <td class="px-3 py-3 text-med-muted">{{ $refund->reason }}</td>
                                    <td class="px-3 py-3 text-med-muted">{{ $refund->refundedBy?->name ?? 'System' }}</td>
                                    <td class="px-3 py-3 text-right font-semibold text-med-ink">&#8358;{{ number_format((float) $refund->amount, 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </x-ui.table>
                </x-ui.card>
            @endif
        @endif

        <x-ui.card title="Recent Refunds">
            <x-ui.table class="shadow-none">
                <thead class="bg-med-canvas text-left text-xs font-semibold uppercase text-med-muted"><tr><th class="px-3 py-2">Refund</th><th class="px-3 py-2">Bill</th><th class="px-3 py-2">Date</th><th class="px-3 py-2">Returned items</th><th class="px-3 py-2">Processed by</th><th class="px-3 py-2 text-right">Amount</th></tr></thead>
                <tbody class="divide-y divide-med-line bg-white">
                    @forelse($refunds as $refund)
                        <tr>
                            <td class="px-3 py-3 font-semibold text-med-ink">{{ $refund->refund_number }}</td>
                            <td class="px-3 py-3"><a class="text-med-primary hover:underline" href="{{ route('pharmacy.refunds.index', ['bill_number' => $refund->bill?->bill_number]) }}">{{ $refund->bill?->bill_number ?? 'N/A' }}</a></td>
                            <td class="px-3 py-3 text-med-muted">{{ $refund->refunded_at?->format('M d, Y h:i A') }}</td>
                            <td class="px-3 py-3">@foreach($refund->items as $refundItem)<div>{{ $refundItem->stockTransactionItem?->medicineBatch?->medicine?->name ?? 'Medicine' }} x {{ $refundItem->quantity }}</div>@endforeach</td>
                            <td class="px-3 py-3 text-med-muted">{{ $refund->refundedBy?->name ?? 'System' }}</td>
                            <td class="px-3 py-3 text-right font-semibold text-med-ink">&#8358;{{ number_format((float) $refund->amount, 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-3 py-6"><x-ui.empty-state title="No Refunds Recorded" /></td></tr>
                    @endforelse
                </tbody>
            </x-ui.table>
            @if($refunds->hasPages())<div class="mt-4">{{ $refunds->links() }}</div>@endif
        </x-ui.card>
    </x-ui.page>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            var fields = document.querySelectorAll('.refund-quantity');
            var output = document.getElementById('refund-estimate');

            if (!output) {
                return;
            }

            function updateEstimate() {
                var total = 0;
                fields.forEach(function (field) {
                    var quantity = Math.min(parseInt(field.value, 10) || 0, parseInt(field.max, 10) || 0);
                    total += quantity * (parseFloat(field.dataset.price) || 0);
                });
                output.textContent = total.toFixed(2);
            }

            fields.forEach(function (field) {
                field.addEventListener('input', updateEstimate);
            });
            var selectAll = document.getElementById('refund-all');
            if (selectAll) {
                selectAll.addEventListener('click', function () {
                    fields.forEach(function (field) {
                        field.value = field.max;
                    });
                    updateEstimate();
                });
            }
            updateEstimate();
        });
    </script>
@endsection
