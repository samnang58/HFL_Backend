<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerSyncLogController extends ApiController
{
    public function index(Request $request)
    {
        $baseQuery = DB::table('customer_sync_logs');

        $summary = [
            'total' => (clone $baseQuery)->count(),
            'pending' => (clone $baseQuery)->where('status', 'pending')->count(),
            'synced' => (clone $baseQuery)->whereIn('status', ['synced', 'success'])->count(),
            'failed' => (clone $baseQuery)->where('status', 'failed')->count(),
        ];

        $query = DB::table('customer_sync_logs')
            ->leftJoin('customers', 'customers.customer_id', '=', 'customer_sync_logs.customer_id')
            ->select([
                'customer_sync_logs.id',
                'customer_sync_logs.customer_id',
                'customers.full_name',
                'customer_sync_logs.status',
                'customer_sync_logs.attempts',
                'customer_sync_logs.last_error',
                'customer_sync_logs.last_attempt_at',
                'customer_sync_logs.synced_at',
                'customer_sync_logs.created_at',
            ]);

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('customer_sync_logs.customer_id', 'like', "%{$search}%")
                    ->orWhere('customers.full_name', 'like', "%{$search}%");
            });
        }

        $perPage = max(1, min(100, (int) $request->input('per_page', 20)));

        return $this->ok([
            'summary' => $summary,
            'logs' => $query->orderByDesc('customer_sync_logs.created_at')
                ->paginate($perPage),
        ], 'Customer sync logs retrieved successfully');
    }
}
