<?php

namespace App\Models;

use App\Models\Traits\EnforcesMonthlyUsageLimit;
use Illuminate\Database\Eloquent\Model;

class StockTransaction extends Model
{
    use EnforcesMonthlyUsageLimit;

    protected $guarded = [];

    protected function monthlyQuotaGrantKey(): ?string
    {
        return $this->type === 'dispense' ? 'medisphere.limit.monthly_dispense_transactions' : null;
    }

    function stockTransactionItems() {
        return $this->hasMany(StockTransactionItem::class, 'transaction_id');
    }

    public function serviceItems() {
        return $this->hasMany(PharmacyServiceItem::class, 'transaction_id');
    }

    public function createdBy() {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function bill() {
        return $this->belongsTo(Bill::class);
    }

    public function payment() {
        return $this->belongsTo(Payment::class);
    }

    public function purchasePayments()
    {
        return $this->hasMany(StockPurchasePayment::class);
    }
}
