<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Customer;
use Illuminate\Http\Request;

class CustomerEditHistoryController extends ApiController
{
    public function index(Request $request, int $id)
    {
        // Customer viewing permission comes from the parent route group.
        $customer = Customer::query()
            ->where(function ($query) {
                $query->whereNull('customer_id')
                    ->orWhere('customer_id', 'not like', 'HFLTEST%');
            })
            ->findOrFail($id);

        $allowedFields = [
            'full_name', 'company_name', 'username',
            'phone', 'telegram', 'email', 'address',
            'province', 'customer_group', 'registration_date',
            'status', 'notes', 'customer_id', 'customer_code',
        ];

        $history = AuditLog::query()
            ->where('entity_type', 'customers')
            ->where('entity_id', (string) $customer->id)
            ->where('action', 'CUSTOMER_PROFILE_UPDATED')
            ->where('status', 'success')
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(function ($log) use ($allowedFields) {
                $fields = $log->metadata['changed_fields'] ?? [];

                return [
                    'id' => $log->id,
                    'user_name' => $log->user_name,
                    'changed_fields' => array_values(
                        array_intersect(
                            is_array($fields) ? $fields : [],
                            $allowedFields
                        )
                    ),
                    'created_at' => $log->created_at,
                ];
            });

        return $this->ok([
            'customer_id' => $customer->customer_id,
            'history' => $history,
        ]);
    }
}
