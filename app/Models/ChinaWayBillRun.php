<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class ChinaWayBillRun extends Model
{
    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    public const COMPLETED = 'completed';
    public const PARTIAL = 'partial';
    public const FAILED = 'failed';

    public const ACTIVE_SLOT = 'waybill';

    public const TERMINAL_STATUSES = [
        self::COMPLETED,
        self::PARTIAL,
        self::FAILED,
    ];

    protected $table = 'china_waybill_runs';

    public $incrementing = false;

    protected $keyType = 'string';

    // Lifecycle changes must use trusted application code.
    protected $guarded = ['*'];

    protected $attributes = [
        'status' => self::QUEUED,
        'active_slot' => self::ACTIVE_SLOT,
    ];

    protected $casts = [
        'requested_by' => 'integer',
        'filters' => 'array',
        'result' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    protected $hidden = [
        'active_slot',
        'filters',
        'requested_by',
    ];

    public function isTerminal(): bool
    {
        return in_array(
            $this->status,
            self::TERMINAL_STATUSES,
            true
        );
    }
}
