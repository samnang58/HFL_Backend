<?php

namespace App\Models;

class TelegramNotificationLog extends BaseModel
{
    protected $table = 'telegram_notification_logs';

    protected $fillable = [
        'package_id',
        'customer_id',
        'old_status',
        'new_status',
        'event_key',
        'status',
        'attempts',
        'error',
        'sent_at',
        'meta',
    ];

    protected $casts = [
        'attempts' => 'integer',
        'sent_at' => 'datetime',
        'meta' => 'array',
    ];
}
