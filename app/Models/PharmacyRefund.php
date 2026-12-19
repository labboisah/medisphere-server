<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PharmacyRefund extends Model
{
    protected $fillable = [
        'refund_number',
        'bill_id',
        'refunded_by',
        'amount',
        'reason',
        'refunded_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'refunded_at' => 'datetime',
    ];

    public function bill()
    {
        return $this->belongsTo(Bill::class);
    }

    public function refundedBy()
    {
        return $this->belongsTo(User::class, 'refunded_by');
    }

    public function items()
    {
        return $this->hasMany(PharmacyRefundItem::class);
    }
}
