<?php

namespace App\Models;

class CustomerSyncLog extends BaseModel
{
    protected $table = 'customer_sync_logs';

    protected $casts = [
        'attempts' => 'integer',
        'last_attempt_at' => 'datetime',
        'synced_at' => 'datetime',
    ];
}
