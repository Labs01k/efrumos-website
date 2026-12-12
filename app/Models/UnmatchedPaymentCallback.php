<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UnmatchedPaymentCallback extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'provider',
        'order_id_raw',
        'payload',
        'ip',
    ];

    protected $casts = [
        'payload' => 'array',
        'created_at' => 'datetime',
    ];
}
