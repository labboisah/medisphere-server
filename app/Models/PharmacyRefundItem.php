<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PharmacyRefundItem extends Model
{
    protected $fillable = [
        'pharmacy_refund_id',
        'stock_transaction_item_id',
        'quantity',
        'unit_price',
        'subtotal',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'unit_price' => 'decimal:2',
        'subtotal' => 'decimal:2',
    ];

    public function refund()
    {
        return $this->belongsTo(PharmacyRefund::class, 'pharmacy_refund_id');
    }

    public function stockTransactionItem()
    {
        return $this->belongsTo(StockTransactionItem::class);
    }
}
