<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderPayment extends Model
{
    protected $table = 'order_payments';

    protected $fillable = [
        'orders_id', 'provider', 'external_payment_id', 'rrn', 'int_ref', 'amount_bani', 'currency',
        'provider_status', 'approval_code', 'card_masked', 'lang', 'signature_verified', 'raw_callback_payload',
        'confirmed_at', 'capture_requested_at', 'authorized_at', 'onec_payment_requested_at', 'hold_released_at',
    ];

    protected $casts = [
        'signature_verified' => 'boolean',
        'raw_callback_payload' => 'array',
        'confirmed_at' => 'datetime',
        'capture_requested_at' => 'datetime',
        'authorized_at' => 'datetime',
        'onec_payment_requested_at' => 'datetime',
        'hold_released_at' => 'datetime',
    ];

    public function order()
    {
        return $this->belongsTo(Orders::class, 'orders_id', 'id');
    }
}
