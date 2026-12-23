<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TelegramCustomerLink extends Model
{
    protected $fillable = [
        'customer_id',
        'verified_customer_id',
        'chat_id',
        'telegram_user_id',
        'telegram_username',
        'linked_at',
    ];

    protected $casts = [
        'linked_at' => 'datetime',
    ];
}
